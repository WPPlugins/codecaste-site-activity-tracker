<?php
/**
 * Validated, normalized filter set for listing/searching events (spec sections 27-28).
 *
 * Built ONLY from untrusted request data through whitelists and strict parsing, so
 * everything downstream (SQL builder, URLs, templates) can rely on clean values.
 * Dates are interpreted in the site timezone and converted to a UTC half-open window.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Filters
 */
final class Event_Filters {

	const CATEGORIES = array( 'core', 'plugin', 'theme', 'user', 'content', 'setting', 'menu', 'media', 'woocommerce', 'form', 'seo', 'widget', 'environment', 'addon' );
	const RANGES     = array( 'today', 'yesterday', '2d', '7d', '30d', 'custom' );
	const GROUPINGS  = array( 'all', 'grouped', 'individual', 'incidents' );
	const IMPACTS    = array( 'high', 'medium', 'low', 'info' );

	const DEFAULT_RANGE    = '2d';
	const DEFAULT_PER_PAGE = 25;
	const MAX_PER_PAGE     = 100;
	const MAX_PAGE         = 4000;
	const MAX_CUSTOM_DAYS  = 400;
	const MAX_SEARCH_WORDS = 5;

	/** @var array */
	private $d;

	/**
	 * @param array $data Already-normalized data (use the factories).
	 */
	private function __construct( array $data ) {
		$this->d = $data;
	}

	/**
	 * Builds filters from raw request data (e.g. wp_unslash( $_GET )).
	 *
	 * @param array        $in  Raw input.
	 * @param \DateTimeZone $tz  Site timezone.
	 * @param int          $now Current unix time.
	 * @return Event_Filters
	 */
	public static function from_request( array $in, \DateTimeZone $tz, $now ) {
		$d = array(
			'range'        => self::DEFAULT_RANGE,
			'from'         => '',
			'to'           => '',
			'notice'       => '',
			'categories'   => self::list_of( isset( $in['category'] ) ? $in['category'] : array(), self::CATEGORIES, array( 'settings' => 'setting' ) ),
			'user'         => self::parse_user( isset( $in['user'] ) ? $in['user'] : 'all' ),
			'sources'      => self::list_of( isset( $in['source'] ) ? $in['source'] : array(), Source_Detector::SOURCES ),
			'impacts'      => self::list_of( isset( $in['impact'] ) ? $in['impact'] : array(), self::IMPACTS ),
			'grouping'     => self::one_of( isset( $in['grouping'] ) ? $in['grouping'] : 'all', self::GROUPINGS, 'all' ),
			'search'       => self::clean_search( isset( $in['s'] ) ? $in['s'] : '' ),
			'page'         => self::bounded_int( isset( $in['paged'] ) ? $in['paged'] : 1, 1, self::MAX_PAGE, 1 ),
			'per_page'     => self::bounded_int( isset( $in['per_page'] ) ? $in['per_page'] : self::DEFAULT_PER_PAGE, 1, self::MAX_PER_PAGE, self::DEFAULT_PER_PAGE ),
			'event_id'     => self::bounded_int( isset( $in['event'] ) ? $in['event'] : 0, 0, PHP_INT_MAX, 0 ),
			'human_only'   => false,
		);

		$range = self::one_of( isset( $in['range'] ) ? $in['range'] : self::DEFAULT_RANGE, self::RANGES, self::DEFAULT_RANGE );
		list( $from_ts, $to_ts, $range, $notice, $from, $to ) = self::resolve_range( $range, $in, $tz, (int) $now );

		$d['range']   = $range;
		$d['from_ts'] = $from_ts;
		$d['to_ts']   = $to_ts;
		$d['from']    = $from;
		$d['to']      = $to;
		$d['notice']  = $notice;
		return new self( $d );
	}

	/**
	 * Exact window (used by investigations): [from_ts, to_ts) in unix time.
	 *
	 * @param int   $from_ts Start (inclusive).
	 * @param int   $to_ts   End (exclusive).
	 * @param array $extra   Other raw filter input.
	 * @return Event_Filters
	 */
	public static function for_window( $from_ts, $to_ts, array $extra = array() ) {
		$base            = self::from_request( $extra, new \DateTimeZone( 'UTC' ), (int) $to_ts );
		$base->d['range']   = 'custom';
		$base->d['from_ts'] = (int) min( $from_ts, $to_ts );
		$base->d['to_ts']   = (int) max( $from_ts, $to_ts );
		return $base;
	}

