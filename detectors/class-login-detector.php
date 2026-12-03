<?php
/**
 * Login lifecycle: success, failure, logout, password-reset requests, and brute-force bursts.
 *
 * IP addresses are never stored in plaintext. When anonymization is enabled (default),
 * a 12-char hex prefix of HMAC-SHA256( IP + site secret ) is stored so same-IP
 * correlation remains possible within one site.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

use SiteActivityTracker\Settings;
use SiteActivityTracker\Settings_Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Class Login_Detector
 */
class Login_Detector extends Detector {

	const FAILURES_OPTION = 'site_activity_tracker_login_failures';

	/** @var bool Prevents double-counting when authenticate and wp_login_failed both fire. */
	private $failure_counted = false;

	/**
	 * @return string
	 */
	public function id() {
		return 'login_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'wp_login', 'on_login', 10, 2 );
		$this->listen( 'wp_login_failed', 'on_login_failed', 10, 2 );
		$this->listen( 'wp_logout', 'on_logout', 10, 1 );
		$this->listen( 'retrieve_password', 'on_retrieve_password', 10, 1 );
		$this->intercept( 'authenticate', 'on_authenticate', 99, 3 );
	}

	/**
	 * wp_login( $user_login, $user ).
	 *
	 * @param string   $user_login Login name.
	 * @param \WP_User $user       User object.
	 * @return void
	 */
	public function on_login( $user_login, $user = null ) {
		$id    = is_object( $user ) && isset( $user->ID ) ? self::to_id( $user->ID ) : 0;
		$login = is_string( $user_login ) ? $user_login : '';
		if ( '' === $login && is_object( $user ) && isset( $user->user_login ) ) {
			$login = (string) $user->user_login;
		}
		if ( '' === $login && $id <= 0 ) {
			return;
		}

		$ip_mask = $this->masked_ip();
		$this->clear_failures( $login, $ip_mask );

		$meta = array();
		if ( null !== $ip_mask ) {
			$meta['ip_mask'] = $ip_mask;
		}

		$this->emit(
			array(
				'event_type'  => 'user.login_success',
				'object_type' => 'user',
				'object_id'   => $id > 0 ? (string) $id : $this->identity_key( $login ),
				'object_name' => $this->display_identity( $login ),
				'action'      => 'login_success',
				'user_id'     => $id > 0 ? $id : null,
				'metadata'    => $meta,
			)
		);
	}

	/**
	 * wp_login_failed( $username, $error ).
	 *
	 * @param string          $username Attempted login.
	 * @param \WP_Error|mixed $error    Optional error (WP 5.4+).
	 * @return void
	 */
	public function on_login_failed( $username, $error = null ) {
		unset( $error );
		$login = is_string( $username ) ? trim( $username ) : '';
		if ( '' === $login ) {
			return;
		}

		$ip_mask = $this->masked_ip();
		$meta    = array();
		if ( null !== $ip_mask ) {
			$meta['ip_mask'] = $ip_mask;
		}

		// Bounded: an anonymous flood must not be able to fill the audit table. Counting for
		// brute-force detection (record_failure below) is unaffected.
		if ( $this->failure_event_allowed() ) {
		// Unique after_value so each failure survives the 60s fingerprint window.
		$this->emit(
			array(
				'event_type'   => 'user.login_failed',
				'object_type'  => 'user',
				'object_id'    => $this->identity_key( $login ),
				'object_name'  => $this->display_identity( $login ),
				'action'       => 'login_failed',
				'user_id'      => null,
				'after_value'  => function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : (string) microtime( true ),
				'metadata'     => $meta,
			)
		);
		}

		if ( ! $this->failure_counted ) {
			$this->record_failure( $login, $ip_mask );
		}
		$this->failure_counted = false;
	}

	const FAIL_BUDGET_OPTION = 'site_activity_tracker_login_fail_budget';
	const FAIL_PER_MINUTE    = 10;
	const FAIL_PER_HOUR      = 100;

