<?php
/**
 * Email Notification Manager with Session Correlation Batching.
 *
 * Sends formatted alert emails for high-impact changes or selected events.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Notification_Manager
 */
class Notification_Manager {

	/** @var array Settings configuration. */
	private $settings;

	/** @var array<string, Notification_Channel> */
	private $channels;

	/**
	 * @param array $settings Plugin settings.
	 */
	public function __construct( array $settings ) {
		$this->settings = $settings;
		$this->channels = array(
			'email'   => new \SiteActivityTracker\Channels\Email_Channel(),
		);
	}

	/**
	 * Evaluates buffered events at flush/shutdown and dispatches correlated alerts.
	 *
	 * @param array $events Stored event arrays.
	 * @return int Number of channel deliveries completed.
	 */
	public function send_notifications( array $events, $force = false ) {
		if ( empty( $this->settings['notifications_enabled'] ) ) {
			return 0;
		}

		if ( ! $events ) {
			return 0;
		}

		// Normalize events data structure
		$normalized_events = array();
		foreach ( $events as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$created_ts = isset( $e['created_ts'] )
				? (int) $e['created_ts']
				: ( isset( $e['created_at'] ) ? (int) strtotime( $e['created_at'] . ' UTC' ) : time() );

			$e['created_ts']      = $created_ts;
			$normalized_events[]  = $e;
		}

		// Filter events matching user notification preferences
		$eligible = array_filter( $normalized_events, array( $this, 'is_event_eligible' ) );
		if ( ! $eligible ) {
			return 0;
		}
		if ( ! $force && ( ( isset( $this->settings['notification_digest'] ) && 'immediate' !== $this->settings['notification_digest'] ) || Notification_Scheduler::is_quiet_hours( $this->settings ) ) ) {
			Notification_Scheduler::enqueue( $eligible, $this->settings );
			return 0;
		}

		// Correlate eligible events into change sessions to reduce noise
		$grouped = Event_Correlator::group_sessions( $eligible );
		$sent    = 0;

		foreach ( $grouped['sessions'] as $session ) {
			$sent += $this->dispatch( $this->make_notification( $session['summary'], $session['start_time'], $session['related_events'] ) );
		}
		foreach ( $grouped['standalone'] as $event ) {
			$summary = sprintf(
				'%s %s',
				! empty( $event['object_name'] ) ? $event['object_name'] : $event['object_type'],
				$event['action']
			);
			$sent += $this->dispatch( $this->make_notification( $summary, $event['created_ts'], array( $event ) ) );
		}

		return $sent;
	}

	/**
	 * Sends one summary notification for all eligible events in a scheduled digest.
	 *
	 * @param array $events Stored event arrays.
	 * @return int Successful channel deliveries.
	 */
	public function send_digest_notifications( array $events ) {
		if ( empty( $this->settings['notifications_enabled'] ) || ! $events ) {
			return 0;
		}
		$normalized = array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$event['created_ts'] = isset( $event['created_ts'] )
				? (int) $event['created_ts']
				: ( isset( $event['created_at'] ) ? (int) strtotime( $event['created_at'] . ' UTC' ) : time() );
			if ( $this->is_event_eligible( $event ) ) {
				$normalized[] = $event;
			}
		}
		if ( ! $normalized ) {
			return 0;
		}

