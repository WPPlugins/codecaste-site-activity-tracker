<?php
/**
 * Admin integration: menu and assets. Only ever constructed inside wp-admin, and
 * assets load only on this plugin's own screens.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Admin;

use SiteActivityTracker\Admin\Pages\Dashboard_Page;
use SiteActivityTracker\Admin\Pages\Security_Page;
use SiteActivityTracker\Admin\Pages\Settings_Page;
use SiteActivityTracker\Capabilities;
use SiteActivityTracker\Event_Repository;
use SiteActivityTracker\Event_Presenter;
use SiteActivityTracker\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Class Admin
 */
class Admin {

	/** @var Dashboard_Page */
	private $dashboard;
	/** @var Dashboard_Widget */
	private $widget;
	/** @var Security_Page */
	private $security;
	/** @var Settings_Page */
	private $settings;

	/** @var string[] Screen hooks returned by add_menu_page/add_submenu_page. */
	private $hooks = array();

	/**
	 * @param Database|null $database Database instance.
	 */
	public function __construct( Database $database = null ) {
		$database             = $database ?: new Database();
		$repo                 = new Event_Repository( $database, array( '\SiteActivityTracker\Plugin', 'search_users' ) );
		$presenter            = new Event_Presenter( wp_timezone(), (string) get_option( 'date_format', 'j F Y' ), (string) get_option( 'time_format', 'g:i A' ) );
		$user_names_cb        = array( '\SiteActivityTracker\Plugin', 'user_names' );

		$this->dashboard      = new Dashboard_Page( $repo, $presenter, $user_names_cb );
		$this->widget         = new Dashboard_Widget( $repo, $presenter, $user_names_cb );
		$this->security       = new Security_Page();
		$this->settings       = new Settings_Page( $database );
	}

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );

		$this->widget->register();
	}

	/**
	 * Hides the WordPress sub-menu flyout: navigation lives in the in-page tab bar instead.
	 *
	 * The pages stay registered (so capability checks, URLs and screen hooks keep working);
	 * only the menu list is hidden. Added as inline CSS on every admin screen because the menu is global.
	 *
	 * @return void
	 */
	public function hide_submenu() {
		$id = 'toplevel_page_' . Dashboard_Page::SLUG;
		$css = '#' . $id . ' .wp-submenu{display:none!important}#' . $id . '.wp-has-current-submenu:after,#' . $id . '.wp-has-submenu.wp-has-current-submenu:after{display:none}';
		wp_register_style( 'site-activity-tracker-menu', false, array(), SITE_ACTIVITY_TRACKER_VERSION );
		wp_enqueue_style( 'site-activity-tracker-menu' );
		wp_add_inline_style( 'site-activity-tracker-menu', $css );
	}

	/**
	 * Registers primary menu and submenus.
	 *
	 * @return void
	 */
	public function menu() {
		$main_hook = (string) add_menu_page(
			__( 'Site Activity Tracker', 'codecaste-site-activity-tracker' ),
			__( 'Site Activity Tracker', 'codecaste-site-activity-tracker' ),
			Capabilities::VIEW,
			Dashboard_Page::SLUG,
			array( $this->dashboard, 'render' ),
			'dashicons-backup',
			80
		);
		$this->hooks[] = $main_hook;

		$this->hooks[] = (string) add_submenu_page(
			Dashboard_Page::SLUG,
			__( 'Dashboard', 'codecaste-site-activity-tracker' ),
			__( 'Dashboard', 'codecaste-site-activity-tracker' ),
			Capabilities::VIEW,
			Dashboard_Page::SLUG,
			array( $this->dashboard, 'render' )
		);

		$this->hooks[] = (string) add_submenu_page(
			Dashboard_Page::SLUG,
			__( 'Security Hygiene', 'codecaste-site-activity-tracker' ),
			__( 'Security Hygiene', 'codecaste-site-activity-tracker' ),
			Capabilities::VIEW,
			Security_Page::SLUG,
			array( $this->security, 'render' )
		);

		$this->hooks[] = (string) add_submenu_page(
			Dashboard_Page::SLUG,
			__( 'Settings', 'codecaste-site-activity-tracker' ),
			__( 'Settings', 'codecaste-site-activity-tracker' ),
			Capabilities::SETTINGS,
			Settings_Page::SLUG,
			array( $this->settings, 'render' )
		);
	}

	/**
	 * Enqueues admin styles only on plugin screens.
	 *
	 * @param string $hook Current admin screen hook.
	 * @return void
	 */
	public function assets( $hook ) {
		$this->hide_submenu();
		// The dashboard widget lives on the main WordPress dashboard and needs the same stylesheet.
		if ( 'index.php' === $hook && current_user_can( Capabilities::VIEW ) ) {
			wp_enqueue_style( 'site-activity-tracker-admin', SITE_ACTIVITY_TRACKER_URL . 'admin/css/admin.css', array(), SITE_ACTIVITY_TRACKER_VERSION );
			return;
		}
		if ( ! in_array( $hook, $this->hooks, true ) ) {
			return;
		}
		wp_enqueue_style( 'site-activity-tracker-admin', SITE_ACTIVITY_TRACKER_URL . 'admin/css/admin.css', array(), SITE_ACTIVITY_TRACKER_VERSION );
		wp_enqueue_script( 'site-activity-tracker-rollback', SITE_ACTIVITY_TRACKER_URL . 'admin/js/rollback.js', array(), SITE_ACTIVITY_TRACKER_VERSION, true );
		wp_enqueue_script( 'site-activity-tracker-settings', SITE_ACTIVITY_TRACKER_URL . 'admin/js/settings.js', array(), SITE_ACTIVITY_TRACKER_VERSION, true );
	}
}
