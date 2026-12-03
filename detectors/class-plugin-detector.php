<?php
/**
 * Plugin lifecycle: activated, deactivated, deleted, auto-update toggles.
 *
 * Installs and updates are owned by Update_Detector (upgrader-driven).
 * Activation/deactivation while the SAME plugin is being updated is suppressed:
 * it is a side effect of the update, not an independent change.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Plugin_Detector
 */
class Plugin_Detector extends Detector {

	/** @var array Plugin file => array( name, version ) captured just before deletion. */
	private $deleting = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'plugin_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'activated_plugin', 'on_activated', 10, 2 );
		$this->listen( 'deactivated_plugin', 'on_deactivated', 10, 2 );
		$this->listen( 'delete_plugin', 'on_before_delete', 10, 1 );
		$this->listen( 'deleted_plugin', 'on_deleted', 10, 2 );
		$auto_plugins_option = 'auto_update_' . 'plugins';
		$this->listen( 'update_option_' . $auto_plugins_option, 'on_auto_update_option', 10, 2 );
		$this->listen( 'update_site_option_' . $auto_plugins_option, 'on_auto_update_site_option', 10, 3 );
	}

	/**
	 * @param string $plugin       Plugin file.
	 * @param bool   $network_wide Network activated.
	 * @return void
	 */
	public function on_activated( $plugin, $network_wide = false ) {
		$this->lifecycle( 'activated', $plugin, array( 'network_wide' => (bool) $network_wide ) );
	}

	/**
	 * @param string $plugin               Plugin file.
	 * @param bool   $network_deactivating Network deactivated.
	 * @return void
	 */
	public function on_deactivated( $plugin, $network_deactivating = false ) {
		$this->lifecycle( 'deactivated', $plugin, array( 'network_wide' => (bool) $network_deactivating ) );
	}

	/**
	 * delete_plugin( $plugin_file ) fires BEFORE deletion: the last chance to read name/version.
	 *
	 * @param string $plugin_file Plugin file.
	 * @return void
	 */
	public function on_before_delete( $plugin_file ) {
		if ( ! self::valid_plugin_file( $plugin_file ) ) {
			return;
		}
		$data = $this->env->plugin_data( $plugin_file );
		if ( $data ) {
			$this->deleting[ $plugin_file ] = $data;
		}
	}

	/**
	 * deleted_plugin( $plugin_file, $deleted ).
	 *
	 * @param string $plugin_file Plugin file.
	 * @param bool   $deleted     Whether deletion succeeded.
	 * @return void
	 */
	public function on_deleted( $plugin_file, $deleted = true ) {
		if ( true !== $deleted || ! self::valid_plugin_file( $plugin_file ) ) {
			return;
		}
		$known = isset( $this->deleting[ $plugin_file ] ) ? $this->deleting[ $plugin_file ] : null;
		$this->emit(
			array(
				'event_type'   => 'plugin.deleted',
				'object_type'  => 'plugin',
				'object_id'    => $plugin_file,
				'object_name'  => $known ? $known['name'] : $plugin_file,
				'action'       => 'deleted',
				'before_value' => $known ? $known['version'] : null,
				'metadata'     => array( 'slug' => self::plugin_slug( $plugin_file ) ),
			)
		);
	}

	/**
	 * update_option_{$option}( $old_value, $value, $option ).
	 *
	 * @param mixed $old Old list.
	 * @param mixed $new New list.
	 * @return void
	 */
	public function on_auto_update_option( $old, $new ) {
		$this->auto_update_changed( $old, $new );
	}

	/**
	 * update_site_option_{$option}( $option, $value, $old_value, $network_id ).
	 *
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
		foreach ( $diff['enabled'] as $file ) {
			$this->toggle( $file, 'enabled' );
		}
		foreach ( $diff['disabled'] as $file ) {
			// WordPress prunes deleted plugins from this list; that is not a user decision.
			if ( null === $this->env->plugin_data( $file ) ) {
				continue;
			}
			$this->toggle( $file, 'disabled' );
		}
	}

	/**
	 * @param string $file  Plugin file.
	 * @param string $state enabled|disabled.
	 * @return void
	 */
	private function toggle( $file, $state ) {
		if ( ! self::valid_plugin_file( $file ) ) {
			return;
		}
		$data = $this->env->plugin_data( $file );
		$this->emit(
			array(
				'event_type'   => 'plugin.auto_update_' . $state,
				'object_type'  => 'plugin',
				'object_id'    => $file,
				'object_name'  => $data ? $data['name'] : $file,
				'action'       => 'auto_update_' . $state,
				'before_value' => 'enabled' === $state ? 'disabled' : 'enabled',
				'after_value'  => $state,
				'metadata'     => array( 'slug' => self::plugin_slug( $file ) ),
			)
		);
	}

	/**
	 * @param string $action   activated|deactivated.
	 * @param string $plugin   Plugin file.
	 * @param array  $metadata Extra metadata.
	 * @return void
	 */
	private function lifecycle( $action, $plugin, array $metadata ) {
		if ( ! self::valid_plugin_file( $plugin ) ) {
			return;
		}
		// Side effect of an update of this same plugin, not an independent change.
		if ( $this->context->flag( 'updating:plugin:' . $plugin ) ) {
			return;
		}
		$data                = $this->env->plugin_data( $plugin );
		$metadata['slug']    = self::plugin_slug( $plugin );
		$this->emit(
			array(
				'event_type'   => 'plugin.' . $action,
				'object_type'  => 'plugin',
				'object_id'    => $plugin,
				'object_name'  => $data ? $data['name'] : $plugin,
				'action'       => $action,
				'before_value' => 'activated' === $action ? 'inactive' : 'active',
				'after_value'  => 'activated' === $action ? 'active' : 'inactive',
				'metadata'     => array_merge( $metadata, $data ? array( 'version' => $data['version'] ) : array() ),
			)
		);
	}
}
