<?php
/**
 * Request context: who/what is executing right now.
 *
 * Signals are read lazily at event-capture time (not at boot) because the
 * current user and REST state are not resolved yet during plugins_loaded.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Context
 */
final class Context {

	/** @var callable|null */
	private $provider;

	/** @var array */
	private $flags = array();

	/**
	 * @param callable|null $provider Returns raw signals; injectable for tests.
	 */
	public function __construct( $provider = null ) {
		$this->provider = $provider;
	}

	/**
	 * Context backed by live WordPress state.
	 *
	 * @return Context
	 */
	public static function detect() {
		return new self( array( __CLASS__, 'live_signals' ) );
	}

	/**
	 * Reads real WordPress signals.
	 *
	 * @return array
	 */
	public static function live_signals() {
		$rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() );

		return array(
			'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'cli'     => defined( 'WP_CLI' ) && WP_CLI,
			'cron'    => function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
			'ajax'    => function_exists( 'wp_doing_ajax' ) && wp_doing_ajax(),
			'rest'    => (bool) $rest,
			'admin'   => function_exists( 'is_admin' ) && is_admin(),
		);
	}

	/**
	 * Sets a request-scoped flag (for example 'auto_update').
	 *
	 * @param string $name  Flag name.
	 * @param bool   $value Value.
	 * @return void
	 */
	public function set_flag( $name, $value = true ) {
		$this->flags[ (string) $name ] = (bool) $value;
	}

	/**
	 * @param string $name Flag name.
	 * @return bool
	 */
	public function flag( $name ) {
		return ! empty( $this->flags[ $name ] );
	}

	/**
	 * Point-in-time copy of all signals.
	 *
	 * @return array
	 */
	public function snapshot() {
		$base = $this->provider ? (array) call_user_func( $this->provider ) : array();
		return array_merge(
			array(
				'user_id' => 0,
				'cli'     => false,
				'cron'    => false,
				'ajax'    => false,
				'rest'    => false,
				'admin'   => false,
			),
			$base,
			array( 'flags' => $this->flags )
		);
	}
}
