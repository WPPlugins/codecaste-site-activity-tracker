<?php
/**
 * Read side of the event table: paged listing, capped counts, single event, summaries.
 *
 * Never loads the table into memory: every list is LIMITed, counts are capped, and
 * summaries are aggregated by the database.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Repository
 */
class Event_Repository {

	const COLUMNS    = 'id, event_uuid, blog_id, event_type, object_type, object_id, object_name, action, user_id, source, source_confidence, confidence, before_value, after_value, impact_level, impact_reason, correlation_id, metadata, event_hash, previous_event_hash, created_at';
	const COUNT_CAP  = 10000;
	const MAX_OFFSET = 100000;

	/** @var Database */
	private $db;

	/** @var callable|null word => int[] user ids. */
	private $user_search;

	/**
	 * @param Database      $db          Database.
	 * @param callable|null $user_search Resolves a word to matching user ids (for username search).
	 */
	public function __construct( Database $db, $user_search = null ) {
		$this->db          = $db;
		$this->user_search = $user_search;
	}

	/**
	 * One page of events, newest first. Fetches per_page + 1 rows to know whether more exist
	 * without a COUNT.
	 *
	 * @param Event_Filters $f Filters.
	 * @return array array( items, page, per_page, has_more )
	 */
	public function query( Event_Filters $f ) {
		global $wpdb;
		list( $where, $args ) = $this->where( $f );
		$per_page             = $f->per_page();
		$offset               = ( $f->page() - 1 ) * $per_page;
		if ( $offset > self::MAX_OFFSET ) {
			return array( 'items' => array(), 'page' => $f->page(), 'per_page' => $per_page, 'has_more' => false );
		}
		$table = $this->db->table();
		$sql   = "SELECT " . self::COLUMNS . " FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $per_page + 1, $offset ) ) ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$rows  = is_array( $rows ) ? $rows : array();

		$has_more = count( $rows ) > $per_page;
		$rows     = array_slice( $rows, 0, $per_page );
		return array(
			'items'    => array_map( array( __CLASS__, 'hydrate' ), $rows ),
			'page'     => $f->page(),
			'per_page' => $per_page,
			'has_more' => $has_more,
		);
	}

	/**
	 * Bounded export page. The caller advances by the returned row count, so the
	 * whole event history is never materialized in memory.
	 *
	 * @param Event_Filters $f      Filters.
	 * @param int           $limit  Maximum rows (capped at 500).
	 * @param int           $offset Zero-based offset.
	 * @return array Hydrated event rows.
	 */
	public function query_batch( Event_Filters $f, $limit = 500, $offset = 0, $max_id = null ) {
		global $wpdb;
		list( $where, $args ) = $this->where( $f );
		$limit                = max( 1, min( 500, (int) $limit ) );
		$offset               = max( 0, (int) $offset );
		$table                = $this->db->table();
		if ( null !== $max_id ) {
			$where .= ' AND id <= %d';
			$args[] = max( 0, (int) $max_id );
		}
		$sql                  = 'SELECT ' . self::COLUMNS . " FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows                 = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $limit, $offset ) ) ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		return array_map( array( __CLASS__, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Highest event id visible to the current site at the start of an export.
	 *
	 * @return int
	 */
	public function latest_id() {
		global $wpdb;
		$table = $this->db->table();
		// Do not cache the export boundary: it must reflect the current chain head.
		return (int) $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Custom audit table; this live boundary must not be cached.
			$wpdb->prepare(
				'SELECT id FROM %i WHERE blog_id = %d ORDER BY id DESC LIMIT 1',
				$table,
				(int) get_current_blog_id()
			)
		);
	}

