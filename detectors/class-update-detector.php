<?php
/**
 * Upgrader-driven events: plugin/theme installed, updated, update failed; core update failed.
 *
 * Design rules (from the verified hook behaviour):
 *  - upgrader_process_complete can fire even when an install failed and bulk lists
 *    contain every REQUESTED item, so success is never assumed from that hook. An
 *    update is reported only when the version on disk changed since upgrader_pre_install.
 *  - Failures come from upgrader_install_package_result (WP_Error) and from
 *    automatic_updates_complete (success is strictly result === true).
 *  - Anything still pending at shutdown is reported as a LOW-confidence failure
 *    with the reason spelled out, never as a certain one.
 *  - While an item is updating, a context flag lets Plugin_Detector suppress the
 *    activate/deactivate side effects of that same item.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Update_Detector
 */
class Update_Detector extends Detector {

	/** @var array "type:id" => array( before, name, was_active, started, done ) */
	private $pending = array();

	/** @var array "type:id" => true for items WordPress announced via pre_auto_update. */
	private $auto_items = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'update_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		// Priority 1 so the OLD version is read before deactivate_plugin_before_upgrade (10) runs.
		$this->intercept( 'upgrader_pre_install', 'on_pre_install', 1, 2 );
		$this->intercept( 'upgrader_install_package_result', 'on_install_package_result', 10, 2 );
		$this->listen( 'upgrader_process_complete', 'on_process_complete', 10, 2 );
		$this->listen( 'pre_auto_update', 'on_pre_auto_update', 10, 3 );
		$this->listen( 'automatic_updates_complete', 'on_automatic_updates_complete', 10, 1 );
		// Before the Event_Manager flush (PHP_INT_MAX) so sweep events are still stored.
		$this->listen( 'shutdown', 'on_shutdown', 9999, 0 );
	}

	/**
	 * upgrader_pre_install( $response, $hook_extra ): snapshot the version before it changes.
	 *
	 * @param mixed $response   Filter value (untouched).
	 * @param mixed $hook_extra Upgrader context.
	 * @return void
	 */
	public function on_pre_install( $response, $hook_extra = array() ) {
		if ( is_wp_error( $response ) ) {
			return;
		}
		foreach ( $this->items( $hook_extra ) as $item ) {
			if ( 'update' !== $item['action'] || 'core' === $item['type'] ) {
				continue;
			}
			$key  = $item['type'] . ':' . $item['id'];
			$info = $this->read( $item['type'], $item['id'] );

			$this->pending[ $key ] = array(
				'before'     => $info ? $info['version'] : null,
				'name'       => $info ? $info['name'] : $item['id'],
				'was_active' => $this->is_active( $item['type'], $item['id'] ),
				'started'    => time(),
				'done'       => false,
			);
			$this->context->set_flag( 'updating:' . $key, true );
		}
	}

	/**
	 * upgrader_install_package_result( $result, $hook_extra ): the primary manual-failure signal.
	 *
	 * @param mixed $result     array|WP_Error.
	 * @param mixed $hook_extra Upgrader context.
	 * @return void
	 */
	public function on_install_package_result( $result, $hook_extra = array() ) {
		if ( ! is_wp_error( $result ) ) {
			return;
		}
		foreach ( $this->items( $hook_extra ) as $item ) {
			if ( 'update' !== $item['action'] ) {
				continue;
			}
			$key = $item['type'] . ':' . $item['id'];
			if ( 'core' === $item['type'] ) {
				$this->fail( 'core', 'wordpress', 'WordPress', $this->env->core_version(), 'install_package', 'high', $result );
				continue;
			}
			if ( isset( $this->pending[ $key ] ) && $this->pending[ $key ]['done'] ) {
				continue;
			}
			$this->fail_item( $item['type'], $item['id'], 'install_package', 'high', $result, '' );
		}
	}

	/**
	 * upgrader_process_complete( $upgrader, $hook_extra ).
	 *
	 * @param object $upgrader   WP_Upgrader instance.
	 * @param mixed  $hook_extra Upgrader context.
	 * @return void
	 */
	public function on_process_complete( $upgrader, $hook_extra = array() ) {
		$extra  = is_array( $hook_extra ) ? $hook_extra : array();
		$action = isset( $extra['action'] ) ? $extra['action'] : 'update';

		if ( 'install' === $action ) {
			$this->handle_install( $upgrader, isset( $extra['type'] ) ? $extra['type'] : '' );
			return;
		}
		if ( 'update' !== $action ) {
			return;
		}

		foreach ( $this->items( $extra ) as $item ) {
			if ( 'core' === $item['type'] ) {
				continue;
			}
			$key = $item['type'] . ':' . $item['id'];
			// No snapshot means pre-install was never reached: we cannot prove anything. Say nothing.
			if ( ! isset( $this->pending[ $key ] ) || $this->pending[ $key ]['done'] ) {
				continue;
			}
			$pending = $this->pending[ $key ];
			$after   = $this->read( $item['type'], $item['id'] );

			if ( null === $pending['before'] ) {
				$this->finish( $key );
				continue; // Old version unknown: cannot state before/after truthfully.
			}
			if ( $after && $after['version'] !== $pending['before'] ) {
				$this->succeed( $item['type'], $item['id'], $pending, $after );
			} else {
				$this->fail_item(
					$item['type'],
					$item['id'],
					'process_complete',
					'medium',
					null,
					$after ? 'Update run finished but the installed version did not change.' : 'Update run finished but the item could not be read afterwards.'
				);
			}
			$this->finish( $key );
		}
	}

	/**
	 * pre_auto_update( $type, $item, $context ).
	 *
	 * @param string $type    core|theme|plugin|translation.
	 * @param mixed  $item    Update offer (object or array).
	 * @param string $context Filesystem context.
	 * @return void
	 */
	public function on_pre_auto_update( $type, $item = null, $context = '' ) {
		if ( ! in_array( $type, array( 'core', 'plugin', 'theme' ), true ) ) {
			return;
		}
		$this->context->set_flag( 'auto_update', true );
		$id = 'core' === $type ? 'wordpress' : self::prop( $item, $type );
		if ( is_string( $id ) && '' !== $id ) {
			$this->auto_items[ $type . ':' . $id ] = true;
		}
	}

	/**
	 * automatic_updates_complete( $update_results ): reports failures, including ones
	 * that never reached the install stage (for example a failed download).
	 *
	 * @param mixed $results Keyed by type; entries are objects with item/result/name/messages.
	 * @return void
	 */
	public function on_automatic_updates_complete( $results ) {
		$this->context->set_flag( 'auto_update', false );
		if ( ! is_array( $results ) ) {
			return;
		}
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			if ( empty( $results[ $type ] ) || ! is_array( $results[ $type ] ) ) {
				continue;
			}
			foreach ( $results[ $type ] as $entry ) {
				$id     = self::prop( self::prop( $entry, 'item' ), $type );
				$result = self::prop( $entry, 'result' );
				$valid  = 'plugin' === $type ? self::valid_plugin_file( $id ) : self::valid_theme_slug( $id );
				if ( ! $valid || true === $result ) {
					continue; // Success is reported by the upgrader path.
				}
				$key = $type . ':' . $id;
				if ( isset( $this->pending[ $key ] ) && $this->pending[ $key ]['done'] ) {
					continue; // Already reported.
				}
				$is_error = is_wp_error( $result );
				$this->auto_items[ $key ] = true;
				$this->fail_item( $type, $id, 'automatic_update', $is_error ? 'high' : 'medium', $is_error ? $result : null, $is_error ? '' : 'Automatic update result was not successful.' );
			}
		}
		if ( ! empty( $results['core'][0] ) ) {
			$result = self::prop( $results['core'][0], 'result' );
			if ( is_wp_error( $result ) ) {
				$this->auto_items['core:wordpress'] = true;
				$this->fail( 'core', 'wordpress', 'WordPress', $this->env->core_version(), 'automatic_update', 'high', $result );
			}
		}
	}

	/**
	 * Anything that started but never completed or failed explicitly.
	 *
	 * @return void
	 */
	public function on_shutdown() {
		foreach ( array_keys( $this->pending ) as $key ) {
			if ( $this->pending[ $key ]['done'] ) {
				continue;
			}
			list( $type, $id ) = explode( ':', $key, 2 );
			$this->fail_item( $type, $id, 'shutdown_sweep', 'low', null, 'Install started but no completion was observed in this request (timeout, fatal error or aborted request).' );
			$this->finish( $key );
		}
	}

	/**
	 * Install events: the upgrader knows what it just installed.
	 *
	 * @param object $upgrader Upgrader.
	 * @param string $type     plugin|theme.
	 * @return void
	 */
	private function handle_install( $upgrader, $type ) {
		if ( 'plugin' === $type && is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) ) {
			$file = $upgrader->plugin_info();
			$data = self::valid_plugin_file( $file ) ? $this->env->plugin_data( $file ) : null;
			if ( $data ) {
				$this->emit( $this->base( 'plugin', $file, $data['name'], 'installed', null, $data['version'], array( 'status' => 'success' ) ) );
			}
		} elseif ( 'theme' === $type && is_object( $upgrader ) && method_exists( $upgrader, 'theme_info' ) ) {
			$theme = $upgrader->theme_info();
			$slug  = is_object( $theme ) && method_exists( $theme, 'get_stylesheet' ) ? $theme->get_stylesheet() : '';
			$data  = self::valid_theme_slug( $slug ) ? $this->env->theme_data( $slug ) : null;
			if ( $data ) {
				$this->emit( $this->base( 'theme', $slug, $data['name'], 'installed', null, $data['version'], array( 'status' => 'success' ) ) );
			}
		}
	}

	/**
	 * @param string $type    plugin|theme.
	 * @param string $id      Item id.
	 * @param array  $pending Snapshot taken at pre-install.
	 * @param array  $after   Fresh data.
	 * @return void
	 */
	private function succeed( $type, $id, array $pending, array $after ) {
		$meta = array(
			'status'        => 'success',
			'active_before' => $pending['was_active'],
			'active_after'  => $this->is_active( $type, $id ),
			'started_at'    => gmdate( 'Y-m-d H:i:s', $pending['started'] ),
			'completed_at'  => gmdate( 'Y-m-d H:i:s' ),
		);
		$this->emit( $this->base( $type, $id, $after['name'], 'updated', $pending['before'], $after['version'], $meta ) );
	}

	/**
	 * Failure for a plugin/theme with before-version taken from the snapshot or the current disk state.
	 *
	 * @param string         $type       plugin|theme.
	 * @param string         $id         Item id.
	 * @param string         $stage      Where the failure was observed.
	 * @param string         $confidence high|medium|low.
	 * @param \WP_Error|null $error      Error, if any.
	 * @param string         $reason     Plain-language reason when there is no error object.
	 * @return void
	 */
	private function fail_item( $type, $id, $stage, $confidence, $error, $reason ) {
		$key     = $type . ':' . $id;
		$pending = isset( $this->pending[ $key ] ) ? $this->pending[ $key ] : null;
		$info    = $this->read( $type, $id );
		$before  = $pending && null !== $pending['before'] ? $pending['before'] : ( $info ? $info['version'] : null );
		$name    = $pending ? $pending['name'] : ( $info ? $info['name'] : $id );

		$this->fail( $type, $id, $name, $before, $stage, $confidence, $error, $reason, $pending );
		$this->finish( $key );
	}

	/**
	 * @param string         $type       plugin|theme|core.
	 * @param string         $id         Item id.
	 * @param string         $name       Display name.
	 * @param string|null    $before     Version before.
	 * @param string         $stage      Stage.
	 * @param string         $confidence Confidence.
	 * @param \WP_Error|null $error      Error.
	 * @param string         $reason     Reason.
	 * @param array|null     $pending    Snapshot.
	 * @return void
	 */
	private function fail( $type, $id, $name, $before, $stage, $confidence, $error = null, $reason = '', $pending = null ) {
		$meta = array(
			'status' => 'failed',
			'stage'  => $stage,
		);
		if ( is_wp_error( $error ) ) {
			$meta['error_code'] = (string) $error->get_error_code();
			$meta['error']      = self::scrub_error( (string) $error->get_error_message() );
		}
		if ( '' !== $reason ) {
			$meta['reason'] = $reason;
		}
		if ( $pending ) {
			$meta['active_before'] = $pending['was_active'];
			$meta['started_at']    = gmdate( 'Y-m-d H:i:s', $pending['started'] );
		}
		$raw               = $this->base( $type, $id, $name, 'update_failed', $before, null, $meta );
		$raw['confidence'] = $confidence;
		$this->emit( $raw );
	}

	/**
	 * Shared event skeleton; adds explicit auto-update attribution when WordPress announced the item.
	 *
	 * @param string      $type   Object type.
	 * @param string      $id     Object id.
	 * @param string      $name   Name.
	 * @param string      $action Action.
	 * @param string|null $before Before.
	 * @param string|null $after  After.
	 * @param array       $meta   Metadata.
	 * @return array
	 */
	private function base( $type, $id, $name, $action, $before, $after, array $meta ) {
		if ( 'plugin' === $type ) {
			$meta['slug'] = self::plugin_slug( $id );
		}
		$raw = array(
			'event_type'   => $type . '.' . $action,
			'object_type'  => $type,
			'object_id'    => $id,
			'object_name'  => $name,
			'action'       => $action,
			'before_value' => $before,
			'after_value'  => $after,
			'metadata'     => $meta,
		);
		if ( isset( $this->auto_items[ $type . ':' . $id ] ) ) {
			$raw['source']            = 'automatic_update';
			$raw['source_confidence'] = 'high';
		}
		return $raw;
	}

	/**
	 * Marks an item finished and lifts its suppression flag.
	 *
	 * @param string $key type:id.
	 * @return void
	 */
	private function finish( $key ) {
		if ( isset( $this->pending[ $key ] ) ) {
			$this->pending[ $key ]['done'] = true;
		} else {
			$this->pending[ $key ] = array( 'before' => null, 'name' => '', 'was_active' => false, 'started' => time(), 'done' => true );
		}
		$this->context->set_flag( 'updating:' . $key, false );
	}

	/**
	 * Extracts affected items from any known hook_extra shape (single or bulk).
	 *
	 * @param mixed $hook_extra Upgrader context.
	 * @return array[] Each: array( type, id, action ).
	 */
	private function items( $hook_extra ) {
		$x       = is_array( $hook_extra ) ? $hook_extra : array();
		$action  = isset( $x['action'] ) ? $x['action'] : 'update';
		$type    = isset( $x['type'] ) ? $x['type'] : '';
		$plugins = array();
		$themes  = array();

		if ( ! empty( $x['plugins'] ) && is_array( $x['plugins'] ) ) {
			$plugins = $x['plugins'];
		} elseif ( ! empty( $x['plugin'] ) && is_string( $x['plugin'] ) ) {
			$plugins = array( $x['plugin'] );
		}
		if ( ! empty( $x['themes'] ) && is_array( $x['themes'] ) ) {
			$themes = $x['themes'];
		} elseif ( ! empty( $x['theme'] ) && is_string( $x['theme'] ) ) {
			$themes = array( $x['theme'] );
		}
		if ( '' === $type ) {
			$type = $plugins ? 'plugin' : ( $themes ? 'theme' : '' );
		}

		$out = array();
		if ( 'plugin' === $type ) {
			foreach ( $plugins as $file ) {
				if ( self::valid_plugin_file( $file ) ) {
					$out[] = array( 'type' => 'plugin', 'id' => $file, 'action' => $action );
				}
			}
		} elseif ( 'theme' === $type ) {
			foreach ( $themes as $slug ) {
				if ( self::valid_theme_slug( $slug ) ) {
					$out[] = array( 'type' => 'theme', 'id' => $slug, 'action' => $action );
				}
			}
		} elseif ( 'core' === $type ) {
			$out[] = array( 'type' => 'core', 'id' => 'wordpress', 'action' => $action );
		}
		return $out;
	}

	/**
	 * @param string $type plugin|theme.
	 * @param string $id   Id.
	 * @return array|null
	 */
	private function read( $type, $id ) {
		return 'plugin' === $type ? $this->env->plugin_data( $id ) : $this->env->theme_data( $id );
	}

	/**
	 * @param string $type plugin|theme.
	 * @param string $id   Id.
	 * @return bool
	 */
	private function is_active( $type, $id ) {
		return 'plugin' === $type ? $this->env->plugin_is_active( $id ) : $this->env->active_stylesheet() === $id;
	}

	/**
	 * Removes URLs (premium download links can embed license keys) and the install path.
	 *
	 * @param string $message Raw error message.
	 * @return string
	 */
	public static function scrub_error( $message ) {
		$message = preg_replace( '#https?://\S+#i', '[url]', $message );
		if ( defined( 'ABSPATH' ) && '' !== ABSPATH ) {
			$message = str_replace( ABSPATH, '[wp]/', $message );
		}
		return $message;
	}
}
