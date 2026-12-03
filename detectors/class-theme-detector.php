<?php
/**
 * Theme lifecycle: activated, deleted, auto-update toggles.
 *
 * Installs and updates are owned by Update_Detector (upgrader-driven).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Theme_Detector
 */
class Theme_Detector extends Detector {

	/** @var array Stylesheet => array( name, version ) captured just before deletion. */
	private $deleting = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'theme_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'switch_theme', 'on_switch', 10, 3 );
		$this->listen( 'delete_theme', 'on_before_delete', 10, 1 );
		$this->listen( 'deleted_theme', 'on_deleted', 10, 2 );
		$this->listen( 'update_option_auto_update_themes', 'on_auto_update_option', 10, 2 );
		$this->listen( 'update_site_option_auto_update_themes', 'on_auto_update_site_option', 10, 3 );
	}

	/**
	 * switch_theme( string $new_name, WP_Theme $new_theme, WP_Theme $old_theme ).
	 *
	 * @param string $new_name  New theme name.
	 * @param object $new_theme New WP_Theme.
	 * @param object $old_theme Old WP_Theme.
	 * @return void
	 */
	public function on_switch( $new_name, $new_theme = null, $old_theme = null ) {
		$slug = is_object( $new_theme ) && method_exists( $new_theme, 'get_stylesheet' ) ? $new_theme->get_stylesheet() : '';
		if ( ! self::valid_theme_slug( $slug ) ) {
			return;
		}
		$old_name    = is_object( $old_theme ) && method_exists( $old_theme, 'get' ) ? (string) $old_theme->get( 'Name' ) : '';
		$old_slug    = is_object( $old_theme ) && method_exists( $old_theme, 'get_stylesheet' ) ? (string) $old_theme->get_stylesheet() : '';
		$old_version = is_object( $old_theme ) && method_exists( $old_theme, 'get' ) ? (string) $old_theme->get( 'Version' ) : '';
		$new_version = is_object( $new_theme ) && method_exists( $new_theme, 'get' ) ? (string) $new_theme->get( 'Version' ) : '';

		$this->emit(
			array(
				'event_type'   => 'theme.activated',
				'object_type'  => 'theme',
				'object_id'    => $slug,
				'object_name'  => (string) $new_name,
				'action'       => 'activated',
				'before_value' => '' !== $old_name ? $old_name : null,
				'after_value'  => (string) $new_name,
				'metadata'     => array(
					'previous_theme'   => $old_slug,
					'previous_version' => $old_version,
					'version'          => $new_version,
				),
			)
		);
	}

	/**
	 * delete_theme( $stylesheet ) fires BEFORE deletion.
	 *
	 * @param string $stylesheet Theme slug.
	 * @return void
	 */
	public function on_before_delete( $stylesheet ) {
		if ( ! self::valid_theme_slug( $stylesheet ) ) {
			return;
		}
		$data = $this->env->theme_data( $stylesheet );
		if ( $data ) {
			$this->deleting[ $stylesheet ] = $data;
		}
	}

	/**
	 * deleted_theme( $stylesheet, $deleted ).
	 *
	 * @param string $stylesheet Theme slug.
	 * @param bool   $deleted    Whether deletion succeeded.
	 * @return void
	 */
	public function on_deleted( $stylesheet, $deleted = true ) {
		if ( true !== $deleted || ! self::valid_theme_slug( $stylesheet ) ) {
			return;
		}
		$known = isset( $this->deleting[ $stylesheet ] ) ? $this->deleting[ $stylesheet ] : null;
		$this->emit(
			array(
				'event_type'   => 'theme.deleted',
				'object_type'  => 'theme',
				'object_id'    => $stylesheet,
				'object_name'  => $known ? $known['name'] : $stylesheet,
				'action'       => 'deleted',
				'before_value' => $known ? $known['version'] : null,
			)
		);
	}

	/**
	 * @param mixed $old Old list.
	 * @param mixed $new New list.
	 * @return void
	 */
	public function on_auto_update_option( $old, $new ) {
		$this->auto_update_changed( $old, $new );
	}

	/**
	 * @param string $option Option name.
	 * @param mixed  $new    New list.
	 * @param mixed  $old    Old list.
	 * @return void
	 */
	public function on_auto_update_site_option( $option, $new, $old ) {
		$this->auto_update_changed( $old, $new );
	}

	/**
	 * @param mixed $old Old list.
	 * @param mixed $new New list.
	 * @return void
	 */
	private function auto_update_changed( $old, $new ) {
		$diff = self::diff_lists( $old, $new );
		foreach ( $diff['enabled'] as $slug ) {
			$this->toggle( $slug, 'enabled' );
		}
		foreach ( $diff['disabled'] as $slug ) {
			if ( null === $this->env->theme_data( $slug ) ) {
				continue; // Pruned because the theme was deleted, not a user decision.
			}
			$this->toggle( $slug, 'disabled' );
		}
	}

	/**
	 * @param string $slug  Theme slug.
	 * @param string $state enabled|disabled.
	 * @return void
	 */
	private function toggle( $slug, $state ) {
		if ( ! self::valid_theme_slug( $slug ) ) {
			return;
		}
		$data = $this->env->theme_data( $slug );
		$this->emit(
			array(
				'event_type'   => 'theme.auto_update_' . $state,
				'object_type'  => 'theme',
				'object_id'    => $slug,
				'object_name'  => $data ? $data['name'] : $slug,
				'action'       => 'auto_update_' . $state,
				'before_value' => 'enabled' === $state ? 'disabled' : 'enabled',
				'after_value'  => $state,
			)
		);
	}
}
