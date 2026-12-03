<?php
/**
 * Authenticated encryption for integration secrets stored in plugin options.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

class Secret_Store {

	const PREFIX = 'cmenc:v1:';

	/**
	 * Encrypts a secret using keys derived from the per-site plugin secret.
	 *
	 * @param string $secret Plain-text secret.
	 * @return string|false Encrypted value, or false when encryption is unavailable.
	 */
	public static function encrypt( $secret ) {
		if ( '' === $secret || ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'random_bytes' ) ) {
			return false;
		}

		try {
			$iv         = random_bytes( 16 );
			$encryption = self::key( 'encryption' );
			$mac_key    = self::key( 'authentication' );
			$ciphertext = openssl_encrypt( $secret, 'aes-256-cbc', $encryption, OPENSSL_RAW_DATA, $iv );
			if ( false === $ciphertext ) {
				return false;
			}
			$mac = hash_hmac( 'sha256', self::PREFIX . $iv . $ciphertext, $mac_key, true );
			return self::PREFIX . base64_encode( $iv . $mac . $ciphertext );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Decrypts an option value written by encrypt().
	 *
	 * @param string $stored Encrypted value.
	 * @return string|false Plain-text secret, or false if it cannot be verified.
	 */
	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, self::PREFIX ) || ! function_exists( 'openssl_decrypt' ) ) {
			return false;
		}

		$packed = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( false === $packed || strlen( $packed ) < 64 ) {
			return false;
		}

		$iv         = substr( $packed, 0, 16 );
		$mac        = substr( $packed, 16, 32 );
		$ciphertext = substr( $packed, 48 );
		$expected   = hash_hmac( 'sha256', self::PREFIX . $iv . $ciphertext, self::key( 'authentication' ), true );
		if ( ! hash_equals( $expected, $mac ) ) {
			return false;
		}

		$secret = openssl_decrypt( $ciphertext, 'aes-256-cbc', self::key( 'encryption' ), OPENSSL_RAW_DATA, $iv );
		return false === $secret ? false : $secret;
	}

	/**
	 * @param string $purpose Key purpose.
	 * @return string
	 */
	private static function key( $purpose ) {
		return Site_Secret::derive( $purpose );
	}
}