	/** @return string */
	public function range() {
		return $this->d['range'];
	}
	/** @return string UTC Y-m-d H:i:s, inclusive. */
	public function from_utc() {
		return gmdate( 'Y-m-d H:i:s', $this->d['from_ts'] );
	}
	/** @return string UTC Y-m-d H:i:s, exclusive. */
	public function to_utc() {
		return gmdate( 'Y-m-d H:i:s', $this->d['to_ts'] );
	}
	/** @return int */
	public function from_ts() {
		return $this->d['from_ts'];
	}
	/** @return int */
	public function to_ts() {
		return $this->d['to_ts'];
	}
	/** @return string Custom range start as Y-m-d in the site timezone ('' unless custom). */
	public function from_date() {
		return $this->d['from'];
	}
	/** @return string */
	public function to_date() {
		return $this->d['to'];
	}
	/** @return string Message about a corrected/invalid range ('' when fine). */
	public function notice() {
		return $this->d['notice'];
	}
	/** @return string[] */
	public function categories() {
		return $this->d['categories'];
	}
	/** @return string|int 'all', 'system' or a user id. */
	public function user() {
		return $this->d['user'];
	}
	/** @return string[] */
	public function sources() {
		return $this->d['sources'];
	}
	/** @return string[] */
	public function impacts() {
		return $this->d['impacts'];
	}
	/** @return string */
	public function grouping() {
		return $this->d['grouping'];
	}
	/** @return string */
	public function search() {
		return $this->d['search'];
	}
	/** @return string[] Distinct lower-cased search words (bounded). */
	public function search_words() {
		if ( '' === $this->d['search'] ) {
			return array();
		}
		$words = preg_split( '/\s+/', $this->d['search'], -1, PREG_SPLIT_NO_EMPTY );
		$words = array_values( array_unique( array_map( 'strtolower', $words ) ) );
		return array_slice( $words, 0, self::MAX_SEARCH_WORDS );
	}
	/** @return int */
	public function page() {
		return $this->d['page'];
	}
	/** @return int */
	public function per_page() {
		return $this->d['per_page'];
	}
	/** @return int 0 when no single event is requested. */
	public function event_id() {
		return $this->d['event_id'];
	}

	/** @return bool True when only changes made by a person are listed. */
	public function human_only() {
		return ! empty( $this->d['human_only'] );
	}

	/**
	 * Restricts the listing to changes made by a person (admin, logged-in user, REST call by a
	 * known user, WP-CLI). Automatic updates, WP-Cron, WordPress internals and system checks are
	 * left out. Set in code only: it is deliberately not read from request input.
	 *
	 * @return Event_Filters
	 */
	public function with_human_only() {
		$copy                  = clone $this;
		$copy->d['human_only'] = true;
		return $copy;
	}

	/**
	 * @param int $page Page number.
	 * @return Event_Filters
	 */
	public function with_page( $page ) {
		$copy         = clone $this;
		$copy->d['page'] = self::bounded_int( $page, 1, self::MAX_PAGE, 1 );
		return $copy;
	}

	/**
	 * Non-default filters as URL query args (no page, no event id). Round-trips through from_request().
	 *
	 * @return array
	 */
	public function to_args() {
		$args = array();
		if ( self::DEFAULT_RANGE !== $this->d['range'] ) {
			$args['range'] = $this->d['range'];
		}
		if ( 'custom' === $this->d['range'] && '' !== $this->d['from'] ) {
			$args['from'] = $this->d['from'];
			$args['to']   = $this->d['to'];
		}
		if ( $this->d['categories'] ) {
			$args['category'] = $this->d['categories'];
		}
		if ( 'all' !== $this->d['user'] ) {
			$args['user'] = $this->d['user'];
		}
		if ( $this->d['sources'] ) {
			$args['source'] = $this->d['sources'];
		}
		if ( $this->d['impacts'] ) {
			$args['impact'] = $this->d['impacts'];
		}
		if ( 'all' !== $this->d['grouping'] ) {
			$args['grouping'] = $this->d['grouping'];
		}
		if ( '' !== $this->d['search'] ) {
			$args['s'] = $this->d['search'];
		}
		if ( self::DEFAULT_PER_PAGE !== $this->d['per_page'] ) {
			$args['per_page'] = $this->d['per_page'];
		}
		return $args;
	}

