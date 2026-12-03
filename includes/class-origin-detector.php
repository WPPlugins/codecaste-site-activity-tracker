<?php
/**
 * Finds WHAT TRIGGERED a change by scanning the PHP call stack.
 *
 * When a change is recorded, the call stack still contains the code that caused it. The
 * innermost frame that is not WordPress core and not this plugin is the best evidence of
 * the real origin (a plugin, a theme, a must-use plugin). When only core frames exist, the
 * entry script (for example wp-admin/options.php) is reported instead.
 *
 * Only file paths relative to wp-content are stored, never arguments or values.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Origin_Detector
 */
class Origin_Detector {

	const MAX_FRAMES = 40;

	/**
	 * Scans the current call stack.
	 *
	 * @return array Metadata keys: origin_type, origin_slug, origin_file, request_screen (omitted when unknown).
	 */
	public static function detect() {
		$out    = array();
		$roots  = self::roots();
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_FRAMES ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$files  = array();
		foreach ( $frames as $frame ) {
			if ( isset( $frame['file'] ) && is_string( $frame['file'] ) ) {
				$files[] = $frame['file'];
			}
		}

		$found = self::origin_from_files( $files, $roots );
		if ( $found ) {
			$out = $found;
		}

		$screen = self::request_screen();
		if ( '' !== $screen ) {
			$out['request_screen'] = $screen;
		}
		return $out;
	}

	/**
	 * Pure classification of a list of stack files (innermost first). Unit-testable.
	 *
	 * @param string[] $files Absolute file paths, innermost call first.
	 * @param array    $roots Keys: self, plugins, mu_plugins, themes, core (absolute dirs, normalized, no trailing slash).
	 * @return array|null origin_type, origin_slug, origin_file; null when nothing identifiable.
	 */
	public static function origin_from_files( array $files, array $roots ) {
		$core_entry = null;
		foreach ( $files as $file ) {
			$file = self::norm( $file );
			if ( '' !== $roots['self'] && 0 === strpos( $file, $roots['self'] . '/' ) ) {
				continue;
			}
			$hit = self::match_root( $file, $roots['plugins'], 'plugin' );
			if ( ! $hit ) {
				$hit = self::match_root( $file, $roots['mu_plugins'], 'mu-plugin' );
			}
			if ( ! $hit ) {
				$hit = self::match_root( $file, $roots['themes'], 'theme' );
			}
			if ( $hit ) {
				return $hit;
			}
			if ( null === $core_entry && '' !== $roots['core'] && 0 === strpos( $file, $roots['core'] . '/' ) ) {
				$relative = substr( $file, strlen( $roots['core'] ) + 1 );
				// Remember the outermost core entry script (wp-admin/*.php or wp-cron.php), not core internals.
				if ( 1 === preg_match( '#^(wp-admin/[A-Za-z0-9_\-]+\.php|wp-cron\.php|xmlrpc\.php|wp-login\.php)$#', $relative ) ) {
					$core_entry = array(
						'origin_type' => 'core',
						'origin_slug' => 'wordpress',
						'origin_file' => $relative,
					);
				}
			}
		}
		return $core_entry ? $core_entry : null;
	}

	/**
	 * @param string $file Normalized absolute path.
	 * @param string $root Normalized root dir.
	 * @param string $type origin_type.
	 * @return array|null
	 */
	private static function match_root( $file, $root, $type ) {
		if ( '' === $root || 0 !== strpos( $file, $root . '/' ) ) {
			return null;
		}
		$relative = substr( $file, strlen( $root ) + 1 );
		$slash    = strpos( $relative, '/' );
		$slug     = false === $slash ? preg_replace( '/\.php$/', '', $relative ) : substr( $relative, 0, $slash );
		if ( '' === $slug || strlen( $relative ) > 190 ) {
			return null;
		}
		return array(
			'origin_type' => $type,
			'origin_slug' => $slug,
			'origin_file' => $relative,
		);
	}

	/**
	 * @return array
	 */
	private static function roots() {
		$plugins = defined( 'SITE_ACTIVITY_TRACKER_FILE' ) ? Paths::plugins_dir() : '';
		$mu      = defined( 'SITE_ACTIVITY_TRACKER_FILE' ) ? Paths::mu_plugins_dir() : '';
		$themes  = function_exists( 'get_theme_root' ) ? get_theme_root() : '';
		return array(
			'self'       => defined( 'SITE_ACTIVITY_TRACKER_DIR' ) ? self::norm( SITE_ACTIVITY_TRACKER_DIR ) : '',
			'plugins'    => self::norm( $plugins ),
			'mu_plugins' => self::norm( $mu ),
			'themes'     => self::norm( $themes ),
			'core'       => defined( 'ABSPATH' ) ? self::norm( ABSPATH ) : '',
		);
	}

	/**
	 * What the request was: the entry script plus the admin page slug (never other query values).
	 *
	 * @return string
	 */
	public static function request_screen() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'wp-cli';
		}
		if ( 'cli' === PHP_SAPI ) {
			return '';
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) && is_string( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\-]+\.php\z/', $script ) ) {
			return '';
		}
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen label, never acted on.
		if ( '' !== $page && 1 === preg_match( '/^[a-z0-9_\-]{1,64}\z/', $page ) ) {
			return $script . '?page=' . $page;
		}
		return $script;
	}

	/**
	 * @param string $path Path.
	 * @return string Forward slashes, no trailing slash.
	 */
	private static function norm( $path ) {
		return rtrim( str_replace( '\\', '/', (string) $path ), '/' );
	}
}
