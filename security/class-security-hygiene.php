<?php
/**
 * Security Hygiene Auditor & Password Rotation Manager.
 *
 * Tracks administrator password age (timestamp only), inactive accounts,
 * and two-factor authentication (2FA) status with honest tracking boundaries.
 *
 * PRIVACY & SECURITY FIRST:
 * NEVER stores passwords, password hashes, reset tokens, reset keys, or password-derived data.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Class Security_Hygiene
 */
class Security_Hygiene {

	const OPTION_PASSWORD_STAMPS  = 'site_activity_tracker_pass_stamps';
	const OPTION_TRACKING_START   = 'site_activity_tracker_tracking_start';
	const OPTION_SENT_REMINDERS   = 'site_activity_tracker_sent_reminders';
	const DEFAULT_ROTATION_DAYS   = 90;

	/**
	 * Records password change timestamp for a user.
	 * Timestamp only — never passwords or tokens.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function record_password_change( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$stamps             = get_option( self::OPTION_PASSWORD_STAMPS, array() );
		$stamps             = is_array( $stamps ) ? $stamps : array();
		$stamps[ $user_id ] = time();
		update_option( self::OPTION_PASSWORD_STAMPS, $stamps, false );
	}

	/**
	 * Gets password change timestamp for a user if an actual change was observed.
	 *
	 * @param int $user_id User ID.
	 * @return int|null Timestamp or null if unrecorded.
	 */
	public static function get_password_change_time( $user_id ) {
		$stamps = get_option( self::OPTION_PASSWORD_STAMPS, array() );
		if ( is_array( $stamps ) && isset( $stamps[ $user_id ] ) ) {
			return (int) $stamps[ $user_id ];
		}
		return null;
	}

	/**
	 * Returns the tracking start date timestamp (initialized on first run).
	 *
	 * @return int Unix timestamp.
	 */
	public static function get_tracking_start_time() {
		$start = get_option( self::OPTION_TRACKING_START, 0 );
		if ( ! $start || (int) $start <= 0 ) {
			$start = time();
			update_option( self::OPTION_TRACKING_START, $start, false );
		}
		return (int) $start;
	}

	/**
	 * Evaluates 2FA status for a user honestly without false assumptions.
	 *
	 * @param int $user_id User ID.
	 * @return string 'enabled'|'disabled'|'unknown'
	 */
	public static function get_user_2fa_status( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return 'unknown';
		}

		// Filter allow-list override for custom integrations
		$filter_status = apply_filters( 'site_activity_tracker_user_2fa_status', null, $user_id );
		if ( null !== $filter_status ) {
			return $filter_status ? 'enabled' : 'disabled';
		}

		// 1. Two-Factor core plugin (WordPress.org standard)
		if ( class_exists( 'Two_Factor_Core' ) ) {
			$providers = get_user_meta( $user_id, '_two_factor_enabled_providers', true );
			if ( is_array( $providers ) && count( $providers ) > 0 ) {
				return 'enabled';
			}
			return 'disabled';
		}

		// 2. Wordfence Login Security
		if ( class_exists( 'WordfenceLS\Controller_WordfenceLS' ) ) {
			$wf = get_user_meta( $user_id, 'wfls-2fa-active', true );
			if ( '1' === (string) $wf || true === $wf ) {
				return 'enabled';
			}
			return 'disabled';
		}

