<?php
/**
 * Schema management and low-level event persistence.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Database
 */
class Database implements Event_Store, Purge_Store {

	const VERSION_OPTION = 'site_activity_tracker_db_version';

	/**
	 * Fully prefixed table name for the current site.
	 *
	 * @return string
	 */
	public function table() {
		global $wpdb;
		return $wpdb->prefix . 'site_activity_tracker_events';
	}

	/**
	 * Creates or upgrades the schema via dbDelta.
	 *
	 * @return void
	 */
	public function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->table();
		$charset = $wpdb->get_charset_collate();

		// dbDelta is picky: two spaces after PRIMARY KEY, one definition per line.
		// Index key length: object_type (32) + object_id prefix (100) = 132 chars x 4 bytes = 528 bytes,
		// safely within the 767-byte limit of older InnoDB row formats with utf8mb4.
		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_uuid char(36) NOT NULL,
  blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
  event_type varchar(64) NOT NULL,
  object_type varchar(32) NOT NULL,
  object_id varchar(150) NOT NULL DEFAULT '',
  object_name varchar(255) NOT NULL DEFAULT '',
  action varchar(32) NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  source varchar(32) NOT NULL DEFAULT 'unknown',
  source_confidence varchar(8) NOT NULL DEFAULT 'low',
  confidence varchar(8) NOT NULL DEFAULT 'high',
  before_value text DEFAULT NULL,
  after_value text DEFAULT NULL,
  impact_level varchar(8) NOT NULL DEFAULT 'info',
  impact_reason varchar(255) NOT NULL DEFAULT '',
  correlation_id varchar(64) DEFAULT NULL,
  metadata text DEFAULT NULL,
  fingerprint char(40) NOT NULL,
  event_hash char(64) DEFAULT NULL,
  previous_event_hash char(64) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY blog_created (blog_id,created_at),
  KEY blog_id_id (blog_id,id),
  KEY type_created (event_type,created_at),
  KEY object_ref (object_type,object_id(100)),
  KEY user_id (user_id),
  KEY impact_created (impact_level,created_at),
  KEY correlation_id (correlation_id),
  KEY fingerprint_created (fingerprint,created_at)
) {$charset};";

		dbDelta( $sql );

		// Only mark the schema as current when the table really exists.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $found !== $table ) {
			return;
		}
		update_option( self::VERSION_OPTION, SITE_ACTIVITY_TRACKER_DB_VERSION, false );
	}

	/**
	 * Runs install() when the stored schema version is behind.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		if ( get_option( self::VERSION_OPTION ) !== SITE_ACTIVITY_TRACKER_DB_VERSION ) {
			$this->install();
		}
	}

	/**
	 * Creates the table for a site added after network activation.
	 *
	 * @param \WP_Site $site New site.
	 * @return void
	 */
	public function on_new_site( $site ) {
		if ( ! is_plugin_active_for_network( plugin_basename( SITE_ACTIVITY_TRACKER_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		$this->install();
		restore_current_blog();
	}

	/**
	 * Inserts one normalized row.
	 *
	 * @param array $row Column => value.
	 * @return int|false Inserted id or false.
	 */
	public function insert( array $row ) {
		global $wpdb;
		$formats = array();
		foreach ( $row as $column => $value ) {
			$formats[] = in_array( $column, array( 'blog_id', 'user_id' ), true ) ? '%d' : '%s';
		}
		$ok = $wpdb->insert( $this->table(), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $ok ) {
			// A rejected row used to vanish silently (for example "Data too long for column"). Surface it.
			do_action( 'site_activity_tracker_error', new \RuntimeException( 'Event insert failed: ' . $wpdb->last_error ) );
			return false;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Whether a row with this fingerprint exists inside the recent window.
	 *
	 * With an object type and id, the match only counts while it is still that object's
	 * latest event; a different event on the same object since then means a repeat of the
	 * earlier change is genuine (A to B, B to A, A to B) and must be stored.
	 *
	 * @param string $fingerprint Event fingerprint.
	 * @param int    $blog_id     Blog id.
	 * @param int    $seconds     Window length in seconds.
	 * @param string $object_type Optional object type.
	 * @param string $object_id   Optional object id.
	 * @return bool
	 */
	public function recent_fingerprint_exists( $fingerprint, $blog_id, $seconds, $object_type = '', $object_id = '' ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) $seconds ) );
		$table = $this->table();
		$found = $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE fingerprint = %s AND blog_id = %d AND created_at >= %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$fingerprint,
				(int) $blog_id,
				$since
			)
		);
		if ( null === $found ) {
			return false;
		}
		if ( '' === (string) $object_type ) {
			return true;
		}
		$latest = $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT fingerprint FROM {$table} WHERE blog_id = %d AND object_type = %s AND object_id = %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $blog_id,
				(string) $object_type,
				(string) $object_id
			)
		);
		// Still the object's latest event: a true repeat. Otherwise the object changed since.
		return (string) $latest === (string) $fingerprint;
	}

	/**
	 * Gets the event_hash of the most recent event on this blog.
	 *
	 * @param int $blog_id Blog id.
	 * @return string|null Hash or null if no previous event.
	 */
	public function get_latest_event_hash( $blog_id ) {
		global $wpdb;
		$table = $this->table();
		$hash  = $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT event_hash FROM {$table} WHERE blog_id = %d ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $blog_id
			)
		);
		return $hash ? (string) $hash : null;
	}

	/**
	 * Acquires an advisory lock for the hash chain on MySQL/MariaDB to prevent forking under concurrency.
	 *
	 * @param int $blog_id Blog id.
	 * @return bool True if acquired or if locks are unsupported.
	 */
	public function acquire_chain_lock( $blog_id ) {
		global $wpdb;
		if ( ! empty( $wpdb->is_mysql ) ) {
			$lock_name = 'site_activity_tracker_chain_lock_' . (int) $blog_id;
			$res       = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return '1' === (string) $res;
		}
		return true;
	}

	/**
	 * Releases the advisory lock for the hash chain.
	 *
	 * @param int $blog_id Blog id.
	 * @return bool
	 */
	public function release_chain_lock( $blog_id ) {
		global $wpdb;
		if ( ! empty( $wpdb->is_mysql ) ) {
			$lock_name = 'site_activity_tracker_chain_lock_' . (int) $blog_id;
			$res       = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return '1' === (string) $res;
		}
		return true;
	}

	/**
	 * Oldest ids before a cutoff. Uses the (blog_id, created_at) index.
	 *
	 * @param string $cutoff_utc Y-m-d H:i:s (UTC).
	 * @param int    $limit      Max ids.
	 * @return int[]
	 */
	public function oldest_ids_before( $cutoff_utc, $limit ) {
		global $wpdb;
		$table = $this->table();
		$ids   = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE blog_id = %d AND created_at < %s ORDER BY created_at ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) get_current_blog_id(),
				(string) $cutoff_utc,
				max( 1, (int) $limit )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Deletes by primary key (fast, replication-friendly) rather than a big range DELETE.
	 *
	 * @param int[] $ids Ids.
	 * @return int Rows deleted.
	 */
	public function delete_ids( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static function ( $id ) { return $id > 0; } ) );
		if ( ! $ids ) {
			return 0;
		}
		$table        = $this->table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// One %d placeholder per id; the table name uses the %i identifier placeholder (WP 6.2+).
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ( {$placeholders} )", array_merge( array( $table ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are generated, values are prepared.
		return (int) $wpdb->rows_affected;
	}
}
