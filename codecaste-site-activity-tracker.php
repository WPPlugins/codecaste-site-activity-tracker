<?php
/**
 * Plugin Name:       CodeCaste Site Activity Tracker
 * Description:       Know exactly what changed on your WordPress website. Something broke? Find out what changed.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            CodeCaste
 * Author URI:        https://www.codecaste.com/
 * License:           GPL-2.0-or-later
 * Text Domain:       codecaste-site-activity-tracker
 *
 * @package SiteActivityTracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SITE_ACTIVITY_TRACKER_VERSION', '1.0.0' );
define( 'SITE_ACTIVITY_TRACKER_DB_VERSION', '4' );
define( 'SITE_ACTIVITY_TRACKER_FILE', __FILE__ );
define( 'SITE_ACTIVITY_TRACKER_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITE_ACTIVITY_TRACKER_URL', plugin_dir_url( __FILE__ ) );

require_once SITE_ACTIVITY_TRACKER_DIR . 'includes/class-autoloader.php';
\SiteActivityTracker\Autoloader::register( SITE_ACTIVITY_TRACKER_DIR );

require_once SITE_ACTIVITY_TRACKER_DIR . 'includes/functions-api.php';

register_activation_hook( __FILE__, array( '\SiteActivityTracker\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\SiteActivityTracker\Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\SiteActivityTracker\Plugin', 'boot' ), 5 );
