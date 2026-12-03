<?php
/**
 * Scheduled WordPress cron jobs added and removed.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Cron_Detector
 */
class Cron_Detector extends Detector {

	/**
	 * @return string
	 */
	public function id() {
		return 'cron_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->intercept( 'schedule_event', 'on_schedule_event', 10, 1 );
		$this->listen( 'update_option_cron', 'on_cron_updated', 10, 3 );
	}

	/**
	 * True only when a person is behind this request: WP-CLI, or a logged-in user submitting
	 * something (POST) in wp-admin, admin-ajax or REST. WP-Cron runs, background tasks and
	 * plugins that re-schedule their own jobs while a page merely loads are not manual changes.
	 *
	 * @return bool
	 */
	private function is_manual_request() {
		if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( ! function_exists( 'get_current_user_id' ) || get_current_user_id() < 1 ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		return 'POST' === $method;
	}

	/**
	 * schedule_event filter receives a candidate event; returned value is untouched.
	 *
	 * Only jobs scheduled by a person are recorded (for example an admin adding an event);
	 * jobs that WordPress or plugins schedule on their own are ignored.
	 *
	 * @param mixed $event Scheduled event.
	 * @return void
	 */
	public function on_schedule_event( $event ) {
		if ( ! $this->is_manual_request() ) {
			return;
		}
		if ( ! is_object( $event ) || ! isset( $event->hook ) || ! is_string( $event->hook ) || '' === $event->hook ) {
			return;
		}
		$this->record( 'cron.job_scheduled', 'scheduled', $event );
	}

	/**
	 * update_option_cron( $old_value, $value, $option ) fires before cron option replacement.
	 * New jobs are recorded by schedule_event; this hook records removals.
	 *
	 * @param mixed  $old Old cron array.
	 * @param mixed  $new New cron array.
	 * @param string $option Option.
	 * @return void
	 */
	public function on_cron_updated( $old, $new, $option ) {
		unset( $option );
		if ( ! $this->is_manual_request() ) {
			return;
		}
		if ( ! is_array( $old ) || ! is_array( $new ) ) {
			return;
		}
		foreach ( $old as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $events ) {
				if ( ! is_string( $hook ) || ! is_array( $events ) ) {
					continue;
				}
				foreach ( $events as $key => $event ) {
					if ( isset( $new[ $timestamp ][ $hook ][ $key ] ) ) {
						continue;
					}
					// Stored cron entries carry schedule/args/interval only; the hook name is the array key.
					$job         = is_array( $event ) ? $event : array();
					$job['hook'] = $hook;
					$this->record( 'cron.job_removed', 'removed', $job, $timestamp );
				}
			}
		}
	}

	/**
	 * @param string $type Event type.
	 * @param string $action Action.
	 * @param mixed  $event Cron event object.
	 * @param mixed  $timestamp Timestamp.
	 * @return void
	 */
	private function record( $type, $action, $event, $timestamp = null ) {
		$hook = self::prop( $event, 'hook' );
		if ( ! is_string( $hook ) || '' === $hook || strlen( $hook ) > 191 ) {
			return;
		}
		$schedule = self::prop( $event, 'schedule' );
		$raw      = array(
			'event_type'  => $type,
			'object_type' => 'cron',
			'object_id'   => $hook,
			'object_name' => $hook,
			'action'      => $action,
			'metadata'    => array( 'schedule' => is_string( $schedule ) ? $schedule : 'single' ),
		);
		if ( null !== $timestamp && is_numeric( $timestamp ) ) {
			$raw['metadata']['timestamp'] = (int) $timestamp;
		}
		$this->emit( $raw );
	}
}
