<?php
/**
 * Yoast SEO metadata changes.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\Yoast;

use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Class Yoast_Integration
 */
class Yoast_Integration {

	/** @var Event_Manager */
	private $events;
	/** @var Context */
	private $context;
	/** @var Environment */
	private $env;
	/** @var array post id => metadata key => old value */
	private $before = array();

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
		return defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}
		add_action( 'update_post_meta', array( $this, 'on_before_update' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'on_updated' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'on_added' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'on_deleted' ), 10, 4 );
	}

	/**
	 * @param int    $meta_id Metadata id.
	 * @param int    $post_id Post id.
	 * @param string $key Metadata key.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function on_before_update( $meta_id, $post_id, $key, $value ) {
		unset( $meta_id );
		if ( ! isset( self::META_EVENTS[ $key ] ) || ! function_exists( 'get_post_meta' ) ) {
			return;
		}
		$this->before[ (int) $post_id ][ $key ] = get_post_meta( (int) $post_id, $key, true );
		unset( $value );
	}

	/**
	 * @param int    $meta_id Metadata id.
	 * @param int    $post_id Post id.
	 * @param string $key Metadata key.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function on_updated( $meta_id, $post_id, $key, $value ) {
		unset( $meta_id );
		$id  = (int) $post_id;
		$old = isset( $this->before[ $id ][ $key ] ) ? $this->before[ $id ][ $key ] : null;
		unset( $this->before[ $id ][ $key ] );
		$this->record_meta_change( $id, $key, $old, $value );
	}

	/**
	 * @param int    $meta_id Metadata id.
	 * @param int    $post_id Post id.
	 * @param string $key Metadata key.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function on_added( $meta_id, $post_id, $key, $value ) {
		unset( $meta_id );
		$this->record_meta_change( (int) $post_id, $key, null, $value );
	}

	/**
	 * @param int|array $meta_ids Metadata ids.
	 * @param int       $post_id Post id.
	 * @param string    $key Metadata key.
	 * @param mixed     $value Old value.
	 * @return void
	 */
	public function on_deleted( $meta_ids, $post_id, $key, $value ) {
		unset( $meta_ids );
		$this->record_meta_change( (int) $post_id, $key, $value, null );
	}

	/**
	 * @param int    $post_id Post id.
	 * @param mixed  $key Metadata key.
	 * @param mixed  $old Old value.
	 * @param mixed  $new New value.
	 * @return void
	 */
	private function record_meta_change( $post_id, $key, $old, $new ) {
		if ( $post_id <= 0 || ! isset( self::META_EVENTS[ $key ] ) || $old === $new ) {
			return;
		}
		$title = $this->env->post_title( $post_id );
		$this->events->record(
			array(
				'event_type'   => self::META_EVENTS[ $key ],
				'object_type'  => 'post',
				'object_id'    => (string) $post_id,
				'object_name'  => null !== $title ? $title : 'Post #' . $post_id,
				'action'       => 'changed',
				'before_value' => $old,
				'after_value'  => $new,
				'metadata'     => array( 'meta_key' => $key ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- This records the changed key; it is not a database query predicate.
			),
			'yoast_integration'
		);
	}

	const META_EVENTS = array(
		'_yoast_wpseo_focuskw'            => 'yoast.focus_keyword_changed',
		'_yoast_wpseo_metadesc'           => 'yoast.meta_description_changed',
		'_yoast_wpseo_meta-robots-noindex' => 'yoast.noindex_changed',
	);
}
