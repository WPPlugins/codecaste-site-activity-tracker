<?php
/**
 * Tamper-Evident History & Integrity Manager.
 *
 * Computes deterministic hashes for events and verifies cryptographic hash chain integrity.
 * The system is tamper-evident: modifications to stored events or broken links are reliably detected.
 *
 * Cryptographic notes:
 * Uses HMAC-SHA256 with a random per-site secret stored in the database (see Site_Secret).
 * It does not depend on WordPress authentication keys or salts, so rotating them does not
 * invalidate stored history.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Integrity_Manager
 */
class Integrity_Manager {

	const SECRET_OPTION = Site_Secret::OPTION;

	/**
	 * Computes a deterministic canonical hash for an event row.
	 *
	 * Important normalized event fields included:
	 *  - event_uuid, blog_id, event_type, object_type, object_id, object_name, action,
	 *    user_id, source, source_confidence, confidence, before_value, after_value,
	 *    impact_level, impact_reason, correlation_id, metadata, created_at, prev_hash.
	 *
	 * Excluded from the hashed payload:
	 *  - id (auto-increment primary key)
	 *  - event_hash (the output hash itself)
	 *
	 * @param array       $row           Event row array.
	 * @param string|null $previous_hash Hash of the previous event in chain.
	 * @return string 64-char hex SHA256 string.
	 */
	public static function compute_hash( array $row, $previous_hash = null ) {
		$payload = self::canonical_payload( $row, $previous_hash );
		$serialized = wp_json_encode( $payload );
		$keys       = self::signing_keys();
		return hash_hmac( 'sha256', $serialized, $keys[0] );
	}

	/**
	 * Hash a row with a specific key (used to verify rows signed before a key change).
	 *
	 * @param array       $row           Event row.
	 * @param string|null $previous_hash Previous hash.
	 * @param string      $key           HMAC key.
	 * @return string
	 */
	private static function compute_hash_with_key( array $row, $previous_hash, $key ) {
		return hash_hmac( 'sha256', wp_json_encode( self::canonical_payload( $row, $previous_hash ) ), $key );
	}

	/**
	 * Signing keys: element 0 signs new events and is the only key accepted when verifying.
	 *
	 * @return string[]
	 */
	private static function signing_keys() {
		return array( Site_Secret::get() );
	}

	/**
	 * Generates normalized canonical array representation of event fields for hashing.
	 *
	 * @param array       $row           Event row.
	 * @param string|null $previous_hash Preceding event hash.
	 * @return array
	 */
	public static function canonical_payload( array $row, $previous_hash = null ) {
		$meta_str = '';
		if ( isset( $row['metadata'] ) ) {
			if ( is_array( $row['metadata'] ) ) {
				$m = $row['metadata'];
				ksort( $m );
				$meta_str = wp_json_encode( $m );
			} elseif ( is_string( $row['metadata'] ) && '' !== $row['metadata'] ) {
				$decoded = json_decode( $row['metadata'], true );
				if ( is_array( $decoded ) ) {
					ksort( $decoded );
					$meta_str = wp_json_encode( $decoded );
				} else {
					$meta_str = $row['metadata'];
				}
			}
		}

		$created_at = '';
		if ( isset( $row['created_at'] ) && '' !== $row['created_at'] ) {
			$created_at = (string) $row['created_at'];
		} elseif ( isset( $row['timestamp'] ) && (int) $row['timestamp'] > 0 ) {
			$created_at = gmdate( 'Y-m-d H:i:s', (int) $row['timestamp'] );
		}

		return array(
			'event_uuid'        => isset( $row['event_uuid'] ) ? (string) $row['event_uuid'] : '',
			'blog_id'           => isset( $row['blog_id'] ) ? (int) $row['blog_id'] : 1,
			'event_type'        => isset( $row['event_type'] ) ? (string) $row['event_type'] : '',
			'object_type'       => isset( $row['object_type'] ) ? (string) $row['object_type'] : '',
			'object_id'         => isset( $row['object_id'] ) ? (string) $row['object_id'] : '',
			'object_name'       => isset( $row['object_name'] ) ? (string) $row['object_name'] : '',
			'action'            => isset( $row['action'] ) ? (string) $row['action'] : '',
			'user_id'           => isset( $row['user_id'] ) && null !== $row['user_id'] && '' !== $row['user_id'] ? (int) $row['user_id'] : null,
			'source'            => isset( $row['source'] ) ? (string) $row['source'] : 'unknown',
			'source_confidence' => isset( $row['source_confidence'] ) ? (string) $row['source_confidence'] : 'low',
			'confidence'        => isset( $row['confidence'] ) ? (string) $row['confidence'] : 'high',
			'before_value'      => isset( $row['before_value'] ) && null !== $row['before_value'] ? (string) $row['before_value'] : null,
			'after_value'       => isset( $row['after_value'] ) && null !== $row['after_value'] ? (string) $row['after_value'] : null,
			'impact_level'      => isset( $row['impact_level'] ) ? (string) $row['impact_level'] : 'info',
			'impact_reason'     => isset( $row['impact_reason'] ) ? (string) $row['impact_reason'] : '',
			'correlation_id'    => isset( $row['correlation_id'] ) && null !== $row['correlation_id'] ? (string) $row['correlation_id'] : null,
			'metadata'          => $meta_str,
			'created_at'        => $created_at,
			'prev_hash'         => $previous_hash ? (string) $previous_hash : '',
		);
	}

