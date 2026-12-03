<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Plugin
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var Context */
	private $context;

	/** @var Event_Manager */
	private $events;

	/** @var Database */
	private $database;

	/** @var Notification_Manager|null */
	private $notifications = null;

	/**
	 * Boots the plugin once.
	 *
	 * @return Plugin
	 */
	public static function boot() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	/**
	 * Returns the booted instance (null before plugins_loaded).
	 *
	 * @return Plugin|null
	 */
	public static function instance() {
		return self::$instance;
	}

	/**
	 * Wires services. Detectors are registered in later stages.
	 *
	 * @return void
	 */
	private function init() {
		$this->database = new Database();
		$this->context  = Context::detect();
		$this->events   = new Event_Manager(
			$this->database,
			new Event_Normalizer(),
			new Source_Detector(),
			new Event_Deduplicator(),
			$this->context
		);

		// Initialize notification service
		$settings            = Settings::load();
		$this->notifications = new Notification_Manager( $settings->all() );
		Notification_Scheduler::register();
		Scheduled_Reports::register();
		Audit_Forwarder::register();
		Privacy_Integration::register();
		CLI_Command::register();

		add_action( 'shutdown', array( $this->events, 'flush' ), PHP_INT_MAX );
		add_action( 'wp_initialize_site', array( $this->database, 'on_new_site' ), 10, 1 );
		add_action( 'admin_init', array( $this->database, 'maybe_upgrade' ) );
		add_action( 'admin_init', array( 'SiteActivityTracker\\Detectors\\File_Integrity_Detector', 'ensure_scheduled' ) );

		add_filter( 'site_activity_tracker_category_enabled', array( $this, 'is_category_enabled' ), 10, 3 );
		add_filter( 'site_activity_tracker_before_store', array( $this, 'process_before_store' ) );
		add_action( 'site_activity_tracker_events_stored', array( $this, 'on_events_stored' ) );

		$this->register_detectors( new Wp_Environment() );
		$this->register_retention( $this->database );
		$this->register_admin( $this->database );
		$this->register_rest( $this->database );
		add_action( 'admin_init', array( __CLASS__, 'admin_housekeeping' ) );

		/**
		 * Fires when core services are ready. Detectors attach here.
		 *
		 * @param Event_Manager $events  Event manager.
		 * @param Context       $context Request context.
		 */
		do_action( 'site_activity_tracker_loaded', $this->events, $this->context );
	}

	/**
	 * Filters whether an event category is enabled based on saved settings.
	 *
	 * @param bool   $enabled  Default enabled flag.
	 * @param string $category Category slug.
	 * @param mixed  $event    Event object.
	 * @return bool
	 */
	public function is_category_enabled( $enabled, $category, $event = null ) {
		$settings = Settings::load();
		return $settings->is_category_enabled( $category );
	}

	/**
	 * Dispatches notifications for stored events, wrapped in suppression to prevent recursive logging.
	 *
	 * @param Event|array $events Stored events (a lone Event when WordPress unwrapped a one-element array).
	 * @return void
	 */
	public function on_events_stored( $events ) {
		// do_action() unwraps a one-element array holding an object, so a single Event arrives bare.
		$events = is_array( $events ) ? $events : ( null === $events ? array() : array( $events ) );
		if ( ! $this->notifications || ! $events ) {
			return;
		}

		$rows = array();
		foreach ( $events as $event ) {
			if ( $event instanceof Event ) {
				$row               = $event->to_row();
				$row['created_ts'] = (int) $event->get( 'timestamp' );
				$rows[]            = $row;
			} elseif ( is_array( $event ) ) {
				$rows[] = $event;
			}
		}

		if ( $rows ) {
			$this->events->suppress( function () use ( $rows ) {
				$this->notifications->send_notifications( $rows );
			} );
		}
	}

	/**
	 * Pre-store processing: impact classification, correlation session assignment, and tamper-evident hash chaining.
	 *
	 * @param Event $event Event.
	 * @return Event
	 */
	public function process_before_store( Event $event ) {
		if ( ! $event instanceof Event ) {
			return $event;
		}

		// 1. Impact Classification
		$row    = $event->to_row();
		$impact = Impact_Classifier::classify( $row );
		$event  = $event->with( array(
			'impact_level'  => $impact['level'],
			'impact_reason' => $impact['reason'],
		) );

		// 2. Session Correlation
		$event = Event_Correlator::process( $event );

		// 3. Cryptographic Hash Chaining (linked to previous stored event)
		$blog_id   = (int) $event->get( 'blog_id' );
		$prev_hash = ( $this->database instanceof Database || $this->database instanceof Event_Store ) ? $this->database->get_latest_event_hash( $blog_id ) : null;
		$event     = $event->with( array( 'previous_event_hash' => $prev_hash ) );

		$hash  = Integrity_Manager::compute_hash( $event->to_row(), $prev_hash );
		$event = $event->with( array( 'event_hash' => $hash ) );

		return $event;
	}

	/**
	 * Registers built-in detectors. A broken detector must never break boot.
	 *
	 * @param Environment $env Environment reader.
	 * @return void
	 */
	private function register_detectors( Environment $env ) {
		$names = apply_filters(
			'site_activity_tracker_builtin_detectors',
			array( 'Core_Detector', 'Plugin_Detector', 'Theme_Detector', 'Update_Detector', 'User_Detector', 'Login_Detector', 'File_Integrity_Detector', 'Customizer_Detector', 'Taxonomy_Detector', 'Comment_Detector', 'App_Password_Detector', 'Capability_Detector', 'Cron_Detector', 'Security_Option_Detector', 'Content_Detector', 'Settings_Detector', 'Media_Detector', 'Menu_Detector', 'Widget_Detector', 'Environment_Detector' )
		);
		foreach ( (array) $names as $name ) {
			try {
				$class    = __NAMESPACE__ . '\\Detectors\\' . $name;
				$detector = new $class( $this->events, $this->context, $env );
				$detector->register();
			} catch ( \Throwable $e ) {
				do_action( 'site_activity_tracker_error', $e );
			}
		}

		// WooCommerce Integration (Modular)
		if ( Integrations\WooCommerce\WooCommerce_Integration::is_active() ) {
			try {
				( new Integrations\WooCommerce\WooCommerce_Integration( $this->events, $this->context, $env ) )->register();
			} catch ( \Throwable $e ) {
				do_action( 'site_activity_tracker_error', $e );
			}
		}

		$optional_integrations = array(
			Integrations\Yoast\Yoast_Integration::class,
			Integrations\Elementor\Elementor_Integration::class,
			Integrations\GravityForms\Gravity_Forms_Integration::class,
			Integrations\ACF\ACF_Integration::class,
			Integrations\Forms\Form_Plugins_Integration::class,
			Integrations\SEO\SEO_Plugins_Integration::class,
			Integrations\Addons\Addon_Settings_Integration::class,
		);
		foreach ( $optional_integrations as $class ) {
			try {
				if ( $class::is_active() ) {
					( new $class( $this->events, $this->context, $env ) )->register();
				}
			} catch ( \Throwable $e ) {
				do_action( 'site_activity_tracker_error', $e );
			}
		}
	}

	/**
	 * Cron callbacks for retention. Settings are read lazily so ordinary requests pay nothing.
	 *
	 * @param Database $database Database.
	 * @return void
	 */
	private function register_retention( Database $database ) {
		$run = static function () use ( $database ) {
			try {
				( new Retention_Manager( $database, Settings::load() ) )->run();
			} catch ( \Throwable $e ) {
				do_action( 'site_activity_tracker_error', $e );
			}
		};
		add_action( Retention_Manager::HOOK, $run );
		add_action( Retention_Manager::CONTINUE_HOOK, $run );
	}

	/**
	 * Registers REST API endpoints.
	 *
	 * @param Database $database Database.
	 * @return void
	 */
	private function register_rest( Database $database ) {
		add_action( 'rest_api_init', static function () use ( $database ) {
			$repo       = new Event_Repository( $database, array( __CLASS__, 'search_users' ) );
			$controller = new API\REST_Controller( $repo );
			$controller->register_routes();
		} );
	}

	/**
	 * Admin UI exists only inside wp-admin (nothing is loaded on public pages).
	 *
	 * @param Database $database Database.
	 * @return void
	 */
	private function register_admin( Database $database ) {
		if ( ! is_admin() ) {
			return;
		}
		$repo = new Event_Repository( $database, array( __CLASS__, 'search_users' ) );
		( new Admin\Admin( $database ) )->register();
		( new Admin\Exporter( $repo ) )->register();
		( new Admin\Rollback( $repo, $this->events ) )->register();
	}

	/**
	 * Cheap, idempotent upkeep that only runs in the admin.
	 *
	 * @return void
	 */
	public static function admin_housekeeping() {
		Capabilities::maybe_upgrade();
		Retention_Manager::ensure_scheduled();
	}

	/**
	 * @param int[] $ids User ids.
	 * @return array id => display name
	 */
	public static function user_names( array $ids ) {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		foreach ( get_users( array( 'include' => $ids, 'fields' => array( 'ID', 'display_name' ) ) ) as $user ) {
			$out[ (int) $user->ID ] = (string) $user->display_name;
		}
		return $out;
	}

	/**
	 * @param string $word Search word.
	 * @return int[] Ids of users whose login/name matches.
	 */
	public static function search_users( $word ) {
		return array_map(
			'intval',
			get_users(
				array(
					'search'         => '*' . $word . '*',
					'search_columns' => array( 'user_login', 'user_nicename', 'display_name' ),
					'fields'         => 'ID',
					'number'         => 20,
				)
			)
		);
	}

	/**
	 * @return Event_Manager
	 */
	public function events() {
		return $this->events;
	}

	/**
	 * @return Context
	 */
	public function context() {
		return $this->context;
	}

	/**
	 * Activation: create schema (per site on network activation).
	 *
	 * @param bool $network_wide Whether network activated.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				self::setup_site();
				restore_current_blog();
			}
			return;
		}
		self::setup_site();
	}

	/**
	 * Everything one site needs: schema, capabilities, retention cron, detector baselines.
	 *
	 * @return void
	 */
	private static function setup_site() {
		( new Database() )->install();
		Capabilities::install();
		Retention_Manager::ensure_scheduled();
		Detectors\File_Integrity_Detector::ensure_scheduled();
		self::seed_state();
	}

	/**
	 * Seeds detector baselines (menus). Never allowed to break activation.
	 *
	 * @return void
	 */
	private static function seed_state() {
		try {
			Detectors\Menu_Detector::seed_baseline( new Wp_Environment() );
		} catch ( \Throwable $e ) {
			do_action( 'site_activity_tracker_error', $e );
		}
	}

	/**
	 * Deactivation: stop the retention cron. Data and capabilities are kept.
	 *
	 * @return void
	 */
	public static function deactivate() {
		Retention_Manager::unschedule();
		Detectors\File_Integrity_Detector::unschedule();
		Notification_Scheduler::unschedule();
		wp_clear_scheduled_hook( Scheduled_Reports::HOOK );
		wp_clear_scheduled_hook( Audit_Forwarder::FORWARD_HOOK );
		wp_clear_scheduled_hook( Audit_Forwarder::ANCHOR_HOOK );
	}
}
