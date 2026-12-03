<?php
/**
 * Elementor page and template changes.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\Elementor;

use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Class Elementor_Integration
 */
class Elementor_Integration {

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
		return did_action( 'elementor/loaded' ) > 0 || class_exists( '\\Elementor\\Plugin' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}
		add_action( 'elementor/editor/after_save', array( $this, 'on_page_saved' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'on_post_deleted' ), 10, 2 );
	}

	/**
	 * @param mixed $post_id Post id.
	 * @param mixed $editor_data Elementor editor data.
	 * @return void
	 */
	public function on_page_saved( $post_id, $editor_data = null ) {
		unset( $editor_data );
		$id    = is_int( $post_id ) || ( is_string( $post_id ) && ctype_digit( $post_id ) ) ? (int) $post_id : 0;
		$title = $id > 0 ? $this->env->post_title( $id ) : null;
		if ( $id <= 0 ) {
			return;
		}
		$this->events->record(
			array(
				'event_type'  => 'elementor.page_saved',
				'object_type' => 'elementor_page',
				'object_id'   => (string) $id,
				'object_name' => null !== $title ? $title : 'Post #' . $id,
				'action'      => 'saved',
			),
			'elementor_integration'
		);
	}

	/**
	 * @param int   $post_id Post id.
	 * @param mixed $post Deleted post.
	 * @return void
	 */
	public function on_post_deleted( $post_id, $post = null ) {
		$id   = is_int( $post_id ) || ( is_string( $post_id ) && ctype_digit( $post_id ) ) ? (int) $post_id : 0;
		$type = is_object( $post ) && isset( $post->post_type ) ? $post->post_type : '';
		if ( $id <= 0 || 'elementor_library' !== $type ) {
			return;
		}
		$title = isset( $post->post_title ) ? (string) $post->post_title : 'Template #' . $id;
		$this->events->record(
			array(
				'event_type'  => 'elementor.template_deleted',
				'object_type' => 'elementor_template',
				'object_id'   => (string) $id,
				'object_name' => $title,
				'action'      => 'deleted',
			),
			'elementor_integration'
		);
	}
}
