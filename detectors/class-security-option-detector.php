<?php
/**
 * Selected WordPress security-related option changes.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

use SiteActivityTracker\Event_Manager;
use SiteActivityTracker\Settings_Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Class Security_Option_Detector
 */
class Security_Option_Detector extends Detector {

	const OPTIONS = array(
		'disallow_file_edit',
		'xmlrpc_enabled',
	);

	/**
	 * @return string
	 */
	public function id() {
		return 'security_option_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'updated_option', 'on_updated', 10, 3 );
		$this->listen( 'added_option', 'on_added', 10, 2 );
	}

	/**
	 * @param string $option Option.
	 * @param mixed  $old Old value.
	 * @param mixed  $new New value.
	 * @return void
	 */
	public function on_updated( $option, $old, $new ) {
		if ( $old !== $new ) {
			$this->record_option( $option, $old, $new );
		}
	}

	/**
	 * @param string $option Option.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function on_added( $option, $value ) {
		$this->record_option( $option, null, $value );
	}

	/**
	 * @param mixed $option Option key.
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 * @return void
	 */
	private function record_option( $option, $old, $new ) {
		if ( ! is_string( $option ) || ! in_array( $option, self::OPTIONS, true ) || Event_Manager::is_internal_option( $option ) ) {
			return;
		}
		$definition = Settings_Catalog::get( $option );
		$before     = null === $old ? null : Settings_Catalog::describe( $option, $old, $this->env );
		$after      = Settings_Catalog::describe( $option, $new, $this->env );
		$this->emit(
			array(
				'event_type'   => 'security.option_changed',
				'object_type'  => 'setting',
				'object_id'    => $option,
				'object_name'  => $definition ? $definition['label'] : $option,
				'action'       => 'option_changed',
				'before_value' => $before,
				'after_value'  => $after,
				'metadata'     => array( 'option' => $option ),
			)
		);
	}
}