	/**
	 * Site-wide budget for stored failed-login events (per minute and per hour).
	 *
	 * @return bool Whether this failure may be stored as its own event.
	 */
	private function failure_event_allowed() {
		$now = time();
		$b   = get_option( self::FAIL_BUDGET_OPTION, array() );
		$b   = is_array( $b ) ? $b : array();
		$min = isset( $b['min'] ) && is_array( $b['min'] ) ? $b['min'] : array( 'start' => $now, 'n' => 0 );
		$hr  = isset( $b['hr'] ) && is_array( $b['hr'] ) ? $b['hr'] : array( 'start' => $now, 'n' => 0 );
		if ( $now - (int) $min['start'] >= 60 ) {
			$min = array( 'start' => $now, 'n' => 0 );
		}
		if ( $now - (int) $hr['start'] >= 3600 ) {
			$hr = array( 'start' => $now, 'n' => 0 );
		}
		$allowed = (int) $min['n'] < self::FAIL_PER_MINUTE && (int) $hr['n'] < self::FAIL_PER_HOUR;
		if ( $allowed ) {
			++$min['n'];
			++$hr['n'];
		}
		update_option( self::FAIL_BUDGET_OPTION, array( 'min' => $min, 'hr' => $hr ), false );
		return $allowed;
	}

	/**
	 * authenticate filter observer: counts credential failures once per request.
	 *
	 * @param mixed  $user     WP_User|WP_Error|null.
	 * @param string $username Username.
	 * @param string $password Password (never read).
	 * @return void
	 */
	public function on_authenticate( $user, $username = '', $password = '' ) {
		unset( $password ); // Never read plaintext credentials.
		if ( $this->failure_counted ) {
			return;
		}
		$login = is_string( $username ) ? trim( $username ) : '';
		if ( '' === $login ) {
			return;
		}
		if ( ! ( is_object( $user ) && method_exists( $user, 'get_error_code' ) ) ) {
			return;
		}
		$code = (string) $user->get_error_code();
		if ( '' === $code || 'empty_username' === $code || 'empty_password' === $code ) {
			return;
		}

		$this->record_failure( $login, $this->masked_ip() );
		$this->failure_counted = true;
	}

	/**
	 * wp_logout( $user_id ).
	 *
	 * @param int $user_id User id (WP 5.5+).
	 * @return void
	 */
	public function on_logout( $user_id = 0 ) {
		$id = self::to_id( $user_id );
		if ( $id <= 0 ) {
			return;
		}
		$snap = $this->env->user_snapshot( $id );
		$meta = array();
		$ip   = $this->masked_ip();
		if ( null !== $ip ) {
			$meta['ip_mask'] = $ip;
		}

		$this->emit(
			array(
				'event_type'  => 'user.logged_out',
				'object_type' => 'user',
				'object_id'   => (string) $id,
				'object_name' => $snap ? $snap['login'] : '#' . $id,
				'action'      => 'logged_out',
				'user_id'     => $id,
				'metadata'    => $meta,
			)
		);
	}

	/**
	 * retrieve_password( $user_login ).
	 *
	 * @param string $user_login Login for which a reset was requested.
	 * @return void
	 */
	public function on_retrieve_password( $user_login ) {
		$login = is_string( $user_login ) ? trim( $user_login ) : '';
		if ( '' === $login ) {
			return;
		}
		$meta = array();
		$ip   = $this->masked_ip();
		if ( null !== $ip ) {
			$meta['ip_mask'] = $ip;
		}

		$this->emit(
			array(
				'event_type'  => 'user.password_reset_requested',
				'object_type' => 'user',
				'object_id'   => $this->identity_key( $login ),
				'object_name' => $this->display_identity( $login ),
				'action'      => 'password_reset_requested',
				'user_id'     => null,
				'metadata'    => $meta,
			)
		);
	}

	/**
	 * HMAC-masks the current client IP, or null when anonymization is off / IP unknown.
	 *
	 * @return string|null 12-char hex prefix, or null.
	 */
	public function masked_ip() {
		$settings = Settings::load();
		if ( ! $settings->get( 'login_ip_anonymize' ) ) {
			return null;
		}
		$ip = $this->client_ip();
		if ( '' === $ip ) {
			return null;
		}
		return substr( hash_hmac( 'sha256', $ip, $this->site_secret() ), 0, 12 );
	}

	/**
	 * @return string Validated client IP or empty string.
	 */
	public function client_ip() {
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
		if ( '' === $raw ) {
			return '';
		}
		return filter_var( $raw, FILTER_VALIDATE_IP ) ? $raw : '';
	}

