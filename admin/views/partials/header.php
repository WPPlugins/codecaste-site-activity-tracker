<?php
/**
 * Shared page header + navigation.
 *
 * Expects (set by the including view):
 *   string $cm_title    Page title.
 *   string $cm_subtitle Short description.
 *   string $cm_icon     Dashicon class suffix (e.g. "backup").
 *   string $cm_current  Slug of the current page, for the active tab.
 *
 * @package SiteActivityTracker
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$cm_nav = array(
	'site-activity-tracker'               => array( __( 'Dashboard', 'codecaste-site-activity-tracker' ), 'dashboard' ),
	'site-activity-tracker-security'      => array( __( 'Security', 'codecaste-site-activity-tracker' ), 'security' ),
);
if ( current_user_can( \SiteActivityTracker\Capabilities::SETTINGS ) ) {
	$cm_nav['site-activity-tracker-settings'] = array( __( 'Settings', 'codecaste-site-activity-tracker' ), 'settings' );
}
?>
<?php /* WordPress inserts admin notices right after .wp-header-end, so they render above the blue header instead of inside it. */ ?>
<hr class="wp-header-end cm-header-end">
<header class="cm-header">
	<div class="cm-header-main">
		<span class="cm-header-icon" aria-hidden="true"><span class="dashicons dashicons-<?php echo esc_attr( $cm_icon ); ?>"></span></span>
		<div>
			<h1><?php echo esc_html( $cm_title ); ?></h1>
			<?php if ( '' !== $cm_subtitle ) : ?>
				<p class="cm-tagline"><?php echo esc_html( $cm_subtitle ); ?></p>
			<?php endif; ?>
		</div>
	</div>
</header>
<nav class="cm-tabs" aria-label="<?php echo esc_attr__( 'Site Activity Tracker sections', 'codecaste-site-activity-tracker' ); ?>">
	<?php foreach ( $cm_nav as $cm_slug => $cm_item ) : ?>
		<a class="cm-tab<?php echo $cm_slug === $cm_current ? ' is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $cm_slug ) ); ?>"<?php echo $cm_slug === $cm_current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $cm_item[0] ); ?></a>
	<?php endforeach; ?>
</nav>
