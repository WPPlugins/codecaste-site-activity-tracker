<?php
/**
 * Settings View Template.
 *
 * @package SiteActivityTracker
 */

defined( 'ABSPATH' ) || exit;

// This template is include()d inside a method, so its variables are function-local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$cm_title    = __( 'Settings', 'codecaste-site-activity-tracker' );
$cm_subtitle = __( 'Choose what is monitored, how long history is kept, and who gets alerted.', 'codecaste-site-activity-tracker' );
$cm_icon     = 'admin-generic';
$cm_current  = 'site-activity-tracker-settings';

$cm_tabs = array(
	'monitoring'    => __( 'Monitoring', 'codecaste-site-activity-tracker' ),
	'retention'     => __( 'Retention', 'codecaste-site-activity-tracker' ),
	'notifications' => __( 'Notifications', 'codecaste-site-activity-tracker' ),
	'security'      => __( 'Security Hygiene', 'codecaste-site-activity-tracker' ),
);

/**
 * Prints a write-only secret/URL field: always empty, shows a "configured" hint and a Remove button.
 *
 * @param string $id         Input id.
 * @param string $name       Setting key (without the settings[] wrapper).
 * @param string $label      Visible label.
 * @param string $type       Input type: url or password.
 * @param bool   $configured Whether a value is already stored.
 * @param string $hint       Placeholder shown when configured.
 * @param string $clear_text Label for the Remove button.
 * @param string $help       Optional help text.
 */
$cm_secret_field = static function ( $id, $name, $label, $type, $configured, $hint, $clear_text, $help = '' ) {
	?>
	<div class="cm-field" data-cm-secret>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<div class="cm-secret-row">
			<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $id ); ?>" name="settings[<?php echo esc_attr( $name ); ?>]" value="" autocomplete="new-password" placeholder="<?php echo $configured ? esc_attr( $hint ) : ''; ?>">
			<?php if ( $configured ) : ?>
				<button type="button" class="button cm-secret-remove" data-undo="<?php esc_attr_e( 'Undo', 'codecaste-site-activity-tracker' ); ?>"><?php echo esc_html( $clear_text ); ?></button>
			<?php endif; ?>
		</div>
		<?php if ( $configured ) : ?>
			<input type="hidden" name="settings[<?php echo esc_attr( $name ); ?>_clear]" value="0" class="cm-secret-clear">
			<span class="cm-secret-note"><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e( 'Saved securely', 'codecaste-site-activity-tracker' ); ?></span>
			<span class="cm-secret-pending" hidden><span class="dashicons dashicons-trash" aria-hidden="true"></span> <?php esc_html_e( 'Will be removed when you click Save Settings.', 'codecaste-site-activity-tracker' ); ?></span>
		<?php endif; ?>
		<?php if ( '' !== $help ) : ?>
			<p class="description"><?php echo esc_html( $help ); ?></p>
		<?php endif; ?>
	</div>
	<?php
};

