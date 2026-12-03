<?php
/**
 * Minimal PSR-4-style autoloader that follows WordPress file naming.
 *
 * SiteActivityTracker\Event_Manager             -> includes/class-event-manager.php
 * SiteActivityTracker\Detectors\Plugin_Detector -> detectors/class-plugin-detector.php
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Autoloader
 */
final class Autoloader {

	const PREFIX = 'SiteActivityTracker\\';

	/** @var string */
	private static $base_dir = '';

	/**
	 * Registers the autoloader.
	 *
	 * @param string $base_dir Plugin directory with trailing slash.
	 * @return void
	 */
	public static function register( $base_dir ) {
		self::$base_dir = rtrim( $base_dir, '/\\' ) . '/';
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Resolves a class name to a relative file path (pure, unit-testable).
	 *
	 * @param string $class Fully qualified class name.
	 * @return string|null Relative path or null when the class is not ours.
	 */
	public static function path_for( $class ) {
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return null;
		}
		$parts = explode( '\\', substr( $class, strlen( self::PREFIX ) ) );
		$name  = array_pop( $parts );
		$file  = 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';

		if ( empty( $parts ) ) {
			$dir = 'includes/';
		} else {
			$first = strtolower( $parts[0] );
			if ( in_array( $first, array( 'detectors', 'security', 'integrations', 'admin' ), true ) ) {
				$dir = strtolower( implode( '/', $parts ) ) . '/';
			} else {
				$dir = 'includes/' . strtolower( implode( '/', $parts ) ) . '/';
			}
		}
		return $dir . $file;
	}

	/**
	 * Loads a class file if it exists.
	 *
	 * @param string $class Class name.
	 * @return void
	 */
	public static function load( $class ) {
		$relative = self::path_for( $class );
		if ( null === $relative ) {
			return;
		}
		$candidates = array( $relative, preg_replace( '#/class-([^/]+)$#', '/interface-$1', $relative ) );
		foreach ( $candidates as $candidate ) {
			$path = self::$base_dir . $candidate;
			if ( is_readable( $path ) ) {
				require_once $path;
				return;
			}
		}
	}
}
