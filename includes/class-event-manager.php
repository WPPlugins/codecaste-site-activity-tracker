<?php
/**
 * Event pipeline: buffer -> attribute -> deduplicate -> store.
 *
 * Detectors only call record(). Nothing touches the database until shutdown,
 * and no monitoring failure may ever surface as a fatal error (spec section 50).
 * Impact classification and correlation attach later via the
 * `site_activity_tracker_before_store` filter.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Manager
 */
class Event_Manager {

	/** Cross-request duplicate window in seconds (only a repeat of an object's latest event counts as a duplicate). */
	const DEDUP_WINDOW = 60;

	/** Option-name prefix of this plugin's own options (never monitored). */
	const INTERNAL_OPTION_PREFIX = 'site_activity_tracker_';

	/** @var Event_Store */
	private $store;
	/** @var Event_Normalizer */
	private $normalizer;
	/** @var Source_Detector */
	private $source;
	/** @var Event_Deduplicator */
	private $dedup;
	/** @var Context */
	private $context;

	/** @var array[] Each: array( 'event' => Event, 'snapshot' => array ). */
	private $buffer = array();
	/** @var int Pause depth; >0 means recording is suppressed. */
	private $paused = 0;
	/** @var bool */
	private $flushing = false;
	/** @var string Real DB base prefix captured at boot (detects temporary test environments). */
	private $home_prefix = '';

	/**
	 * @param Event_Store      $store      Store.
	 * @param Event_Normalizer $normalizer Normalizer.
	 * @param Source_Detector  $source     Source detector.
	 * @param Event_Deduplicator $dedup    Deduplicator.
	 * @param Context          $context    Context.
	 */
	public function __construct( Event_Store $store, Event_Normalizer $normalizer, Source_Detector $source, Event_Deduplicator $dedup, Context $context ) {
		$this->store      = $store;
		$this->normalizer = $normalizer;
		$this->source     = $source;
		$this->dedup      = $dedup;
		$this->context    = $context;
		$this->home_prefix = self::current_base_prefix();
	}

	/**
	 * Current DB base prefix, or '' when unavailable.
	 *
	 * @return string
	 */
	private static function current_base_prefix() {
		global $wpdb;
		if ( is_object( $wpdb ) && isset( $wpdb->base_prefix ) && is_string( $wpdb->base_prefix ) ) {
			return $wpdb->base_prefix;
		}
		return '';
	}

	/**
	 * True while WordPress is running a throw-away install/test environment whose changes are
	 * not changes to this site. Examples: wp_install() inside wp_installing(), and the Plugin
	 * Check plugin, which swaps $wpdb to a temporary table prefix and runs wp_install() with a
	 * dummy "plugincheck" admin, "Plugin Check" title, discouraged indexing and default crons.
	 *
	 * @return bool
	 */
	public function in_temporary_environment() {
		$temporary = ( function_exists( 'wp_installing' ) && wp_installing() )
			|| ( '' !== $this->home_prefix && self::current_base_prefix() !== $this->home_prefix );
		/**
		 * Filters whether recording is skipped because of a temporary environment.
		 *
		 * @param bool $temporary Detected state.
		 */
		return (bool) apply_filters( 'site_activity_tracker_is_temporary_environment', $temporary );
	}

	/**
	 * Whether an option belongs to this plugin (settings detectors must skip it).
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	public static function is_internal_option( $option ) {
		return 0 === strpos( (string) $option, self::INTERNAL_OPTION_PREFIX );
	}

	/**
	 * Suppresses recording while the callback runs (plugin-internal operations).
	 *
	 * @param callable $callback Callback.
	 * @return mixed Callback result.
	 */
	public function suppress( $callback ) {
		++$this->paused;
		try {
			return call_user_func( $callback );
		} finally {
			--$this->paused;
		}
	}

	/**
	 * Checks whether recording is currently suppressed.
	 *
	 * @return bool
	 */
	public function is_suppressed() {
		return $this->paused > 0 || $this->flushing;
	}

