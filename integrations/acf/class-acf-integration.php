<?php
/**
 * Advanced Custom Fields field-group lifecycle.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\ACF;

use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Class ACF_Integration
 */
class ACF_Integration {

	/** @var Event_Manager */
	private $events;
	/** @var Context */
	private $context;
	/** @var Environment */
	private $env;

	/**
	 * @param Event_Manager $events Event manager.
	 * @param Context       $context Request context.
	 * @param Environment   $env Environment.
	 */
	public function __construct( Event_Manager $events, Context $context, Environment $env ) {
		$this->events  = $events;
		$this->context = $context;
		$this->env     = $env;
	}

	/**
	 * @return bool
	 */
	public static function is_active() {
		return function_exists( 'acf' ) || class_exists( 'ACF' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}
		add_action( 'acf/update_field_group', array( $this, 'on_saved' ), 10, 1 );
		add_action( 'acf/delete_field_group', array( $this, 'on_deleted' ), 10, 1 );
		// ACF stores a field group's Active toggle as its post status (publish <-> acf-disabled).
		// Every path (edit screen, list-table toggle, bulk action) goes through a status transition.
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
	}

	/** Post type ACF uses for field groups. */
	const POST_TYPE = 'acf-field-group';

	/** Post status ACF uses for a deactivated field group. */
	const DISABLED_STATUS = 'acf-disabled';

	/**
	 * transition_post_status( $new_status, $old_status, $post ): reports activation changes.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param mixed  $post       Post.
	 * @return void
	 */
	public function on_transition( $new_status, $old_status, $post = null ) {
		if ( ! is_object( $post ) || ! isset( $post->post_type ) || self::POST_TYPE !== $post->post_type ) {
			return;
		}
		$was_active = 'publish' === $old_status;
		$is_active  = 'publish' === $new_status;
		$was_off    = self::DISABLED_STATUS === $old_status;
		$is_off     = self::DISABLED_STATUS === $new_status;
		if ( $is_off && ! $was_off ) {
			$type = 'acf.field_group_deactivated';
			$verb = 'deactivated';
		} elseif ( $is_active && $was_off ) {
			$type = 'acf.field_group_activated';
			$verb = 'activated';
		} else {
			return;
		}
		$id    = isset( $post->ID ) && is_numeric( $post->ID ) ? (int) $post->ID : 0;
		$title = isset( $post->post_title ) && is_string( $post->post_title ) ? $post->post_title : '';
		if ( $id <= 0 ) {
			return;
		}
		$this->events->record(
			array(
				'event_type'   => $type,
				'object_type'  => 'acf_field_group',
				'object_id'    => (string) $id,
				'object_name'  => '' !== $title ? $title : (string) $id,
				'action'       => $verb,
				'before_value' => $was_off ? 'Inactive' : 'Active',
				'after_value'  => $is_off ? 'Inactive' : 'Active',
			),
			'acf_integration'
		);
	}

	/**
	 * @param mixed $field_group Field group.
	 * @return void
	 */
	public function on_saved( $field_group ) {
		$this->record_group( 'acf.field_group_saved', 'saved', $field_group );
	}

	/**
	 * @param mixed $field_group Field group.
	 * @return void
	 */
	public function on_deleted( $field_group ) {
		$this->record_group( 'acf.field_group_deleted', 'deleted', $field_group );
	}

	/**
	 * @param string $type Event type.
	 * @param string $action Action.
	 * @param mixed  $field_group Field group.
	 * @return void
	 */
	private function record_group( $type, $action, $field_group ) {
		$id    = is_array( $field_group ) && isset( $field_group['ID'] ) && is_numeric( $field_group['ID'] ) ? (int) $field_group['ID'] : 0;
		$key   = is_array( $field_group ) && isset( $field_group['key'] ) && is_string( $field_group['key'] ) ? $field_group['key'] : '';
		$title = is_array( $field_group ) && isset( $field_group['title'] ) && is_string( $field_group['title'] ) ? $field_group['title'] : '';
		if ( $id <= 0 && '' === $key ) {
			return;
		}
		$identity = $id > 0 ? (string) $id : $key;
		$this->events->record(
			array(
				'event_type'  => $type,
				'object_type' => 'acf_field_group',
				'object_id'   => $identity,
				'object_name' => '' !== $title ? $title : $identity,
				'action'      => $action,
			),
			'acf_integration'
		);
	}
}