$cm_url_hint    = __( 'URL configured; enter a new value to replace it', 'codecaste-site-activity-tracker' );
?>
<div class="wrap cm-wrap">
	<?php include __DIR__ . '/partials/header.php'; ?>

	<?php if ( ! empty( $message ) ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $message ); ?></p></div>
	<?php endif; ?>
	<?php if ( ! empty( $error_message ) ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $error_message ); ?></p></div>
	<?php endif; ?>

	<?php if ( $verify_result ) : ?>
		<div class="notice notice-<?php echo $verify_result['valid'] ? 'success' : 'warning'; ?> is-dismissible">
			<p><strong><?php echo esc_html( $verify_result['message'] ); ?></strong></p>
		</div>
	<?php endif; ?>

	<?php
	$cm_unreadable = array();
	foreach ( array( 'audit_forward_url', 'audit_forward_secret', 'audit_anchor_url', 'audit_anchor_secret' ) as $cm_secret_key ) {
		if ( ! empty( $settings[ $cm_secret_key ] ) && false === \SiteActivityTracker\Secret_Store::decrypt( $settings[ $cm_secret_key ] ) ) {
			$cm_unreadable[] = $cm_secret_key;
		}
	}
	if ( $cm_unreadable ) :
		?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'Some saved webhook URLs or secrets can no longer be decrypted, usually because the site security keys (salts) changed. Notifications or audit forwarding that use them are not working. Re-enter and save them on the Notifications tab.', 'codecaste-site-activity-tracker' ); ?></p></div>
	<?php endif; ?>

	<nav class="cm-tabs cm-settings-tabs" aria-label="<?php echo esc_attr__( 'Settings sections', 'codecaste-site-activity-tracker' ); ?>">
		<?php foreach ( $cm_tabs as $cm_tab_key => $cm_tab_label ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=site-activity-tracker-settings&tab=' . $cm_tab_key ) ); ?>" class="cm-tab <?php echo $cm_tab_key === $tab ? 'is-active' : ''; ?>"<?php echo $cm_tab_key === $tab ? ' aria-current="page"' : ''; ?> data-tab="<?php echo esc_attr( $cm_tab_key ); ?>"><?php echo esc_html( $cm_tab_label ); ?></a>
		<?php endforeach; ?>
	</nav>

	<div class="cm-tab-panel<?php echo 'monitoring' === $tab ? ' is-active' : ''; ?>" data-tab-panel="monitoring"<?php echo 'monitoring' === $tab ? '' : ' hidden'; ?>>
		<form method="post" action="">
			<?php wp_nonce_field( 'site_activity_tracker_save_settings_nonce' ); ?>
			<input type="hidden" name="settings_tab" value="monitoring">
			<section class="cm-card">
				<h2><?php esc_html_e( 'Monitoring Category Preferences', 'codecaste-site-activity-tracker' ); ?></h2>
				<p class="cm-card-sub"><?php esc_html_e( 'Turn monitoring on or off for each area of your site.', 'codecaste-site-activity-tracker' ); ?></p>
				<?php
				// Keep the "Label (details)" literal format: a unit test scans these slugs against the page constant.
				$categories = array(
					'core'        => 'WordPress Core (Version changes, updates, auto-updates)',
					'plugin'      => 'Plugins (Installs, activations, updates, deletions)',
					'theme'       => 'Themes (Installs, activations, updates, deletions)',
					'user'        => 'Users (Creation, role changes, profile updates)',
					'content'     => 'Content (Posts, Pages, Custom Post Types)',
					'settings'    => 'Site Settings (Site URL, permalinks, search visibility)',
					'media'       => 'Media (Uploads, updates, deletions)',
					'menu'        => 'Menus (Creation, updates, menu item changes)',
					'woocommerce' => 'WooCommerce (Product updates, price changes, stock changes)',
				);
				?>
				<div class="cm-check-grid">
					<?php
					foreach ( $categories as $key => $full_label ) :
						$enabled = ! isset( $settings['categories'][ $key ] ) || ! empty( $settings['categories'][ $key ] );
						$parts   = explode( ' (', $full_label, 2 );
						$info    = array( $parts[0], isset( $parts[1] ) ? rtrim( $parts[1], ')' ) : '' );
						?>
						<label class="cm-check-card">
							<input type="checkbox" name="settings[categories][<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $enabled ); ?>>
							<span><strong><?php echo esc_html( $info[0] ); ?></strong><?php echo esc_html( $info[1] ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
			</section>

			<div class="cm-save-bar">
				<input type="submit" name="site_activity_tracker_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Settings', 'codecaste-site-activity-tracker' ); ?>">
			</div>
		</form>
	</div>

	<div class="cm-tab-panel<?php echo 'retention' === $tab ? ' is-active' : ''; ?>" data-tab-panel="retention"<?php echo 'retention' === $tab ? '' : ' hidden'; ?>>
		<form method="post" action="">
			<?php wp_nonce_field( 'site_activity_tracker_save_settings_nonce' ); ?>
			<input type="hidden" name="settings_tab" value="retention">
			<section class="cm-card">
				<h2><?php esc_html_e( 'Event Retention Settings', 'codecaste-site-activity-tracker' ); ?></h2>
				<p class="cm-card-sub"><?php esc_html_e( 'Old events are automatically purged by scheduled background tasks.', 'codecaste-site-activity-tracker' ); ?></p>
				<div class="cm-field">
					<label for="cm-retention-days"><?php esc_html_e( 'Retention Period', 'codecaste-site-activity-tracker' ); ?></label>
					<select id="cm-retention-days" name="settings[retention_days]">
						<option value="7" <?php selected( $settings['retention_days'], 7 ); ?>><?php esc_html_e( '7 Days', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="30" <?php selected( $settings['retention_days'], 30 ); ?>><?php esc_html_e( '30 Days', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="90" <?php selected( $settings['retention_days'], 90 ); ?>><?php esc_html_e( '90 Days (Default)', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="180" <?php selected( $settings['retention_days'], 180 ); ?>><?php esc_html_e( '180 Days', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="365" <?php selected( $settings['retention_days'], 365 ); ?>><?php esc_html_e( '1 Year (365 Days)', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="0" <?php selected( $settings['retention_days'], 0 ); ?>><?php esc_html_e( 'Keep Indefinitely', 'codecaste-site-activity-tracker' ); ?></option>
					</select>
				</div>
			</section>

			<div class="cm-save-bar">
				<input type="submit" name="site_activity_tracker_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Settings', 'codecaste-site-activity-tracker' ); ?>">
			</div>
		</form>
	</div>

	<div class="cm-tab-panel<?php echo 'notifications' === $tab ? ' is-active' : ''; ?>" data-tab-panel="notifications"<?php echo 'notifications' === $tab ? '' : ' hidden'; ?>>
		<form method="post" action="">
			<?php wp_nonce_field( 'site_activity_tracker_save_settings_nonce' ); ?>
			<input type="hidden" name="settings_tab" value="notifications">
			<section class="cm-card">
				<h2><?php esc_html_e( 'Notification Settings', 'codecaste-site-activity-tracker' ); ?></h2>
				<p class="cm-card-sub"><?php esc_html_e( 'Alerts for eligible monitored changes are sent by email.', 'codecaste-site-activity-tracker' ); ?></p>

				<div class="cm-settings-section">
					<h3><?php esc_html_e( 'General', 'codecaste-site-activity-tracker' ); ?></h3>
					<p><label class="cm-check"><input type="checkbox" name="settings[notifications_enabled]" value="1" <?php checked( ! empty( $settings['notifications_enabled'] ) ); ?>> <?php esc_html_e( 'Send alerts for monitored changes', 'codecaste-site-activity-tracker' ); ?></label></p>

					<input type="hidden" name="settings[notification_channels][]" value="email">

					<div class="cm-field">
						<label for="cm-notif-email"><?php esc_html_e( 'Notification Email', 'codecaste-site-activity-tracker' ); ?></label>
						<input type="email" id="cm-notif-email" name="settings[notification_email]" value="<?php echo esc_attr( isset( $settings['notification_email'] ) ? $settings['notification_email'] : get_option( 'admin_email' ) ); ?>">
					</div>
				</div>

				<div class="cm-settings-section">
					<h3><?php esc_html_e( 'What to send', 'codecaste-site-activity-tracker' ); ?></h3>
					<p><label class="cm-check">
						<input type="checkbox" name="settings[notifications_high_only]" value="1" <?php checked( ! array_key_exists( 'notifications_high_only', $settings ) || ! empty( $settings['notifications_high_only'] ) ); ?>>
						<?php esc_html_e( 'Only send notifications for HIGH impact events (Recommended)', 'codecaste-site-activity-tracker' ); ?>
					</label></p>
					<p class="description"><?php esc_html_e( 'High-impact changes include WordPress core updates, active theme updates, WooCommerce changes, administrator role modifications, and critical site settings.', 'codecaste-site-activity-tracker' ); ?></p>

					<div class="cm-field">
						<span class="cm-field-label"><?php esc_html_e( 'Notify on Categories', 'codecaste-site-activity-tracker' ); ?></span>
						<?php
						$notif_categories = array(
							'core'        => __( 'WordPress Core', 'codecaste-site-activity-tracker' ),
							'plugins'     => __( 'Plugins', 'codecaste-site-activity-tracker' ),
							'themes'      => __( 'Themes', 'codecaste-site-activity-tracker' ),
							'users'       => __( 'Users', 'codecaste-site-activity-tracker' ),
							'settings'    => __( 'Settings', 'codecaste-site-activity-tracker' ),
							'woocommerce' => __( 'WooCommerce', 'codecaste-site-activity-tracker' ),
						);
						$user_notif_cats = isset( $settings['notification_categories'] ) && is_array( $settings['notification_categories'] ) ? $settings['notification_categories'] : array();
						?>
						<div class="cm-checks">
							<?php
							foreach ( $notif_categories as $ncat_slug => $ncat_label ) :
								$cat_checked = empty( $user_notif_cats ) || ! empty( $user_notif_cats[ $ncat_slug ] );
								?>
								<label>
									<input type="checkbox" name="settings[notification_categories][]" value="<?php echo esc_attr( $ncat_slug ); ?>" <?php checked( $cat_checked ); ?>>
									<?php echo esc_html( $ncat_label ); ?>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="description"><?php esc_html_e( 'Leave all checked to receive alerts for any eligible category.', 'codecaste-site-activity-tracker' ); ?></p>
					</div>
				</div>

				<div class="cm-settings-section">
					<h3><?php esc_html_e( 'When to send', 'codecaste-site-activity-tracker' ); ?></h3>
					<?php $cm_digest = isset( $settings['notification_digest'] ) ? $settings['notification_digest'] : 'immediate'; ?>
					<div class="cm-field">
						<label for="cm-notification-digest"><?php esc_html_e( 'Delivery Schedule', 'codecaste-site-activity-tracker' ); ?></label>
						<select id="cm-notification-digest" name="settings[notification_digest]">
							<option value="immediate" <?php selected( $cm_digest, 'immediate' ); ?>><?php esc_html_e( 'Immediately', 'codecaste-site-activity-tracker' ); ?></option>
							<option value="daily" <?php selected( $cm_digest, 'daily' ); ?>><?php esc_html_e( 'Daily digest', 'codecaste-site-activity-tracker' ); ?></option>
							<option value="weekly" <?php selected( $cm_digest, 'weekly' ); ?>><?php esc_html_e( 'Weekly digest', 'codecaste-site-activity-tracker' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Digests are sent once per day or week, based on your WordPress site timezone.', 'codecaste-site-activity-tracker' ); ?></p>
					</div>

					<div class="cm-field">
						<span class="cm-field-label"><?php esc_html_e( 'Quiet Hours', 'codecaste-site-activity-tracker' ); ?></span>
						<label class="cm-check">
							<input type="checkbox" name="settings[notification_quiet_hours_enabled]" value="1" <?php checked( ! empty( $settings['notification_quiet_hours_enabled'] ) ); ?>>
							<?php esc_html_e( 'Hold notifications during quiet hours', 'codecaste-site-activity-tracker' ); ?>
						</label>
						<div class="cm-inline-fields">
							<div class="cm-field">
								<label for="cm-quiet-start"><?php esc_html_e( 'Start', 'codecaste-site-activity-tracker' ); ?></label>
								<input type="time" id="cm-quiet-start" name="settings[notification_quiet_hours_start]" value="<?php echo esc_attr( $settings['notification_quiet_hours_start'] ); ?>">
							</div>
							<div class="cm-field">
								<label for="cm-quiet-end"><?php esc_html_e( 'End', 'codecaste-site-activity-tracker' ); ?></label>
								<input type="time" id="cm-quiet-end" name="settings[notification_quiet_hours_end]" value="<?php echo esc_attr( $settings['notification_quiet_hours_end'] ); ?>">
							</div>
						</div>
						<p class="description"><?php esc_html_e( 'Uses the WordPress site timezone. Quiet hours may cross midnight; setting the same start and end time disables the interval.', 'codecaste-site-activity-tracker' ); ?></p>
					</div>

					<div class="cm-field">
						<span class="cm-field-label"><?php esc_html_e( 'Scheduled Reports', 'codecaste-site-activity-tracker' ); ?></span>
						<div class="cm-inline-fields">
							<div class="cm-field">
								<label for="cm-scheduled-report"><?php esc_html_e( 'Frequency', 'codecaste-site-activity-tracker' ); ?></label>
								<select id="cm-scheduled-report" name="settings[scheduled_report_schedule]">
									<option value="disabled" <?php selected( $settings['scheduled_report_schedule'], 'disabled' ); ?>><?php esc_html_e( 'Disabled', 'codecaste-site-activity-tracker' ); ?></option>
									<option value="daily" <?php selected( $settings['scheduled_report_schedule'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'codecaste-site-activity-tracker' ); ?></option>
									<option value="weekly" <?php selected( $settings['scheduled_report_schedule'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'codecaste-site-activity-tracker' ); ?></option>
								</select>
							</div>
							<div class="cm-field" id="cm-report-weekday-field"<?php echo 'weekly' === $settings['scheduled_report_schedule'] ? '' : ' hidden'; ?>>
								<label for="cm-report-weekday"><?php esc_html_e( 'Weekly on', 'codecaste-site-activity-tracker' ); ?></label>
								<select id="cm-report-weekday" name="settings[scheduled_report_weekday]">
									<?php foreach ( array( 1 => __( 'Monday', 'codecaste-site-activity-tracker' ), 2 => __( 'Tuesday', 'codecaste-site-activity-tracker' ), 3 => __( 'Wednesday', 'codecaste-site-activity-tracker' ), 4 => __( 'Thursday', 'codecaste-site-activity-tracker' ), 5 => __( 'Friday', 'codecaste-site-activity-tracker' ), 6 => __( 'Saturday', 'codecaste-site-activity-tracker' ), 7 => __( 'Sunday', 'codecaste-site-activity-tracker' ) ) as $weekday_value => $weekday_label ) : ?>
										<option value="<?php echo (int) $weekday_value; ?>" <?php selected( $settings['scheduled_report_weekday'], $weekday_value ); ?>><?php echo esc_html( $weekday_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
						<p class="description"><?php esc_html_e( 'Email a summary and up to 25 recent event descriptions to the notification email address. Report periods use the WordPress site timezone; event before/after values are excluded.', 'codecaste-site-activity-tracker' ); ?></p>
					</div>
				</div>
			</section>

			<div class="cm-save-bar">
				<input type="submit" name="site_activity_tracker_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Settings', 'codecaste-site-activity-tracker' ); ?>">
			</div>
		</form>
	</div>

	<div class="cm-tab-panel<?php echo 'security' === $tab ? ' is-active' : ''; ?>" data-tab-panel="security"<?php echo 'security' === $tab ? '' : ' hidden'; ?>>
		<form method="post" action="">
			<?php wp_nonce_field( 'site_activity_tracker_save_settings_nonce' ); ?>
			<input type="hidden" name="settings_tab" value="security">
			<section class="cm-card">
				<h2><?php esc_html_e( 'Security Hygiene Settings', 'codecaste-site-activity-tracker' ); ?></h2>
				<?php $cm_rotation = isset( $settings['security_hygiene']['password_rotation_days'] ) ? $settings['security_hygiene']['password_rotation_days'] : 90; ?>
				<div class="cm-field">
					<label for="cm-rotation-days"><?php esc_html_e( 'Password Rotation Threshold', 'codecaste-site-activity-tracker' ); ?></label>
					<select id="cm-rotation-days" name="settings[security_hygiene][password_rotation_days]">
						<option value="30" <?php selected( $cm_rotation, 30 ); ?>><?php esc_html_e( '30 Days', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="60" <?php selected( $cm_rotation, 60 ); ?>><?php esc_html_e( '60 Days', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="90" <?php selected( $cm_rotation, 90 ); ?>><?php esc_html_e( '90 Days (Recommended)', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="120" <?php selected( $cm_rotation, 120 ); ?>><?php esc_html_e( '120 Days', 'codecaste-site-activity-tracker' ); ?></option>
						<option value="180" <?php selected( $cm_rotation, 180 ); ?>><?php esc_html_e( '180 Days', 'codecaste-site-activity-tracker' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Administrators whose password is older than this are flagged on the Security page.', 'codecaste-site-activity-tracker' ); ?></p>
				</div>
			</section>

			<div class="cm-save-bar">
				<input type="submit" name="site_activity_tracker_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Settings', 'codecaste-site-activity-tracker' ); ?>">
			</div>
		</form>

		<section class="cm-card">
			<h2><?php esc_html_e( 'Tamper-Evident Event Integrity Verification', 'codecaste-site-activity-tracker' ); ?></h2>
			<p class="cm-card-sub"><?php esc_html_e( 'Verifies that stored event records have not been tampered with or modified directly in the database.', 'codecaste-site-activity-tracker' ); ?></p>
			<form method="post" action="">
				<?php wp_nonce_field( 'site_activity_tracker_verify_integrity_nonce' ); ?>
				<input type="submit" name="site_activity_tracker_verify_integrity" class="button" value="<?php esc_attr_e( 'Verify Event History Integrity', 'codecaste-site-activity-tracker' ); ?>">
			</form>
		</section>
	</div>
</div>
