<?php
/**
 * Catalog of popular third-party plugins whose SETTINGS are worth tracking.
 *
 * Data only. Each entry names a WordPress option (exact name, name prefix, or regex) that
 * the plugin saves its settings in, which plugin it belongs to, and a settings group
 * (used for the impact explanation). Add your own with the "site_activity_tracker_addon_options"
 * filter:
 *
 *   add_filter( 'site_activity_tracker_addon_options', function ( $entries ) {
 *       $entries['my_plugin_options'] = array( 'plugin' => 'My Plugin', 'group' => 'general', 'impact' => 'medium' );
 *       return $entries;
 *   } );
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\Addons;

defined( 'ABSPATH' ) || exit;

/**
 * Class Addon_Catalog
 */
class Addon_Catalog {

	/** Settings groups: id => label, and the sentence explaining why a change matters. */
	const GROUPS = array(
		'cache'        => array( 'Caching and speed', 'Caching and optimisation settings change what visitors are served and how fast pages load.' ),
		'security'     => array( 'Security', 'Security settings control who can reach and log in to the site.' ),
		'backup'       => array( 'Backups', 'Backup settings decide whether the site can be restored after a problem.' ),
		'email'        => array( 'Email', 'Mail settings decide whether email sent by the site is delivered.' ),
		'redirects'    => array( 'Redirects', 'Redirect settings change where visitors and search engines end up.' ),
		'multilingual' => array( 'Languages', 'Language settings change which version of the site visitors see.' ),
		'analytics'    => array( 'Analytics', 'Analytics settings change what is measured and which account receives it.' ),
		'ecommerce'    => array( 'Store', 'Store, tax and payment settings can affect checkout and what customers pay.' ),
		'membership'   => array( 'Memberships', 'Membership settings control who can access paid or private content.' ),
		'events'       => array( 'Events', 'Event settings change how events are listed and displayed.' ),
		'theme'        => array( 'Theme options', 'Theme options change how the whole site looks.' ),
		'images'       => array( 'Images', 'Image settings change how media is compressed and served.' ),
		'general'      => array( 'Plugin settings', 'This plugin\'s settings were changed.' ),
	);

	/**
	 * Exact option name => entry. Entry: plugin (label), group (key of GROUPS), impact (high|medium),
	 * type (optional, "list" for a plain list of enabled items).
	 *
	 * @return array[]
	 */
	public static function exact() {
		$e = array(
			// Caching and performance.
			'wp_rocket_settings'         => array( 'plugin' => 'WP Rocket', 'group' => 'cache' ),
			'WpFastestCache'             => array( 'plugin' => 'WP Fastest Cache', 'group' => 'cache' ),
			'autoptimize_html'           => array( 'plugin' => 'Autoptimize', 'group' => 'cache' ),
			'autoptimize_js'             => array( 'plugin' => 'Autoptimize', 'group' => 'cache' ),
			'autoptimize_css'            => array( 'plugin' => 'Autoptimize', 'group' => 'cache' ),
			'autoptimize_cdn_url'        => array( 'plugin' => 'Autoptimize', 'group' => 'cache' ),
			'wp-smush-settings'          => array( 'plugin' => 'Smush', 'group' => 'images' ),
			'imagify_settings'           => array( 'plugin' => 'Imagify', 'group' => 'images' ),
			// Security.
			'itsec-storage'              => array( 'plugin' => 'Solid Security', 'group' => 'security', 'impact' => 'high' ),
			'aio_wp_security_configs'    => array( 'plugin' => 'All In One WP Security', 'group' => 'security', 'impact' => 'high' ),
			'rsssl_options'              => array( 'plugin' => 'Really Simple Security', 'group' => 'security', 'impact' => 'high' ),
			'rlrsssl_options'            => array( 'plugin' => 'Really Simple Security', 'group' => 'security', 'impact' => 'high' ),
			'whl_page'                   => array( 'plugin' => 'WPS Hide Login', 'group' => 'security', 'impact' => 'high' ),
			'wordpress_api_key'          => array( 'plugin' => 'Akismet', 'group' => 'security' ),
			'akismet_strictness'         => array( 'plugin' => 'Akismet', 'group' => 'security' ),
			// Backups.
			'updraft_interval'           => array( 'plugin' => 'UpdraftPlus', 'group' => 'backup' ),
			'updraft_interval_database'  => array( 'plugin' => 'UpdraftPlus', 'group' => 'backup' ),
			'updraft_retain'             => array( 'plugin' => 'UpdraftPlus', 'group' => 'backup' ),
			'updraft_retain_db'          => array( 'plugin' => 'UpdraftPlus', 'group' => 'backup' ),
			'updraft_service'            => array( 'plugin' => 'UpdraftPlus', 'group' => 'backup' ),
			'updraft_email'              => array( 'plugin' => 'UpdraftPlus', 'group' => 'backup' ),
			// Email.
			'wp_mail_smtp'               => array( 'plugin' => 'WP Mail SMTP', 'group' => 'email' ),
			'postman_options'            => array( 'plugin' => 'Post SMTP', 'group' => 'email' ),
			'fluentmail-settings'        => array( 'plugin' => 'FluentSMTP', 'group' => 'email' ),
			'wpcf7'                      => array( 'plugin' => 'Contact Form 7', 'group' => 'email' ),
			// Redirects, languages, analytics.
			'redirection_options'        => array( 'plugin' => 'Redirection', 'group' => 'redirects' ),
			'polylang'                   => array( 'plugin' => 'Polylang', 'group' => 'multilingual' ),
			'monsterinsights_settings'   => array( 'plugin' => 'MonsterInsights', 'group' => 'analytics' ),
			'jetpack_active_modules'     => array( 'plugin' => 'Jetpack', 'group' => 'general', 'type' => 'list' ),
			// Store and memberships.
			'woocommerce_currency'               => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce', 'impact' => 'high' ),
			'woocommerce_default_country'        => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce' ),
			'woocommerce_calc_taxes'             => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce', 'impact' => 'high' ),
			'woocommerce_prices_include_tax'     => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce', 'impact' => 'high' ),
			'woocommerce_enable_guest_checkout'  => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce', 'impact' => 'high' ),
			'woocommerce_enable_coupons'         => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce' ),
			'woocommerce_manage_stock'           => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce' ),
			'woocommerce_cart_page_id'           => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce', 'impact' => 'high' ),
			'woocommerce_checkout_page_id'       => array( 'plugin' => 'WooCommerce', 'group' => 'ecommerce', 'impact' => 'high' ),
			'edd_settings'               => array( 'plugin' => 'Easy Digital Downloads', 'group' => 'ecommerce' ),
			'mepr_options'               => array( 'plugin' => 'MemberPress', 'group' => 'membership' ),
			'tribe_events_calendar_options' => array( 'plugin' => 'The Events Calendar', 'group' => 'events' ),
			// Themes.
			'astra-settings'             => array( 'plugin' => 'Astra theme', 'group' => 'theme' ),
			'generate_settings'          => array( 'plugin' => 'GeneratePress theme', 'group' => 'theme' ),
			'et_divi'                    => array( 'plugin' => 'Divi theme', 'group' => 'theme' ),
		);
		return $e;
	}

