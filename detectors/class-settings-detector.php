<?php
/**
 * Selected high-impact settings (see Settings_Catalog), with readable before/after.
 *
 * Two generic option hooks are used instead of ~70 per-option hooks: one
 * isset() lookup rejects every option that is not on the list.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

use SiteActivityTracker\Event_Manager;
use SiteActivityTracker\Settings_Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Class Settings_Detector
 */
class Settings_Detector extends Detector {

	/**
	 * @return string
	 */
	public function id() {
		return 'settings_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'updated_option', 'on_updated', 10, 3 );
		$this->listen( 'added_option', 'on_added', 10, 2 );
	}

	/**
	 * updated_option( $option, $old_value, $value ).
	 *
	 * @param string $option Option.
	 * @param mixed  $old    Old value.
	 * @param mixed  $new    New value.
	 * @return void
	 */
	public function on_updated( $option, $old = null, $new = null ) {
		$this->handle( $option, $old, $new );
	}

	/**
	 * added_option( $option, $value ): the option did not exist before.
	 *
	 * @param string $option Option.
	 * @param mixed  $value  Value.
	 * @return void
	 */
	public function on_added( $option, $value = null ) {
		$this->handle( $option, null, $value );
	}

	/**
	 * @param mixed $option Option.
	 * @param mixed $old    Old.
	 * @param mixed $new    New.
	 * @return void
	 */
	private function handle( $option, $old, $new ) {
		if ( ! is_string( $option ) || ! Settings_Catalog::has( $option ) || Event_Manager::is_internal_option( $option ) || $this->env->installing() ) {
			return;
		}
		if ( in_array( $option, Security_Option_Detector::OPTIONS, true ) ) {
			return;
		}
		// With a named timezone the numeric offset is derived by WordPress: one change, one event.
		if ( 'gmt_offset' === $option && '' !== (string) get_option( 'timezone_string', '' ) ) {
			return;
		}
		$def    = Settings_Catalog::get( $option );
		$before = Settings_Catalog::describe( $option, $old, $this->env );
		$after  = Settings_Catalog::describe( $option, $new, $this->env );
		if ( $before === $after ) {
			return; // e.g. "1" vs 1: WordPress fired, but nothing a person would call a change.
		}
		$this->emit(
			array(
				'event_type'   => 'setting.changed',
				'object_type'  => 'setting',
				'object_id'    => $option,
				'object_name'  => $def['label'],
				'action'       => 'changed',
				'before_value' => $before,
				'after_value'  => $after,
				'metadata'     => array(
					'option' => $option,
					'group'  => $def['group'],
				),
			)
		);
	}
}
