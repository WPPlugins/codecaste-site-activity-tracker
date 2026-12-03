<?php
/**
 * Turns Event_Filters into a parameterized WHERE clause. Pure: no database access.
 *
 * Every dynamic value is a placeholder (%s / %d) with the value in the returned args,
 * ready for $wpdb->prepare(). LIKE wildcards in user input are escaped.
 *
 * Index notes: blog_id + created_at lead the clause so the (blog_id, created_at) index
 * bounds every query to the date window first; the remaining predicates filter that set.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Query_Builder
 */
final class Query_Builder {

	/**
	 * @param Event_Filters $f                 Filters.
	 * @param int           $blog_id           Current blog id.
	 * @param array         $user_ids_by_word  word => int[] of users whose name matches the word.
	 * @return array array( string $where, array $args )
	 */
	public static function where( Event_Filters $f, $blog_id, array $user_ids_by_word = array() ) {
		$sql  = array( 'blog_id = %d', 'created_at >= %s', 'created_at < %s' );
		$args = array( (int) $blog_id, $f->from_utc(), $f->to_utc() );

		if ( $f->categories() ) {
			$parts = array();
			foreach ( $f->categories() as $category ) {
				$parts[] = 'event_type LIKE %s';
				$args[]  = self::like( $category . '.' ) . '%';
			}
			$sql[] = '(' . implode( ' OR ', $parts ) . ')';
		}

		if ( 'system' === $f->user() ) {
			$sql[] = 'user_id IS NULL';
		} elseif ( is_int( $f->user() ) ) {
			$sql[]  = 'user_id = %d';
			$args[] = $f->user();
		}

		if ( $f->sources() ) {
			$sql[] = 'source IN (' . implode( ',', array_fill( 0, count( $f->sources() ), '%s' ) ) . ')';
			$args  = array_merge( $args, $f->sources() );
		}

		if ( $f->human_only() ) {
			$sql[]  = "( ( source IN ('admin','user','rest_api') AND user_id IS NOT NULL ) OR source = 'wp_cli' )";
		}

		if ( $f->impacts() ) {
			$sql[] = 'impact_level IN (' . implode( ',', array_fill( 0, count( $f->impacts() ), '%s' ) ) . ')';
			$args  = array_merge( $args, $f->impacts() );
		}

		if ( 'grouped' === $f->grouping() ) {
			$sql[] = 'correlation_id IS NOT NULL';
		} elseif ( 'individual' === $f->grouping() ) {
			$sql[] = 'correlation_id IS NULL';
		} elseif ( 'incidents' === $f->grouping() ) {
			$anomaly_types = array_keys( Anomaly_Flagger::EVENT_RULES );
			$sql[]         = '(event_type IN (' . implode( ',', array_fill( 0, count( $anomaly_types ), '%s' ) ) . ') OR (impact_level = %s AND confidence = %s))';
			$args          = array_merge( $args, $anomaly_types, array( 'high', 'low' ) );
		}

		// Every word must match somewhere (AND); a word may match any one field (OR).
		foreach ( $f->search_words() as $word ) {
			$needle = '%' . self::like( $word ) . '%';
			$any    = array( 'object_name LIKE %s', 'event_type LIKE %s', 'object_id LIKE %s' );
			$args[] = $needle;
			$args[] = $needle;
			$args[] = $needle;
			// Versions live in the value columns; only search those when the word could be one.
			if ( preg_match( '/\d/', $word ) ) {
				$any[]  = 'before_value LIKE %s';
				$any[]  = 'after_value LIKE %s';
				$args[] = $needle;
				$args[] = $needle;
			}
			if ( ! empty( $user_ids_by_word[ $word ] ) ) {
				$ids   = array_values( array_unique( array_filter( array_map( 'intval', $user_ids_by_word[ $word ] ) ) ) );
				$any[] = $ids ? 'user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')' : '1 = 0';
				$args  = array_merge( $args, $ids );
			}
			$sql[] = '(' . implode( ' OR ', $any ) . ')';
		}

		return array( implode( ' AND ', $sql ), $args );
	}

	/**
	 * Escapes LIKE wildcards (backslash is the default escape character).
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function like( $text ) {
		return addcslashes( (string) $text, '\\%_' );
	}
}
