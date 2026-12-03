<?php
/**
 * Dashboard View Template.
 *
 * @package SiteActivityTracker
 */

defined( 'ABSPATH' ) || exit;

// This template is include()d inside a method, so its variables are function-local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$cm_title    = __( 'Site Activity Tracker', 'codecaste-site-activity-tracker' );
$cm_subtitle = __( 'Know exactly what changed on your WordPress website. Something broke? Find out what changed.', 'codecaste-site-activity-tracker' );
$cm_icon     = 'backup';
$cm_current  = 'site-activity-tracker';

$high_today = isset( $today_summary['by_impact']['high'] ) ? (int) $today_summary['by_impact']['high'] : 0;
$high_week  = isset( $week_summary['by_impact']['high'] ) ? (int) $week_summary['by_impact']['high'] : 0;
$core_cnt   = isset( $week_summary['by_category']['core'] ) ? (int) $week_summary['by_category']['core'] : 0;
$plugin_cnt = isset( $week_summary['by_category']['plugin'] ) ? (int) $week_summary['by_category']['plugin'] : 0;
$theme_cnt  = isset( $week_summary['by_category']['theme'] ) ? (int) $week_summary['by_category']['theme'] : 0;
?>
<div class="wrap cm-wrap">
	<?php include __DIR__ . '/partials/header.php'; ?>

	<div class="cm-stats cols-3">
		<section class="cm-stat">
			<h3 class="cm-stat-label"><?php esc_html_e( 'Today', 'codecaste-site-activity-tracker' ); ?></h3>
			<p class="cm-stat-value"><?php echo (int) $today_summary['total']; ?> <small><?php esc_html_e( 'changes', 'codecaste-site-activity-tracker' ); ?></small></p>
			<p class="cm-stat-note">
				<?php
				/* translators: %d: number of high impact changes today */
				printf( esc_html__( '%d High Impact', 'codecaste-site-activity-tracker' ), absint( $high_today ) );
				?>
			</p>
		</section>

		<section class="cm-stat">
			<h3 class="cm-stat-label"><?php esc_html_e( 'Last 7 Days', 'codecaste-site-activity-tracker' ); ?></h3>
			<p class="cm-stat-value"><?php echo (int) $week_summary['total']; ?> <small><?php esc_html_e( 'total changes', 'codecaste-site-activity-tracker' ); ?></small></p>
			<p class="cm-stat-note">
				<?php
				/* translators: 1: number of core changes, 2: number of plugin changes, 3: number of theme changes */
				printf( esc_html__( '%1$d Core, %2$d Plugins, %3$d Themes', 'codecaste-site-activity-tracker' ), absint( $core_cnt ), absint( $plugin_cnt ), absint( $theme_cnt ) );
				?>
			</p>
		</section>

		<section class="cm-stat <?php echo $high_week > 0 ? 'is-high' : 'is-ok'; ?>">
			<h3 class="cm-stat-label"><?php esc_html_e( 'High Impact Changes', 'codecaste-site-activity-tracker' ); ?></h3>
			<p class="cm-stat-value"><?php echo (int) $high_week; ?></p>
			<p class="cm-stat-note"><?php esc_html_e( 'In the last 7 days', 'codecaste-site-activity-tracker' ); ?></p>
		</section>
	</div>

	<section class="cm-card">
		<div class="cm-card-head">
			<h2><?php esc_html_e( 'Recent Changes', 'codecaste-site-activity-tracker' ); ?></h2>
			<span class="cm-card-note"><?php esc_html_e( 'Manual changes made by people in the last 7 days', 'codecaste-site-activity-tracker' ); ?></span>
		</div>

		<?php if ( ! $groups ) : ?>
			<p class="cm-empty"><?php esc_html_e( 'No manual changes recorded in the last 7 days.', 'codecaste-site-activity-tracker' ); ?></p>
		<?php endif; ?>

		<?php foreach ( $groups as $group ) : ?>
			<section class="cm-day">
				<h3><?php echo esc_html( $group['label'] ); ?></h3>
				<ol class="cm-events cm-events-simple">
					<?php foreach ( $group['items'] as $item ) : ?>
						<li class="cm-event<?php echo '' !== $item['impact'] ? ' cm-impact-' . esc_attr( $item['impact'] ) : ''; ?>">
							<span class="cm-time"><time datetime="<?php echo esc_attr( $item['iso'] ); ?>"><?php echo esc_html( $item['time'] ); ?></time></span>
							<div class="cm-body">
								<strong class="cm-title"><?php echo esc_html( $item['title'] ); ?></strong>
								<?php if ( '' !== $item['impact'] ) : ?>
									<span class="cm-badge cm-badge-<?php echo esc_attr( $item['impact'] ); ?>"><?php echo esc_html( strtoupper( $item['impact'] ) ); ?></span>
								<?php endif; ?>
								<?php foreach ( $item['anomalies'] as $anomaly ) : ?>
									<span class="cm-badge cm-badge-warning" title="<?php echo esc_attr( $anomaly['label'] ); ?>"><?php esc_html_e( 'Review', 'codecaste-site-activity-tracker' ); ?></span>
								<?php endforeach; ?>
								<div class="cm-object"><?php echo esc_html( $item['object'] ); ?></div>
								<?php if ( '' !== $item['change'] ) : ?>
									<div class="cm-change"><?php echo esc_html( $item['change'] ); ?></div>
								<?php endif; ?>
								<div class="cm-actor"><?php echo esc_html( $item['actor'] ); ?>
									<a href="<?php echo esc_url( call_user_func( $url, array( 'event' => $item['id'] ) ) ); ?>"><?php esc_html_e( 'View Event', 'codecaste-site-activity-tracker' ); ?> →</a>
								</div>
							</div>
						</li>
					<?php endforeach; ?>
				</ol>
			</section>
		<?php endforeach; ?>

		<?php if ( $page > 1 || $has_more ) : ?>
			<p class="cm-pager">
				<?php if ( $page > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( call_user_func( $url, array( 'paged' => $page - 1 ) ) ); ?>"><?php esc_html_e( '← Newer', 'codecaste-site-activity-tracker' ); ?></a>
				<?php endif; ?>
				<?php if ( $has_more ) : ?>
					<a class="button" href="<?php echo esc_url( call_user_func( $url, array( 'paged' => $page + 1 ) ) ); ?>"><?php esc_html_e( 'Older →', 'codecaste-site-activity-tracker' ); ?></a>
				<?php endif; ?>
			</p>
		<?php endif; ?>
	</section>
</div>
