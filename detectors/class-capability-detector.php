<?php
/**
 * User capabilities and explicitly monitored user metadata.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Capability_Detector
 */
class Capability_Detector extends Detector {

	/** @var array user id => key => prior value captured before updates. */
	private $before = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'capability_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'update_user_meta', 'on_before_update', 10, 4 );
		$this->listen( 'updated_user_meta', 'on_updated', 10, 4 );
		$this->listen( 'added_user_meta', 'on_added', 10, 4 );
		$this->listen( 'delete_user_meta', 'on_deleted', 10, 4 );
	}

	/**
	 * update_user_meta action fires before the value changes.
	 *
	 * @param int    $meta_id Meta id.
	 * @param int    $user_id User id.
	 * @param string $key Meta key.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function on_before_update( $meta_id, $user_id, $key, $value ) {
		unset( $meta_id );
		$this->remember_before( $user_id, $key, $value );
	}

	/**
	 * @param int    $meta_id Meta id.
	 * @param int    $user_id User id.
	 * @param string $key Meta key.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function on_updated( $meta_id, $user_id, $key, $value ) {
		unset( $meta_id );
		$this->record_change( 'updated', $user_id, $key, $value );
	}

	/**
	 * @param int    $meta_id Meta id.
	 * @param int    $user_id User id.
	 * @param string $key Meta key.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function on_added( $meta_id, $user_id, $key, $value ) {
		unset( $meta_id );
		$this->record_change( 'added', $user_id, $key, $value );
	}

	/**
	 * delete_user_meta action fires before deletion.
	 *
	 * @param int    $meta_id Meta id.
	 * @param int    $user_id User id.
	 * @param string $key Meta key.
	 * @param mixed  $value Old value.
	 * @return void
	 */
	public function on_deleted( $meta_id, $user_id, $key, $value ) {
		unset( $meta_id );
		$this->record_change( 'deleted', $user_id, $key, null, $value );
	}

	/**
	 * @param mixed $user_id User id.
	 * @param mixed $key Meta key.
	 * @param mixed $new New value.
	 * @return void
	 */
	private function remember_before( $user_id, $key, $new ) {
		$id = self::to_id( $user_id );
		if ( $id <= 0 || ! $this->monitored_key( $key ) ) {
			return;
		}
		$old = function_exists( 'get_user_meta' ) ? get_user_meta( $id, $key, true ) : null;
		$this->before[ $id ][ $key ] = array(
			'value'   => $old,
			'changed' => $old !== $new,
		);
	}

	/**
	 * Values are compared internally but never copied into events.
	 *
	 * @param string $action Operation.
	 * @param mixed  $user_id User id.
	 * @param mixed  $key Meta key.
	 * @param mixed  $new New value.
	 * @param mixed  $old Old value for deletions.
	 * @return void
	 */
	private function record_change( $action, $user_id, $key, $new, $old = null ) {
		$id = self::to_id( $user_id );
		if ( $id <= 0 || ! $this->monitored_key( $key ) ) {
			return;
		}
		if ( 'updated' === $action ) {
			$snapshot = isset( $this->before[ $id ][ $key ] ) ? $this->before[ $id ][ $key ] : null;
			unset( $this->before[ $id ][ $key ] );
			if ( ! $snapshot || empty( $snapshot['changed'] ) ) {
				return;
			}
		}
		$is_cap = $this->is_capabilities_key( $key );
		$event  = $is_cap ? 'user.capability_changed' : 'user.meta_changed';
		$snap   = $this->env->user_snapshot( $id );
		$this->emit(
			array(
				'event_type'  => $event,
				'object_type' => 'user',
				'object_id'   => (string) $id,
				'object_name' => $snap ? $snap['login'] : '#' . $id,
				'action'      => $is_cap ? 'capability_changed' : 'meta_' . $action,
				'metadata'    => array(
					'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- This records the changed key; it is not a database query predicate.
					'target_user_id' => $id,
				),
			)
		);
		unset( $new, $old );
	}

	/**
	 * Checks if a meta key is a WordPress capabilities key for any blog prefix.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private function is_capabilities_key( $key ) {
		return is_string( $key ) && (bool) preg_match( '/(^|_)capabilities$/', $key );
	}

	/**
	 * Checks if a meta key is a WordPress user level key for any blog prefix.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private function is_user_level_key( $key ) {
		return is_string( $key ) && (bool) preg_match( '/(^|_)user_level$/', $key );
	}

	/**
	 * Resolves the blog-specific capabilities meta key.
	 *
	 * @return string
	 */
	private function cap_meta_key() {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ) {
			return $wpdb->get_blog_prefix() . 'capabilities';
		}
		if ( is_object( $wpdb ) && isset( $wpdb->prefix ) && is_string( $wpdb->prefix ) ) {
			return $wpdb->prefix . 'capabilities';
		}
		return 'wp_capabilities';
	}

	/**
	 * @param mixed $key Candidate meta key.
	 * @return bool
	 */
	private function monitored_key( $key ) {
		if ( ! is_string( $key ) || '' === $key || 1 === preg_match( '/pass(word|wd)?|secret|token|auth|cookie|nonce|salt|api[_-]?key|credential/i', $key ) ) {
			return false;
		}
		if ( $this->is_capabilities_key( $key ) || $this->is_user_level_key( $key ) ) {
			return true;
		}
		$default_keys = array( $this->cap_meta_key(), 'wp_capabilities', 'wp_user_level', 'admin_color', 'locale', 'rich_editing', 'show_admin_bar_front' );
		$keys         = apply_filters( 'site_activity_tracker_monitored_user_meta_keys', array_values( array_unique( $default_keys ) ) );
		return is_array( $keys ) && in_array( $key, $keys, true );
	}
}