	/**
	 * Count capped at COUNT_CAP so a huge result never turns into a full scan.
	 *
	 * @param Event_Filters $f   Filters.
	 * @param int           $cap Maximum counted.
	 * @return array array( count, capped )
	 */
	public function count( Event_Filters $f, $cap = self::COUNT_CAP ) {
		global $wpdb;
		list( $where, $args ) = $this->where( $f );
		$cap                  = max( 1, (int) $cap );
		$table                = $this->db->table();
		$sql                  = "SELECT COUNT(*) FROM (SELECT 1 FROM {$table} WHERE {$where} LIMIT %d) capped"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n                    = (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( $args, array( $cap + 1 ) ) ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		return array(
			'count'  => min( $n, $cap ),
			'capped' => $n > $cap,
		);
	}

	/**
	 * @param int $id Event id.
	 * @return array|null
	 */
	public function find( $id ) {
		global $wpdb;
		$table   = $this->db->table();
		$columns = self::COLUMNS; // Fixed internal column list, never user input.
		$sql     = "SELECT {$columns} FROM {$table} WHERE id = %d AND blog_id = %d LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row     = $wpdb->get_row( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( $sql, (int) $id, (int) get_current_blog_id() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Aggregated counts for the filtered window (the "12 changes found" header).
	 *
	 * @param Event_Filters $f Filters.
	 * @return array array( total, by_category[], by_type[], by_impact[] )
	 */
	public function summary( Event_Filters $f ) {
		global $wpdb;
		list( $where, $args ) = $this->where( $f );
		$table                = $this->db->table();
		$sql                  = "SELECT event_type, impact_level, COUNT(*) AS n FROM {$table} WHERE {$where} GROUP BY event_type, impact_level"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows                 = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared

		$out = array( 'total' => 0, 'by_category' => array(), 'by_type' => array(), 'by_impact' => array() );
		foreach ( (array) $rows as $row ) {
			$n        = (int) $row['n'];
			$type     = (string) $row['event_type'];
			$category = (string) strtok( $type, '.' );
			$out['total']                            += $n;
			$out['by_type'][ $type ]                  = ( isset( $out['by_type'][ $type ] ) ? $out['by_type'][ $type ] : 0 ) + $n;
			$out['by_category'][ $category ]          = ( isset( $out['by_category'][ $category ] ) ? $out['by_category'][ $category ] : 0 ) + $n;
			$out['by_impact'][ $row['impact_level'] ] = ( isset( $out['by_impact'][ $row['impact_level'] ] ) ? $out['by_impact'][ $row['impact_level'] ] : 0 ) + $n;
		}
		arsort( $out['by_category'] );
		arsort( $out['by_type'] );
		return $out;
	}

	/**
	 * Users who appear in the filtered window (for the user filter dropdown), busiest first.
	 *
	 * @param Event_Filters $f     Filters (only the window is used).
	 * @param int           $limit Max users.
	 * @return int[]
	 */
	public function active_user_ids( Event_Filters $f, $limit = 50 ) {
		global $wpdb;
		$table = $this->db->table();
		$ids   = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT user_id FROM {$table} WHERE blog_id = %d AND created_at >= %s AND created_at < %s AND user_id IS NOT NULL GROUP BY user_id ORDER BY COUNT(*) DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) get_current_blog_id(),
				$f->from_utc(),
				$f->to_utc(),
				max( 1, (int) $limit )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @param Event_Filters $f Filters.
	 * @return array array( where, args )
	 */
	private function where( Event_Filters $f ) {
		$by_word = array();
		if ( is_callable( $this->user_search ) ) {
			foreach ( $f->search_words() as $word ) {
				$ids = call_user_func( $this->user_search, $word );
				if ( is_array( $ids ) && $ids ) {
					$by_word[ $word ] = array_slice( $ids, 0, 50 );
				}
			}
		}
		return Query_Builder::where( $f, (int) get_current_blog_id(), $by_word );
	}

	/**
	 * Raw row to a typed array.
	 *
	 * @param array $row Database row.
	 * @return array
	 */
	public static function hydrate( array $row ) {
		$meta = array();
		if ( ! empty( $row['metadata'] ) ) {
			$decoded = json_decode( (string) $row['metadata'], true );
			$meta    = is_array( $decoded ) ? $decoded : array();
		}
		return array(
			'id'                => (int) $row['id'],
			'event_uuid'        => (string) $row['event_uuid'],
			'blog_id'           => (int) $row['blog_id'],
			'event_type'        => (string) $row['event_type'],
			'object_type'       => (string) $row['object_type'],
			'object_id'         => (string) $row['object_id'],
			'object_name'       => (string) $row['object_name'],
			'action'            => (string) $row['action'],
			'user_id'           => null === $row['user_id'] ? null : (int) $row['user_id'],
			'source'            => (string) $row['source'],
			'source_confidence' => (string) $row['source_confidence'],
			'confidence'        => (string) $row['confidence'],
			'before_value'      => null === $row['before_value'] ? null : (string) $row['before_value'],
			'after_value'       => null === $row['after_value'] ? null : (string) $row['after_value'],
			'impact_level'      => (string) $row['impact_level'],
			'impact_reason'     => (string) $row['impact_reason'],
			'correlation_id'      => null === $row['correlation_id'] ? null : (string) $row['correlation_id'],
			'metadata'            => $meta,
			'event_hash'          => isset( $row['event_hash'] ) && null !== $row['event_hash'] ? (string) $row['event_hash'] : null,
			'previous_event_hash' => isset( $row['previous_event_hash'] ) && null !== $row['previous_event_hash'] ? (string) $row['previous_event_hash'] : null,
			'created_at'          => isset( $row['created_at'] ) ? (string) $row['created_at'] : '',
			'created_ts'          => (int) strtotime( ( isset( $row['created_at'] ) ? $row['created_at'] : 'now' ) . ' UTC' ),
		);
	}
}
