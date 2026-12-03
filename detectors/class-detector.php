<?php
/**
 * Base class for detectors.
 *
 * A detector only DETECTS and reports to the Event_Manager. It never writes
 * to the database. Hook callbacks are wrapped so an exception inside a
 * detector can never break the request that triggered the hook, and observer
 * filters always return their original value untouched.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Class Detector
 */
abstract class Detector {

	/** @var Event_Manager */
	protected $events;
	/** @var Context */
	protected $context;
	/** @var Environment */
	protected $env;

	/**
	 * @param Event_Manager $events  Event manager.
	 * @param Context       $context Request context.
	 * @param Environment   $env     Environment reader.
	 */
	public function __construct( Event_Manager $events, Context $context, Environment $env ) {
		$this->events  = $events;
		$this->context = $context;
		$this->env     = $env;
	}

	/**
	 * @return string Stable detector id (stored in observed_by).
	 */
	abstract public function id();

	/**
	 * Attaches WordPress hooks.
	 *
	 * @return void
	 */
	abstract public function register();

	/**
	 * @param array $raw Raw event fields.
	 * @return bool
	 */
	protected function emit( array $raw ) {
		return $this->events->record( $raw, $this->id() );
	}

	/**
	 * Safely attaches an action handler (a public method of this class).
	 *
	 * @param string $tag      Hook name.
	 * @param string $method   Public method name.
	 * @param int    $priority Priority.
	 * @param int    $args     Accepted argument count.
	 * @return void
	 */
	protected function listen( $tag, $method, $priority = 10, $args = 1 ) {
		$self = $this;
		add_action(
			$tag,
			function () use ( $self, $method ) {
				try {
					call_user_func_array( array( $self, $method ), func_get_args() );
				} catch ( \Throwable $e ) {
					do_action( 'site_activity_tracker_error', $e );
				}
			},
			$priority,
			$args
		);
	}

	/**
	 * Safely attaches an OBSERVER filter: the handler's return value is ignored
	 * and the first argument is always passed through unchanged.
	 *
	 * @param string $tag      Hook name.
	 * @param string $method   Public method name.
	 * @param int    $priority Priority.
	 * @param int    $args     Accepted argument count.
	 * @return void
	 */
	protected function intercept( $tag, $method, $priority = 10, $args = 1 ) {
		$self = $this;
		add_filter(
			$tag,
			function () use ( $self, $method ) {
				$passed = func_get_args();
				try {
					call_user_func_array( array( $self, $method ), $passed );
				} catch ( \Throwable $e ) {
					do_action( 'site_activity_tracker_error', $e );
				}
				return $passed[0];
			},
			$priority,
			$args
		);
	}

	/**
	 * @param mixed $file Candidate plugin basename path.
	 * @return bool
	 */
	public static function valid_plugin_file( $file ) {
		return is_string( $file )
			&& strlen( $file ) <= 191
			&& false === strpos( $file, '..' )
			&& 1 === preg_match( '#^[A-Za-z0-9_\-\.]+(/[A-Za-z0-9_\-\.]+)*\.php$#', $file );
	}

	/**
	 * @param mixed $slug Candidate theme directory slug.
	 * @return bool
	 */
	public static function valid_theme_slug( $slug ) {
		return is_string( $slug ) && strlen( $slug ) <= 191 && 1 === preg_match( '#^[A-Za-z0-9_\-\.]+$#', $slug ) && '.' !== $slug[0];
	}

	/**
	 * Strict id parsing for values that arrive from hooks. Casting is unsafe: (int) on an
	 * object warns and yields 1, on a non-empty array yields 1. Only a positive integer or a
	 * digit string is an id; anything else is 0.
	 *
	 * @param mixed $value Candidate id.
	 * @return int
	 */
	public static function to_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( is_string( $value ) && ctype_digit( $value ) && strlen( $value ) <= 18 ) {
			return (int) $value;
		}
		return 0;
	}

	/**
	 * "woocommerce/woocommerce.php" => "woocommerce"; "hello.php" => "hello".
	 *
	 * @param string $plugin_file Plugin basename path.
	 * @return string
	 */
	public static function plugin_slug( $plugin_file ) {
		$pos = strpos( $plugin_file, '/' );
		return false !== $pos ? substr( $plugin_file, 0, $pos ) : preg_replace( '/\.php$/', '', $plugin_file );
	}

	/**
	 * Reads a property from an object or array (WordPress mixes both).
	 *
	 * @param mixed  $item Object or array.
	 * @param string $key  Property.
	 * @return mixed|null
	 */
	protected static function prop( $item, $key ) {
		if ( is_object( $item ) && isset( $item->$key ) ) {
			return $item->$key;
		}
		if ( is_array( $item ) && isset( $item[ $key ] ) ) {
			return $item[ $key ];
		}
		return null;
	}

	/**
	 * Diffs two auto-update lists.
	 *
	 * @param mixed $old Old option value.
	 * @param mixed $new New option value.
	 * @return array array( 'enabled' => string[], 'disabled' => string[] )
	 */
	protected static function diff_lists( $old, $new ) {
		$old = is_array( $old ) ? array_map( 'strval', $old ) : array();
		$new = is_array( $new ) ? array_map( 'strval', $new ) : array();
		return array(
			'enabled'  => array_values( array_diff( $new, $old ) ),
			'disabled' => array_values( array_diff( $old, $new ) ),
		);
	}
}
