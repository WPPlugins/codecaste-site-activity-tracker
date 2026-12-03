<?php
/**
 * Queues notifications for digests and configured quiet hours.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

class Notification_Scheduler {

	const HOOK   = 'site_activity_tracker_send_notifications';
	const OPTION = 'site_activity_tracker_notification_queue';
	const LIMIT  = 1000;

	/**
	 * Registers the dispatcher and resumes a pending queue.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		self::reschedule();
	}

	/**
	 * Recalculates the pending one-shot after settings changes or plugin activation.
	 *
	 * @return void
	 */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$settings = Settings::load()->all();
		if ( empty( $settings['notifications_enabled'] ) ) {
			delete_option( self::OPTION );
			return;
		}
		$queue = get_option( self::OPTION, array() );
		if ( is_array( $queue ) && $queue ) {
			self::schedule( $settings );
		}
	}

	/**
	 * Removes the dispatcher schedule while preserving queued events for reactivation.
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Whether the current time is within the configured quiet interval.
	 *
	 * @param array    $settings Plugin settings.
	 * @param int|null $timestamp Unix timestamp.
	 * @return bool
	 */
	public static function is_quiet_hours( array $settings, $timestamp = null ) {
		if ( empty( $settings['notification_quiet_hours_enabled'] ) ) {
			return false;
		}
		$start = isset( $settings['notification_quiet_hours_start'] ) ? $settings['notification_quiet_hours_start'] : '22:00';
		$end   = isset( $settings['notification_quiet_hours_end'] ) ? $settings['notification_quiet_hours_end'] : '07:00';
		if ( $start === $end ) {
			return false;
		}

		$local = self::local_time( $timestamp );
		$time  = $local->format( 'H:i' );
		return $start < $end
			? $time >= $start && $time < $end
			: $time >= $start || $time < $end;
	}

	/**
	 * Queues eligible event fields without copying unrelated event data.
	 *
	 * @param array $events   Events to queue.
	 * @param array $settings Current settings.
	 * @return void
	 */
	public static function enqueue( array $events, array $settings ) {
		$queue = get_option( self::OPTION, array() );
		$queue = is_array( $queue ) ? $queue : array();
		$fields = array_flip(
			array(
				'event_type',
				'object_type',
				'object_name',
				'action',
				'source',
				'impact_level',
				'impact_reason',
				'created_ts',
				'before_value',
				'after_value',
			)
		);

		foreach ( $events as $event ) {
			if ( is_array( $event ) ) {
				$queue[] = array_intersect_key( $event, $fields );
			}
		}
		if ( count( $queue ) > self::LIMIT ) {
			$dropped = count( $queue ) - self::LIMIT;
			$queue   = array_slice( $queue, -self::LIMIT );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Site Activity Tracker notification queue reached its limit; dropped ' . $dropped . ' oldest events.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
		update_option( self::OPTION, array_values( $queue ), false );
		self::schedule( $settings );
	}

	/**
	 * Dispatches the pending queue when digest or quiet-hour timing permits.
	 *
	 * @return void
	 */
	public static function run() {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next && $next > time() ) {
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
		$queue = get_option( self::OPTION, array() );
		if ( ! is_array( $queue ) || ! $queue ) {
			delete_option( self::OPTION );
			return;
		}

		$settings = Settings::load()->all();
		if ( empty( $settings['notifications_enabled'] ) ) {
			delete_option( self::OPTION );
			return;
		}
		if ( self::is_quiet_hours( $settings ) ) {
			self::schedule( $settings );
			return;
		}

		delete_option( self::OPTION );
		$manager = new Notification_Manager( $settings );
		if ( isset( $settings['notification_digest'] ) && 'immediate' !== $settings['notification_digest'] ) {
			$manager->send_digest_notifications( $queue );
		} else {
			$manager->send_notifications( $queue, true );
		}
	}

	/**
	 * Computes and registers the next digest or quiet-hours delivery time.
	 *
	 * @param array $settings Plugin settings.
	 * @return void
	 */
	public static function schedule( array $settings ) {
		if ( wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		$now = time();
		if ( self::is_quiet_hours( $settings, $now ) ) {
			$next = self::quiet_hours_end( $settings, $now );
		} else {
			$digest = isset( $settings['notification_digest'] ) ? $settings['notification_digest'] : 'immediate';
			$local  = self::local_time( $now );
			if ( 'daily' === $digest ) {
				$next = $local->setTime( 0, 0 )->modify( '+1 day' )->getTimestamp();
			} elseif ( 'weekly' === $digest ) {
				$next = $local->setTime( 0, 0 )->modify( 'next monday' )->getTimestamp();
			} else {
				$next = $now + 60;
			}
		}
		wp_schedule_single_event( max( $now + 1, $next ), self::HOOK );
	}

	/**
	 * @param array $settings Plugin settings.
	 * @param int   $timestamp Current timestamp.
	 * @return int
	 */
	private static function quiet_hours_end( array $settings, $timestamp ) {
		$local = self::local_time( $timestamp );
		$start = $settings['notification_quiet_hours_start'];
		$end   = $settings['notification_quiet_hours_end'];
		$date  = $local->format( 'Y-m-d' );
		if ( $start > $end && $local->format( 'H:i' ) >= $start ) {
			$date = $local->modify( '+1 day' )->format( 'Y-m-d' );
		}
		$end_time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . $end, $local->getTimezone() );
		return false === $end_time ? time() + 60 : $end_time->getTimestamp();
	}

	/**
	 * @param int|null $timestamp Unix timestamp.
	 * @return \DateTimeImmutable
	 */
	private static function local_time( $timestamp = null ) {
		$timestamp = null === $timestamp ? time() : (int) $timestamp;
		return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( wp_timezone() );
	}
}
