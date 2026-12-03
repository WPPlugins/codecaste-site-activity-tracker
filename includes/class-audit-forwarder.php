<?php
/**
 * Opt-in signed log forwarding and periodic external chain anchoring.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

class Audit_Forwarder {

	const QUEUE_OPTION  = 'site_activity_tracker_forward_queue';
	const ANCHOR_OPTION = 'site_activity_tracker_last_anchor';
	const FORWARD_HOOK  = 'site_activity_tracker_forward_logs';
	const ANCHOR_HOOK   = 'site_activity_tracker_anchor_chain';
	const QUEUE_LIMIT   = 5000;
	const BATCH_SIZE    = 50;

	/**
	 * Registers event queueing and the scheduled anchor task.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'site_activity_tracker_events_stored', array( __CLASS__, 'enqueue_events' ), 20, 1 );
		add_action( self::FORWARD_HOOK, array( __CLASS__, 'forward_batch' ) );
		add_action( self::ANCHOR_HOOK, array( __CLASS__, 'anchor_chain' ) );
		$queue = get_option( self::QUEUE_OPTION, array() );
		if ( is_array( $queue ) && $queue && ! wp_next_scheduled( self::FORWARD_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::FORWARD_HOOK );
		}
		self::ensure_anchor_schedule();
	}

	/**
	 * Applies forwarding enablement changes after settings have been saved.
	 *
	 * @return void
	 */
	public static function settings_changed() {
		$settings = Settings::load()->all();
		if ( empty( $settings['audit_forwarding_enabled'] ) ) {
			wp_clear_scheduled_hook( self::FORWARD_HOOK );
			delete_option( self::QUEUE_OPTION );
		} elseif ( get_option( self::QUEUE_OPTION, array() ) && ! wp_next_scheduled( self::FORWARD_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::FORWARD_HOOK );
		}
		self::ensure_anchor_schedule( true );
	}

	/**
	 * Adds an event batch to the bounded forwarding queue.
	 *
	 * @param Event|array $events Stored events (a lone Event when WordPress unwrapped a one-element array).
	 * @return void
	 */
	public static function enqueue_events( $events ) {
		// do_action() unwraps a one-element array holding an object, so a single Event arrives bare.
		$events = is_array( $events ) ? $events : ( null === $events ? array() : array( $events ) );
		$settings = Settings::load()->all();
		if ( empty( $settings['audit_forwarding_enabled'] ) ) {
			return;
		}

		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? $queue : array();
		$fields = array_flip(
			array(
				'event_uuid',
				'blog_id',
				'event_type',
				'object_type',
				'object_id',
				'object_name',
				'action',
				'user_id',
				'source',
				'source_confidence',
				'confidence',
				'before_value',
				'after_value',
				'impact_level',
				'impact_reason',
				'correlation_id',
				'event_hash',
				'previous_event_hash',
				'created_at',
			)
		);
		foreach ( $events as $event ) {
			if ( $event instanceof Event ) {
				$event = $event->to_row();
			}
			if ( is_array( $event ) ) {
				$queue[] = array_intersect_key( $event, $fields );
			}
		}
		if ( ! $queue ) {
			return;
		}
		if ( count( $queue ) > self::QUEUE_LIMIT ) {
			$dropped = count( $queue ) - self::QUEUE_LIMIT;
			$queue   = array_slice( $queue, -self::QUEUE_LIMIT );
			do_action( 'site_activity_tracker_error', new \RuntimeException( sprintf( 'Audit forwarding queue limit reached; dropped %d oldest rows.', $dropped ) ) );
		}
		update_option( self::QUEUE_OPTION, array_values( $queue ), false );
		if ( ! wp_next_scheduled( self::FORWARD_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::FORWARD_HOOK );
		}
	}

	/**
	 * Sends at most one batch and leaves failures queued for retry.
	 *
	 * @return bool Whether the batch was delivered.
	 */
	public static function forward_batch() {
		$settings = Settings::load()->all();
		if ( empty( $settings['audit_forwarding_enabled'] ) ) {
			return false;
		}
		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? array_values( $queue ) : array();
		if ( ! $queue ) {
			delete_option( self::QUEUE_OPTION );
			return true;
		}

		$url    = self::secret( $settings, 'audit_forward_url' );
		$secret = self::secret( $settings, 'audit_forward_secret' );
		if ( false === $url || false === $secret ) {
			self::report_error( 'Audit forwarding is enabled but its encrypted HTTPS URL or signing secret is unavailable.' );
			return false;
		}
		$batch = array_slice( $queue, 0, self::BATCH_SIZE );
		$sent  = self::post_signed(
			$url,
			$secret,
			array(
				'type'      => 'site_activity_tracker_events',
				'blog_id'   => (int) get_current_blog_id(),
				'sent_at'   => gmdate( 'c' ),
				'events'    => $batch,
			)
		);
		if ( ! $sent ) {
			self::schedule_forward_retry();
			return false;
		}

		$remaining = array_slice( $queue, count( $batch ) );
		if ( $remaining ) {
			update_option( self::QUEUE_OPTION, $remaining, false );
			self::schedule_forward_retry();
		} else {
			delete_option( self::QUEUE_OPTION );
		}
		return true;
	}

	/**
	 * Sends the current event-chain head to the external anchor endpoint.
	 *
	 * @return bool Whether the anchor was acknowledged.
	 */
	public static function anchor_chain() {
		$settings = Settings::load()->all();
		if ( empty( $settings['audit_anchor_enabled'] ) ) {
			return false;
		}
		$url    = self::secret( $settings, 'audit_anchor_url' );
		$secret = self::secret( $settings, 'audit_anchor_secret' );
		$db     = new Database();
		$hash   = $db->get_latest_event_hash( (int) get_current_blog_id() );
		if ( false === $url || false === $secret || ! is_string( $hash ) || '' === $hash ) {
			self::report_error( 'External chain anchor could not run: endpoint credentials or a chain head are unavailable.' );
			return false;
		}

		$repository = new Event_Repository( $db );
		$anchor     = array(
			'type'      => 'site_activity_tracker_chain_anchor',
			'blog_id'   => (int) get_current_blog_id(),
			'event_id'  => $repository->latest_id(),
			'event_hash'=> $hash,
			'anchored_at' => gmdate( 'c' ),
		);
		if ( ! self::post_signed( $url, $secret, $anchor ) ) {
			return false;
		}

		update_option(
			self::ANCHOR_OPTION,
			array(
				'event_id'    => $anchor['event_id'],
				'event_hash'  => $hash,
				'anchored_at' => $anchor['anchored_at'],
			),
			false
		);
		return true;
	}

	/**
	 * Starts the daily anchor schedule only while enabled.
	 *
	 * @param bool $reschedule Clear and recalculate an existing schedule.
	 * @return void
	 */
	public static function ensure_anchor_schedule( $reschedule = false ) {
		$settings = Settings::load()->all();
		if ( empty( $settings['audit_anchor_enabled'] ) ) {
			wp_clear_scheduled_hook( self::ANCHOR_HOOK );
			return;
		}
		if ( $reschedule ) {
			wp_clear_scheduled_hook( self::ANCHOR_HOOK );
		}
		if ( ! wp_next_scheduled( self::ANCHOR_HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::ANCHOR_HOOK );
		}
	}

	/**
	 * Signs a JSON body and posts only to the configured safe HTTPS endpoint.
	 *
	 * @param string $url     Endpoint.
	 * @param string $secret  Shared secret.
	 * @param array  $payload Request body.
	 * @return bool
	 */
	private static function post_signed( $url, $secret, array $payload ) {
		$body = wp_json_encode( $payload );
		if ( ! is_string( $body ) ) {
			self::report_error( 'Audit forwarding payload could not be encoded.' );
			return false;
		}
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => 3,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type'               => 'application/json; charset=utf-8',
					'X-Site-Activity-Tracker-Signature' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			self::report_error( 'Signed audit request failed: ' . sanitize_text_field( $response->get_error_message() ) );
			return false;
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			self::report_error( 'Signed audit request was rejected with HTTP status ' . (int) $status . '.' );
			return false;
		}
		return true;
	}

	/**
	 * @param array  $settings Settings.
	 * @param string $key      Encrypted option key.
	 * @return string|false
	 */
	private static function secret( array $settings, $key ) {
		return isset( $settings[ $key ] ) ? Secret_Store::decrypt( $settings[ $key ] ) : false;
	}

	/**
	 * Schedules retry with a delay and avoids duplicate events.
	 *
	 * @return void
	 */
	private static function schedule_forward_retry() {
		if ( ! wp_next_scheduled( self::FORWARD_HOOK ) ) {
			wp_schedule_single_event( time() + 600, self::FORWARD_HOOK );
		}
	}

	/**
	 * @param string $message Operational error.
	 * @return void
	 */
	private static function report_error( $message ) {
		do_action( 'site_activity_tracker_error', new \RuntimeException( $message ) );
	}
}
