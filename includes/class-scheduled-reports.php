<?php
/**
 * Scheduled email summaries of recorded changes.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

class Scheduled_Reports {

	const HOOK = 'site_activity_tracker_scheduled_report';

	/**
	 * Registers report delivery and its bounded daily clock.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		self::ensure_scheduled();
	}

	/**
	 * Starts or removes the daily clock based on settings.
	 *
	 * @return void
	 */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		self::ensure_scheduled();
	}

	/**
	 * Ensures the daily clock exists without pushing it out on every page load.
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		$settings = Settings::load()->all();
		if ( empty( $settings['scheduled_report_schedule'] ) || 'disabled' === $settings['scheduled_report_schedule'] ) {
			wp_clear_scheduled_hook( self::HOOK );
			return;
		}
		if ( wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		$now   = new \DateTimeImmutable( 'now', wp_timezone() );
		$next  = $now->setTime( 0, 15 )->modify( '+1 day' );
		wp_schedule_event( $next->getTimestamp(), 'daily', self::HOOK );
	}

	/**
	 * Builds and sends the report for the completed prior day/week.
	 *
	 * @return bool Whether a report was delivered.
	 */
	public static function run() {
		$settings = Settings::load()->all();
		$schedule = isset( $settings['scheduled_report_schedule'] ) ? $settings['scheduled_report_schedule'] : 'disabled';
		if ( ! in_array( $schedule, array( 'daily', 'weekly' ), true ) ) {
			return false;
		}

		$now = new \DateTimeImmutable( 'now', wp_timezone() );
		if ( 'weekly' === $schedule && (int) $now->format( 'N' ) !== (int) $settings['scheduled_report_weekday'] ) {
			return false;
		}

		$period_days = 'weekly' === $schedule ? 7 : 1;
		$end         = $now->setTime( 0, 0 );
		$start       = $end->modify( '-' . $period_days . ' days' );
		$filters     = Event_Filters::for_window( $start->getTimestamp(), $end->getTimestamp(), array( 'per_page' => 25 ) );
		$repo        = new Event_Repository( new Database() );
		$summary     = $repo->summary( $filters );
		$events      = $repo->query( $filters )['items'];
		$recipient   = ! empty( $settings['notification_email'] ) ? sanitize_email( $settings['notification_email'] ) : get_option( 'admin_email' );
		if ( ! is_email( $recipient ) ) {
			do_action( 'site_activity_tracker_error', new \RuntimeException( 'Scheduled report recipient is not a valid email address.' ) );
			return false;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: report period. */
			__( '[%1$s] Site Activity Tracker %2$s Report', 'codecaste-site-activity-tracker' ),
			get_bloginfo( 'name' ),
			'daily' === $schedule ? __( 'Daily', 'codecaste-site-activity-tracker' ) : __( 'Weekly', 'codecaste-site-activity-tracker' )
		);
		$body = self::format_report( $start, $end, $summary, $events );
		$sent = wp_mail( $recipient, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		if ( ! $sent ) {
			do_action( 'site_activity_tracker_error', new \RuntimeException( 'Scheduled Site Activity Tracker report email could not be delivered.' ) );
			return false;
		}
		return true;
	}

	/**
	 * Creates a report containing aggregated totals and safe event summaries only.
	 *
	 * @param \DateTimeImmutable $start   Inclusive local period start.
	 * @param \DateTimeImmutable $end     Exclusive local period end.
	 * @param array              $summary Aggregated event counts.
	 * @param array              $events  Recent event rows, bounded by the repository query.
	 * @return string
	 */
	public static function format_report( \DateTimeImmutable $start, \DateTimeImmutable $end, array $summary, array $events ) {
		$body  = "CodeCaste Site Activity Tracker Report\n\n";
		$body .= sprintf( "Website: %s (%s)\n", get_bloginfo( 'name' ), home_url() );
		$body .= sprintf( "Period: %s to %s\n", $start->format( 'Y-m-d H:i T' ), $end->format( 'Y-m-d H:i T' ) );
		$body .= sprintf( "Total changes: %d\n", isset( $summary['total'] ) ? (int) $summary['total'] : 0 );
		$body .= sprintf( "High impact: %d\n\n", isset( $summary['by_impact']['high'] ) ? (int) $summary['by_impact']['high'] : 0 );
		$body .= "Recent changes (up to 25):\n";

		if ( ! $events ) {
			$body .= "- No changes recorded in this period.\n";
		}
		foreach ( $events as $event ) {
			$name  = ! empty( $event['object_name'] ) ? $event['object_name'] : $event['object_type'];
			$body .= sprintf(
				"- %s: %s %s by %s [%s]\n",
				isset( $event['created_at'] ) ? $event['created_at'] : '',
				$name,
				isset( $event['action'] ) ? $event['action'] : '',
				isset( $event['source'] ) ? $event['source'] : '',
				strtoupper( isset( $event['impact_level'] ) ? $event['impact_level'] : 'info' )
			);
		}
		$body .= "\nView the complete history: " . admin_url( 'admin.php?page=site-activity-tracker' ) . "\n";
		return $body;
	}
}
