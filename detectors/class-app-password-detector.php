<?php
/**
 * Application-password lifecycle events; never records credentials.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class App_Password_Detector
 */
class App_Password_Detector extends Detector {

	/**
	 * @return string
	 */
	public function id() {
		return 'app_password_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'wp_create_application_password', 'on_created', 10, 4 );
		$this->listen( 'wp_delete_application_password', 'on_deleted', 10, 2 );
		$this->listen( 'wp_delete_all_application_passwords', 'on_all_deleted', 10, 1 );
	}

	/**
	 * @param int    $user_id User id.
	 * @param mixed  $new_item New password record.
	 * @param mixed  $item Password record.
	 * @param string $password Plaintext password (deliberately ignored).
	 * @return void
	 */
	public function on_created( $user_id, $new_item, $item = null, $password = '' ) {
		unset( $item, $password );
		$this->record( 'user.app_password_created', 'created', $user_id, $new_item );
	}

	/**
	 * @param int   $user_id User id.
	 * @param mixed $item Password record.
	 * @return void
	 */
	public function on_deleted( $user_id, $item ) {
		$this->record( 'user.app_password_deleted', 'deleted', $user_id, $item );
	}

	/**
	 * @param int $user_id User id.
	 * @return void
	 */
	public function on_all_deleted( $user_id ) {
		$this->record( 'user.app_password_deleted', 'deleted_all', $user_id, array( 'name' => 'All application passwords' ) );
	}

	/**
	 * @param string $type Event type.
	 * @param string $action Action.
	 * @param mixed  $user_id User id.
	 * @param mixed  $item Password metadata.
	 * @return void
	 */
	private function record( $type, $action, $user_id, $item ) {
		$id = self::to_id( $user_id );
		if ( $id <= 0 ) {
			return;
		}
		$snapshot = $this->env->user_snapshot( $id );
		$name     = $snapshot ? $snapshot['login'] : '#' . $id;
		$app_name = is_array( $item ) && isset( $item['name'] ) && is_string( $item['name'] ) ? $item['name'] : '';
		$meta     = array( 'target_user_id' => $id );
		if ( '' !== $app_name ) {
			$meta['application_name'] = $app_name;
		}
		$raw      = array(
			'event_type'  => $type,
			'object_type' => 'user',
			'object_id'   => (string) $id,
			'object_name' => $name,
			'action'      => $action,
			'metadata'    => $meta,
		);
		$this->emit( $raw );
	}
}
