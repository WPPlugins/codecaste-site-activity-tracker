<?php
/**
 * Readable before/after comparison (spec section 30).
 *
 * Stored values are already flattened to text by the normalizer ("k: v; k2: v2" for maps,
 * "a, b, c" for lists), so this parses them back heuristically for DISPLAY ONLY. When the
 * text does not clearly look like a map or list it is treated as a plain value, which is
 * always safe. Raw serialized PHP never appears.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Value_Diff
 */
final class Value_Diff {

	/** Keys that exist only to make saves distinguishable; never shown. */
	const HIDDEN_KEYS = array( 'modified' );

	/**
	 * @param string|null $before Stored before value.
	 * @param string|null $after  Stored after value.
	 * @return array array( type => none|scalar|map|list, ... )
	 */
	public static function compare( $before, $after ) {
		if ( null === $before && null === $after ) {
			return array( 'type' => 'none' );
		}

		$b_map = self::parse_map( $before );
		$a_map = self::parse_map( $after );
		if ( ( null !== $b_map || null === $before ) && ( null !== $a_map || null === $after ) && ( $b_map || $a_map ) ) {
			$b_map = (array) $b_map;
			$a_map = (array) $a_map;
			foreach ( self::HIDDEN_KEYS as $hidden ) {
				unset( $b_map[ $hidden ], $a_map[ $hidden ] );
			}
			if ( ! $b_map && ! $a_map ) {
				return array( 'type' => 'none' );
			}
			$rows = array();
			foreach ( array_unique( array_merge( array_keys( $b_map ), array_keys( $a_map ) ) ) as $key ) {
				$old    = isset( $b_map[ $key ] ) ? $b_map[ $key ] : null;
				$new    = isset( $a_map[ $key ] ) ? $a_map[ $key ] : null;
				$rows[] = array( 'key' => (string) $key, 'before' => $old, 'after' => $new, 'changed' => $old !== $new );
			}
			return array( 'type' => 'map', 'rows' => $rows );
		}

		$b_list = self::parse_list( $before );
		$a_list = self::parse_list( $after );
		if ( null !== $b_list || null !== $a_list ) {
			$b_list = null === $b_list ? ( null === $before || '' === $before ? array() : array( (string) $before ) ) : $b_list;
			$a_list = null === $a_list ? ( null === $after || '' === $after ? array() : array( (string) $after ) ) : $a_list;
			$sorted_equal = $b_list !== $a_list && self::sorted( $b_list ) === self::sorted( $a_list );
			return array(
				'type'      => 'list',
				'before'    => $b_list,
				'after'     => $a_list,
				'added'     => array_values( array_diff( $a_list, $b_list ) ),
				'removed'   => array_values( array_diff( $b_list, $a_list ) ),
				'reordered' => $sorted_equal,
			);
		}

		return array( 'type' => 'scalar', 'before' => $before, 'after' => $after );
	}

	/**
	 * "title: Home; slug: home" => array( title => Home, slug => home ), or null when it is not a clean map.
	 *
	 * @param string|null $text Text.
	 * @return array|null
	 */
	public static function parse_map( $text ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return null;
		}
		$out = array();
		foreach ( explode( '; ', $text ) as $segment ) {
			if ( ! preg_match( '/^([A-Za-z0-9_ \-]{1,64}): (.*)$/s', $segment, $m ) ) {
				return null;
			}
			$out[ $m[1] ] = $m[2];
		}
		return $out;
	}

	/**
	 * "a, b, c" => array( a, b, c ); null for single values and maps.
	 *
	 * @param string|null $text Text.
	 * @return string[]|null
	 */
	public static function parse_list( $text ) {
		if ( ! is_string( $text ) || false === strpos( $text, ', ' ) || null !== self::parse_map( $text ) ) {
			return null;
		}
		return explode( ', ', $text );
	}

	/**
	 * @param string[] $items Items.
	 * @return string[]
	 */
	private static function sorted( array $items ) {
		sort( $items );
		return $items;
	}
}
