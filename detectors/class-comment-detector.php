<?php
/**
 * Comment moderation and deletion events.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Comment_Detector
 */
class Comment_Detector extends Detector {

	/**
	 * @return string
	 */
	public function id() {
		return 'comment_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'comment_post', 'on_posted', 10, 3 );
		$this->listen( 'transition_comment_status', 'on_status_transition', 10, 3 );
		$this->listen( 'deleted_comment', 'on_deleted', 10, 2 );
	}

	/**
	 * @param int   $comment_id Comment id.
	 * @param mixed $approved Approval status.
	 * @param mixed $commentdata Submitted data.
	 * @return void
	 */
	public function on_posted( $comment_id, $approved, $commentdata = null ) {
		unset( $commentdata );
		if ( 1 === $approved || '1' === $approved || true === $approved || 'approve' === $approved ) {
			$this->record_comment( 'comment.approved', 'approved', $comment_id, null, 'unapproved' );
		}
	}

	/**
	 * @param string $new New status.
	 * @param string $old Old status.
	 * @param mixed  $comment Comment.
	 * @return void
	 */
	public function on_status_transition( $new, $old, $comment = null ) {
		$id = is_object( $comment ) ? self::to_id( self::prop( $comment, 'comment_ID' ) ) : 0;
		if ( $id <= 0 || ! is_string( $new ) || ! is_string( $old ) || $new === $old || 'new' === $old ) {
			return;
		}
		if ( 'approved' === $new ) {
			$this->record_comment( 'comment.approved', 'approved', $id, $comment, $old );
		} elseif ( 'spam' === $new ) {
			$this->record_comment( 'comment.spam_marked', 'spam_marked', $id, $comment, $old );
		} else {
			$this->record_comment( 'comment.status_changed', 'status_changed', $id, $comment, $old, $new );
		}
	}

	/**
	 * @param int   $comment_id Comment id.
	 * @param mixed $comment Deleted comment object.
	 * @return void
	 */
	public function on_deleted( $comment_id, $comment = null ) {
		$this->record_comment( 'comment.deleted', 'deleted', $comment_id, $comment );
	}

	/**
	 * @param string $type Event type.
	 * @param string $action Action.
	 * @param mixed  $comment_id Comment id.
	 * @param mixed  $comment Comment object.
	 * @param string $before Previous status.
	 * @param string $after New status.
	 * @return void
	 */
	private function record_comment( $type, $action, $comment_id, $comment, $before = '', $after = '' ) {
		$id = self::to_id( $comment_id );
		if ( $id <= 0 ) {
			return;
		}
		$post_id = is_object( $comment ) ? self::to_id( self::prop( $comment, 'comment_post_ID' ) ) : 0;
		$this->emit(
			array(
				'event_type'   => $type,
				'object_type'  => 'comment',
				'object_id'    => (string) $id,
				'object_name'  => 'Comment #' . $id,
				'action'       => $action,
				'before_value' => '' !== $before ? $before : null,
				'after_value'  => '' !== $after ? $after : null,
				'metadata'     => $post_id > 0 ? array( 'post_id' => $post_id ) : array(),
			)
		);
	}
}
