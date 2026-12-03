<?php
/**
 * Rule-based Impact Classifier for events.
 *
 * Classifies events into HIGH, MEDIUM, LOW, or INFO with clear human-readable explanations.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Impact_Classifier
 */
class Impact_Classifier {

	const LEVEL_HIGH   = 'high';
	const LEVEL_MEDIUM = 'medium';
	const LEVEL_LOW    = 'low';
	const LEVEL_INFO   = 'info';

	/**
	 * Classifies an event array.
	 *
	 * @param array $event Event array containing event_type, object_type, object_name, action, before_value, after_value, metadata, etc.
	 * @return array array( 'level' => string, 'reason' => string )
	 */
	public static function classify( array $event ) {
		$type   = isset( $event['event_type'] ) ? (string) $event['event_type'] : '';
		$name   = isset( $event['object_name'] ) ? (string) $event['object_name'] : '';
		$obj    = isset( $event['object_type'] ) ? (string) $event['object_type'] : '';
		$action = isset( $event['action'] ) ? (string) $event['action'] : '';
		$before = isset( $event['before_value'] ) ? (string) $event['before_value'] : '';
		$after  = isset( $event['after_value'] ) ? (string) $event['after_value'] : '';
		$meta   = isset( $event['metadata'] ) && is_array( $event['metadata'] ) ? $event['metadata'] : array();

		// 1. WordPress Core Updates
		if ( 0 === strpos( $type, 'core.' ) ) {
			if ( 'core.updated' === $type || 'core.auto_updated' === $type ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( 'WordPress core was updated to version %s. Core updates change fundamental site execution logic.', $after ?: 'new version' ),
				);
			}
			if ( 'core.update_failed' === $type ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => 'WordPress core update failed, which may leave the site in an inconsistent state.',
				);
			}
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'WordPress core configuration change (%s).', $action ),
			);
		}

		if ( 'security.option_changed' === $type ) {
			return array(
				'level'  => self::LEVEL_HIGH,
				'reason' => sprintf( 'Security-related site option "%s" changed.', $name ?: 'unknown option' ),
			);
		}

		// 2. High-impact Setting Changes
		if ( 'setting.changed' === $type || 'setting' === $obj ) {
			$setting_id = isset( $event['object_id'] ) ? (string) $event['object_id'] : '';
			if ( in_array( $setting_id, array( 'siteurl', 'home', 'permalink_structure', 'blog_public', 'admin_email' ), true ) ) {
				$descriptions = array(
					'siteurl'             => 'Site URL was changed. Incorrect site URL settings break site navigation and assets.',
					'home'                => 'Home URL was changed. Incorrect home URL settings break site routing and domain setup.',
					'permalink_structure' => 'Permalink structure was changed. Routing and canonical URLs across the site are altered.',
					'blog_public'         => 'Search Engine Visibility setting was changed. This directly impacts SEO indexing.',
					'admin_email'         => 'Administration email address was changed. Critical site security and recovery notices are affected.',
				);
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => isset( $descriptions[ $setting_id ] ) ? $descriptions[ $setting_id ] : sprintf( 'Critical system setting "%s" was changed.', $name ?: $setting_id ),
				);
			}
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'Site setting "%s" was changed.', $name ?: $setting_id ),
			);
		}

		// 3. User Role Changes & Admin Account Operations
		if ( 0 === strpos( $type, 'user.' ) ) {
			if ( 'user.capability_changed' === $type || 'user.app_password_created' === $type ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( 'Security-sensitive access for user "%s" changed.', $name ?: 'unknown user' ),
				);
			}
			if ( 'user.role_changed' === $type || 'role_changed' === $action ) {
				$has_admin_after  = false !== stripos( $after, 'administrator' );
				$has_admin_before = false !== stripos( $before, 'administrator' );
				if ( $has_admin_after || $has_admin_before ) {
					return array(
						'level'  => self::LEVEL_HIGH,
						'reason' => sprintf( 'Administrator role privileges modified for user "%s". User access boundaries changed.', $name ),
					);
				}
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'User roles updated for "%s" (%s → %s).', $name, $before, $after ),
				);
			}
			if ( 'user.created' === $type || 'user.deleted' === $type ) {
				$roles = isset( $meta['roles'] ) && is_array( $meta['roles'] ) ? $meta['roles'] : array();
				if ( in_array( 'administrator', $roles, true ) ) {
					return array(
						'level'  => self::LEVEL_HIGH,
						'reason' => sprintf( 'Administrator account "%s" was %s.', $name, 'user.created' === $type ? 'created' : 'deleted' ),
					);
				}
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'User account "%s" was %s.', $name, 'user.created' === $type ? 'created' : 'deleted' ),
				);
			}
			if ( 'user.password_changed' === $type ) {
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'Password changed for user account "%s".', $name ),
				);
			}
			if ( 'user.brute_force_detected' === $type ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( 'Possible brute-force login activity detected against "%s".', $name ?: 'an account' ),
				);
			}
			if ( 'user.login_failed' === $type ) {
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'Failed login attempt for "%s".', $name ?: 'unknown user' ),
				);
			}
			if ( 'user.password_reset_requested' === $type ) {
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'Password reset requested for "%s".', $name ?: 'unknown user' ),
				);
			}
			if ( 'user.login_success' === $type ) {
				return array(
					'level'  => self::LEVEL_INFO,
					'reason' => sprintf( 'Successful login for "%s".', $name ?: 'unknown user' ),
				);
			}
			if ( 'user.logged_out' === $type ) {
				return array(
					'level'  => self::LEVEL_INFO,
					'reason' => sprintf( 'User "%s" logged out.', $name ?: 'unknown user' ),
				);
			}
			return array(
				'level'  => self::LEVEL_INFO,
				'reason' => sprintf( 'User profile updated for "%s".', $name ),
			);
		}

		// 4. WooCommerce Integration Changes
		if ( 0 === strpos( $type, 'woocommerce.' ) ) {
			if ( 'woocommerce.product_deleted' === $type || 'woocommerce.price_changed' === $type ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( 'WooCommerce product price or catalog structure modified for "%s". Commerce functionality affected.', $name ),
				);
			}
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'WooCommerce product change for "%s" (%s).', $name, $action ),
			);
		}

		// 5. Active Theme Updates / Changes
		if ( 0 === strpos( $type, 'theme.' ) ) {
			if ( 'theme.activated' === $type || 'theme.updated' === $type ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( 'Active theme "%s" was %s. Theme changes alter site rendering and templates.', $name, 'theme.activated' === $type ? 'activated' : 'updated' ),
				);
			}
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'Theme change for "%s" (%s).', $name, $action ),
			);
		}

		// 6. Plugin Updates / Activations
		if ( 0 === strpos( $type, 'plugin.' ) ) {
			$is_woocommerce = false !== stripos( $name, 'woocommerce' ) || false !== stripos( (string) ( isset( $event['object_id'] ) ? $event['object_id'] : '' ), 'woocommerce' );
			if ( $is_woocommerce && ( 'plugin.updated' === $type || 'plugin.deactivated' === $type || 'plugin.activated' === $type ) ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( 'Active commerce dependency "%s" was %s. Plugin updates can affect checkout, pricing, and store functionality.', $name, $action ),
				);
			}
			if ( 'plugin.updated' === $type ) {
				// Major vs minor version check
				$is_major = self::is_major_version_jump( $before, $after );
				if ( $is_major ) {
					return array(
						'level'  => self::LEVEL_HIGH,
						'reason' => sprintf( 'Plugin "%s" underwent a major version update (%s → %s).', $name, $before, $after ),
					);
				}
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'Plugin "%s" was updated (%s → %s).', $name, $before, $after ),
				);
			}
			if ( 'plugin.activated' === $type || 'plugin.deactivated' === $type || 'plugin.deleted' === $type ) {
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'Plugin "%s" was %s.', $name, $action ),
				);
			}
			return array(
				'level'  => self::LEVEL_INFO,
				'reason' => sprintf( 'Plugin "%s" change (%s).', $name, $action ),
			);
		}

		// 7. Content Changes (Posts, Pages, CPTs)
		if ( 0 === strpos( $type, 'content.' ) ) {
			if ( 'content.deleted' === $type ) {
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'Content "%s" was deleted.', $name ),
				);
			}
			return array(
				'level'  => self::LEVEL_LOW,
				'reason' => sprintf( 'Content "%s" was %s.', $name, $action ),
			);
		}

		// 8. Media & Menu Operations
		if ( 0 === strpos( $type, 'media.' ) ) {
			return array(
				'level'  => self::LEVEL_LOW,
				'reason' => sprintf( 'Media file "%s" was %s.', $name, $action ),
			);
		}
		if ( 0 === strpos( $type, 'menu.' ) ) {
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'Navigation menu "%s" was %s.', $name, $action ),
			);
		}

		// 8b. Forms, widgets, SEO settings, server environment.
		if ( 0 === strpos( $type, 'form.' ) ) {
			if ( 'form.created' === $type || 'form.restored' === $type ) {
				return array(
					'level'  => self::LEVEL_LOW,
					'reason' => sprintf( 'Form \"%s\" was %s.', $name, $action ),
				);
			}
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'Form \"%s\" was %s. Form changes can affect enquiries and email delivery.', $name, $action ),
			);
		}
		if ( 'addon.settings_changed' === $type ) {
			$groups = \SiteActivityTracker\Integrations\Addons\Addon_Catalog::GROUPS;
			$gid    = isset( $meta['group_id'] ) && isset( $groups[ $meta['group_id'] ] ) ? $meta['group_id'] : 'general';
			$high   = isset( $meta['impact_hint'] ) && 'high' === $meta['impact_hint'];
			return array(
				'level'  => $high ? self::LEVEL_HIGH : self::LEVEL_MEDIUM,
				'reason' => sprintf( '%s changed. %s', $name ?: 'Plugin settings', $groups[ $gid ][1] ),
			);
		}
		if ( 'widget.area_changed' === $type ) {
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'Widgets in \"%s\" were changed. Widget areas show on every page that uses them.', $name ?: 'a widget area' ),
			);
		}
		if ( 'seo.settings_changed' === $type ) {
			if ( isset( $meta['affects_indexing'] ) && 'yes' === $meta['affects_indexing'] ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( '%s changed an indexing or robots setting, which can remove pages from search results.', $name ?: 'SEO settings' ),
				);
			}
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( '%s changed. SEO settings affect titles, sitemaps and how search engines see the site.', $name ?: 'SEO settings' ),
			);
		}
		if ( 'environment.php_version_changed' === $type ) {
			if ( isset( $meta['kind'] ) && 'patch' === $meta['kind'] ) {
				return array(
					'level'  => self::LEVEL_LOW,
					'reason' => sprintf( 'PHP patch release changed (%s to %s).', $before, $after ),
				);
			}
			return array(
				'level'  => self::LEVEL_HIGH,
				'reason' => sprintf( 'The server PHP version changed (%s to %s). Plugins and themes can break on a different PHP version.', $before, $after ),
			);
		}

		if ( 0 === strpos( $type, 'taxonomy.' ) || 0 === strpos( $type, 'comment.' ) || 'site_editor.changed' === $type || 'customizer.changed' === $type || 0 === strpos( $type, 'cron.' ) || 'user.meta_changed' === $type || 'user.app_password_deleted' === $type ) {
			return array(
				'level'  => self::LEVEL_MEDIUM,
				'reason' => sprintf( 'Site configuration or content object "%s" was %s.', $name ?: $obj, $action ),
			);
		}

		// 9. File integrity.
		if ( 0 === strpos( $type, 'file.' ) ) {
			if ( in_array( $type, array( 'file.core_modified', 'file.unknown_php_detected', 'file.config_changed' ), true ) ) {
				return array(
					'level'  => self::LEVEL_HIGH,
					'reason' => sprintf( 'A protected site file "%s" was modified or newly discovered.', $name ),
				);
			}
			if ( 'file.editor_changed' === $type ) {
				return array(
					'level'  => self::LEVEL_MEDIUM,
					'reason' => sprintf( 'PHP file "%s" changed since the last integrity scan.', $name ),
				);
			}
		}

		return array(
			'level'  => self::LEVEL_INFO,
			'reason' => sprintf( 'System event %s on %s.', $action, $name ?: $obj ),
		);
	}

	/**
	 * Checks if version bump is a major version jump.
	 *
	 * @param string $v1 Version before.
	 * @param string $v2 Version after.
	 * @return bool
	 */
	private static function is_major_version_jump( $v1, $v2 ) {
		if ( ! $v1 || ! $v2 ) {
			return false;
		}
		$p1 = explode( '.', trim( $v1, 'vV' ) );
		$p2 = explode( '.', trim( $v2, 'vV' ) );
		return isset( $p1[0], $p2[0] ) && $p1[0] !== $p2[0];
	}
}
