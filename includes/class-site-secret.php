<?php
/**
 * Per-site random secret used for hashing and encrypting plugin data.
 *
 * The secret is generated once and stored in a plugin option. It is deliberately independent of
 * WordPress authentication keys, salts and cookies, so rotating those never breaks stored history
 * or saved integration secrets.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Site_Secret
 */
class Site_Secret {

	const OPTION = 'site_activity_tracker_hash_secret';

	/**
	 * Returns the site secret, creating it on first use.
	 *
	 * @return string
	 */
	public static function get() {
		$stored = get_option( self::OPTION, '' );
		if ( is_string( $stored ) && strlen( $stored ) >= 32 ) {
			return $stored;
		}
		$generated = bin2hex( random_bytes( 32 ) );
		update_option( self::OPTION, $generated, false );
		return $generated;
	}

	/**
	 * Derives a purpose-specific binary key from the site secret.
	 *
	 * @param string $purpose Key purpose.
	 * @return string 32 raw bytes.
	 */
	public static function derive( $purpose ) {
		return hash_hmac( 'sha256', 'site-activity-tracker-' . $purpose, self::get(), true );
	}
}
