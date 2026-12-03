<?php
/**
 * Deterministic duplicate suppression (spec section 18).
 *
 * The fingerprint deliberately excludes user and source: the same real-world
 * change can be observed with different attribution, and the best-attributed
 * observation wins. Time is handled by a sliding window query, not a bucket,
 * so there is no bucket-boundary blind spot.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Deduplicator
 */
class Event_Deduplicator {

	/**
	 * @param Event $event Event.
	 * @return string 40-char SHA-1.
	 */
	public function fingerprint( Event $event ) {
		return sha1(
			implode(
				"\x1f",
				array(
					(string) $event->get( 'blog_id' ),
					$event->get( 'event_type' ),
					$event->get( 'object_type' ),
					(string) $event->get( 'object_id' ),
					$event->get( 'action' ),
					(string) $event->get( 'before_value' ),
					(string) $event->get( 'after_value' ),
				)
			)
		);
	}

	/**
	 * Collapses same-request duplicates, preserving first-seen order.
	 *
	 * @param Event[] $events Events (already attributed).
	 * @return Event[] Fingerprinted, unique events.
	 */
	public function collapse( array $events ) {
		$unique = array();
		foreach ( $events as $event ) {
			$event = $event->with( array( 'fingerprint' => $this->fingerprint( $event ) ) );
			$fp    = $event->get( 'fingerprint' );

			if ( ! isset( $unique[ $fp ] ) ) {
				$unique[ $fp ] = $event;
				continue;
			}
			$unique[ $fp ] = $this->merge( $unique[ $fp ], $event );
		}
		return array_values( $unique );
	}

	/**
	 * Keeps the better-attributed event and records that it was observed more than once.
	 *
	 * @param Event $kept      Event already kept.
	 * @param Event $candidate Later duplicate.
	 * @return Event
	 */
	private function merge( Event $kept, Event $candidate ) {
		$winner = $this->rank( $candidate ) > $this->rank( $kept ) ? $candidate : $kept;
		$loser  = $winner === $candidate ? $kept : $candidate;

		$kept_meta = $kept->get( 'metadata' );
		$previous  = isset( $kept_meta['duplicates_suppressed'] ) ? (int) $kept_meta['duplicates_suppressed'] : 0;

		// Union of what every observer knew; the winner's values take precedence.
		$meta                          = array_merge( $loser->get( 'metadata' ), $winner->get( 'metadata' ) );
		$meta['duplicates_suppressed'] = $previous + 1;

		return $winner->with(
			array(
				'metadata'    => $meta,
				'observed_by' => array_values( array_unique( array_merge( $kept->get( 'observed_by' ), $candidate->get( 'observed_by' ) ) ) ),
			)
		);
	}

	/**
	 * Higher is better: source confidence, then having a known user.
	 *
	 * @param Event $event Event.
	 * @return int
	 */
	private function rank( Event $event ) {
		$levels = array(
			'low'    => 1,
			'medium' => 2,
			'high'   => 3,
		);
		$conf   = isset( $levels[ $event->get( 'source_confidence' ) ] ) ? $levels[ $event->get( 'source_confidence' ) ] : 0;
		return $conf * 10 + ( null !== $event->get( 'user_id' ) ? 1 : 0 );
	}
}
