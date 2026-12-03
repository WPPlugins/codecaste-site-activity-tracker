<?php
/**
 * Single event view. Every dynamic value is escaped where it is printed.
 *
 * @var callable      $url
 * @var array|null    $detail
 * @var bool|null     $denied
 * @var bool|null     $missing
 * @var int           $rollback_event_id
 *
 * @package SiteActivityTracker
 */

defined( 'ABSPATH' ) || exit;

// This template is include()d inside a method, so its variables are function-local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$back = call_user_func( $url );

$cm_title    = __( 'Event Details', 'codecaste-site-activity-tracker' );
$cm_subtitle = __( 'Exactly what changed, who changed it, and when.', 'codecaste-site-activity-tracker' );
$cm_icon     = 'search';
$cm_current  = 'site-activity-tracker';
?>
<div class="wrap cm-wrap">
	<?php include __DIR__ . '/partials/header.php'; ?>

	<p><a class="cm-back" href="<?php echo esc_url( $back ); ?>">← <?php echo esc_html__( 'Back to dashboard', 'codecaste-site-activity-tracker' ); ?></a></p>

	<?php if ( ! empty( $denied ) ) : ?>
		<div class="notice notice-error inline"><p><?php echo esc_html__( 'You do not have permission to view event details.', 'codecaste-site-activity-tracker' ); ?></p></div>
	<?php elseif ( ! empty( $missing ) ) : ?>
		<div class="notice notice-warning inline"><p><?php echo esc_html__( 'This event no longer exists. It may have been removed by the retention policy.', 'codecaste-site-activity-tracker' ); ?></p></div>
	<?php else : ?>
		<section class="cm-card">
		<h2 class="cm-detail-title"><?php echo esc_html( strtoupper( $detail['title'] ) ); ?></h2>
		<p class="cm-detail-object"><?php echo esc_html( $detail['object'] ); ?></p>
		<?php if ( ! empty( $detail['anomalies'] ) ) : ?>
			<div class="cm-callout is-warning" role="status">
				<h3><?php esc_html_e( 'Review flags', 'codecaste-site-activity-tracker' ); ?></h3>
				<ul>
					<?php foreach ( $detail['anomalies'] as $anomaly ) : ?>
						<li><?php echo esc_html( $anomaly['label'] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<p><?php esc_html_e( 'These rules highlight events for human review; they do not establish that an incident occurred.', 'codecaste-site-activity-tracker' ); ?></p>
			</div>
		<?php endif; ?>

		<div class="cm-table-wrap">
		<table class="cm-table cm-detail">
			<tbody>
				<?php foreach ( $detail['rows'] as $row ) : ?>
					<tr><th scope="row"><?php echo esc_html( $row[0] ); ?></th><td><?php echo esc_html( $row[1] ); ?></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		</section>

		<?php $diff = $detail['diff']; ?>
		<?php if ( 'none' !== $diff['type'] ) : ?>
			<section class="cm-card">
			<h2><?php echo esc_html__( 'Before / After', 'codecaste-site-activity-tracker' ); ?></h2>
			<?php if ( 'scalar' === $diff['type'] ) : ?>
				<div class="cm-diff">
					<div class="cm-before"><span class="cm-diff-label"><?php echo esc_html__( 'BEFORE', 'codecaste-site-activity-tracker' ); ?></span><del><?php echo esc_html( null === $diff['before'] ? '—' : $diff['before'] ); ?></del></div>
					<div class="cm-after"><span class="cm-diff-label"><?php echo esc_html__( 'AFTER', 'codecaste-site-activity-tracker' ); ?></span><ins><?php echo esc_html( null === $diff['after'] ? '—' : $diff['after'] ); ?></ins></div>
				</div>
			<?php elseif ( 'map' === $diff['type'] ) : ?>
				<div class="cm-table-wrap"><table class="cm-diff-map">
					<thead><tr><th><?php echo esc_html__( 'Field', 'codecaste-site-activity-tracker' ); ?></th><th><?php echo esc_html__( 'Before', 'codecaste-site-activity-tracker' ); ?></th><th><?php echo esc_html__( 'After', 'codecaste-site-activity-tracker' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $diff['rows'] as $r ) : ?>
							<tr class="<?php echo $r['changed'] ? 'cm-changed' : ''; ?>">
								<td><?php echo esc_html( $r['key'] ); ?></td>
								<td><?php echo esc_html( null === $r['before'] ? '—' : $r['before'] ); ?></td>
								<td><?php echo esc_html( null === $r['after'] ? '—' : $r['after'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php else : ?>
				<div class="cm-diff cm-diff-list">
					<?php if ( $diff['reordered'] ) : ?>
						<p><?php echo esc_html__( 'Same items, different order.', 'codecaste-site-activity-tracker' ); ?></p>
					<?php endif; ?>
					<div class="cm-before"><span class="cm-diff-label"><?php echo esc_html__( 'BEFORE', 'codecaste-site-activity-tracker' ); ?></span>
						<ol><?php foreach ( $diff['before'] as $item ) : ?><li class="<?php echo in_array( $item, $diff['removed'], true ) ? 'cm-removed' : ''; ?>"><?php echo esc_html( $item ); ?></li><?php endforeach; ?></ol>
					</div>
					<div class="cm-after"><span class="cm-diff-label"><?php echo esc_html__( 'AFTER', 'codecaste-site-activity-tracker' ); ?></span>
						<ol><?php foreach ( $diff['after'] as $item ) : ?><li class="<?php echo in_array( $item, $diff['added'], true ) ? 'cm-added' : ''; ?>"><?php echo esc_html( $item ); ?></li><?php endforeach; ?></ol>
					</div>
				</div>
			<?php endif; ?>
			</section>
		<?php endif; ?>

		<?php if ( $detail['metadata'] ) : ?>
			<section class="cm-card">
			<h2><?php echo esc_html__( 'Details', 'codecaste-site-activity-tracker' ); ?></h2>
			<div class="cm-table-wrap">
			<table class="cm-table cm-meta">
				<tbody>
					<?php foreach ( $detail['metadata'] as $m ) : ?>
						<tr><th scope="row"><?php echo esc_html( $m[0] ); ?></th><td><?php echo esc_html( $m[1] ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			</section>
		<?php endif; ?>

		<?php if ( $detail['links'] || ! empty( $detail['group_id'] ) || ! empty( $rollback_event_id ) ) : ?>
		<section class="cm-card">
		<?php endif; ?>

		<?php if ( $detail['links'] ) : ?>
			<p class="cm-links">
				<?php foreach ( $detail['links'] as $link ) : ?>
					<?php $href = null !== $link['url'] ? $link['url'] : admin_url( (string) $link['path'] ); ?>
					<a class="button" href="<?php echo esc_url( $href ); ?>"><?php echo esc_html( $link['label'] ); ?></a>
				<?php endforeach; ?>
			</p>
		<?php endif; ?>

		<?php if ( ! empty( $detail['group_id'] ) ) : ?>
			<p class="description"><?php echo esc_html__( 'This event is part of a grouped change session.', 'codecaste-site-activity-tracker' ); ?></p>
		<?php endif; ?>
		<?php if ( ! empty( $rollback_event_id ) ) : ?>
			<form class="cm-rollback" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-confirm="<?php echo esc_attr__( 'Restore the previous option value? This action will be added to the activity log.', 'codecaste-site-activity-tracker' ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( \SiteActivityTracker\Admin\Rollback::ACTION ); ?>" />
				<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $rollback_event_id ); ?>" />
				<?php wp_nonce_field( \SiteActivityTracker\Admin\Rollback::NONCE_ACTION ); ?>
				<button type="submit" class="button"><?php echo esc_html__( 'Restore previous value', 'codecaste-site-activity-tracker' ); ?></button>
			</form>
		<?php endif; ?>
		<?php if ( $detail['links'] || ! empty( $detail['group_id'] ) || ! empty( $rollback_event_id ) ) : ?>
		</section>
		<?php endif; ?>
	<?php endif; ?>
</div>
