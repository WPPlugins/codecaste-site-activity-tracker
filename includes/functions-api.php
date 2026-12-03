<?php
/**
 * Public developer API (global functions). More arrive with the Developer API stage.
 *
 * @package SiteActivityTracker
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'site_activity_tracker_log_event' ) ) {
	/**
	 * Logs a custom event. It passes through normalization, attribution,
	 * deduplication and storage like every built-in event.
	 *
	 * @param array  $event    Keys: event_type, object_type, object_id, object_name, action,
	 *                         before_value, after_value, user_id (optional), metadata (optional).
	 * @param string $detector Optional identifier of the calling detector/integration.
	 * @return bool True when the event was queued.
	 */
	function site_activity_tracker_log_event( array $event, $detector = 'api' ) {
		$plugin = \SiteActivityTracker\Plugin::instance();
		if ( ! $plugin ) {
			return false;
		}
		return $plugin->events()->record( $event, (string) $detector );
	}
}

if ( ! function_exists( 'site_activity_tracker_register_event_detector' ) ) {
	/**
	 * Registers a custom third-party event detector callback.
	 *
	 * @param string $id   Unique detector ID.
	 * @param array  $args Registration args ('callback' => callable, 'event_types' => string[]).
	 * @return bool True on success.
	 */
	function site_activity_tracker_register_event_detector( $id, array $args ) {
		return \SiteActivityTracker\Developer_API::register_detector( $id, $args );
	}
}

