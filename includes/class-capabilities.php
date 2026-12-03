<?php
/**
 * Dedicated capabilities (spec section 40). Checks always use current_user_can()
 * with these capabilities, never role names.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Capabilities
 */
final class Capabilities {

	const VIEW     = 'view_site_activity_tracker';
	const DETAILS  = 'view_site_activity_tracker_details';
	const MANAGE   = 'manage_site_activity_tracker';
	const EXPORT   = 'export_site_activity_tracker';
	const SETTINGS = 'manage_site_activity_tracker_settings';

	const VERSION_OPTION = 'site_activity_tracker_caps_version';
	const VERSION        = '1';

	/**
	 * @return string[]
	 */
	public static function all() {
		return array( self::VIEW, self::DETAILS, self::MANAGE, self::EXPORT, self::SETTINGS );
	}

	/**
	 * Grants every capability to administrators (site owners can delegate via role editors).
	 *
	 * @return void
	 */
	public static function install() {
		$role = get_role( 'administrator' );
		if ( $role ) {
			foreach ( self::all() as $cap ) {
				$role->add_cap( $cap );
			}
		}
		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Cheap upgrade path: only touches roles when the stored version differs.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::VERSION_OPTION ) !== self::VERSION ) {
			self::install();
		}
	}

	/**
	 * @return void
	 */
	public static function uninstall() {
		foreach ( array( 'administrator' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				foreach ( self::all() as $cap ) {
					$role->remove_cap( $cap );
				}
			}
		}
		delete_option( self::VERSION_OPTION );
	}
}
