<?php
/**
 * Retention: removes events older than the configured age, in small batches.
 *
 * Safety rules:
 *  - never deletes anything newer than MIN_DAYS, whatever the setting or filter says;
 *  - refuses to run when the clock looks wrong;
 *  - works in bounded batches by primary key with a time budget, then re-schedules itself,
 *    so one run can never hog a request or lock the table;
 *  - 0 days means "keep indefinitely" and does nothing.
 *
 * Note for the integrity layer (later): purging removes the OLDEST events, so hash-chain
 * verification must start from the earliest remaining event, not from event #1.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Retention_Manager
 */
class Retention_Manager {

	const HOOK          = 'site_activity_tracker_retention';
	/** Separate hook so a pending continuation is not masked by the always-present daily event. */
	const CONTINUE_HOOK = 'site_activity_tracker_retention_continue';
	const BATCH_SIZE = 1000;
	const MIN_DAYS   = 7;
	/** Earliest plausible "now" (2020-01-01): a smaller value means the clock is broken. */
	const SANE_AFTER = 1577836800;

	/** @var Purge_Store */
	private $store;
	/** @var Settings */
	private $settings;
	/** @var callable returns float seconds. */
	private $clock;
	/** @var callable|null called when work remains. */
	private $reschedule;

	/**
	 * @param Purge_Store   $store      Store.
	 * @param Settings      $settings   Settings.
	 * @param callable|null $clock      Returns microtime(true); injectable for tests.
	 * @param callable|null $reschedule Called to schedule a continuation run.
	 */
	public function __construct( Purge_Store $store, Settings $settings, $clock = null, $reschedule = null ) {
		$this->store      = $store;
		$this->settings   = $settings;
		$this->clock      = $clock ? $clock : static function () {
			return microtime( true );
		};
		$this->reschedule = $reschedule ? $reschedule : array( __CLASS__, 'schedule_continuation' );
	}

	/**
	 * Cutoff as UTC Y-m-d H:i:s, or null when events are kept indefinitely.
	 *
	 * @param int $days Retention days (0 = indefinitely).
	 * @param int $now  Unix time.
	 * @return string|null
	 */
	public static function cutoff_utc( $days, $now ) {
		$days = (int) $days;
		if ( $days <= 0 ) {
			return null;
		}
		$days = max( self::MIN_DAYS, $days );
		return gmdate( 'Y-m-d H:i:s', (int) $now - $days * 86400 );
	}

	/**
	 * Retention in effect (setting, then filter), validated.
	 *
	 * @return int
	 */
	public function effective_days() {
		$days = (int) apply_filters( 'site_activity_tracker_retention_days', $this->settings->retention_days() );
		if ( 0 === $days ) {
			return 0;
		}
		return $days >= self::MIN_DAYS ? $days : self::MIN_DAYS;
	}

	/**
	 * Cron callback.
	 *
	 * @param float $time_budget Seconds this run may use.
	 * @param int   $max_batches Maximum batches this run.
	 * @return array array( deleted, finished, skipped )
	 */
	public function run( $time_budget = 20.0, $max_batches = 100 ) {
		$now  = (int) call_user_func( $this->clock );
		$days = $this->effective_days();
		if ( 0 === $days ) {
			return array( 'deleted' => 0, 'finished' => true, 'skipped' => 'indefinite' );
		}
		if ( $now < self::SANE_AFTER ) {
			return array( 'deleted' => 0, 'finished' => true, 'skipped' => 'clock' );
		}
		$cutoff   = self::cutoff_utc( $days, $now );
		$started  = (float) call_user_func( $this->clock );
		$deleted  = 0;
		$batches  = 0;
		$finished = false;

		while ( true ) {
			$ids = $this->store->oldest_ids_before( $cutoff, self::BATCH_SIZE );
			if ( ! $ids ) {
				$finished = true;
				break;
			}
			$deleted += $this->store->delete_ids( $ids );
			++$batches;
			if ( count( $ids ) < self::BATCH_SIZE ) {
				$finished = true;
				break;
			}
			if ( $batches >= $max_batches || ( (float) call_user_func( $this->clock ) - $started ) >= $time_budget ) {
				break;
			}
		}

		if ( ! $finished ) {
			call_user_func( $this->reschedule );
		}
		do_action( 'site_activity_tracker_retention_complete', $deleted, $finished );
		return array( 'deleted' => $deleted, 'finished' => $finished, 'skipped' => '' );
	}

	/**
	 * Registers the daily event if missing (cheap; call from admin_init and activation).
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		// Clean up the one-minute test schedule left by an earlier test build.
		if ( function_exists( 'wp_get_schedule' ) && 'site_activity_tracker_test_minute' === wp_get_schedule( self::HOOK ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::HOOK );
		}
	}

	/**
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK );
	}

	/**
	 * Continues a large purge in five minutes without waiting for tomorrow.
	 *
	 * @return void
	 */
	public static function schedule_continuation() {
		if ( ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + 300, self::CONTINUE_HOOK );
		}
	}
}