	/**
	 * Option name prefix => entry (plugins that save one option per setting).
	 *
	 * @return array[]
	 */
	public static function prefixes() {
		return array(
			'litespeed.conf.' => array( 'plugin' => 'LiteSpeed Cache', 'group' => 'cache' ),
		);
	}

	/**
	 * Regex => entry (families of options such as one per payment gateway).
	 *
	 * @return array[]
	 */
	public static function patterns() {
		return array(
			// woocommerce_stripe_settings, woocommerce_flat_rate_1_settings ... (not the e-mail template settings).
			'/^woocommerce_(?!email_)[a-z0-9_\-]+_settings$/' => array( 'plugin' => 'WooCommerce payments and shipping', 'group' => 'ecommerce', 'impact' => 'high' ),
		);
	}

	/**
	 * Finds the catalog entry for an option name.
	 *
	 * @param string $option Option name.
	 * @return array|null Normalised entry (plugin, group, impact, type, key, strip) or null.
	 */
	public static function find( $option ) {
		if ( ! is_string( $option ) || '' === $option || strlen( $option ) > 191 ) {
			return null;
		}
		$exact = self::all_exact();
		if ( isset( $exact[ $option ] ) ) {
			return self::normalise( $exact[ $option ], $option, '' );
		}
		foreach ( self::prefixes() as $prefix => $entry ) {
			if ( 0 === strpos( $option, $prefix ) ) {
				return self::normalise( $entry, $option, $prefix );
			}
		}
		foreach ( self::patterns() as $regex => $entry ) {
			if ( 1 === @preg_match( $regex, $option ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A filtered-in bad regex must not break the request.
				return self::normalise( $entry, $option, '' );
			}
		}
		return null;
	}

	/**
	 * Exact entries including those added through the filter (validated).
	 *
	 * @return array[]
	 */
	private static function all_exact() {
		$entries = self::exact();
		$extra   = apply_filters( 'site_activity_tracker_addon_options', array() );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $option => $entry ) {
				if ( is_string( $option ) && '' !== $option && is_array( $entry ) && isset( $entry['plugin'] ) && is_string( $entry['plugin'] ) && '' !== $entry['plugin'] ) {
					$entries[ $option ] = $entry;
				}
			}
		}
		return $entries;
	}

	/**
	 * @param array  $entry  Raw entry.
	 * @param string $option Option name.
	 * @param string $prefix Prefix to strip from the option name when naming a field.
	 * @return array
	 */
	private static function normalise( array $entry, $option, $prefix ) {
		$group  = isset( $entry['group'] ) && isset( self::GROUPS[ $entry['group'] ] ) ? $entry['group'] : 'general';
		$impact = isset( $entry['impact'] ) && 'high' === $entry['impact'] ? 'high' : 'medium';
		return array(
			'plugin' => (string) $entry['plugin'],
			'group'  => $group,
			'impact' => $impact,
			'type'   => isset( $entry['type'] ) && 'list' === $entry['type'] ? 'list' : 'value',
			'field'  => '' !== $prefix ? substr( $option, strlen( $prefix ) ) : $option,
		);
	}
}
