<?php
/**
 * Site-wide SEO settings for Yoast SEO, Rank Math, All in One SEO and SEOPress.
 *
 * (Per-post Yoast metadata is covered by Yoast_Integration.)
 *
 * Only the NAMES of the settings that changed are recorded, never their values: these
 * option arrays can hold licence keys, API tokens and verification codes. A change to a
 * "noindex" / "robots" style setting is flagged because it can remove pages from search.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\SEO;

use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Class SEO_Plugins_Integration
 */
class SEO_Plugins_Integration {

	/** Option name => SEO plugin. */
	const OPTIONS = array(
		'wpseo'                            => 'Yoast SEO',
		'wpseo_titles'                     => 'Yoast SEO',
		'wpseo_social'                     => 'Yoast SEO',
		'rank-math-options-general'        => 'Rank Math',
		'rank-math-options-titles'         => 'Rank Math',
		'rank-math-options-sitemap'        => 'Rank Math',
		'aioseo_options'                   => 'All in One SEO',
		'seopress_titles_option_name'      => 'SEOPress',
		'seopress_xml_sitemap_option_name' => 'SEOPress',
		'seopress_social_option_name'      => 'SEOPress',
		'seopress_advanced_option_name'    => 'SEOPress',
	);

	/** Keys that change on their own (counters, timestamps, dismissed notices): not a person's decision. */
	const NOISE_PATTERN = '/(version|timestamp|_time|last_|activation|ignore|dismiss|notice|wizard|license|install|cache)/i';

	/** Keys whose change can hide pages from search engines. */
	const INDEXING_PATTERN = '/(noindex|robots|nofollow|discourage)/i';

	const MAX_SHOWN = 10;
	const MAX_DEPTH = 4;

	/** @var Event_Manager */
	private $events;
	/** @var Context */
	private $context;
	/** @var Environment */
	private $env;

	/**
	 * @param Event_Manager $events  Event manager.
	 * @param Context       $context Request context.
	 * @param Environment   $env     Environment.
	 */
	public function __construct( Event_Manager $events, Context $context, Environment $env ) {
		$this->events  = $events;
		$this->context = $context;
		$this->env     = $env;
	}

	/**
	 * @return bool
	 */
	public static function is_active() {
		return defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' )
			|| defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' )
			|| defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' )
			|| defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}
		add_action( 'updated_option', array( $this, 'on_updated' ), 10, 3 );
	}

	/**
	 * updated_option( $option, $old_value, $value ).
	 *
	 * @param mixed $option Option.
	 * @param mixed $old    Old value.
	 * @param mixed $new    New value.
	 * @return void
	 */
	public function on_updated( $option, $old = null, $new = null ) {
		if ( ! is_string( $option ) || ! isset( self::OPTIONS[ $option ] ) || $this->env->installing() ) {
			return;
		}
		try {
			$fields = self::changed_fields( $old, $new );
			if ( ! $fields ) {
				return;
			}
			$indexing = false;
			foreach ( $fields as $field ) {
				if ( 1 === preg_match( self::INDEXING_PATTERN, $field ) ) {
					$indexing = true;
					break;
				}
			}
			$shown = array_slice( $fields, 0, self::MAX_SHOWN );
			$list  = implode( ', ', $shown ) . ( count( $fields ) > self::MAX_SHOWN ? ', … (+' . ( count( $fields ) - self::MAX_SHOWN ) . ' more)' : '' );
			$meta  = array(
				'seo_plugin'     => self::OPTIONS[ $option ],
				'option'         => $option,
				'changed_fields' => $list,
				'item_count'     => (string) count( $fields ),
			);
			if ( $indexing ) {
				$meta['affects_indexing'] = 'yes';
			}
			$this->events->record(
				array(
					'event_type'  => 'seo.settings_changed',
					'object_type' => 'seo_settings',
					'object_id'   => $option,
					'object_name' => self::OPTIONS[ $option ] . ' settings',
					'action'      => 'changed',
					'after_value' => 'Changed: ' . $list,
					'metadata'    => $meta,
				),
				'seo_plugins_integration'
			);
		} catch ( \Throwable $e ) {
			do_action( 'site_activity_tracker_error', $e );
		}
	}

	/**
	 * Names (dotted paths) of the settings whose value differs, noise excluded.
	 *
	 * @param mixed $old Old option value (array, JSON string or scalar).
	 * @param mixed $new New option value.
	 * @param string|null $noise_pattern Regex of keys to ignore (defaults to NOISE_PATTERN).
	 * @return string[]
	 */
	public static function changed_fields( $old, $new, $noise_pattern = null ) {
		$noise_pattern = null === $noise_pattern ? self::NOISE_PATTERN : $noise_pattern;
		$a      = self::flatten( $old );
		$b      = self::flatten( $new );
		$fields = array();
		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $key ) {
			$key = (string) $key;
			$x   = array_key_exists( $key, $a ) ? $a[ $key ] : '';
			$y   = array_key_exists( $key, $b ) ? $b[ $key ] : '';
			if ( $x !== $y && 1 !== preg_match( $noise_pattern, $key ) ) {
				$fields[] = $key;
			}
		}
		return $fields;
	}

	/**
	 * Flattens nested settings to dotted-path => comparable string. Values are only compared,
	 * never stored. Long or nested leaves are compared by hash.
	 *
	 * @param mixed  $value  Value.
	 * @param string $prefix Path prefix.
	 * @param int    $depth  Depth.
	 * @return array
	 */
	private static function flatten( $value, $prefix = '', $depth = 0 ) {
		if ( is_string( $value ) && '' !== $value && ( '{' === $value[0] || '[' === $value[0] ) ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				$value = $decoded;
			}
		}
		if ( ! is_array( $value ) || $depth > self::MAX_DEPTH ) {
			$leaf = is_scalar( $value ) ? (string) $value : md5( serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed for comparison, never stored or unserialized.
			return array( $prefix => $leaf );
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$out += self::flatten( $item, '' === $prefix ? (string) $key : $prefix . '.' . $key, $depth + 1 );
		}
		return $out;
	}
}