		// No known verifiable per-user 2FA provider is active
		return 'unknown';
	}

	/**
	 * Performs a complete Security Hygiene audit.
	 *
	 * @param int      $rotation_days Configured rotation threshold in days (30, 60, 90, 120, 180).
	 * @param string[] $target_roles  Roles to audit (defaults to 'administrator').
	 * @return array Structured security audit findings.
	 */
	public static function audit( $rotation_days = self::DEFAULT_ROTATION_DAYS, array $target_roles = array( 'administrator' ) ) {
		$rotation_days  = max( 1, (int) $rotation_days );
		$tracking_start = self::get_tracking_start_time();
		$now            = time();

		// Fetch target role users
		$roles = ! empty( $target_roles ) ? $target_roles : array( 'administrator' );
		$users = get_users( array(
			'role__in' => $roles,
			'fields'   => array( 'ID', 'user_login', 'user_email', 'display_name', 'user_registered' ),
		) );

		$stamps            = get_option( self::OPTION_PASSWORD_STAMPS, array() );
		$stamps            = is_array( $stamps ) ? $stamps : array();
		$password_warnings = array();
		$password_records  = array();
		$inactive_admins   = array();
		$active_admins     = array();
		$unknown_logins    = array();
		$two_factor_stats  = array(
			'enabled'  => 0,
			'disabled' => 0,
			'unknown'  => 0,
		);

		foreach ( $users as $user ) {
			$uid      = (int) $user->ID;
			$has_exact = isset( $stamps[ $uid ] );
			$base_ts   = $has_exact ? (int) $stamps[ $uid ] : $tracking_start;
			$age_days  = max( 0, (int) floor( ( $now - $base_ts ) / 86400 ) );

			$record = array(
				'user_id'          => $uid,
				'user_login'       => $user->user_login,
				'display_name'     => $user->display_name,
				'age_days'         => $age_days,
				'is_exact'         => $has_exact,
				'reference_date'   => gmdate( 'Y-m-d', $base_ts ),
				'date_label'       => $has_exact
					? sprintf( 'Password changed on %s', gmdate( 'Y-m-d', $base_ts ) )
					: sprintf( 'Tracking started on %s (historical date unknown)', gmdate( 'Y-m-d', $base_ts ) ),
			);
			$password_records[] = $record;

			if ( $age_days >= $rotation_days ) {
				$password_warnings[] = $record;
			}

			// Inactive user detection: never assume inactive merely because last_login is missing
			$last_login = (int) get_user_meta( $uid, 'last_login', true );
			if ( $last_login <= 0 ) {
				$last_login = (int) get_user_meta( $uid, 'last_active', true );
			}

			if ( $last_login > 0 ) {
				$inactive_days = max( 0, (int) floor( ( $now - $last_login ) / 86400 ) );
				if ( $inactive_days > 90 ) {
					$inactive_admins[] = array(
						'user_id'       => $uid,
						'user_login'    => $user->user_login,
						'display_name'  => $user->display_name,
						'inactive_days' => $inactive_days,
						'last_login'    => gmdate( 'Y-m-d', $last_login ),
					);
				} else {
					$active_admins[] = $uid;
				}
			} else {
				$unknown_logins[] = array(
					'user_id'      => $uid,
					'user_login'   => $user->user_login,
					'display_name' => $user->display_name,
					'status'       => 'unavailable',
				);
			}

			// 2FA status
			$two_fa = self::get_user_2fa_status( $uid );
			if ( isset( $two_factor_stats[ $two_fa ] ) ) {
				++$two_factor_stats[ $two_fa ];
			}
		}

		// Security Checklist items
		$checklist = array();

		// 1. Password Age
		$checklist[] = array(
			'title'       => 'Administrator Password Rotation',
			'status'      => empty( $password_warnings ) ? 'pass' : 'warning',
			'description' => empty( $password_warnings )
				? sprintf( 'All administrator passwords are within the %d day rotation recommendation.', $rotation_days )
				: sprintf( '%d administrator account(s) exceed the %d day rotation recommendation.', count( $password_warnings ), $rotation_days ),
		);

		// 2. 2FA Status
		$fa_status = 'warning';
		$fa_desc   = 'Two-Factor Authentication is not verified or active.';
		if ( $two_factor_stats['enabled'] > 0 && 0 === $two_factor_stats['disabled'] && 0 === $two_factor_stats['unknown'] ) {
			$fa_status = 'pass';
			$fa_desc   = 'Two-Factor Authentication is active for all administrator accounts.';
		} elseif ( $two_factor_stats['unknown'] > 0 ) {
			$fa_status = 'info';
			$fa_desc   = sprintf( 'Two-Factor Authentication status is unknown / unverified for %d administrator account(s).', $two_factor_stats['unknown'] );
		}
		$checklist[] = array(
			'title'       => 'Two-Factor Authentication (2FA)',
			'status'      => $fa_status,
			'description' => $fa_desc,
		);

		// 3. Inactive Accounts
		$inactive_status = 'pass';
		$inactive_desc   = 'No inactive administrator accounts detected.';
		if ( ! empty( $inactive_admins ) ) {
			$inactive_status = 'warning';
			$inactive_desc   = sprintf( '%d administrator account(s) have been inactive for over 90 days.', count( $inactive_admins ) );
		} elseif ( ! empty( $unknown_logins ) ) {
			$inactive_desc .= sprintf( ' Note: Login history metadata is not tracked by default WordPress for %d account(s).', count( $unknown_logins ) );
		}
		$checklist[] = array(
			'title'       => 'Inactive Administrator Accounts',
			'status'      => $inactive_status,
			'description' => $inactive_desc,
		);

		return array(
			'admin_count'       => count( $users ),
			'rotation_days'     => $rotation_days,
			'tracking_start'    => gmdate( 'Y-m-d', $tracking_start ),
			'password_records'  => $password_records,
			'password_warnings' => $password_warnings,
			'inactive_admins'   => $inactive_admins,
			'unknown_logins'    => $unknown_logins,
			'two_factor_stats'  => $two_factor_stats,
			'has_2fa'           => ( $two_factor_stats['enabled'] > 0 ),
			'checklist'         => $checklist,
		);
	}
}
