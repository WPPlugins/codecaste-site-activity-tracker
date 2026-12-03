<?php
/**
 * WordPress core: version changes and the major auto-update setting.
 *
 * Core update FAILURES are owned by Update_Detector (single owner per event).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Core_Detector
 */
class Core_Detector extends Detector {

	/** @var string Version loaded at request start (before any in-request update). */
	private $start_version = '';

	/**
	 * @return string
	 */
	public function id() {
		return 'core_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->start_version = $this->env->core_version();

		$this->listen( '_core_updated_successfully', 'on_core_updated', 10, 1 );
		// Single-site: update_site_option() delegates to update_option(); multisite: network option hook.
		$this->listen( 'update_option_auto_update_core_major', 'on_major_option', 10, 2 );
		$this->listen( 'update_site_option_auto_update_core_major', 'on_major_site_option', 10, 3 );
	}

	/**
	 * _core_updated_successfully( string $wp_version ) - receives the NEW version.
	 *
	 * @param string $new_version New version.
	 * @return void
	 */
	public function on_core_updated( $new_version ) {
		// Validate, don't cast: a third party calling this hook with junk must not create a "version".
		if ( ! is_string( $new_version ) || ! self::looks_like_version( $new_version ) ) {
			return;
		}
		$before = '' !== $this->start_version ? $this->start_version : null;

		$this->emit(
			array(
				'event_type'   => 'core.updated',
				'object_type'  => 'core',
				'object_id'    => 'wordpress',
				'object_name'  => 'WordPress',
				'action'       => 'updated',
				'before_value' => $before,
				'after_value'  => $new_version,
				'metadata'     => array(
					'status'    => 'success',
					'reinstall' => $before === $new_version,
				),
			)
		);
	}

	/**
	 * @param string $version Candidate version string (e.g. 6.8, 6.8.1, 6.9-beta2).
	 * @return bool
	 */
	public static function looks_like_version( $version ) {
		return strlen( $version ) <= 32 && 1 === preg_match( '/^\d+(\.\d+){1,3}([\-+.][0-9A-Za-z.\-]+)?\z/', $version );
	}

	/**
	 * update_option_{$option}( $old_value, $value, $option ).
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 * @return void
	 */
	public function on_major_option( $old, $new ) {
		$this->major_changed( $old, $new );
	}

	/**
	 * update_site_option_{$option}( $option, $value, $old_value, $network_id ).
	 *
	 * @param string $option  Option name.
	 * @param mixed  $new     New value.
	 * @param mixed  $old     Old value.
	 * @return void
	 */
	public function on_major_site_option( $option, $new, $old ) {
		$this->major_changed( $old, $new );
	}

	/**
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 * @return void
	 */
	private function major_changed( $old, $new ) {
		$state = array( 'enabled', 'disabled' );
		if ( ! in_array( $new, $state, true ) || $old === $new ) {
			return;
		}
		$this->emit(
			array(
				'event_type'   => 'core.auto_update_' . $new,
				'object_type'  => 'core',
				'object_id'    => 'wordpress',
				'object_name'  => 'Major core auto-updates',
				'action'       => 'auto_update_' . $new,
				'before_value' => in_array( $old, $state, true ) ? $old : 'disabled',
				'after_value'  => $new,
				'metadata'     => array( 'option' => 'auto_update_core_major' ),
			)
		);
	}
}
