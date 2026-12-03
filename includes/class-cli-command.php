<?php
/**
 * WP-CLI commands for audit history and integrity operations.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

class CLI_Command {

	/**
	 * Registers the `wp site-activity-tracker` command group.
	 *
	 * @return void
	 */
	public static function register() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'site-activity-tracker', __CLASS__ );
		}
	}

	/**
	 * Lists recent audit records.
	 *
	 * ## OPTIONS
	 *
	 * [--range=<range>]
	 * : today, yesterday, 7d, 30d, or custom (defaults to 7d).
	 *
	 * [--per-page=<number>]
	 * : Number of rows to show, capped at 100.
	 *
	 * [--network]
	 * : Run on each site in the multisite network.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-activity-tracker events --range=7d --per-page=25
	 *
	 * @param array $args Positional args.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function events( $args, $assoc_args ) {
		$this->require_view_capability();
		$range    = isset( $assoc_args['range'] ) ? sanitize_key( $assoc_args['range'] ) : '7d';
		$per_page = isset( $assoc_args['per-page'] ) ? min( 100, max( 1, (int) $assoc_args['per-page'] ) ) : 25;
		if ( ! in_array( $range, array( 'today', 'yesterday', '7d', '30d' ), true ) ) {
			\WP_CLI::error( 'Use a supported range: today, yesterday, 7d, or 30d.' );
			return;
		}

		$blog_ids = $this->blog_ids( ! empty( $assoc_args['network'] ) );
		foreach ( $blog_ids as $blog_id ) {
			$switched = false;
			try {
				if ( (int) $blog_id !== (int) get_current_blog_id() ) {
					$switched = switch_to_blog( (int) $blog_id );
				}
				if ( ! current_user_can( Capabilities::VIEW ) ) {
					\WP_CLI::warning( sprintf( 'Skipping site %d: the current WP-CLI user lacks the required capability.', (int) $blog_id ) );
					continue;
				}
				$filters = Event_Filters::from_request(
					array( 'range' => $range, 'per_page' => $per_page ),
					wp_timezone(),
					time()
				);
				$rows   = ( new Event_Repository( new Database() ) )->query( $filters )['items'];
				$output = array();
				foreach ( $rows as $row ) {
					$output[] = array(
						'ID'        => (int) $row['id'],
						'Time UTC'  => (string) $row['created_at'],
						'Event'     => (string) $row['event_type'],
						'Object'    => (string) $row['object_name'],
						'Action'    => (string) $row['action'],
						'Source'    => (string) $row['source'],
						'Impact'    => strtoupper( (string) $row['impact_level'] ),
					);
				}
				if ( $output ) {
					\WP_CLI\Utils\format_items( 'table', $output, array( 'ID', 'Time UTC', 'Event', 'Object', 'Action', 'Source', 'Impact' ) );
				} else {
					\WP_CLI::log( sprintf( 'No events for site %d in the selected range.', (int) $blog_id ) );
				}
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Verifies this site's integrity chain.
	 *
	 * ## OPTIONS
	 *
	 * [--network]
	 * : Verify every site in the multisite network.
	 *
	 * @param array $args Positional args.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function verify( $args, $assoc_args ) {
		$this->require_view_capability();
		foreach ( $this->blog_ids( ! empty( $assoc_args['network'] ) ) as $blog_id ) {
			$switched = false;
			try {
				if ( (int) $blog_id !== (int) get_current_blog_id() ) {
					$switched = switch_to_blog( (int) $blog_id );
				}
				if ( ! current_user_can( Capabilities::VIEW ) ) {
					\WP_CLI::warning( sprintf( 'Skipping site %d: the current WP-CLI user lacks the required capability.', (int) $blog_id ) );
					continue;
				}
				$result = Integrity_Manager::verify_chain( new Database(), 5000 );
				if ( $result['valid'] ) {
					\WP_CLI::success( sprintf( 'Site %d: %s', (int) $blog_id, $result['message'] ) );
				} else {
					\WP_CLI::warning( sprintf( 'Site %d: %s', (int) $blog_id, $result['message'] ) );
				}
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Sends the configured external anchor immediately.
	 *
	 * @param array $args Positional args.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function anchor( $args, $assoc_args ) {
		$this->require_view_capability( Capabilities::SETTINGS );
		if ( Audit_Forwarder::anchor_chain() ) {
			\WP_CLI::success( 'The current chain head was acknowledged by the external anchor receiver.' );
			return;
		}
		\WP_CLI::error( 'The external anchor was not acknowledged. Check settings and the site-activity-tracker error hook/log.' );
	}

	/**
	 * Sends the configured scheduled report immediately.
	 *
	 * @param array $args Positional args.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function report( $args, $assoc_args ) {
		$this->require_view_capability( Capabilities::SETTINGS );
		if ( Scheduled_Reports::run() ) {
			\WP_CLI::success( 'Scheduled Site Activity Tracker report sent.' );
			return;
		}
		\WP_CLI::error( 'Report was not sent. Enable a report schedule and check the recipient address.' );
	}

	/**
	 * @return void
	 */
	private function require_view_capability( $capability = Capabilities::VIEW ) {
		if ( ! current_user_can( $capability ) ) {
			\WP_CLI::error( 'The current WP-CLI user does not have the required Site Activity Tracker capability.' );
		}
	}

	/**
	 * @param bool $network Whether to target every site.
	 * @return int[]
	 */
	private function blog_ids( $network ) {
		if ( ! $network || ! is_multisite() ) {
			return array( (int) get_current_blog_id() );
		}
		$sites = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		return array_map( 'intval', $sites );
	}
}
