<?php
/**
 * Read-only view of the WordPress install used by detectors.
 *
 * A seam so detectors can be unit-tested without a WordPress runtime.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Interface Environment
 */
interface Environment {

	/**
	 * Fresh (uncached) plugin header data.
	 *
	 * @param string $plugin_file Basename path, e.g. "woocommerce/woocommerce.php".
	 * @return array|null array( 'name' => string, 'version' => string ) or null if unreadable.
	 */
	public function plugin_data( $plugin_file );

	/**
	 * @param string $plugin_file Plugin basename path.
	 * @return bool
	 */
	public function plugin_is_active( $plugin_file );

	/**
	 * Fresh (uncached) theme header data from style.css.
	 *
	 * @param string $stylesheet Theme directory slug.
	 * @return array|null array( 'name' => string, 'version' => string ) or null.
	 */
	public function theme_data( $stylesheet );

	/**
	 * @return string Active theme stylesheet slug.
	 */
	public function active_stylesheet();

	/**
	 * @return string WordPress version currently loaded.
	 */
	public function core_version();

	/** @return string|null Raw post title, or null if the post does not exist. */
	public function post_title( $post_id );

	/** @return string|null Permalink, or null when unavailable. */
	public function permalink( $post_id );

	/** @return string[] Post types whose changes are worth recording (before filters). */
	public function monitored_post_types();

	/** @return bool True during a classic-editor autosave request. */
	public function doing_autosave();

	/** @return bool True while WordPress is installing (options are being seeded). */
	public function installing();

	/**
	 * Credential-free view of a user.
	 *
	 * @param int|object|array $user User id, WP_User or an already-normalized array.
	 * @return array|null array( login, email, display_name, url, nicename, roles[] )
	 */
	public function user_snapshot( $user );

	/** @return string[] Current roles of a user. */
	public function user_roles( $user_id );

	/**
	 * Whether the stored password hash differs from the one in $old_user.
	 * Hashes are compared internally and NEVER returned.
	 *
	 * @param mixed $old_user User data from before the update.
	 * @param int   $user_id  User id.
	 * @return bool
	 */
	public function password_hash_changed( $old_user, $user_id );

	/**
	 * For a wp_set_password call: does the plaintext still match the OLD hash
	 * (meaning WordPress merely rehashed it)? The plaintext is used for this
	 * single comparison and is never stored or returned.
	 *
	 * @param string $plaintext Plaintext password given to wp_set_password().
	 * @param mixed  $old_user  Old user data, if WordPress supplied it.
	 * @return bool|null true = unchanged (rehash), false = really changed, null = cannot tell.
	 */
	public function password_unchanged_after_set( $plaintext, $old_user );

	/** @return array|null array( name, title, mime, parent ) for an attachment. */
	public function attachment_info( $attachment_id );

	/** @return int[] Ids of all navigation menus. */
	public function menu_ids();

	/** @return array|null array( name, items => id => array( title, parent, target ), order => id[] ) */
	public function menu_state( $menu_id );

	/** @return array|null array( menu_id, title ) for a nav_menu_item post. */
	public function menu_item_info( $post_id );

	/**
	 * Small persistent state owned by this plugin (never monitored).
	 *
	 * @param string $key     State key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function state_get( $key, $default = array() );

	/**
	 * @param string $key   State key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	public function state_set( $key, $value );
}