	/**
	 * @param string        $range Requested range key.
	 * @param array         $in    Raw input (from/to).
	 * @param \DateTimeZone $tz    Timezone.
	 * @param int           $now   Now.
	 * @return array array( from_ts, to_ts, range, notice, from, to )
	 */
	private static function resolve_range( $range, array $in, \DateTimeZone $tz, $now ) {
		$today = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->setTime( 0, 0, 0 );
		$tomorrow = $today->modify( '+1 day' );
		$notice   = '';

		if ( 'custom' === $range ) {
			$from = self::parse_date( isset( $in['from'] ) ? $in['from'] : '', $tz );
			$to   = self::parse_date( isset( $in['to'] ) ? $in['to'] : '', $tz );
			if ( null === $from && null === $to ) {
				$range  = self::DEFAULT_RANGE;
				$notice = 'invalid_range';
			} else {
				$from = $from ? $from : $to;
				$to   = $to ? $to : $from;
				if ( $from > $to ) {
					list( $from, $to ) = array( $to, $from );
				}
				$max = $from->modify( '+' . ( self::MAX_CUSTOM_DAYS - 1 ) . ' days' );
				if ( $to > $max ) {
					$to     = $max;
					$notice = 'range_clamped';
				}
				return array( $from->getTimestamp(), $to->modify( '+1 day' )->getTimestamp(), 'custom', $notice, $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) );
			}
		}

		switch ( $range ) {
			case 'today':
				return array( $today->getTimestamp(), $tomorrow->getTimestamp(), 'today', $notice, '', '' );
			case 'yesterday':
				return array( $today->modify( '-1 day' )->getTimestamp(), $today->getTimestamp(), 'yesterday', $notice, '', '' );
			case '2d':
				return array( $today->modify( '-1 day' )->getTimestamp(), $tomorrow->getTimestamp(), '2d', $notice, '', '' );
			case '7d':
				return array( $today->modify( '-6 days' )->getTimestamp(), $tomorrow->getTimestamp(), '7d', $notice, '', '' );
			case '30d':
				return array( $today->modify( '-29 days' )->getTimestamp(), $tomorrow->getTimestamp(), '30d', $notice, '', '' );
			default:
				return array( $today->modify( '-1 day' )->getTimestamp(), $tomorrow->getTimestamp(), '2d', $notice, '', '' );
		}
	}

	/**
	 * Strict Y-m-d parse in the site timezone; rejects impossible dates (2026-02-31).
	 *
	 * @param mixed         $value Input.
	 * @param \DateTimeZone $tz    Timezone.
	 * @return \DateTimeImmutable|null Midnight of that day.
	 */
	private static function parse_date( $value, \DateTimeZone $tz ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $value ) ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * @param mixed    $value   Array or comma-separated string.
	 * @param string[] $allowed Allowed values.
	 * @param array    $aliases Alias => canonical.
	 * @return string[]
	 */
	private static function list_of( $value, array $allowed, array $aliases = array() ) {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$item = strtolower( trim( $item ) );
			$item = isset( $aliases[ $item ] ) ? $aliases[ $item ] : $item;
			if ( in_array( $item, $allowed, true ) && ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * @param mixed    $value   Input.
	 * @param string[] $allowed Allowed.
	 * @param string   $default Default.
	 * @return string
	 */
	private static function one_of( $value, array $allowed, $default ) {
		return is_string( $value ) && in_array( strtolower( $value ), $allowed, true ) ? strtolower( $value ) : $default;
	}

	/**
	 * @param mixed $value User filter input.
	 * @return string|int
	 */
	private static function parse_user( $value ) {
		if ( 'system' === $value ) {
			return 'system';
		}
		if ( ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0 && strlen( (string) $value ) <= 18 ) {
			return (int) $value;
		}
		return 'all';
	}

	/**
	 * @param mixed $value Input.
	 * @param int   $min   Min.
	 * @param int   $max   Max.
	 * @param int   $default Default.
	 * @return int
	 */
	private static function bounded_int( $value, $min, $max, $default ) {
		if ( ! ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) && strlen( $value ) <= 18 ) ) ) {
			return $default;
		}
		return (int) max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Strips tags and control characters, collapses whitespace, bounds length.
	 *
	 * @param mixed $value Input.
	 * @return string
	 */
	private static function clean_search( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = wp_strip_all_tags( $value );
		$value = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$value = null === $value ? '' : trim( preg_replace( '/\s+/u', ' ', $value ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 100 ) : substr( $value, 0, 100 );
	}
}
