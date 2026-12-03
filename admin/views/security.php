<?php
/**
 * Security Hygiene View Template.
 *
 * @package SiteActivityTracker
 */

defined( 'ABSPATH' ) || exit;

// This template is include()d inside a method, so its variables are function-local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$cm_title    = __( 'Security Hygiene', 'codecaste-site-activity-tracker' );
$cm_subtitle = __( 'Audits administrator accounts, password age, 2FA status, and access boundaries without storing sensitive data.', 'codecaste-site-activity-tracker' );
$cm_icon     = 'shield';
$cm_current  = 'site-activity-tracker-security';

$tfa      = isset( $audit['two_factor_stats'] ) ? $audit['two_factor_stats'] : array();
$tfa_cls  = ! empty( $tfa['enabled'] ) ? 'is-ok' : ( ! empty( $tfa['unknown'] ) ? 'is-muted' : 'is-warn' );
$pw_clean = empty( $audit['password_warnings'] );
?>
<div class="wrap cm-wrap">
	<?php include __DIR__ . '/partials/header.php'; ?>

	<div class="cm-stats cols-3">
		<section class="cm-stat">
			<h3 class="cm-stat-label"><?php esc_html_e( 'Administrators', 'codecaste-site-activity-tracker' ); ?></h3>
			<p class="cm-stat-value"><?php echo (int) $audit['admin_count']; ?></p>
			<p class="cm-stat-note"><?php esc_html_e( 'Total administrator accounts', 'codecaste-site-activity-tracker' ); ?></p>
		</section>

		<section class="cm-stat <?php echo $pw_clean ? 'is-ok' : 'is-high'; ?>">
			<h3 class="cm-stat-label"><?php esc_html_e( 'Password Rotation', 'codecaste-site-activity-tracker' ); ?></h3>
			<p class="cm-stat-value"><?php echo $pw_clean ? '✓' : (int) count( $audit['password_warnings'] ); ?></p>
			<p class="cm-stat-note">
				<?php
				/* translators: %d: password rotation threshold in days */
				printf( esc_html__( 'Threshold: %d days', 'codecaste-site-activity-tracker' ), (int) $rotation_days );
				?>
			</p>
		</section>

		<section class="cm-stat <?php echo esc_attr( $tfa_cls ); ?>">
			<h3 class="cm-stat-label"><?php esc_html_e( '2FA Integration', 'codecaste-site-activity-tracker' ); ?></h3>
			<p class="cm-stat-value">
				<?php
				if ( ! empty( $tfa['enabled'] ) ) {
					/* translators: %d: number of users with 2FA enabled */
					echo esc_html( sprintf( __( '✓ %d Enabled', 'codecaste-site-activity-tracker' ), (int) $tfa['enabled'] ) );
				} elseif ( ! empty( $tfa['unknown'] ) ) {
					echo esc_html__( 'Not Verifiable', 'codecaste-site-activity-tracker' );
				} else {
					echo esc_html__( 'Not Active', 'codecaste-site-activity-tracker' );
				}
				?>
			</p>
			<p class="cm-stat-note"><?php esc_html_e( 'Two-factor protection status', 'codecaste-site-activity-tracker' ); ?></p>
		</section>
	</div>

	<section class="cm-card">
		<h2><?php esc_html_e( 'Security Checklist Audit', 'codecaste-site-activity-tracker' ); ?></h2>
		<p class="cm-card-sub"><?php esc_html_e( 'Each check shows its status and what to do about it.', 'codecaste-site-activity-tracker' ); ?></p>
		<div class="cm-table-wrap">
			<table class="cm-table cm-table-stack">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Check', 'codecaste-site-activity-tracker' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'codecaste-site-activity-tracker' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details & Recommendation', 'codecaste-site-activity-tracker' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $audit['checklist'] as $check ) : ?>
						<?php
						$status_key = in_array( $check['status'], array( 'pass', 'info' ), true ) ? $check['status'] : 'fail';
						?>
						<tr>
							<td data-label="<?php echo esc_attr__( 'Check', 'codecaste-site-activity-tracker' ); ?>"><strong><?php echo esc_html( $check['title'] ); ?></strong></td>
							<td data-label="<?php echo esc_attr__( 'Status', 'codecaste-site-activity-tracker' ); ?>">
								<span class="cm-badge cm-badge-<?php echo esc_attr( $status_key ); ?> cm-badge-flush"><?php echo esc_html( strtoupper( $check['status'] ) ); ?></span>
							</td>
							<td data-label="<?php echo esc_attr__( 'Details', 'codecaste-site-activity-tracker' ); ?>"><?php echo esc_html( $check['description'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</section>

	<?php if ( ! $pw_clean ) : ?>
		<section class="cm-callout is-danger">
			<h3><?php esc_html_e( 'Password Rotation Reminders', 'codecaste-site-activity-tracker' ); ?></h3>
			<p><?php esc_html_e( 'The following administrator passwords exceed the recommended rotation interval:', 'codecaste-site-activity-tracker' ); ?></p>
			<ul class="cm-reminders">
				<?php foreach ( $audit['password_warnings'] as $warn ) : ?>
					<li>
						<span>
							<strong><?php echo esc_html( $warn['display_name'] ); ?></strong> (<?php echo esc_html( $warn['user_login'] ); ?>) —
							<?php
							/* translators: 1: number of days since reference date, 2: descriptive label of date */
							printf( esc_html__( 'Unchanged for %1$d days (%2$s).', 'codecaste-site-activity-tracker' ), (int) $warn['age_days'], esc_html( $warn['date_label'] ) );
							?>
						</span>
						<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . (int) $warn['user_id'] . '#password' ) ); ?>" class="button button-small">
							<?php esc_html_e( 'Change Password in WordPress', 'codecaste-site-activity-tracker' ); ?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endif; ?>
</div>
