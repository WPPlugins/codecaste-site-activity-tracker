<?php
/**
 * Notification channel contract.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

interface Notification_Channel {

	/**
	 * Delivers one grouped notification.
	 *
	 * @param array $notification Notification payload.
	 * @param array $settings     Plugin settings.
	 * @return bool Whether delivery succeeded.
	 */
	public function send( array $notification, array $settings );
}
