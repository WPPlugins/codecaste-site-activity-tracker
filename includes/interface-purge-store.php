<?php
/**
 * Write-side contract for retention (lets tests swap the store).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Interface Purge_Store
 */
interface Purge_Store {

	/**
	 * Ids of the oldest events created before the cutoff, oldest first.
	 *
	 * @param string $cutoff_utc Y-m-d H:i:s (UTC).
	 * @param int    $limit      Max ids.
	 * @return int[]
	 */
	public function oldest_ids_before( $cutoff_utc, $limit );

	/**
	 * Deletes events by primary key.
	 *
	 * @param int[] $ids Ids.
	 * @return int Rows deleted.
	 */
	public function delete_ids( array $ids );
}