	/**
	 * Verifies event chain integrity from database.
	 *
	 * Checks:
	 *  - Missing hashes on expected protected records (returns legacy/unverified warning).
	 *  - Content modifications on hashed fields.
	 *  - Broken previous-hash links.
	 *  - Retention boundaries (documented chain checkpoints).
	 *
	 * @param Database $db    Database store.
	 * @param int      $limit Max events to check.
	 * @return array array( 'valid' => bool, 'status' => string, 'message' => string, 'failed_id' => int|null, 'checked' => int )
	 */
	public static function verify_chain( Database $db, $limit = 5000 ) {
		global $wpdb;
		$table = $db->table();
		$rows  = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id, event_uuid, blog_id, event_type, object_type, object_id, object_name, action, user_id, source, source_confidence, confidence, before_value, after_value, impact_level, impact_reason, correlation_id, metadata, created_at, event_hash, previous_event_hash FROM {$table} WHERE blog_id = %d ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) get_current_blog_id(),
				max( 1, (int) $limit ) + 1
			),
			ARRAY_A
		);
		// Newest rows are verified first-class: when the table is larger than the limit, the OLDEST rows are skipped, never the newest.
		$rows    = is_array( $rows ) ? array_reverse( $rows ) : array();
		$partial = count( $rows ) > max( 1, (int) $limit );
		if ( $partial ) {
			array_shift( $rows );
		}

		if ( ! $rows ) {
			return array(
				'valid'     => true,
				'status'    => 'verified',
				'message'   => 'Integrity verified: No stored events to verify.',
				'failed_id' => null,
				'checked'   => 0,
			);
		}

		$prev_hash   = null;
		$checked     = 0;
		$checkpoint  = null;

		foreach ( $rows as $row ) {
			$row_id        = (int) $row['id'];
			$expected_prev = isset( $row['previous_event_hash'] ) && null !== $row['previous_event_hash'] && '' !== $row['previous_event_hash'] ? (string) $row['previous_event_hash'] : null;
			$stored_hash   = isset( $row['event_hash'] ) && null !== $row['event_hash'] && '' !== $row['event_hash'] ? (string) $row['event_hash'] : null;

			// Check for missing hashes: records without hashes must NOT be falsely reported as verified
			if ( null === $stored_hash ) {
				return array(
					'valid'     => false,
					'status'    => 'legacy_unverified',
					'message'   => sprintf( 'Verification incomplete: Event #%d has no integrity hash (legacy record not covered by integrity verification).', $row_id ),
					'failed_id' => $row_id,
					'checked'   => $checked,
				);
			}

			// Chain linkage verification
			if ( null !== $prev_hash ) {
				if ( $expected_prev !== $prev_hash ) {
					return array(
						'valid'     => false,
						'status'    => 'chain_broken',
						'message'   => sprintf( 'Integrity warning: Chain broken at event #%d (previous-hash link mismatch).', $row_id ),
						'failed_id' => $row_id,
						'checked'   => $checked,
					);
				}
			} else {
				// Very first verified event in the query
				if ( null !== $expected_prev ) {
					// Preceding events were pruned by retention policy or query offset
					$checkpoint = $expected_prev;
				}
			}

			// Canonical content verification
			$matched = false;
			foreach ( self::signing_keys() as $key ) {
				if ( hash_equals( self::compute_hash_with_key( $row, $expected_prev, $key ), $stored_hash ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				return array(
					'valid'     => false,
					'status'    => 'content_modified',
					'message'   => sprintf( 'Integrity warning: Event content modified at event #%d (hash mismatch detected).', $row_id ),
					'failed_id' => $row_id,
					'checked'   => $checked,
				);
			}

			$prev_hash = $stored_hash;
			++$checked;
		}

		$message = sprintf( 'Integrity verified successfully: %d events validated in chain.', $checked );
		if ( $partial ) {
			$message .= sprintf( ' Only the newest %d events were checked; older events were not verified.', $checked );
		} elseif ( null !== $checkpoint ) {
			$message .= ' (Verified from documented retention checkpoint).';
		}

		return array(
			'valid'      => true,
			'status'     => 'verified',
			'message'    => $message,
			'failed_id'  => null,
			'checked'    => $checked,
			'checkpoint' => $checkpoint,
			'partial'    => $partial,
		);
	}
}
