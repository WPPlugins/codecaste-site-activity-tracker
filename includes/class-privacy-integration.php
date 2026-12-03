<?php
/**
 * WordPress personal-data export integration for audit events.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

class Privacy_Integration {

	/**
	 * Registers the WordPress export callback.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
	}

	/**
	 * @param array $exporters Registered privacy exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['codecaste-site-activity-tracker'] = array(
			'exporter_friendly_name' => __( 'CodeCaste Site Activity Tracker', 'codecaste-site-activity-tracker' ),
			'callback'               => array( __CLASS__, 'export_user_events' ),
		);
		return $exporters;
	}

	/**
	 * Exports an identity's event references without event diffs or internal metadata.
	 *
	 * @param string $email_address Email address supplied by WordPress privacy tools.
	 * @param int    $page          Zero-based export page.
	 * @return array
	 */
	public static function export_user_events( $email_address, $page = 1 ) {
		$user = get_user_by( 'email', sanitize_email( $email_address ) );
		if ( ! $user ) {
			return array( 'data' => array(), 'done' => true );
		}

		global $wpdb;
		$db    = new Database();
		$table = $db->table();
		$page  = max( 1, min( 1000, (int) $page ) );
		$limit = 100;
		// This paged privacy export reads the custom audit table; results must reflect current records.
		$rows  = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Paginated reads from the custom audit table are required for the privacy exporter and must be current.
			$wpdb->prepare(
				'SELECT id, event_type, object_type, object_name, action, source, impact_level, created_at FROM %i WHERE blog_id = %d AND user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d',
				$table,
				(int) get_current_blog_id(),
				(int) $user->ID,
				$limit,
				( $page - 1 ) * $limit
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'name'  => __( 'Audit event', 'codecaste-site-activity-tracker' ),
				'value' => sprintf(
					'%s: %s %s (%s), %s, impact %s',
					(string) $row['created_at'],
					(string) $row['object_type'],
					(string) $row['object_name'],
					(string) $row['event_type'],
					(string) $row['source'],
					(string) $row['impact_level']
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $rows ) < $limit,
		);
	}
}
