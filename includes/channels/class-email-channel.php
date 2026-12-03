<?php
/**
 * Email notification channel.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Channels;

use SiteActivityTracker\Notification_Channel;

defined( 'ABSPATH' ) || exit;

class Email_Channel implements Notification_Channel {

	const CHANGES_PAGE_SLUG = 'site-activity-tracker';

	/**
	 * {@inheritDoc}
	 */
	public function send( array $notification, array $settings ) {
		$to = ! empty( $settings['notification_email'] ) ? sanitize_email( $settings['notification_email'] ) : get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return false;
		}

		$site_name = get_bloginfo( 'name' );
		$subject   = sprintf( '[%s] Change Detected: %s', $site_name, $notification['summary'] );
		$body      = "CodeCaste Site Activity Tracker Notification\n\n";
		$body     .= sprintf( "Website: %s (%s)\n", $site_name, home_url() );
		$body     .= sprintf( "Change: %s\n", $notification['summary'] );
		$body     .= sprintf( "Time: %s UTC\n\n", gmdate( 'Y-m-d H:i:s', $notification['timestamp'] ) );
		$body     .= "Events:\n--------------------------------------------------\n";

		foreach ( $notification['events'] as $event ) {
			$name  = ! empty( $event['object_name'] ) ? $event['object_name'] : $event['object_type'];
			$body .= sprintf(
				"- %s (%s) by %s [Impact: %s]\n",
				$name,
				$event['action'],
				$event['source'],
				strtoupper( $event['impact_level'] )
			);
			if ( ! empty( $event['impact_reason'] ) ) {
				$body .= sprintf( "  Reason: %s\n", $event['impact_reason'] );
			}
			if ( ! empty( $event['before_value'] ) || ! empty( $event['after_value'] ) ) {
				$body .= sprintf( "  Change: %s -> %s\n", $event['before_value'] ?: 'none', $event['after_value'] ?: 'none' );
			}
		}

		$body .= "\nView details in your WordPress admin dashboard:\n";
		$body .= admin_url( 'admin.php?page=' . self::CHANGES_PAGE_SLUG ) . "\n";

		return (bool) wp_mail( $to, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
	}
}