	/**
	 * Records a failure and emits user.brute_force_detected when the threshold is crossed.
	 *
	 * @param string      $username Attempted username.
	 * @param string|null $ip_mask  Masked IP or null.
	 * @return void
	 */
	public function record_failure( $username, $ip_mask ) {
		$settings  = Settings::load();
		$threshold = max( 2, (int) $settings->get( 'login_brute_force_threshold' ) );
		$window    = max( 1, (int) $settings->get( 'login_brute_force_window_minutes' ) );
		$window_s  = $window * 60;
		$now       = time();

		$data = get_option( self::FAILURES_OPTION, array() );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$keys = array( 'user:' . $this->identity_key( $username ) );
		if ( is_string( $ip_mask ) && '' !== $ip_mask ) {
			$keys[] = 'ip:' . $ip_mask;
		}

		$triggered_by = null;
		$count_at     = 0;

		foreach ( $keys as $key ) {
			$bucket = isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? $data[ $key ] : array();
			$times  = isset( $bucket['times'] ) && is_array( $bucket['times'] ) ? $bucket['times'] : array();
			$times  = array_values(
				array_filter(
					array_map( 'intval', $times ),
					function ( $t ) use ( $now, $window_s ) {
						return $t > ( $now - $window_s );
					}
				)
			);
			$times[] = $now;

			$alerted = isset( $bucket['alerted'] ) ? (int) $bucket['alerted'] : 0;
			if ( count( $times ) >= $threshold && $alerted < ( $now - $window_s ) ) {
				$candidate = 0 === strpos( $key, 'ip:' ) ? 'ip' : 'username';
				// Prefer username when both IP and username cross the threshold together.
				if ( null === $triggered_by || ( 'username' === $candidate && 'ip' === $triggered_by ) ) {
					$triggered_by = $candidate;
					$count_at     = count( $times );
				}
				$alerted = $now;
			}

			$data[ $key ] = array(
				'times'   => $times,
				'alerted' => $alerted,
			);
		}

		// Drop stale buckets.
		foreach ( $data as $key => $bucket ) {
			$times = isset( $bucket['times'] ) && is_array( $bucket['times'] ) ? $bucket['times'] : array();
			$fresh = array_filter(
				array_map( 'intval', $times ),
				function ( $t ) use ( $now, $window_s ) {
					return $t > ( $now - $window_s );
				}
			);
			if ( ! $fresh ) {
				unset( $data[ $key ] );
			}
		}

		update_option( self::FAILURES_OPTION, $data, false );

		if ( null === $triggered_by ) {
			return;
		}

		$meta = array(
			'trigger'         => $triggered_by,
			'failure_count'   => (string) $count_at,
			'window_minutes'  => (string) $window,
			'threshold'       => (string) $threshold,
		);
		if ( is_string( $ip_mask ) && '' !== $ip_mask ) {
			$meta['ip_mask'] = $ip_mask;
		}

		$this->emit(
			array(
				'event_type'  => 'user.brute_force_detected',
				'object_type' => 'user',
				'object_id'   => $this->identity_key( $username ),
				'object_name' => $this->display_identity( $username ),
				'action'      => 'brute_force_detected',
				'user_id'     => null,
				'confidence'  => 'high',
				'metadata'    => $meta,
			)
		);
	}

	/**
	 * Clears failure counters after a successful login.
	 *
	 * @param string      $username Login.
	 * @param string|null $ip_mask  Masked IP.
	 * @return void
	 */
	private function clear_failures( $username, $ip_mask ) {
		$data = get_option( self::FAILURES_OPTION, array() );
		if ( ! is_array( $data ) || ! $data ) {
			return;
		}
		unset( $data[ 'user:' . $this->identity_key( $username ) ] );
		if ( is_string( $ip_mask ) && '' !== $ip_mask ) {
			unset( $data[ 'ip:' . $ip_mask ] );
		}
		update_option( self::FAILURES_OPTION, $data, false );
	}

	/**
	 * Stable non-reversible key for a login string (avoids storing emails as object_id).
	 *
	 * @param string $username Username.
	 * @return string
	 */
	private function identity_key( $username ) {
		return substr( hash_hmac( 'sha256', strtolower( trim( (string) $username ) ), $this->site_secret() ), 0, 12 );
	}

	/**
	 * @param string $username Raw username (may be an email).
	 * @return string
	 */
	private function display_identity( $username ) {
		$username = sanitize_text_field( (string) $username );
		if ( false !== strpos( $username, '@' ) ) {
			return Settings_Catalog::mask_email( $username );
		}
		return $username;
	}

	/**
	 * Site-specific random HMAC secret stored by the plugin.
	 *
	 * @return string
	 */
	private function site_secret() {
		$stored = get_option( 'site_activity_tracker_ip_secret', '' );
		if ( is_string( $stored ) && strlen( $stored ) >= 32 ) {
			return $stored;
		}
		$generated = function_exists( 'wp_generate_password' )
			? wp_generate_password( 64, true, true )
			: bin2hex( random_bytes( 32 ) );
		update_option( 'site_activity_tracker_ip_secret', $generated, false );
		return $generated;
	}
}
