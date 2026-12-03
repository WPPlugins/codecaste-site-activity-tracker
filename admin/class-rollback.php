<?php
/**
 * Safe rollback for a small allowlist of simple site options.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Admin;

use SiteActivityTracker\Capabilities;
use SiteActivityTracker\Event_Manager;
use SiteActivityTracker\Event_Repository;
use SiteActivityTracker\Settings;
use SiteActivityTracker\Settings_Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Class Rollback
 */
class Rollback {

	const ACTION       = 'site_activity_tracker_rollback';
	const NONCE_ACTION = 'site_activity_tracker_rollback';
	const SAFE_OPTIONS = array( 'blogname', 'blogdescription', 'WPLANG', 'timezone_string', 'category_base', 'tag_base' );

	/** @var Event_Repository */
	private $repo;
	/** @var Event_Manager */
	private $events;

	/**
	 * @param Event_Repository $repo Event repository.
	 * @param Event_Manager    $events Event manager.
	 */
	public function __construct( Event_Repository $repo, Event_Manager $events ) {
		$this->repo   = $repo;
		$this->events = $events;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Whether the current user may restore site options.
	 *
	 * Rollback writes core site options, so the plugin's delegable capability is not enough on its
	 * own: the user must also hold the WordPress capability that governs changing those options.
	 *
	 * @return bool
	 */
	public static function current_user_can_rollback() {
		return current_user_can( Capabilities::MANAGE ) && current_user_can( 'manage_options' );
	}

	/**
	 * Whether an event qualifies for option-only rollback.
	 *
	 * @param array $event Event row.
	 * @return bool
	 */
	public static function is_supported_event( array $event ) {
		if ( ! isset( $event['event_type'], $event['object_type'], $event['action'], $event['object_id'], $event['object_name'], $event['before_value'], $event['after_value'], $event['metadata'] )
			|| 'setting.changed' !== $event['event_type'] || 'setting' !== $event['object_type'] || 'changed' !== $event['action']
			|| ! is_string( $event['object_id'] ) || ! in_array( $event['object_id'], self::SAFE_OPTIONS, true )
			|| ! is_string( $event['object_name'] )
			|| ! is_string( $event['before_value'] ) || ! is_string( $event['after_value'] )
			|| strlen( $event['before_value'] ) >= 997 || strlen( $event['after_value'] ) >= 997
			|| $event['before_value'] === $event['after_value']
			|| in_array( $event['before_value'], array( '(not set)', '(empty)', '[complex value]' ), true )
			|| in_array( $event['after_value'], array( '(not set)', '(empty)', '[complex value]' ), true )
			|| ! is_array( $event['metadata'] ) || ! isset( $event['metadata']['option'] )
			|| $event['metadata']['option'] !== $event['object_id'] ) {
			return false;
		}
		$definition = Settings_Catalog::get( $event['object_id'] );
		return is_array( $definition ) && 'text' === $definition['type'];
	}

	/**
	 * Applies the original value only if the option still has the event's recorded after value.
	 *
	 * @param mixed $event_id Event id.
	 * @return true|\WP_Error
	 */
	public function revert( $event_id ) {
		if ( ! self::current_user_can_rollback() ) {
			return new \WP_Error( 'site_activity_tracker_forbidden', __( 'You do not have permission to restore site options.', 'codecaste-site-activity-tracker' ) );
		}
		if ( ! Settings::load()->is_category_enabled( 'settings' ) ) {
			return new \WP_Error( 'site_activity_tracker_settings_disabled', __( 'Settings monitoring is disabled, so a rollback cannot be audited.', 'codecaste-site-activity-tracker' ) );
		}
		if ( ! is_int( $event_id ) && ( ! is_string( $event_id ) || ! ctype_digit( $event_id ) || strlen( $event_id ) > 18 ) ) {
			return new \WP_Error( 'site_activity_tracker_invalid_event', __( 'The selected event id is invalid.', 'codecaste-site-activity-tracker' ) );
		}
		$id    = (int) $event_id;
		$event = $id > 0 ? $this->repo->find( $id ) : null;
		if ( ! $event || ! self::is_supported_event( $event ) ) {
			return new \WP_Error( 'site_activity_tracker_unsupported_rollback', __( 'This event is not eligible for safe option rollback.', 'codecaste-site-activity-tracker' ) );
		}

		$option  = $event['object_id'];
		$current = get_option( $option, null );
		if ( ! is_string( $current ) || $current !== $event['after_value'] ) {
			return new \WP_Error( 'site_activity_tracker_option_changed', __( 'The option has changed since this event; no value was restored.', 'codecaste-site-activity-tracker' ) );
		}
		if ( ! update_option( $option, $event['before_value'] ) ) {
			return new \WP_Error( 'site_activity_tracker_rollback_failed', __( 'WordPress could not restore the previous option value.', 'codecaste-site-activity-tracker' ) );
		}
		$restored = get_option( $option, null );
		if ( ! is_string( $restored ) || $restored !== $event['before_value'] ) {
			return new \WP_Error( 'site_activity_tracker_rollback_failed', __( 'The option value did not match the requested restoration.', 'codecaste-site-activity-tracker' ) );
		}

		$recorded = $this->events->record(
			array(
				'event_type'   => 'option.reverted',
				'object_type'  => 'setting',
				'object_id'    => $option,
				'object_name'  => $event['object_name'],
				'action'       => 'reverted',
				'before_value' => $current,
				'after_value'  => $restored,
				'metadata'     => array( 'option' => $option, 'original_event_id' => $id ),
			),
			'option_rollback'
		);
		if ( ! $recorded ) {
			return new \WP_Error( 'site_activity_tracker_rollback_not_audited', __( 'The option was restored, but the rollback event could not be recorded.', 'codecaste-site-activity-tracker' ) );
		}
		return true;
	}

	/**
	 * Handles the nonce-protected admin-post request.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! self::current_user_can_rollback() ) {
			wp_die( esc_html__( 'You do not have permission to restore site options.', 'codecaste-site-activity-tracker' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		$raw_id = isset( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
		$result = $this->revert( $raw_id );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) );
		}
		$url = add_query_arg(
			array(
				'page'  => Pages\Dashboard_Page::SLUG,
				'event' => (int) $raw_id,
				'site_activity_tracker_notice' => 'rollback',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}
}
