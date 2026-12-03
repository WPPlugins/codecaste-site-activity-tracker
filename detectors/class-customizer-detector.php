<?php
/**
 * Customizer and block-site-editor changes.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Customizer_Detector
 */
class Customizer_Detector extends Detector {

	/** @var array Post ids emitted by the generic content hooks for this request. */
	private $site_editor_posts = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'customizer_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'customize_save_after', 'on_customize_save', 10, 1 );
		$this->listen( 'wp_after_insert_post', 'on_after_insert_post', 20, 4 );
	}

	/**
	 * customize_save_after( WP_Customize_Manager $manager ).
	 *
	 * @param mixed $manager Customizer manager.
	 * @return void
	 */
	public function on_customize_save( $manager = null ) {
		$changeset = '';
		if ( is_object( $manager ) && method_exists( $manager, 'changeset_post_id' ) ) {
			$id = self::to_id( $manager->changeset_post_id() );
			if ( $id > 0 ) {
				$changeset = (string) $id;
			}
		}
		$this->emit(
			array(
				'event_type'  => 'customizer.changed',
				'object_type' => 'customizer',
				'object_id'   => $changeset,
				'object_name' => 'Theme Customizer',
				'action'      => 'changed',
				'metadata'    => array( 'changeset_id' => $changeset ),
			)
		);
	}

	/**
	 * Records saved site-editor templates/patterns once, after their post data is saved.
	 *
	 * Content_Detector already provides the detailed content event; this event marks the
	 * distinct site-editor surface without duplicating every save.
	 *
	 * @param int    $post_id Post id.
	 * @param mixed  $post Post object.
	 * @param bool   $update Whether this was an update.
	 * @param mixed  $post_before Previous post.
	 * @return void
	 */
	public function on_after_insert_post( $post_id, $post = null, $update = false, $post_before = null ) {
		unset( $update, $post_before );
		$id   = self::to_id( $post_id );
		$type = is_object( $post ) ? (string) self::prop( $post, 'post_type' ) : '';
		if ( $id <= 0 || $this->env->doing_autosave() || ! in_array( $type, array( 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation', 'wp_global_styles', 'custom_css' ), true ) || isset( $this->site_editor_posts[ $id ] ) ) {
			return;
		}
		$this->site_editor_posts[ $id ] = true;
		$this->emit(
			array(
				'event_type'  => 'site_editor.changed',
				'object_type' => 'site_editor',
				'object_id'   => (string) $id,
				'object_name' => (string) self::prop( $post, 'post_title' ),
				'action'      => 'changed',
				'metadata'    => array( 'post_type' => $type ),
			)
		);
	}
}
