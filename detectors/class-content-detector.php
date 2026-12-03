<?php
/**
 * Posts, pages, custom post types and block/site-editor entities.
 *
 * ONE hook does the work: wp_after_insert_post( $post_id, $post, $update, $post_before ).
 * It fires once after the post, its terms and its meta are saved (REST controllers call
 * it manually for the same reason), and hands us the previous state to diff against.
 *
 * Decisions that keep the log meaningful:
 *  - One event per save. A status transition wins over a plain edit, so "edit + Publish"
 *    is a single content.published event that lists the changed fields.
 *  - A save that changes no tracked field records nothing. That also swallows the
 *    classic meta-box request that follows a block-editor save.
 *  - Plain edits to posts that are not live (draft/pending) are NOT recorded by default:
 *    they are not site changes and are the main source of autosave noise.
 *    Creation and status changes are always recorded. Filter:
 *    site_activity_tracker_record_draft_edits.
 *  - Status events carry before/after STATUS so that two hooks observing the same
 *    transition produce identical fingerprints and dedupe.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Content_Detector
 */
class Content_Detector extends Detector {

	const LIVE_STATUSES = array( 'publish', 'private', 'future' );

	/** Fields compared between the before/after post, label => WP_Post property. */
	const TRACKED = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
		'slug'    => 'post_name',
		'parent'  => 'post_parent',
		'author'  => 'post_author',
		'date'    => 'post_date_gmt',
	);

	/**
	 * @return string
	 */
	public function id() {
		return 'content_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'wp_after_insert_post', 'on_after_insert', 10, 4 );
		// Scheduled posts going live may bypass wp_after_insert_post; dedupes when both fire.
		$this->listen( 'transition_post_status', 'on_transition', 10, 3 );
		$this->listen( 'deleted_post', 'on_deleted', 10, 2 );
	}

	/**
	 * @param int    $post_id     Post id.
	 * @param object $post        Post after.
	 * @param bool   $update      Whether this was an update.
	 * @param object $post_before Post before (null for new posts).
	 * @return void
	 */
	public function on_after_insert( $post_id, $post = null, $update = false, $post_before = null ) {
		if ( ! is_object( $post ) || self::to_id( $post_id ) <= 0 ) {
			return;
		}
		$type = (string) self::prop( $post, 'post_type' );
		$new  = (string) self::prop( $post, 'post_status' );
		if ( 'auto-draft' === $new || ! $this->monitored( $type ) || $this->env->doing_autosave() ) {
			return;
		}
		$old = is_object( $post_before ) ? (string) self::prop( $post_before, 'post_status' ) : null;

		// First real save of a post (WordPress creates an auto-draft when the editor opens).
		if ( ! $update || null === $old || 'auto-draft' === $old ) {
			$this->emit( $this->build( $post_id, $post, 'created', null, $new, array( 'published' => 'publish' === $new ) ) );
			return;
		}

		$changed = $this->changed_fields( $post_before, $post );

		if ( 'trash' === $old && 'trash' !== $new ) {
			$kind = 'restored';
		} elseif ( 'trash' === $new && 'trash' !== $old ) {
			$kind = 'trashed';
		} elseif ( 'publish' === $new && 'publish' !== $old ) {
			$kind = 'published';
		} elseif ( 'publish' === $old && 'publish' !== $new ) {
			$kind = 'unpublished';
		} elseif ( $old !== $new ) {
			$kind = 'status_changed';
		} else {
			$kind = 'updated';
		}

		if ( 'updated' === $kind ) {
			if ( ! $changed ) {
				return;
			}
			if ( ! in_array( $new, self::LIVE_STATUSES, true ) && ! apply_filters( 'site_activity_tracker_record_draft_edits', false, $post ) ) {
				return;
			}
			list( $before, $after ) = $this->edit_values( $post_before, $post, $changed );
			$this->emit( $this->build( $post_id, $post, 'updated', $before, $after, array( 'changed_fields' => implode( ', ', $changed ) ) ) );
			return;
		}

		$extra = $changed ? array( 'changed_fields' => implode( ', ', $changed ) ) : array();
		$this->emit( $this->build( $post_id, $post, $kind, $old, $new, $extra ) );
	}

	/**
	 * transition_post_status( $new_status, $old_status, $post ): only scheduled-to-live.
	 *
	 * @param string $new  New status.
	 * @param string $old  Old status.
	 * @param object $post Post.
	 * @return void
	 */
	public function on_transition( $new, $old, $post = null ) {
		if ( 'publish' !== $new || 'future' !== $old || ! is_object( $post ) || ! $this->monitored( (string) self::prop( $post, 'post_type' ) ) ) {
			return;
		}
		$this->emit( $this->build( self::to_id( self::prop( $post, 'ID' ) ), $post, 'published', 'future', 'publish', array( 'scheduled' => true ) ) );
	}

	/**
	 * deleted_post( $post_id, $post ): permanent deletion.
	 *
	 * @param int    $post_id Post id.
	 * @param object $post    Post.
	 * @return void
	 */
	public function on_deleted( $post_id, $post = null ) {
		if ( ! is_object( $post ) || self::to_id( $post_id ) <= 0 ) {
			return;
		}
		$status = (string) self::prop( $post, 'post_status' );
		if ( 'auto-draft' === $status || ! $this->monitored( (string) self::prop( $post, 'post_type' ) ) ) {
			return;
		}
		$this->emit( $this->build( $post_id, $post, 'deleted', $status, null, array( 'permanent' => true ) ) );
	}

	/**
	 * @param string $type Post type.
	 * @return bool
	 */
	private function monitored( $type ) {
		$types = apply_filters( 'site_activity_tracker_content_post_types', $this->env->monitored_post_types() );
		return is_array( $types ) && in_array( $type, $types, true );
	}

	/**
	 * Which tracked fields differ. Password protection is reported as a flag only.
	 *
	 * @param object $before Post before.
	 * @param object $after  Post after.
	 * @return string[]
	 */
	private function changed_fields( $before, $after ) {
		$changed = array();
		foreach ( self::TRACKED as $label => $prop ) {
			if ( (string) self::prop( $before, $prop ) !== (string) self::prop( $after, $prop ) ) {
				$changed[] = $label;
			}
		}
		if ( (string) self::prop( $before, 'post_password' ) !== (string) self::prop( $after, 'post_password' ) ) {
			$changed[] = 'visibility';
		}
		return $changed;
	}

	/**
	 * Before/after for plain edits: short fields are shown, body text is not copied (V1: no diff).
	 * The modified timestamp makes two genuine saves distinguishable to the deduplicator.
	 *
	 * @param object   $before  Post before.
	 * @param object   $after   Post after.
	 * @param string[] $changed Changed field labels.
	 * @return array array( before|null, after )
	 */
	private function edit_values( $before, $after, array $changed ) {
		$b = array();
		$a = array();
		foreach ( array( 'title' => 'post_title', 'slug' => 'post_name' ) as $label => $prop ) {
			if ( in_array( $label, $changed, true ) ) {
				$b[ $label ] = (string) self::prop( $before, $prop );
				$a[ $label ] = (string) self::prop( $after, $prop );
			}
		}
		$a['modified'] = (string) self::prop( $after, 'post_modified_gmt' );
		return array( $b ? $b : null, $a );
	}

	/**
	 * @param int         $post_id Post id.
	 * @param object      $post    Post.
	 * @param string      $kind    created|updated|trashed|restored|published|unpublished|status_changed|deleted.
	 * @param mixed       $before  Before.
	 * @param mixed       $after   After.
	 * @param array       $extra   Extra metadata.
	 * @return array
	 */
	private function build( $post_id, $post, $kind, $before, $after, array $extra ) {
		$title = (string) self::prop( $post, 'post_title' );
		$type  = (string) self::prop( $post, 'post_type' );
		$meta  = array_merge(
			array(
				'post_type' => $type,
				'status'    => (string) self::prop( $post, 'post_status' ),
				'author_id' => (int) self::prop( $post, 'post_author' ),
			),
			$extra
		);
		if ( in_array( $type, array( 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation', 'wp_global_styles', 'custom_css' ), true ) ) {
			$meta['site_editor'] = true;
		}
		$status = (string) self::prop( $post, 'post_status' );
		if ( in_array( $status, array( 'publish', 'private' ), true ) || 'unpublished' === $kind || 'trashed' === $kind || 'deleted' === $kind ) {
			$url = $this->env->permalink( self::to_id( $post_id ) );
			if ( null !== $url ) {
				$meta['url'] = $url;
			}
		}
		return array(
			'event_type'   => 'trashed' === $kind ? 'content.deleted' : 'content.' . $kind,
			'object_type'  => 'content',
			'object_id'    => (string) self::to_id( $post_id ),
			'object_name'  => '' !== $title ? $title : '(no title)',
			'action'       => $kind,
			'before_value' => $before,
			'after_value'  => $after,
			'metadata'     => $meta,
		);
	}
}
