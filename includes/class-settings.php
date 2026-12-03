<?php
/**
 * Plugin settings (stage 4: retention + uninstall behaviour; more arrive with the settings page).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Settings
 */
final class Settings {

	const OPTION = 'site_activity_tracker_settings';

	/** Allowed retention choices in days; 0 = keep indefinitely. */
	const RETENTION_CHOICES = array( 7, 30, 90, 180, 365, 0 );

	/** @var array */
	private $values;

	/**
	 * @param array $stored Raw stored settings (sanitized on the way in).
	 */
	public function __construct( array $stored = array() ) {
		$this->values = self::sanitize( $stored );
	}

	/**
	 * @return Settings
	 */
	public static function load() {
		$stored = get_option( self::OPTION, array() );
		return new self( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * @return array
	 */
	public static function defaults() {
		return array(
			'retention_days'                   => 90,
			'delete_on_uninstall'              => false,
			'notifications_enabled'            => false,
			'notification_email'               => '',
			'notification_channels'            => array( 'email' => '1' ),
			'notifications_high_only'          => true,
			'notification_categories'          => array(),
			'notification_digest'              => 'immediate',
			'notification_quiet_hours_enabled' => false,
			'notification_quiet_hours_start'   => '22:00',
			'notification_quiet_hours_end'     => '07:00',
			'scheduled_report_schedule'        => 'disabled',
			'scheduled_report_weekday'         => 1,
			'audit_forwarding_enabled'         => false,
			'audit_forward_url'                => '',
			'audit_forward_secret'             => '',
			'audit_anchor_enabled'             => false,
			'audit_anchor_url'                 => '',
			'audit_anchor_secret'              => '',
			'setup_completed'                  => false,
			'categories'                       => array(),
			'security_hygiene'                 => array(
				'password_rotation_days' => 90,
			),
			'login_brute_force_threshold'      => 5,
			'login_brute_force_window_minutes' => 5,
			'login_ip_anonymize'               => true,
		);
	}

	/**
	 * Canonical category name mapping between event prefixes and settings slugs.
	 *
	 * @param string $category Category slug or event type prefix.
	 * @return string Canonical category slug.
	 */
	public static function canonical_category( $category ) {
		$map = array(
			'core'        => 'core',
			'plugin'      => 'plugins',
			'plugins'     => 'plugins',
			'theme'       => 'themes',
			'themes'      => 'themes',
			'user'        => 'users',
			'users'       => 'users',
			'login'       => 'users',
			'content'     => 'content',
			'setting'     => 'settings',
			'settings'    => 'settings',
			'media'       => 'media',
			'menu'        => 'menus',
			'menus'       => 'menus',
			'woocommerce' => 'woocommerce',
			'taxonomy'    => 'content',
			'comment'     => 'content',
			'site_editor' => 'content',
			'customizer'  => 'settings',
			'security'    => 'settings',
			'cron'        => 'settings',
			'option'      => 'settings',
		);
		$key = strtolower( trim( (string) $category ) );
		return isset( $map[ $key ] ) ? $map[ $key ] : $key;
	}

	/**
	 * Whitelist-sanitizes input; unknown keys are dropped, bad values fall back to defaults.
	 * Preserves existing values when saving partial forms (e.g. separate settings tabs).
	 *
	 * @param array $input    Raw values.
	 * @param array $existing Existing stored values to preserve.
	 * @return array
	 */
	public static function sanitize( array $input, array $existing = array() ) {
		$out = array_merge( self::defaults(), is_array( $existing ) ? $existing : array() );

		// Retention. A value from an earlier test build (-5) falls back to the default.
		if ( ! in_array( (int) $out['retention_days'], self::RETENTION_CHOICES, true ) ) {
			$out['retention_days'] = 90;
		}
		if ( isset( $input['retention_days'] ) && is_numeric( $input['retention_days'] ) ) {
			$days = (int) $input['retention_days'];
			if ( in_array( $days, self::RETENTION_CHOICES, true ) ) {
				$out['retention_days'] = $days;
			}
		}

		// Uninstall.
		if ( isset( $input['delete_on_uninstall'] ) ) {
			$out['delete_on_uninstall'] = filter_var( $input['delete_on_uninstall'], FILTER_VALIDATE_BOOLEAN );
		}
		if ( array_key_exists( 'setup_completed', $input ) ) {
			$out['setup_completed'] = ! empty( $input['setup_completed'] );
		}

		// Notifications.
		if ( array_key_exists( 'notifications_enabled', $input ) ) {
			$out['notifications_enabled'] = ! empty( $input['notifications_enabled'] );
		}
		if ( isset( $input['notification_email'] ) && is_string( $input['notification_email'] ) ) {
			$email = trim( $input['notification_email'] );
			if ( filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
				$out['notification_email'] = function_exists( 'sanitize_email' )
					? sanitize_email( $email )
					: strtolower( $email );
			} elseif ( '' === $email ) {
				$out['notification_email'] = '';
			}
		}
		if ( array_key_exists( 'notifications_high_only', $input ) ) {
			$out['notifications_high_only'] = ! empty( $input['notifications_high_only'] );
		}
		if ( isset( $input['notification_digest'] ) && is_string( $input['notification_digest'] ) && in_array( $input['notification_digest'], array( 'immediate', 'daily', 'weekly' ), true ) ) {
			$out['notification_digest'] = $input['notification_digest'];
		}
		if ( isset( $input['scheduled_report_schedule'] ) && is_string( $input['scheduled_report_schedule'] ) && in_array( $input['scheduled_report_schedule'], array( 'disabled', 'daily', 'weekly' ), true ) ) {
			$out['scheduled_report_schedule'] = $input['scheduled_report_schedule'];
		}
		if ( isset( $input['scheduled_report_weekday'] ) && is_numeric( $input['scheduled_report_weekday'] ) ) {
			$weekday = (int) $input['scheduled_report_weekday'];
			if ( $weekday >= 1 && $weekday <= 7 ) {
				$out['scheduled_report_weekday'] = $weekday;
			}
		}
		foreach ( array( 'audit_forwarding_enabled', 'audit_anchor_enabled' ) as $toggle ) {
			if ( array_key_exists( $toggle, $input ) ) {
				$out[ $toggle ] = ! empty( $input[ $toggle ] );
			}
		}
		foreach ( array( 'audit_forward_url', 'audit_anchor_url' ) as $url_key ) {
			if ( ! empty( $input[ $url_key . '_clear' ] ) ) {
				$out[ $url_key ] = '';
				continue;
			}
			if ( ! isset( $input[ $url_key ] ) || ! is_string( $input[ $url_key ] ) || '' === trim( $input[ $url_key ] ) ) {
				continue;
			}
			$url = trim( $input[ $url_key ] );
			if ( 0 === strpos( $url, Secret_Store::PREFIX ) ) {
				// Only an authentic stored value is kept; anything else with the prefix is ignored.
				if ( false !== Secret_Store::decrypt( $url ) ) {
					$out[ $url_key ] = $url;
				}
				continue;
			}
			$parsed = wp_parse_url( $url );
			if ( is_array( $parsed ) && isset( $parsed['scheme'], $parsed['host'] ) && 'https' === strtolower( $parsed['scheme'] ) ) {
				$url       = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url, array( 'https' ) ) : $url;
				$encrypted = Secret_Store::encrypt( $url );
				if ( false !== $encrypted ) {
					$out[ $url_key ] = $encrypted;
				}
			}
		}
		foreach ( array( 'audit_forward_secret', 'audit_anchor_secret' ) as $secret_key ) {
			if ( ! empty( $input[ $secret_key . '_clear' ] ) ) {
				$out[ $secret_key ] = '';
			} elseif ( isset( $input[ $secret_key ] ) && is_string( $input[ $secret_key ] ) && '' !== $input[ $secret_key ] ) {
				if ( 0 === strpos( $input[ $secret_key ], Secret_Store::PREFIX ) ) {
					if ( false !== Secret_Store::decrypt( $input[ $secret_key ] ) ) {
						$out[ $secret_key ] = $input[ $secret_key ];
					}
				} else {
					$encrypted = Secret_Store::encrypt( $input[ $secret_key ] );
					if ( false !== $encrypted ) {
						$out[ $secret_key ] = $encrypted;
					}
				}
			}
		}
		if ( array_key_exists( 'notification_quiet_hours_enabled', $input ) ) {
			$out['notification_quiet_hours_enabled'] = ! empty( $input['notification_quiet_hours_enabled'] );
		}
		foreach ( array( 'notification_quiet_hours_start', 'notification_quiet_hours_end' ) as $time_key ) {
			if ( isset( $input[ $time_key ] ) && is_string( $input[ $time_key ] ) && preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $input[ $time_key ] ) ) {
				$out[ $time_key ] = $input[ $time_key ];
			}
		}
		if ( isset( $input['notification_channels'] ) && is_array( $input['notification_channels'] ) ) {
			$channels = array();
			foreach ( array( 'email' ) as $channel ) {
				if ( ! empty( $input['notification_channels'][ $channel ] ) || in_array( $channel, $input['notification_channels'], true ) ) {
					$channels[ $channel ] = '1';
				}
			}
			$out['notification_channels'] = $channels;
		}
		// Removed channels (generic webhook, Teams, Slack, Discord): drop any value saved by older versions.
		unset( $out['webhook_url'], $out['webhook_secret'], $out['teams_webhook_url'], $out['slack_webhook_url'], $out['discord_webhook_url'] );
		if ( isset( $out['notification_channels'] ) && is_array( $out['notification_channels'] ) ) {
			unset( $out['notification_channels']['webhook'], $out['notification_channels']['teams'], $out['notification_channels']['slack'], $out['notification_channels']['discord'] );
		}
		if ( isset( $input['notification_categories'] ) && is_array( $input['notification_categories'] ) ) {
			// Accepts the form shape (list of slugs) and the stored shape (slug => '1'),
			// so a saved value survives being loaded and sanitized again.
			$known      = array( 'core', 'plugins', 'themes', 'users', 'content', 'settings', 'media', 'menus', 'woocommerce' );
			$notif_cats = array();
			foreach ( $input['notification_categories'] as $key => $value ) {
				if ( is_string( $key ) ) {
					if ( empty( $value ) ) {
						continue;
					}
					$slug = $key;
				} else {
					$slug = $value;
				}
				if ( ! is_string( $slug ) ) {
					continue;
				}
				$canon = self::canonical_category( $slug );
				if ( in_array( $canon, $known, true ) ) {
					$notif_cats[ $canon ] = '1';
				}
			}
			$out['notification_categories'] = $notif_cats;
		}

		// Monitoring categories (array of slugs => '1' or '0').
		if ( isset( $input['categories'] ) && is_array( $input['categories'] ) ) {
			$allowed = array( 'core', 'plugins', 'themes', 'users', 'content', 'settings', 'media', 'menus', 'woocommerce', 'plugin', 'theme', 'user', 'setting', 'menu' );
			$cats    = array();
			foreach ( $allowed as $slug ) {
				$canon = self::canonical_category( $slug );
				if ( array_key_exists( $slug, $input['categories'] ) ) {
					$val = ! empty( $input['categories'][ $slug ] ) ? '1' : '0';
					$cats[ $slug ]  = $val;
					$cats[ $canon ] = $val;
				}
			}
			$out['categories'] = array_merge( isset( $out['categories'] ) && is_array( $out['categories'] ) ? $out['categories'] : array(), $cats );
		}

		// Security hygiene.
		if ( isset( $input['security_hygiene'] ) && is_array( $input['security_hygiene'] ) ) {
			$rot = isset( $input['security_hygiene']['password_rotation_days'] )
				? (int) $input['security_hygiene']['password_rotation_days']
				: 90;
			$out['security_hygiene']['password_rotation_days'] = in_array( $rot, array( 30, 60, 90, 120, 180 ), true ) ? $rot : 90;
		}

		// Login / brute-force monitoring.
		if ( isset( $input['login_brute_force_threshold'] ) && is_numeric( $input['login_brute_force_threshold'] ) ) {
			$n = (int) $input['login_brute_force_threshold'];
			$out['login_brute_force_threshold'] = ( $n >= 2 && $n <= 50 ) ? $n : 5;
		}
		if ( isset( $input['login_brute_force_window_minutes'] ) && is_numeric( $input['login_brute_force_window_minutes'] ) ) {
			$m = (int) $input['login_brute_force_window_minutes'];
			$out['login_brute_force_window_minutes'] = ( $m >= 1 && $m <= 60 ) ? $m : 5;
		}
		if ( array_key_exists( 'login_ip_anonymize', $input ) ) {
			$out['login_ip_anonymize'] = ! empty( $input['login_ip_anonymize'] );
		}

		return $out;
	}

