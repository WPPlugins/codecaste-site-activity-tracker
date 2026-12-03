<?php
/**
 * The curated list of high-impact options, with human-readable value formatting.
 *
 * Deliberately NOT "every option": only settings an administrator would call a
 * site-wide change. Values are normalized to readable text, never raw data.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Settings_Catalog
 */
final class Settings_Catalog {

	/**
	 * option => array( label, group, type [, map] )
	 *
	 * @return array
	 */
	public static function all() {
		static $catalog = null;
		if ( null !== $catalog ) {
			return $catalog;
		}
		$toggle  = array( 'type' => 'bool' );
		$catalog = array(
			// General.
			'blogname'                       => array( 'label' => 'Site title', 'group' => 'general', 'type' => 'text' ),
			'blogdescription'                => array( 'label' => 'Tagline', 'group' => 'general', 'type' => 'text' ),
			'siteurl'                        => array( 'label' => 'WordPress address (siteurl)', 'group' => 'general', 'type' => 'text' ),
			'home'                           => array( 'label' => 'Site address (home)', 'group' => 'general', 'type' => 'text' ),
			'admin_email'                    => array( 'label' => 'Administration email address', 'group' => 'general', 'type' => 'email' ),
			'users_can_register'             => array( 'label' => 'Anyone can register', 'group' => 'general' ) + $toggle,
			'default_role'                   => array( 'label' => 'New user default role', 'group' => 'general', 'type' => 'text' ),
			'timezone_string'                => array( 'label' => 'Timezone', 'group' => 'general', 'type' => 'text' ),
			'gmt_offset'                     => array( 'label' => 'UTC offset', 'group' => 'general', 'type' => 'offset' ),
			'WPLANG'                         => array( 'label' => 'Site language', 'group' => 'general', 'type' => 'text' ),
			// Reading.
			'show_on_front'                  => array(
				'label' => 'Homepage displays',
				'group' => 'reading',
				'type'  => 'enum',
				'map'   => array(
					'posts' => 'Your latest posts',
					'page'  => 'A static page',
				),
			),
			'page_on_front'                  => array( 'label' => 'Homepage page', 'group' => 'reading', 'type' => 'page' ),
			'page_for_posts'                 => array( 'label' => 'Posts page', 'group' => 'reading', 'type' => 'page' ),
			'posts_per_page'                 => array( 'label' => 'Blog pages show at most', 'group' => 'reading', 'type' => 'text' ),
			'blog_public'                    => array(
				'label' => 'Search engine visibility',
				'group' => 'reading',
				'type'  => 'enum',
				'map'   => array(
					'1' => 'Allow search engines to index this site',
					'0' => 'Discourage search engines from indexing this site',
				),
			),
			// Discussion.
			'default_comment_status'         => array(
				'label' => 'Default comment status',
				'group' => 'discussion',
				'type'  => 'enum',
				'map'   => array(
					'open'   => 'Open',
					'closed' => 'Closed',
				),
			),
			'comment_moderation'             => array( 'label' => 'Comments must be manually approved', 'group' => 'discussion' ) + $toggle,
			'comment_registration'           => array( 'label' => 'Users must be registered to comment', 'group' => 'discussion' ) + $toggle,
			'require_name_email'             => array( 'label' => 'Comment author must fill name and email', 'group' => 'discussion' ) + $toggle,
			'close_comments_for_old_posts'   => array( 'label' => 'Close comments on old posts', 'group' => 'discussion' ) + $toggle,
			'close_comments_days_old'        => array( 'label' => 'Close comments after (days)', 'group' => 'discussion', 'type' => 'text' ),
			'default_ping_status'            => array(
				'label' => 'Default pingback status',
				'group' => 'discussion',
				'type'  => 'enum',
				'map'   => array(
					'open'   => 'Open',
					'closed' => 'Closed',
				),
			),
			// Media.
			'thumbnail_size_w'               => array( 'label' => 'Thumbnail width', 'group' => 'media', 'type' => 'text' ),
			'thumbnail_size_h'               => array( 'label' => 'Thumbnail height', 'group' => 'media', 'type' => 'text' ),
			'medium_size_w'                  => array( 'label' => 'Medium width', 'group' => 'media', 'type' => 'text' ),
			'medium_size_h'                  => array( 'label' => 'Medium height', 'group' => 'media', 'type' => 'text' ),
			'large_size_w'                   => array( 'label' => 'Large width', 'group' => 'media', 'type' => 'text' ),
			'large_size_h'                   => array( 'label' => 'Large height', 'group' => 'media', 'type' => 'text' ),
			'uploads_use_yearmonth_folders'  => array( 'label' => 'Organize uploads into month/year folders', 'group' => 'media' ) + $toggle,
			// Permalinks.
			'permalink_structure'            => array( 'label' => 'Permalink structure', 'group' => 'permalinks', 'type' => 'permalink' ),
			'category_base'                  => array( 'label' => 'Category base', 'group' => 'permalinks', 'type' => 'text' ),
			'tag_base'                       => array( 'label' => 'Tag base', 'group' => 'permalinks', 'type' => 'text' ),
			// Security-sensitive WordPress options.
			'disallow_file_edit'             => array( 'label' => 'Plugin and theme file editing', 'group' => 'security', 'type' => 'bool' ),
			'xmlrpc_enabled'                 => array( 'label' => 'XML-RPC access', 'group' => 'security', 'type' => 'bool' ),
		);
		return $catalog;
	}

	/**
	 * @param string $option Option name.
	 * @return bool
	 */
	public static function has( $option ) {
		return is_string( $option ) && isset( self::all()[ $option ] );
	}

	/**
	 * @param string $option Option name.
	 * @return array|null
	 */
	public static function get( $option ) {
		return self::has( $option ) ? self::all()[ $option ] : null;
	}

	/**
	 * Human-readable form of a value for a catalogued option.
	 *
	 * @param string      $option Option name.
	 * @param mixed       $value  Raw value (null = option did not exist).
	 * @param Environment $env    Environment (for page titles).
	 * @return string
	 */
	public static function describe( $option, $value, Environment $env ) {
		$def = self::get( $option );
		if ( null === $value ) {
			return '(not set)';
		}
		if ( ! is_scalar( $value ) || null === $def ) {
			return is_scalar( $value ) ? (string) $value : '[complex value]';
		}
		$text = (string) $value;
		switch ( $def['type'] ) {
			case 'bool':
				return in_array( $text, array( '1', 'yes', 'on', 'true' ), true ) ? 'Enabled' : 'Disabled';
			case 'enum':
				return isset( $def['map'][ $text ] ) ? $def['map'][ $text ] : $text;
			case 'page':
				$id = (int) $text;
				if ( $id <= 0 ) {
					return '(none)';
				}
				$title = $env->post_title( $id );
				return null !== $title ? $title . ' (#' . $id . ')' : 'Page #' . $id;
			case 'email':
				return self::mask_email( $text );
			case 'permalink':
				return '' === $text ? 'Plain (?p=123)' : $text;
			case 'offset':
				return 'UTC' . ( (float) $text >= 0 ? '+' : '' ) . rtrim( rtrim( (string) (float) $text, '0' ), '.' );
			default:
				return '' === $text ? '(empty)' : $text;
		}
	}

	/**
	 * "john@example.com" => "j***@example.com". Emails are personal data; the
	 * history only needs to show THAT it changed and enough to recognise it.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function mask_email( $email ) {
		$at = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return '' === $email ? '(empty)' : '[hidden]';
		}
		return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}
}
