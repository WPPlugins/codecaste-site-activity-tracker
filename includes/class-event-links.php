<?php
/**
 * Where an event's object can be viewed. Returns RELATIVE wp-admin paths (and the
 * public URL recorded in metadata); the view turns them into escaped absolute URLs.
 * Objects that no longer exist get no link.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Links
 */
final class Event_Links {

	const SETTING_PAGES = array(
		'general'    => 'options-general.php',
		'reading'    => 'options-reading.php',
		'discussion' => 'options-discussion.php',
		'media'      => 'options-media.php',
		'permalinks' => 'options-permalink.php',
	);

	/**
	 * @param array $e Hydrated event.
	 * @return array[] Each: array( label, path|null, url|null )
	 */
	public static function for_event( array $e ) {
		$type  = $e['event_type'];
		$gone  = in_array( $e['action'], array( 'deleted' ), true );
		$id    = ctype_digit( $e['object_id'] ) ? (int) $e['object_id'] : 0;
		$meta  = $e['metadata'];
		$links = array();

		switch ( $e['object_type'] ) {
			case 'content':
				$label = isset( $meta['post_type'] ) && 'page' === $meta['post_type'] ? __( 'View Page', 'codecaste-site-activity-tracker' ) : __( 'View Post', 'codecaste-site-activity-tracker' );
				if ( ! empty( $meta['url'] ) && 'trashed' !== $e['action'] && ! $gone ) {
					$links[] = array( 'label' => $label, 'path' => null, 'url' => (string) $meta['url'] );
				}
				if ( $id && ! $gone ) {
					$links[] = array( 'label' => __( 'Edit', 'codecaste-site-activity-tracker' ), 'path' => 'post.php?post=' . $id . '&action=edit', 'url' => null );
				}
				break;
			case 'media':
				if ( $id && ! $gone ) {
					$links[] = array( 'label' => __( 'View Media', 'codecaste-site-activity-tracker' ), 'path' => 'post.php?post=' . $id . '&action=edit', 'url' => null );
				}
				break;
			case 'plugin':
				if ( 'plugin.deleted' !== $type ) {
					$slug    = isset( $meta['slug'] ) ? (string) $meta['slug'] : '';
					$links[] = array( 'label' => __( 'View Plugin', 'codecaste-site-activity-tracker' ), 'path' => 'plugins.php' . ( '' !== $slug ? '?s=' . rawurlencode( $slug ) : '' ), 'url' => null );
				}
				break;
			case 'theme':
				if ( 'theme.deleted' !== $type ) {
					$links[] = array( 'label' => __( 'View Themes', 'codecaste-site-activity-tracker' ), 'path' => 'themes.php', 'url' => null );
				}
				break;
			case 'user':
				if ( $id && 'user.deleted' !== $type ) {
					$links[] = array( 'label' => __( 'View User', 'codecaste-site-activity-tracker' ), 'path' => 'user-edit.php?user_id=' . $id, 'url' => null );
				}
				break;
			case 'menu':
				if ( $id && 'menu.deleted' !== $type ) {
					$links[] = array( 'label' => __( 'View Menu', 'codecaste-site-activity-tracker' ), 'path' => 'nav-menus.php?action=edit&menu=' . $id, 'url' => null );
				}
				break;
			case 'setting':
				$group = isset( $meta['group'] ) ? (string) $meta['group'] : '';
				if ( isset( self::SETTING_PAGES[ $group ] ) ) {
					$links[] = array( 'label' => __( 'View Setting', 'codecaste-site-activity-tracker' ), 'path' => self::SETTING_PAGES[ $group ], 'url' => null );
				}
				break;
			case 'core':
				$links[] = array( 'label' => __( 'View Updates', 'codecaste-site-activity-tracker' ), 'path' => 'update-core.php', 'url' => null );
				break;
		}
		return $links;
	}
}