		$times = array_column( $normalized, 'created_ts' );
		// translators: %d is the number of changes included in the scheduled digest.
		$format = _n(
			'%d change in scheduled digest',
			'%d changes in scheduled digest',
			count( $normalized ),
			'codecaste-site-activity-tracker'
		);
		$label = sprintf(
			$format,
			count( $normalized )
		);
		return $this->dispatch( $this->make_notification( $label, min( $times ), $normalized ) );
	}

	/**
	 * Creates the normalized payload shared by all delivery channels.
	 *
	 * @param string $summary Summary.
	 * @param int    $time    Unix timestamp.
	 * @param array  $events  Related events.
	 * @return array
	 */
	private function make_notification( $summary, $time, array $events ) {
		$normalized = array();
		foreach ( $events as $event ) {
			$normalized[] = array(
				'event_type'   => isset( $event['event_type'] ) ? (string) $event['event_type'] : '',
				'object_type'  => isset( $event['object_type'] ) ? (string) $event['object_type'] : '',
				'object_name'  => isset( $event['object_name'] ) ? (string) $event['object_name'] : '',
				'action'       => isset( $event['action'] ) ? (string) $event['action'] : '',
				'source'       => isset( $event['source'] ) ? (string) $event['source'] : '',
				'impact_level' => isset( $event['impact_level'] ) ? (string) $event['impact_level'] : 'info',
				'impact_reason' => isset( $event['impact_reason'] ) ? (string) $event['impact_reason'] : '',
				'created_ts'   => isset( $event['created_ts'] ) ? (int) $event['created_ts'] : (int) $time,
				'before_value' => isset( $event['before_value'] ) ? (string) $event['before_value'] : '',
				'after_value'  => isset( $event['after_value'] ) ? (string) $event['after_value'] : '',
			);
		}

		return array(
			'summary'   => sanitize_text_field( $summary ),
			'timestamp' => (int) $time,
			'site_name' => sanitize_text_field( get_bloginfo( 'name' ) ),
			'site_url'  => home_url(),
			'admin_url' => admin_url( 'admin.php?page=site-activity-tracker' ),
			'events'    => $normalized,
		);
	}

	/**
	 * Sends a grouped alert to each configured channel.
	 *
	 * @param array $notification Normalized payload.
	 * @return int Successful deliveries.
	 */
	private function dispatch( array $notification ) {
		$selected = isset( $this->settings['notification_channels'] ) && is_array( $this->settings['notification_channels'] )
			? $this->settings['notification_channels']
			: array( 'email' => '1' );
		$sent     = 0;

		foreach ( $this->channels as $name => $channel ) {
			$enabled = isset( $selected[ $name ] ) ? ! empty( $selected[ $name ] ) : in_array( $name, $selected, true );
			if ( ! $enabled ) {
				continue;
			}
			try {
				if ( $channel->send( $notification, $this->settings ) ) {
					++$sent;
				} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'Site Activity Tracker notification delivery failed for channel: ' . $name ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			} catch ( \Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'Site Activity Tracker notification error for channel ' . $name . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			}
		}

		return $sent;
	}

	/**
	 * Checks if an event is eligible for email notification based on settings.
	 *
	 * Defaults to high-impact only if no notification preferences configured.
	 *
	 * @param array $event Event array.
	 * @return bool
	 */
	public function is_event_eligible( array $event ) {
		$impact   = isset( $event['impact_level'] ) ? $event['impact_level'] : 'info';
		$type     = isset( $event['event_type'] ) ? $event['event_type'] : '';
		$cat_raw  = (string) strtok( $type, '.' );
		$cat_slug = Settings::canonical_category( $cat_raw );

		// Legacy preference support: notification_events
		if ( isset( $this->settings['notification_events'] ) && is_array( $this->settings['notification_events'] ) ) {
			$pref = $this->settings['notification_events'];
			if ( in_array( 'high', $pref, true ) && 'high' === $impact ) {
				return true;
			}
			if ( in_array( $cat_raw, $pref, true ) || in_array( $cat_slug, $pref, true ) ) {
				return true;
			}
			return false;
		}

		// High-impact only filter (default true if unconfigured)
		$high_only = ! array_key_exists( 'notifications_high_only', $this->settings ) || ! empty( $this->settings['notifications_high_only'] );
		if ( $high_only && 'high' !== $impact ) {
			return false;
		}

		// Category filter if configured
		if ( ! empty( $this->settings['notification_categories'] ) && is_array( $this->settings['notification_categories'] ) ) {
			$allowed_cats = $this->settings['notification_categories'];
			if ( empty( $allowed_cats[ $cat_slug ] ) && empty( $allowed_cats[ $cat_raw ] ) ) {
				return false;
			}
		}

		return true;
	}

}
