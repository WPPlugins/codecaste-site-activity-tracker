<?php
/**
 * Attribution: decides the event source and says why (spec section 17).
 *
 * Rules are deterministic and evaluated in a fixed order. When no rule has
 * evidence, the result is "unknown" with low confidence - never a guess.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Source_Detector
 */
class Source_Detector {

	const SOURCES = array(
		'admin',            // Logged-in user acting in wp-admin / admin-ajax.
		'user',             // Logged-in user acting from a public request.
		'rest_api',         // REST request (with or without an authenticated user).
		'wp_cli',           // WP-CLI process.
		'automatic_update', // WordPress background auto-update.
		'scheduled_task',   // WP-Cron.
		'wordpress',        // Reported explicitly by a detector as a core-internal action.
		'system',           // Reported explicitly by a detector as a system process.
		'unknown',
	);

	/** Sources that mean a person made the change (REST only counts when a user is known). */
	const HUMAN_SOURCES = array( 'admin', 'user', 'rest_api', 'wp_cli' );

	/**
	 * @param Event $event Event (source may be pre-set by its detector).
	 * @param array $snap  Context snapshot taken when the event was captured.
	 * @return Event Event with source, source_confidence and metadata.source_reason.
	 */
	public function resolve( Event $event, array $snap ) {
		list( $source, $confidence, $reason ) = $this->decide( $event, $snap );

		$meta                  = $event->get( 'metadata' );
		$meta['source_reason'] = $reason;

		return $event->with(
			array(
				'source'            => $source,
				'source_confidence' => $confidence,
				'metadata'          => $meta,
			)
		);
	}

	/**
	 * @param Event $event Event.
	 * @param array $snap  Snapshot.
	 * @return array [source, confidence, reason]
	 */
	private function decide( Event $event, array $snap ) {
		$flags  = isset( $snap['flags'] ) ? (array) $snap['flags'] : array();
		$actor  = (int) $event->get( 'user_id' );
		$object = $event->get( 'object_type' );

		// 1. A detector with direct evidence may name the source itself.
		$explicit = $event->get( 'source' );
		if ( null !== $explicit && in_array( $explicit, self::SOURCES, true ) ) {
			return array( $explicit, $event->get( 'source_confidence' ), 'Reported explicitly by the detector.' );
		}

		// 2. Auto-update flag, but only for objects an auto-update can touch.
		if ( ! empty( $flags['auto_update'] ) && in_array( $object, array( 'core', 'plugin', 'theme' ), true ) ) {
			return array( 'automatic_update', 'high', 'WordPress auto-update was in progress in this request.' );
		}

		// 3. WP-CLI.
		if ( ! empty( $snap['cli'] ) ) {
			return array( 'wp_cli', 'high', 'Request is running under WP-CLI.' );
		}

		// 4. Authenticated user.
		if ( $actor > 0 ) {
			if ( ! empty( $snap['rest'] ) ) {
				return array( 'rest_api', 'high', 'Authenticated user made a REST API request.' );
			}
			if ( ! empty( $snap['ajax'] ) || ! empty( $snap['admin'] ) ) {
				return array( 'admin', 'high', 'Authenticated user in the WordPress admin.' );
			}
			return array( 'user', 'medium', 'Authenticated user on a public request; interface not identifiable.' );
		}

		// 5. Cron without a user: a scheduled task ran, but which one is not known.
		if ( ! empty( $snap['cron'] ) ) {
			return array( 'scheduled_task', 'medium', 'Request is a WP-Cron run; the specific task is not identified.' );
		}

		// 6. REST without an authenticated user.
		if ( ! empty( $snap['rest'] ) ) {
			return array( 'rest_api', 'medium', 'REST API request without an authenticated user.' );
		}

		// 7. No evidence.
		return array( 'unknown', 'low', 'No user, WP-CLI, cron, REST or admin signal was available.' );
	}
}
