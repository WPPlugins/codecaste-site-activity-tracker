<?php
/**
 * Live WordPress implementation of Environment.
 *
 * Reads plugin/theme headers straight from disk. WP_Theme and get_plugins()
 * cache aggressively, which would return the OLD version right after an update.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Wp_Environment
 */
class Wp_Environment implements Environment {

	/**
	 * @return void
	 */
	private function load_plugin_api() {
		if ( ! function_exists( 'get_plugin_data' ) || ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/**
	 * @param string $plugin_file Plugin basename path.
	 * @return array|null
	 */
	public function plugin_data( $plugin_file ) {
		if ( ! is_string( $plugin_file ) || '' === $plugin_file || 0 !== validate_file( $plugin_file ) ) {
			return null;
		}
		$path = Paths::plugins_dir() . '/' . $plugin_file;
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$this->load_plugin_api();
		$data    = get_plugin_data( $path, false, false );
		$version = isset( $data['Version'] ) ? (string) $data['Version'] : '';
		if ( '' === $version ) {
			return null;
		}
		return array(
			'name'    => ! empty( $data['Name'] ) ? (string) $data['Name'] : $plugin_file,
			'version' => $version,
		);
	}

	/**
	 * @param string $plugin_file Plugin basename path.
	 * @return bool
	 */
	public function plugin_is_active( $plugin_file ) {
		$this->load_plugin_api();
		return is_plugin_active( $plugin_file ) || ( is_multisite() && is_plugin_active_for_network( $plugin_file ) );
	}

	/**
	 * @param string $stylesheet Theme slug.
	 * @return array|null
	 */
	public function theme_data( $stylesheet ) {
		if ( ! is_string( $stylesheet ) || '' === $stylesheet || 0 !== validate_file( $stylesheet ) ) {
			return null;
		}
		$file = get_theme_root( $stylesheet ) . '/' . $stylesheet . '/style.css';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data    = get_file_data(
			$file,
			array(
				'Name'    => 'Theme Name',
				'Version' => 'Version',
			),
			'theme'
		);
		$version = (string) $data['Version'];
		if ( '' === $version ) {
			return null;
		}
		return array(
			'name'    => '' !== $data['Name'] ? (string) $data['Name'] : $stylesheet,
			'version' => $version,
		);
	}

	/**
	 * @return string
	 */
	public function active_stylesheet() {
		return (string) get_stylesheet();
	}

	/**
	 * @return string
	 */
	public function core_version() {
		if ( function_exists( 'wp_get_wp_version' ) ) {
			return (string) wp_get_wp_version();
		}
		return isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
	}

	/**
	 * @param int $post_id Post id.
	 * @return string|null
	 */
	public function post_title( $post_id ) {
		$title = get_post_field( 'post_title', (int) $post_id );
		return is_string( $title ) && '' !== $title ? $title : null;
	}

	/**
	 * @param int $post_id Post id.
	 * @return string|null
	 */
	public function permalink( $post_id ) {
		$url = get_permalink( (int) $post_id );
		return is_string( $url ) ? $url : null;
	}

	/**
	 * @return string[]
	 */
	public function monitored_post_types() {
		$public = array_diff( array_values( get_post_types( array( 'public' => true ) ) ), array( 'attachment' ) );
		// Block/site-editor entities and Additional CSS: changes here can alter the whole site.
		$extra = array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'custom_css' );
		// Non-public types that still change what customers see or pay: WooCommerce coupons, Elementor templates.
		$extra = array_merge( $extra, array( 'shop_coupon', 'elementor_library' ) );
		$types = array_values( array_unique( array_merge( $public, $extra ) ) );
		$types = apply_filters( 'site_activity_tracker_monitored_post_types', $types );
		return is_array( $types ) ? array_values( array_filter( $types, 'is_string' ) ) : array();
	}

	/**
	 * @return bool
	 */
	public function doing_autosave() {
		return defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE;
	}

	/**
	 * @return bool
	 */
	public function installing() {
		return function_exists( 'wp_installing' ) && wp_installing();
	}

	/**
	 * @param int|object|array $user User.
	 * @return array|null
	 */
	public function user_snapshot( $user ) {
		if ( is_array( $user ) ) {
			return $user;
		}
		if ( is_int( $user ) || ( is_string( $user ) && ctype_digit( $user ) ) ) {
			$user = get_userdata( (int) $user );
		}
		if ( ! is_object( $user ) || empty( $user->user_login ) ) {
			return null;
		}
		return array(
			'login'        => (string) $user->user_login,
			'email'        => (string) $user->user_email,
			'display_name' => (string) $user->display_name,
			'url'          => (string) $user->user_url,
			'nicename'     => (string) $user->user_nicename,
			'roles'        => isset( $user->roles ) ? array_values( (array) $user->roles ) : array(),
		);
	}

	/**
	 * @param int $user_id User id.
	 * @return string[]
	 */
	public function user_roles( $user_id ) {
		$user = get_userdata( (int) $user_id );
		return $user && isset( $user->roles ) ? array_values( (array) $user->roles ) : array();
	}

	/**
	 * Reads the CURRENT hash straight from the database (user caches may still be stale
	 * inside profile_update) and compares it to the old one. Only a boolean leaves here.
	 *
	 * @param mixed $old_user Old user data.
	 * @param int   $user_id  User id.
	 * @return bool
	 */
	public function password_hash_changed( $old_user, $user_id ) {
		global $wpdb;
		if ( ! is_object( $old_user ) || empty( $old_user->user_pass ) ) {
			return false;
		}
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT user_pass FROM {$wpdb->users} WHERE ID = %d", (int) $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_string( $current ) && '' !== $current && ! hash_equals( (string) $old_user->user_pass, $current );
	}

	/**
	 * @param string $plaintext Plaintext password (used once, never stored).
	 * @param mixed  $old_user  Old user data (WordPress 6.7+ only).
	 * @return bool|null
	 */
	public function password_unchanged_after_set( $plaintext, $old_user ) {
		if ( ! is_object( $old_user ) || empty( $old_user->user_pass ) || ! function_exists( 'wp_check_password' ) ) {
			return null;
		}
		// No user id on purpose: with an id, legacy-hash handling would call wp_set_password() again.
		return (bool) wp_check_password( (string) $plaintext, (string) $old_user->user_pass );
	}

	/**
	 * @param int $attachment_id Attachment id.
	 * @return array|null
	 */
	public function attachment_info( $attachment_id ) {
		$post = get_post( (int) $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return null;
		}
		$file = get_attached_file( $post->ID );
		return array(
			'name'   => $file ? wp_basename( $file ) : (string) $post->post_title,
			'title'  => (string) $post->post_title,
			'mime'   => (string) $post->post_mime_type,
			'parent' => (int) $post->post_parent,
		);
	}

	/**
	 * @return int[]
	 */
	public function menu_ids() {
		$menus = wp_get_nav_menus();
		return is_array( $menus ) ? array_map( 'intval', wp_list_pluck( $menus, 'term_id' ) ) : array();
	}

	/**
	 * @param int $menu_id Menu id.
	 * @return array|null
	 */
	public function menu_state( $menu_id ) {
		$menu = wp_get_nav_menu_object( (int) $menu_id );
		if ( ! $menu ) {
			return null;
		}
		$items = wp_get_nav_menu_items( (int) $menu_id, array( 'update_post_term_cache' => false ) );
		$items = is_array( $items ) ? array_slice( $items, 0, 500 ) : array();
		usort(
			$items,
			static function ( $a, $b ) {
				return (int) $a->menu_order - (int) $b->menu_order;
			}
		);
		$state = array(
			'name'  => (string) $menu->name,
			'items' => array(),
			'order' => array(),
		);
		foreach ( $items as $item ) {
			$id                    = (int) $item->db_id;
			$state['items'][ $id ] = array(
				'title'  => (string) $item->title,
				'parent' => (int) $item->menu_item_parent,
				'target' => 'custom' === $item->object ? 'url:' . $item->url : $item->type . ':' . $item->object . ':' . $item->object_id,
			);
			$state['order'][]      = $id;
		}
		return $state;
	}

	/**
	 * @param int $post_id nav_menu_item post id.
	 * @return array|null
	 */
	public function menu_item_info( $post_id ) {
		if ( 'nav_menu_item' !== get_post_type( (int) $post_id ) ) {
			return null;
		}
		$terms = wp_get_object_terms( (int) $post_id, 'nav_menu', array( 'fields' => 'ids' ) );
		return array(
			'menu_id' => is_array( $terms ) && $terms ? (int) $terms[0] : 0,
			'title'   => (string) get_post_field( 'post_title', (int) $post_id ),
		);
	}

	/**
	 * @param string $key     State key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function state_get( $key, $default = array() ) {
		$all = get_option( 'site_activity_tracker_state', array() );
		return is_array( $all ) && array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * @param string $key   State key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	public function state_set( $key, $value ) {
		$all = get_option( 'site_activity_tracker_state', array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $key ] = $value;
		update_option( 'site_activity_tracker_state', $all, false ); // Internal option (site_activity_tracker_ prefix): never monitored.
	}
}
