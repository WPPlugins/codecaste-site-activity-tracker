<?php
/**
 * Public Developer API Class.
 *
 * Provides static methods for registering third-party custom detectors and dispatching custom events.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Developer_API
 */
class Developer_API {

	/** @var array Registered custom detectors. */
	private static $registry = array();

	/**
	 * Registers a custom detector.
	 *
	 * @param string $id   Unique detector identifier.
	 * @param array  $args Registration args ('callback' => callable, 'event_types' => string[]).
	 * @return bool
	 */
	public static function register_detector( $id, array $args ) {
		$id = sanitize_key( $id );
		if ( ! $id || empty( $args['callback'] ) || ! is_callable( $args['callback'] ) ) {
			return false;
		}

		self::$registry[ $id ] = array(
			'callback'    => $args['callback'],
			'event_types' => isset( $args['event_types'] ) ? (array) $args['event_types'] : array(),
		);

		add_action( 'site_activity_tracker_loaded', static function ( Event_Manager $events, Context $context ) use ( $id, $args ) {
			try {
				call_user_func( $args['callback'], $events, $context, $id );
			} catch ( \Throwable $e ) {
				do_action( 'site_activity_tracker_error', $e );
			}
		}, 10, 2 );

		return true;
	}

	/**
	 * Gets all registered custom detectors.
	 *
	 * @return array
	 */
	public static function get_registered_detectors() {
		return self::$registry;
	}
}
