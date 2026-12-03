<?php
/**
 * Persistence contract used by the Event_Manager (lets tests swap in a fake).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Interface Event_Store
 */
interface Event_Store {

	/**
	 * Inserts one row.
	 *
	 * @param array $row Column => value.
	 * @return int|false Inserted id or false.
	 */
	public function insert( array $row );

	/**
	 * Whether a row with this fingerprint exists within the recent window.
	 *
	 * When an object type and id are given, a match only counts while it is still the
	 * object's latest event: if the object changed to something else since, a repeat of
	 * the earlier change is a genuine new change (A to B, B to A, A to B), not a duplicate.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @param int    $blog_id     Blog id.
	 * @param int    $seconds     Window in seconds.
	 * @param string $object_type Optional object type.
	 * @param string $object_id   Optional object id.
	 * @return bool
	 */
	public function recent_fingerprint_exists( $fingerprint, $blog_id, $seconds, $object_type = '', $object_id = '' );

	/**
	 * Gets the event_hash of the most recent event on this blog.
	 *
	 * @param int $blog_id Blog id.
	 * @return string|null Hash or null if no previous event.
	 */
	public function get_latest_event_hash( $blog_id );
}