	/**
	 * Checks if a specific category is enabled for monitoring.
	 *
	 * Backward compatibility: If no preferences configured yet, all categories are enabled.
	 * Explicitly disabled categories return false.
	 *
	 * @param string $category Category name or event prefix.
	 * @return bool
	 */
	public function is_category_enabled( $category ) {
		$cats = isset( $this->values['categories'] ) && is_array( $this->values['categories'] )
			? $this->values['categories']
			: array();

		// Backward compatibility: default enabled when no category config exists yet.
		if ( empty( $cats ) ) {
			return true;
		}

		$canonical = self::canonical_category( $category );
		$raw       = strtolower( trim( (string) $category ) );

		if ( array_key_exists( $raw, $cats ) ) {
			return ! empty( $cats[ $raw ] );
		}
		if ( array_key_exists( $canonical, $cats ) ) {
			return ! empty( $cats[ $canonical ] );
		}

		return true;
	}

	/**
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( $key ) {
		return array_key_exists( $key, $this->values ) ? $this->values[ $key ] : null;
	}

	/**
	 * @return int Retention in days (0 = indefinitely).
	 */
	public function retention_days() {
		return (int) $this->values['retention_days'];
	}

	/**
	 * @return array
	 */
	public function all() {
		return $this->values;
	}

	/**
	 * Persists sanitized settings.
	 *
	 * @param array $input Raw input.
	 * @return array The values actually stored.
	 */
	public static function save( array $input ) {
		$stored = get_option( self::OPTION, array() );
		$clean  = self::sanitize( $input, is_array( $stored ) ? $stored : array() );
		update_option( self::OPTION, $clean, false );
		return $clean;
	}
}
