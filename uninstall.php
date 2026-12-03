<?php
/**
 * Uninstall.
 *
 * Always removed: scheduled events, capabilities, housekeeping options (no user data).
 * Removed only if the site owner opted in: the event history and settings.
 *
 * @package SiteActivityTracker
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$site_activity_tracker_cleanup = static function () use ( $wpdb ) {
	wp_clear_scheduled_hook( 'site_activity_tracker_retention' );
	wp_clear_scheduled_hook( 'site_activity_tracker_retention_continue' );
	wp_clear_scheduled_hook( 'site_activity_tracker_file_scan' );
	wp_clear_scheduled_hook( 'site_activity_tracker_file_scan_continue' );
	wp_clear_scheduled_hook( 'site_activity_tracker_send_notifications' );
	wp_clear_scheduled_hook( 'site_activity_tracker_scheduled_report' );
	wp_clear_scheduled_hook( 'site_activity_tracker_forward_logs' );
	wp_clear_scheduled_hook( 'site_activity_tracker_anchor_chain' );
	delete_option( 'site_activity_tracker_file_baseline' );
	delete_option( 'site_activity_tracker_file_scan_cursor' );
	delete_option( 'site_activity_tracker_file_baseline_ready' );

	$role = get_role( 'administrator' );
	if ( $role ) {
		foreach ( array( 'view_site_activity_tracker', 'view_site_activity_tracker_details', 'manage_site_activity_tracker', 'export_site_activity_tracker', 'manage_site_activity_tracker_settings' ) as $cap ) {
			$role->remove_cap( $cap );
		}
	}
	delete_option( 'site_activity_tracker_caps_version' );

	$settings = get_option( 'site_activity_tracker_settings', array() );
	if ( empty( $settings['delete_on_uninstall'] ) ) {
		return; // Keep the history unless the owner explicitly chose deletion.
	}
	delete_option( 'site_activity_tracker_notification_queue' );
	delete_option( 'site_activity_tracker_forward_queue' );
	delete_option( 'site_activity_tracker_last_anchor' );
	delete_option( 'site_activity_tracker_php_version' );
	delete_option( 'site_activity_tracker_pass_stamps' );
	delete_option( 'site_activity_tracker_tracking_start' );
	delete_option( 'site_activity_tracker_sent_reminders' );
	delete_option( 'site_activity_tracker_login_failures' );
	delete_option( 'site_activity_tracker_ip_secret' );
	delete_option( 'site_activity_tracker_hash_secret' );
	delete_option( 'site_activity_tracker_login_fail_budget' );
	$table = $wpdb->prefix . 'site_activity_tracker_events';
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.NoCaching
	delete_option( 'site_activity_tracker_settings' );
	delete_option( 'site_activity_tracker_db_version' );
	delete_option( 'site_activity_tracker_state' );
};

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_activity_tracker_blog_id ) {
		switch_to_blog( (int) $site_activity_tracker_blog_id );
		$site_activity_tracker_cleanup();
		restore_current_blog();
	}
} else {
	$site_activity_tracker_cleanup();
}
