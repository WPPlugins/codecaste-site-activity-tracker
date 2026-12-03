<?php
/**
 * Resolves WordPress directories without relying on hard-coded constants.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Paths
 */
class Paths {

	/**
	 * Directory that contains all regular plugins (parent of this plugin's folder).
	 *
	 * @return string No trailing slash.
	 */
	public static function plugins_dir() {
		return dirname( untrailingslashit( plugin_dir_path( SITE_ACTIVITY_TRACKER_FILE ) ) );
	}

	/**
	 * The wp-content directory (parent of the plugins directory).
	 *
	 * @return string No trailing slash.
	 */
	public static function content_dir() {
		return dirname( self::plugins_dir() );
	}

	/**
	 * The must-use plugins directory, or an empty string when it cannot be determined.
	 *
	 * @return string No trailing slash.
	 */
	public static function mu_plugins_dir() {
		if ( function_exists( 'wp_get_mu_plugins' ) ) {
			$files = wp_get_mu_plugins();
			if ( ! empty( $files ) ) {
				return dirname( (string) reset( $files ) );
			}
		}
		$default = self::content_dir() . '/mu-plugins';
		return is_dir( $default ) ? $default : '';
	}

	/**
	 * Absolute path of a file in the site's home directory (e.g. .htaccess).
	 *
	 * @param string $file File name.
	 * @return string
	 */
	public static function home_file( $file ) {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return trailingslashit( get_home_path() ) . ltrim( $file, '/\\' );
	}
}