	/**
	 * Queues an event. Safe to call from any hook; never throws.
	 *
	 * @param array  $raw      Raw event fields.
	 * @param string $detector Reporting detector id.
	 * @return bool True when queued.
	 */
	public function record( array $raw, $detector = '' ) {
		try {
			// Paused (internal operation) or mid-flush (prevents recursive logging).
			if ( $this->paused > 0 || $this->flushing ) {
				return false;
			}
			// Installer / Plugin Check sandbox: not a real change to this site.
			if ( $this->in_temporary_environment() ) {
				return false;
			}
			$event = $this->normalizer->normalize( $raw, $detector );
			if ( null === $event ) {
				return false;
			}

			$category = (string) strtok( $event->get( 'event_type' ), '.' );
			if ( ! apply_filters( 'site_activity_tracker_category_enabled', true, $category, $event ) ) {
				return false;
			}

			// Root-cause evidence: which plugin/theme/core file triggered this, and from which screen.
			$origin = Origin_Detector::detect();
			if ( $origin ) {
				$meta  = $event->get( 'metadata' );
				$event = $event->with( array( 'metadata' => array_merge( $origin, $meta ) ) );
			}

			$snapshot = $this->context->snapshot();
			if ( null === $event->get( 'user_id' ) && $snapshot['user_id'] > 0 && ! array_key_exists( 'user_id', $raw ) ) {
				$event = $event->with( array( 'user_id' => (int) $snapshot['user_id'] ) );
			}

			$this->buffer[] = array(
				'event'    => $event,
				'snapshot' => $snapshot,
			);

			// Events raised after shutdown already ran would otherwise be lost.
			if ( did_action( 'shutdown' ) ) {
				$this->flush();
			}
			return true;
		} catch ( \Throwable $e ) {
			$this->report( $e );
			return false;
		}
	}

	/**
	 * Attributes, deduplicates and stores everything buffered. Runs on shutdown.
	 *
	 * @return void
	 */
	public function flush() {
		if ( $this->flushing || ! $this->buffer ) {
			return;
		}
		$this->flushing = true;
		$observed       = count( $this->buffer );
		$stored         = 0;
		$unique_count   = 0;

		try {
			$resolved = array();
			foreach ( $this->buffer as $item ) {
				try {
					$resolved[] = $this->source->resolve( $item['event'], $item['snapshot'] );
				} catch ( \Throwable $e ) {
					$this->report( $e );
				}
			}
			$this->buffer = array();

			$unique       = $this->dedup->collapse( $resolved );
			$unique_count = count( $unique );

			$stored_events = array();
			$has_lock      = false;
			if ( $this->store instanceof Database ) {
				$has_lock = $this->store->acquire_chain_lock( (int) get_current_blog_id() );
				if ( ! $has_lock ) {
					// One more attempt, then continue: dropping audit events is worse than a possible chain fork.
					$has_lock = $this->store->acquire_chain_lock( (int) get_current_blog_id() );
				}
				if ( ! $has_lock ) {
					$this->report( new \RuntimeException( 'Hash-chain lock unavailable; events were stored without it and the chain may need a manual integrity check.' ) );
				}
			}
			try {
				foreach ( $unique as $event ) {
					try {
						if ( $this->store->recent_fingerprint_exists( $event->get( 'fingerprint' ), $event->get( 'blog_id' ), self::DEDUP_WINDOW, (string) $event->get( 'object_type' ), (string) $event->get( 'object_id' ) ) ) {
							continue;
						}
						/**
						 * Last stage before storage: impact classifier and correlator hook here.
						 *
						 * @param Event $event Event about to be stored.
						 */
						$event = apply_filters( 'site_activity_tracker_before_store', $event );
						if ( $event instanceof Event && $this->store->insert( $event->to_row() ) ) {
							++$stored;
							$stored_events[] = $event;
						}
					} catch ( \Throwable $e ) {
						$this->report( $e );
					}
				}
			} finally {
				if ( $has_lock && $this->store instanceof Database ) {
					$this->store->release_chain_lock( (int) get_current_blog_id() );
				}
			}

			if ( $stored_events ) {
				do_action( 'site_activity_tracker_events_stored', $stored_events );
			}
		} catch ( \Throwable $e ) {
			$this->report( $e );
		} finally {
			$this->buffer   = array();
			$this->flushing = false;
		}

		/**
		 * Debug/Phase 0 statistics for one flush.
		 *
		 * @param array $stats observed (captured), unique (after in-request dedup), stored.
		 */
		do_action(
			'site_activity_tracker_flush_stats',
			array(
				'observed' => $observed,
				'unique'   => $unique_count,
				'stored'   => $stored,
			)
		);
	}

	/**
	 * Swallows monitoring errors; surfaces them only to debug logs and a hook.
	 *
	 * @param \Throwable $e Error.
	 * @return void
	 */
	private function report( \Throwable $e ) {
		do_action( 'site_activity_tracker_error', $e );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'Site Activity Tracker: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
