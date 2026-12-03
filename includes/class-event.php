<?php
/**
 * Normalized event value object (spec section 14).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event
 *
 * Immutable in spirit: use with() to derive a modified copy.
 */
final class Event {

	/** @var array */
	private $data;

	/**
	 * Field defaults. Keys define the complete allowed field set.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'event_uuid'        => '',
			'blog_id'           => 1,
			'event_type'        => '',
			'object_type'       => '',
			'object_id'         => '',
			'object_name'       => '',
			'action'            => '',
			'user_id'           => null,
			'source'            => null,   // Null until resolved (or explicitly reported by a detector).
			'source_confidence' => 'low',
			'confidence'        => 'high', // Reliability of the event itself (spec section 24).
			'before_value'      => null,
			'after_value'       => null,
			'impact_level'      => 'info',
			'impact_reason'     => '',
			'correlation_id'    => null,
			'metadata'          => array(),
			'observed_by'       => array(), // Detectors that reported this event (not persisted directly).
			'fingerprint'         => '',
			'event_hash'          => null,
			'previous_event_hash' => null,
			'timestamp'           => 0,
		);
	}

	/**
	 * @param array $data Field values; unknown keys are dropped.
	 */
	public function __construct( array $data = array() ) {
		$defaults   = self::defaults();
		$this->data = array_merge( $defaults, array_intersect_key( $data, $defaults ) );
	}

	/**
	 * @param string $key Field.
	 * @return mixed
	 */
	public function get( $key ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : null;
	}

	/**
	 * Returns a modified copy.
	 *
	 * @param array $changes Field => value.
	 * @return Event
	 */
	public function with( array $changes ) {
		$copy       = clone $this;
		$copy->data = array_merge( $this->data, array_intersect_key( $changes, $this->data ) );
		return $copy;
	}

	/**
	 * @return array
	 */
	public function to_array() {
		return $this->data;
	}

	/**
	 * Database row. Hash-chain columns are filled by the integrity layer.
	 *
	 * @return array
	 */
	public function to_row() {
		$meta = $this->data['metadata'];
		if ( count( $this->data['observed_by'] ) > 1 ) {
			$meta['observed_by'] = array_values( $this->data['observed_by'] );
		}
		return array(
			'event_uuid'          => $this->data['event_uuid'],
			'blog_id'             => (int) $this->data['blog_id'],
			'event_type'          => $this->data['event_type'],
			'object_type'         => $this->data['object_type'],
			'object_id'           => $this->data['object_id'],
			'object_name'         => $this->data['object_name'],
			'action'              => $this->data['action'],
			'user_id'             => null === $this->data['user_id'] ? null : (int) $this->data['user_id'],
			'source'              => null === $this->data['source'] ? 'unknown' : $this->data['source'],
			'source_confidence'   => $this->data['source_confidence'],
			'confidence'          => $this->data['confidence'],
			'before_value'        => $this->data['before_value'],
			'after_value'         => $this->data['after_value'],
			'impact_level'        => $this->data['impact_level'],
			'impact_reason'       => $this->data['impact_reason'],
			'correlation_id'      => $this->data['correlation_id'],
			'metadata'            => $meta ? wp_json_encode( $meta ) : null,
			'fingerprint'         => $this->data['fingerprint'],
			'event_hash'          => $this->data['event_hash'],
			'previous_event_hash' => $this->data['previous_event_hash'],
			'created_at'          => gmdate( 'Y-m-d H:i:s', (int) $this->data['timestamp'] ),
		);
	}
}
