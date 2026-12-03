<?php
/**
 * Admin Settings Page Controller.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Admin\Pages;

use SiteActivityTracker\Settings;
use SiteActivityTracker\Capabilities;
use SiteActivityTracker\Integrity_Manager;
use SiteActivityTracker\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Class Settings_Page
 */
class Settings_Page {

	const SLUG = 'site-activity-tracker-settings';

	/** Category slugs shown as checkboxes on the Monitoring tab (keep in sync with the view). */
	const MONITORING_CATEGORIES = array( 'core', 'plugin', 'theme', 'user', 'content', 'settings', 'media', 'menu', 'woocommerce' );

	/**
	 * Settings fields that hold a URL.
	 */
	const URL_FIELDS = array( 'audit_forward_url', 'audit_anchor_url' );

	/**
	 * Settings fields that hold a shared secret (kept as typed, minus control characters).
	 */
	const SECRET_FIELDS = array( 'audit_forward_secret', 'audit_anchor_secret' );

	/**
	 * Recursively sanitizes the posted `settings` array as soon as it is received.
	 *
	 * URLs use esc_url_raw(), shared secrets lose control characters only, and every other
	 * string uses sanitize_text_field() (which also removes line breaks). Keys are sanitized too.
	 * Settings::sanitize() still applies its own per-field validation afterwards.
	 *
	 * @param array  $input Unslashed `settings` POST array.
	 * @param string $field Name of the field being processed (internal).
	 * @return array
	 */
	public static function sanitize_posted( array $input, $field = '' ) {
		$clean = array();
		foreach ( $input as $key => $value ) {
			$key = is_string( $key ) ? sanitize_key( $key ) : (int) $key;
			if ( is_array( $value ) ) {
				$clean[ $key ] = self::sanitize_posted( $value, (string) $key );
			} elseif ( is_string( $value ) ) {
				if ( in_array( $key, self::URL_FIELDS, true ) ) {
					$clean[ $key ] = esc_url_raw( trim( $value ) );
				} elseif ( in_array( $key, self::SECRET_FIELDS, true ) ) {
					$clean[ $key ] = preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $value ) );
				} else {
					$clean[ $key ] = sanitize_text_field( $value );
				}
			} elseif ( is_scalar( $value ) ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Turns posted form data into a complete settings array.
	 *
	 * Browsers do not submit unchecked checkboxes, so an absent field means "off" for the
	 * tab that was submitted. Without this, unchecking a box could never be saved.
	 *
	 * @param array  $raw Unslashed `settings` POST array.
	 * @param string $tab Tab the form was submitted from.
	 * @return array
	 */
	public static function prepare_input( array $raw, $tab ) {
		if ( in_array( $tab, array( 'monitoring' ), true ) ) {
			$posted = isset( $raw['categories'] ) && is_array( $raw['categories'] ) ? $raw['categories'] : array();
			$cats   = array();
			foreach ( self::MONITORING_CATEGORIES as $slug ) {
				$cats[ $slug ] = ! empty( $posted[ $slug ] ) ? '1' : '0';
			}
			$raw['categories'] = $cats;
		}
		if ( 'notifications' === $tab ) {
			foreach ( array( 'notifications_enabled', 'notifications_high_only' ) as $key ) {
				if ( ! array_key_exists( $key, $raw ) ) {
					$raw[ $key ] = 0;
				}
			}
			if ( ! array_key_exists( 'notification_quiet_hours_enabled', $raw ) ) {
				$raw['notification_quiet_hours_enabled'] = 0;
			}
			foreach ( array( 'audit_forwarding_enabled', 'audit_anchor_enabled' ) as $key ) {
				if ( ! array_key_exists( $key, $raw ) ) {
					$raw[ $key ] = 0;
				}
			}
			if ( ! isset( $raw['notification_digest'] ) ) {
				$raw['notification_digest'] = 'immediate';
			}
			if ( ! isset( $raw['notification_channels'] ) || ! is_array( $raw['notification_channels'] ) ) {
				$raw['notification_channels'] = array();
			}
			if ( ! isset( $raw['notification_categories'] ) || ! is_array( $raw['notification_categories'] ) ) {
				$raw['notification_categories'] = array();
			}
		}
		return $raw;
	}

	/** @var Database */
	private $database;

	/**
	 * @param Database $database Database.
	 */
	public function __construct( Database $database ) {
		$this->database = $database;
	}

	/**
	 * Handles form save and renders settings tabs.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Capabilities::SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage Site Activity Tracker settings.', 'codecaste-site-activity-tracker' ) );
		}

		// Use ?tab= from the GET param for initial render; POST settings_tab is read only after nonce is verified below.
		$tab           = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'monitoring'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$message       = '';
		$error_message = '';
		$verify_result = null;

		if ( isset( $_POST['site_activity_tracker_save_settings'] ) && check_admin_referer( 'site_activity_tracker_save_settings_nonce' ) ) {
			// Nonce verified — now safe to read all POST data.
			$raw            = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? self::sanitize_posted( wp_unslash( $_POST['settings'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized recursively by sanitize_posted().
			$submitting_tab = isset( $_POST['settings_tab'] ) ? sanitize_key( wp_unslash( $_POST['settings_tab'] ) ) : $tab;
			$tab            = $submitting_tab;
			$error_message = self::notification_validation_error( $raw, $submitting_tab );
			if ( '' === $error_message ) {
				Settings::save( self::prepare_input( $raw, $submitting_tab ) );
				if ( 'notifications' === $submitting_tab ) {
					\SiteActivityTracker\Notification_Scheduler::reschedule();
					\SiteActivityTracker\Scheduled_Reports::reschedule();
					\SiteActivityTracker\Audit_Forwarder::settings_changed();
				}
				$message = __( 'Settings saved successfully.', 'codecaste-site-activity-tracker' );
			}
		}

		if ( isset( $_POST['site_activity_tracker_verify_integrity'] ) && check_admin_referer( 'site_activity_tracker_verify_integrity_nonce' ) ) {
			$verify_result = Integrity_Manager::verify_chain( $this->database );
			$tab           = 'security';
		}

		if ( ! in_array( $tab, array( 'monitoring', 'retention', 'notifications', 'security' ), true ) ) {
			$tab = 'monitoring';
		}

		$settings = Settings::load()->all();

		include SITE_ACTIVITY_TRACKER_DIR . 'admin/views/settings.php';
	}

	/**
	 * Validates notification endpoints and secret encryption before saving.
	 *
	 * @param array  $raw Unslashed form data.
	 * @param string $tab Submitted tab.
	 * @return string Error message or an empty string.
	 */
	public static function notification_validation_error( array $raw, $tab ) {
		if ( 'notifications' !== $tab ) {
			return '';
		}

		foreach ( array( 'notification_quiet_hours_start', 'notification_quiet_hours_end' ) as $key ) {
			if ( isset( $raw[ $key ] ) && ( ! is_string( $raw[ $key ] ) || ! preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]\\z/', $raw[ $key ] ) ) ) {
				return __( 'Quiet-hour times must use 24-hour HH:MM format. No settings were saved.', 'codecaste-site-activity-tracker' );
			}
		}

		foreach ( array( 'audit_forward_url', 'audit_anchor_url' ) as $key ) {
			if ( empty( $raw[ $key ] ) ) {
				continue;
			}
			if ( ! is_string( $raw[ $key ] ) ) {
				return __( 'Notification webhook URLs must be valid HTTPS URLs. No settings were saved.', 'codecaste-site-activity-tracker' );
			}
			$parsed = wp_parse_url( $raw[ $key ] );
			if ( false === filter_var( $raw[ $key ], FILTER_VALIDATE_URL ) || ! is_array( $parsed ) || empty( $parsed['host'] ) || empty( $parsed['scheme'] ) || 'https' !== strtolower( $parsed['scheme'] ) ) {
				return __( 'Notification webhook URLs must be valid HTTPS URLs. No settings were saved.', 'codecaste-site-activity-tracker' );
			}
			if ( false === \SiteActivityTracker\Secret_Store::encrypt( $raw[ $key ] ) ) {
				return __( 'Webhook URLs could not be encrypted on this server. Enable the PHP OpenSSL extension, then try again. No settings were saved.', 'codecaste-site-activity-tracker' );
			}
		}

		foreach ( array( 'audit_forward_secret', 'audit_anchor_secret' ) as $key ) {
			if ( ! empty( $raw[ $key ] ) && ( ! is_string( $raw[ $key ] ) || false === \SiteActivityTracker\Secret_Store::encrypt( $raw[ $key ] ) ) ) {
				return __( 'The audit receiver secret could not be encrypted on this server. Enable the PHP OpenSSL extension, then try again. No settings were saved.', 'codecaste-site-activity-tracker' );
			}
		}

		$existing = Settings::load()->all();
		foreach ( array(
			'audit_forwarding_enabled' => array( 'audit_forward_url', 'audit_forward_secret' ),
			'audit_anchor_enabled'     => array( 'audit_anchor_url', 'audit_anchor_secret' ),
		) as $toggle => $keys ) {
			if ( empty( $raw[ $toggle ] ) ) {
				continue;
			}
			list( $url_key, $secret_key ) = $keys;
			$new_url       = isset( $raw[ $url_key ] ) && is_string( $raw[ $url_key ] ) && '' !== trim( $raw[ $url_key ] );
			$saved_url     = empty( $raw[ $url_key . '_clear' ] ) && false !== \SiteActivityTracker\Secret_Store::decrypt( isset( $existing[ $url_key ] ) ? $existing[ $url_key ] : '' );
			$new_secret    = isset( $raw[ $secret_key ] ) && is_string( $raw[ $secret_key ] ) && '' !== $raw[ $secret_key ];
			$saved_secret  = empty( $raw[ $secret_key . '_clear' ] ) && false !== \SiteActivityTracker\Secret_Store::decrypt( isset( $existing[ $secret_key ] ) ? $existing[ $secret_key ] : '' );
			if ( ( ! $new_url && ! $saved_url ) || ( ! $new_secret && ! $saved_secret ) ) {
				return __( 'Enabled audit forwarding and anchoring require a valid HTTPS URL and a signing secret. No settings were saved.', 'codecaste-site-activity-tracker' );
			}
		}

		return '';
	}
}
