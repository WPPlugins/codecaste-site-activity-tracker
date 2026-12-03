<?php
/**
 * Term creation, edits and deletion.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Taxonomy_Detector
 */
class Taxonomy_Detector extends Detector {

	/**
	 * @return string
	 */
	public function id() {
		return 'taxonomy_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'created_term', 'on_created', 10, 4 );
		$this->listen( 'edited_term', 'on_edited', 10, 4 );
		$this->listen( 'delete_term', 'on_deleted', 10, 5 );
	}

	/**
	 * @param int    $term_id Term id.
	 * @param int    $tt_id Term-taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 * @param array  $args Term arguments.
	 * @return void
	 */
	public function on_created( $term_id, $tt_id, $taxonomy, $args = array() ) {
		unset( $tt_id, $args );
		$this->record_term( 'taxonomy.term_created', 'created', $term_id, $taxonomy );
	}

	/**
	 * @param int    $term_id Term id.
	 * @param int    $tt_id Term-taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 * @param array  $args Term arguments.
	 * @return void
	 */
	public function on_edited( $term_id, $tt_id, $taxonomy, $args = array() ) {
		unset( $tt_id, $args );
		$this->record_term( 'taxonomy.term_updated', 'updated', $term_id, $taxonomy );
	}

	/**
	 * @param int    $term_id Term id.
	 * @param int    $tt_id Term-taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 * @param mixed  $deleted_term Deleted term row.
	 * @param array  $object_ids Associated object ids.
	 * @return void
	 */
	public function on_deleted( $term_id, $tt_id, $taxonomy, $deleted_term = null, $object_ids = array() ) {
		unset( $tt_id, $object_ids );
		$name = is_object( $deleted_term ) ? (string) self::prop( $deleted_term, 'name' ) : '';
		$this->record_term( 'taxonomy.term_deleted', 'deleted', $term_id, $taxonomy, $name );
	}

	/**
	 * @param string $type Event type.
	 * @param string $action Action.
	 * @param mixed  $term_id Term id.
	 * @param mixed  $taxonomy Taxonomy name.
	 * @param string $fallback_name Name available before term deletion.
	 * @return void
	 */
	private function record_term( $type, $action, $term_id, $taxonomy, $fallback_name = '' ) {
		$id = self::to_id( $term_id );
		if ( $id <= 0 || ! is_string( $taxonomy ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,32}\z/', $taxonomy ) ) {
			return;
		}
		$name = $fallback_name;
		if ( '' === $name && function_exists( 'get_term' ) ) {
			$term = get_term( $id, $taxonomy );
			if ( is_object( $term ) && ! is_wp_error( $term ) ) {
				$name = (string) self::prop( $term, 'name' );
			}
		}
		$this->emit(
			array(
				'event_type'  => $type,
				'object_type' => 'term',
				'object_id'   => (string) $id,
				'object_name' => '' !== $name ? $name : $taxonomy . ' #' . $id,
				'action'      => $action,
				'metadata'    => array( 'taxonomy' => $taxonomy ),
			)
		);
	}
}
