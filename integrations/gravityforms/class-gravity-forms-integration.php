<?php
/**
 * Gravity Forms lifecycle events.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\GravityForms;

use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Class Gravity_Forms_Integration
 */
class Gravity_Forms_Integration {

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
		return class_exists( 'GFForms' ) || defined( 'GF_VERSION' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}
		add_action( 'gform_after_save_form', array( $this, 'on_form_saved' ), 10, 2 );
		add_action( 'gform_after_delete_form', array( $this, 'on_form_deleted' ), 10, 1 );
	}

	/**
	 * @param mixed $form Form data.
	 * @param bool  $is_new Whether newly created.
	 * @return void
	 */
	public function on_form_saved( $form, $is_new = false ) {
		$id = is_array( $form ) && isset( $form['id'] ) && is_numeric( $form['id'] ) ? (int) $form['id'] : 0;
		if ( $id <= 0 ) {
			return;
		}
		$title = is_array( $form ) && isset( $form['title'] ) && is_string( $form['title'] ) ? $form['title'] : 'Form #' . $id;
		$this->events->record(
			array(
				'event_type'  => $is_new ? 'gravityforms.form_created' : 'gravityforms.form_updated',
				'object_type' => 'gravityforms_form',
				'object_id'   => (string) $id,
				'object_name' => $title,
				'action'      => $is_new ? 'created' : 'updated',
			),
			'gravity_forms_integration'
		);
	}

	/**
	 * @param mixed $form_id Form id.
	 * @return void
	 */
	public function on_form_deleted( $form_id ) {
		$id = is_int( $form_id ) || ( is_string( $form_id ) && ctype_digit( $form_id ) ) ? (int) $form_id : 0;
		if ( $id <= 0 ) {
			return;
		}
		$this->events->record(
			array(
				'event_type'  => 'gravityforms.form_deleted',
				'object_type' => 'gravityforms_form',
				'object_id'   => (string) $id,
				'object_name' => 'Form #' . $id,
				'action'      => 'deleted',
			),
			'gravity_forms_integration'
		);
	}
}
