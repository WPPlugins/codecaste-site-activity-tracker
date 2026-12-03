<?php
/**
 * Admin Security Hygiene Page Controller.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Admin\Pages;

use SiteActivityTracker\Security\Security_Hygiene;
use SiteActivityTracker\Capabilities;
use SiteActivityTracker\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Class Security_Page
 */
class Security_Page {

	const SLUG = 'site-activity-tracker-security';

	/**
	 * Renders the security hygiene page view.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( Capabilities::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to access Security Hygiene.', 'codecaste-site-activity-tracker' ) );
		}

		$settings_obj  = Settings::load();
		$settings      = $settings_obj->all();
		$rotation_days = isset( $settings['security_hygiene']['password_rotation_days'] ) ? (int) $settings['security_hygiene']['password_rotation_days'] : 90;

		$audit = Security_Hygiene::audit( $rotation_days );

		include SITE_ACTIVITY_TRACKER_DIR . 'admin/views/security.php';
	}
}
