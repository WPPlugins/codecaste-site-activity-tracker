<?php
/**
 * Media library: uploaded, updated (title/caption/description), deleted.
 *
 * Generated thumbnail sizes are intentionally ignored: only add_attachment is
 * used, never the metadata-generation hooks, so one upload is one event.
 * Replacing a file is not detectable from core hooks (see Known limitations).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Media_Detector
 */
class Media_Detector extends Detector {

	/** @var array attachment id => info captured before deletion. */
	private $deleting = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'media_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'add_attachment', 'on_added', 10, 1 );
		$this->listen( 'attachment_updated', 'on_updated', 10, 3 );
		$this->listen( 'delete_attachment', 'on_before_delete', 10, 2 );
		$this->listen( 'deleted_post', 'on_deleted', 10, 2 );
	}

	/**
	 * @param int $attachment_id Attachment id.
	 * @return void
	 */
	public function on_added( $attachment_id ) {
		$id   = self::to_id( $attachment_id );
		$info = $id > 0 ? $this->env->attachment_info( $id ) : null;
		if ( ! $info ) {
			return;
		}
		$this->emit(
			array(
				'event_type'  => 'media.uploaded',
				'object_type' => 'media',
				'object_id'   => (string) $id,
				'object_name' => $info['name'],
				'action'      => 'uploaded',
				'after_value' => $info['mime'],
				'metadata'    => array(
					'title'     => $info['title'],
					'attached_to' => $info['parent'] > 0 ? $info['parent'] : 'none',
				),
			)
		);
	}

	/**
	 * attachment_updated( $post_id, $post_after, $post_before ).
	 *
	 * @param int   $attachment_id Attachment id.
	 * @param mixed $after         Post after.
	 * @param mixed $before        Post before.
	 * @return void
	 */
	public function on_updated( $attachment_id, $after = null, $before = null ) {
		$id = self::to_id( $attachment_id );
		if ( $id <= 0 || ! is_object( $after ) || ! is_object( $before ) ) {
			return;
		}
		$changed = array();
		foreach ( array(
			'title'       => 'post_title',
			'caption'     => 'post_excerpt',
			'description' => 'post_content',
		) as $label => $key ) {
			if ( (string) self::prop( $before, $key ) !== (string) self::prop( $after, $key ) ) {
				$changed[] = $label;
			}
		}
		if ( ! $changed ) {
			return;
		}
		$info = $this->env->attachment_info( $id );
		$raw  = array(
			'event_type'  => 'media.updated',
			'object_type' => 'media',
			'object_id'   => (string) $id,
			'object_name' => $info ? $info['name'] : (string) self::prop( $after, 'post_title' ),
			'action'      => 'updated',
			'metadata'    => array( 'changed_fields' => implode( ', ', $changed ) ),
		);
		if ( in_array( 'title', $changed, true ) ) {
			$raw['before_value'] = array( 'title' => (string) self::prop( $before, 'post_title' ) );
			$raw['after_value']  = array( 'title' => (string) self::prop( $after, 'post_title' ), 'modified' => (string) self::prop( $after, 'post_modified_gmt' ) );
		} else {
			$raw['after_value'] = array( 'modified' => (string) self::prop( $after, 'post_modified_gmt' ) );
		}
		$this->emit( $raw );
	}

	/**
	 * delete_attachment( $post_id, $post ) fires before deletion.
	 *
	 * @param int   $attachment_id Attachment id.
	 * @param mixed $post          Post.
	 * @return void
	 */
	public function on_before_delete( $attachment_id, $post = null ) {
		$info = $this->env->attachment_info( self::to_id( $attachment_id ) );
		if ( $info ) {
			$this->deleting[ self::to_id( $attachment_id ) ] = $info;
		}
	}

	/**
	 * deleted_post( $post_id, $post ): only attachments are ours here.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $post    Post.
	 * @return void
	 */
	public function on_deleted( $post_id, $post = null ) {
		$id = self::to_id( $post_id );
		if ( $id <= 0 || ! is_object( $post ) || 'attachment' !== self::prop( $post, 'post_type' ) ) {
			return;
		}
		$info = isset( $this->deleting[ $id ] ) ? $this->deleting[ $id ] : null;
		$this->emit(
			array(
				'event_type'   => 'media.deleted',
				'object_type'  => 'media',
				'object_id'    => (string) $id,
				'object_name'  => $info ? $info['name'] : ( (string) self::prop( $post, 'post_title' ) ?: '#' . $id ),
				'action'       => 'deleted',
				'before_value' => $info ? $info['mime'] : (string) self::prop( $post, 'post_mime_type' ),
			)
		);
	}
}
