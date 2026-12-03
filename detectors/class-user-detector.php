<?php
/**
 * Users: created, deleted, role changes, profile/email changes, password changes.
 *
 * Credential handling rules:
 *  - The raw $userdata array given to user_register/profile_update can contain a
 *    plaintext password for new users. These handlers never read it.
 *  - The plaintext given to wp_set_password is handed to the Environment for a single
 *    comparison and dropped. Only a boolean comes back.
 *  - Password changes are recorded as "password changed" plus a timestamp. Nothing else.
 *  - Email addresses are masked before storage.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

use SiteActivityTracker\Settings_Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Class User_Detector
 */
class User_Detector extends Detector {

	/** @var array user_id => role set while the user is being created (set_user_role fires BEFORE user_register). */
	private $initial_roles = array();

	/** @var array User id => list of array( before, after, change, role ) add/remove events held back. Current WordPress fires add_user_role/remove_user_role from inside set_role(), so they are only reported if no set_user_role follows. */
	private $pending_roles = array();

	/** @var array user_id => snapshot captured just before deletion. */
	private $deleting = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'user_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'user_register', 'on_register', 10, 2 );
		$this->listen( 'set_user_role', 'on_set_role', 10, 3 );
		$this->listen( 'add_user_role', 'on_add_role', 10, 2 );
		$this->listen( 'remove_user_role', 'on_remove_role', 10, 2 );
		$this->listen( 'profile_update', 'on_profile_update', 10, 3 );
		$this->listen( 'wp_set_password', 'on_set_password', 10, 3 );
		$this->listen( 'password_reset', 'on_password_reset', 10, 2 );
		$this->listen( 'delete_user', 'on_before_delete', 10, 1 );
		$this->listen( 'deleted_user', 'on_deleted', 10, 2 );
		// Before the Event_Manager flush.
		$this->listen( 'shutdown', 'on_shutdown', 9990, 0 );
	}

	/**
	 * password_reset( $user, $new_pass ).
	 *
	 * @param \WP_User|int $user     User object or id.
	 * @param string       $new_pass NEVER READ (plaintext password).
	 * @return void
	 */
	public function on_password_reset( $user, $new_pass = null ) {
		unset( $new_pass );
		$id   = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : self::to_id( $user );
		if ( $id <= 0 ) {
			return;
		}
		$snap = $this->env->user_snapshot( $id );
		$this->password_changed( $id, $snap ? $snap['login'] : '#' . $id, 'high', 'password_reset' );
	}

	/**
	 * user_register( $user_id, $userdata ). $userdata is deliberately ignored.
	 *
	 * @param int   $user_id  User id.
	 * @param mixed $userdata NEVER READ (may hold a plaintext password).
	 * @return void
	 */
	public function on_register( $user_id, $userdata = null ) {
		$id   = self::to_id( $user_id );
		$snap = $id > 0 ? $this->env->user_snapshot( $id ) : null;
		if ( ! $snap ) {
			return;
		}
		$roles = isset( $this->initial_roles[ $id ] ) ? $this->initial_roles[ $id ] : implode( ', ', $snap['roles'] );
		unset( $this->initial_roles[ $id ] );

		$this->emit(
			array(
				'event_type'   => 'user.created',
				'object_type'  => 'user',
				'object_id'    => (string) $id,
				'object_name'  => $snap['login'],
				'action'       => 'created',
				'after_value'  => '' !== $roles ? $roles : 'none',
				'metadata'     => array( 'roles' => '' !== $roles ? $roles : 'none' ),
			)
		);
	}

	/**
	 * set_user_role( $user_id, $role, $old_roles ).
	 *
	 * @param int    $user_id   User id.
	 * @param string $role      New role.
	 * @param mixed  $old_roles Previous roles.
	 * @return void
	 */
	public function on_set_role( $user_id, $role, $old_roles = array() ) {
		$id  = self::to_id( $user_id );
		$old = is_array( $old_roles ) ? array_values( array_map( 'strval', $old_roles ) ) : array();
		$new = is_string( $role ) ? $role : '';
		if ( $id <= 0 ) {
			return;
		}
		// set_role() fires remove/add hooks first; this one event describes the whole change.
		unset( $this->pending_roles[ $id ] );
		// No previous role: this is account creation (user_register follows) or a roleless user getting a role.
		if ( ! $old ) {
			$this->initial_roles[ $id ] = $new;
			return;
		}
		if ( array( $new ) === $old ) {
			return;
		}
		$this->role_event( $id, implode( ', ', $old ), '' === $new ? 'none' : $new, 'set', $new );
	}

	/**
	 * add_user_role( $user_id, $role ) fires after the role was added.
	 *
	 * @param int    $user_id User id.
	 * @param string $role    Added role.
	 * @return void
	 */
	public function on_add_role( $user_id, $role ) {
		$id      = self::to_id( $user_id );
		$current = $this->env->user_roles( $id );
		if ( $id <= 0 || ! is_string( $role ) || ! in_array( $role, $current, true ) ) {
			return;
		}
		$before = array_values( array_diff( $current, array( $role ) ) );
		$this->pending_roles[ $id ][] = array( $before ? implode( ', ', $before ) : 'none', implode( ', ', $current ), 'added', $role );
	}

	/**
	 * remove_user_role( $user_id, $role ) fires after the role was removed.
	 *
	 * @param int    $user_id User id.
	 * @param string $role    Removed role.
	 * @return void
	 */
	public function on_remove_role( $user_id, $role ) {
		$id      = self::to_id( $user_id );
		$current = $this->env->user_roles( $id );
		if ( $id <= 0 || ! is_string( $role ) || in_array( $role, $current, true ) ) {
			return;
		}
		$before = array_merge( $current, array( $role ) );
		$this->pending_roles[ $id ][] = array( implode( ', ', $before ), $current ? implode( ', ', $current ) : 'none', 'removed', $role );
	}

	/**
	 * profile_update( $user_id, $old_user_data, $userdata ). $userdata is deliberately ignored.
	 *
	 * @param int   $user_id       User id.
	 * @param mixed $old_user_data User before the update.
	 * @param mixed $userdata      NEVER READ.
	 * @return void
	 */
	public function on_profile_update( $user_id, $old_user_data = null, $userdata = null ) {
		$id  = self::to_id( $user_id );
		$old = $id > 0 ? $this->env->user_snapshot( $old_user_data ) : null;
		$new = $id > 0 ? $this->env->user_snapshot( $id ) : null;
		if ( ! $old || ! $new ) {
			return;
		}

		if ( $old['email'] !== $new['email'] ) {
			$this->emit( $this->base( $id, $new['login'], 'email_changed', Settings_Catalog::mask_email( $old['email'] ), Settings_Catalog::mask_email( $new['email'] ) ) );
		}

		if ( $this->env->password_hash_changed( $old_user_data, $id ) ) {
			$this->password_changed( $id, $new['login'], 'high', 'profile_update' );
		}

		$before = array();
		$after  = array();
		foreach ( array( 'display_name', 'url', 'nicename' ) as $field ) {
			if ( $old[ $field ] !== $new[ $field ] ) {
				$before[ $field ] = $old[ $field ];
				$after[ $field ]  = $new[ $field ];
			}
		}
		if ( $after ) {
			$raw             = $this->base( $id, $new['login'], 'updated', $before, $after );
			$raw['metadata'] = array( 'changed_fields' => implode( ', ', array_keys( $after ) ) );
			$this->emit( $raw );
		}
	}

	/**
	 * wp_set_password( $password, $user_id, $old_user_data ).
	 *
	 * WordPress also calls wp_set_password() to silently REHASH a correct password at login
	 * (bcrypt migration in 6.8). That is not a password change, so the Environment checks
	 * whether the plaintext still matches the OLD hash.
	 *
	 * @param string $password      PLAINTEXT. Passed straight to the environment, never kept.
	 * @param int    $user_id       User id.
	 * @param mixed  $old_user_data Old user (6.7+).
	 * @return void
	 */
	public function on_set_password( $password, $user_id = 0, $old_user_data = null ) {
		$unchanged = $this->env->password_unchanged_after_set( $password, $old_user_data );
		unset( $password );

		$id = self::to_id( $user_id );
		if ( true === $unchanged || $id <= 0 ) {
			return;
		}
		$snap = $this->env->user_snapshot( $id );
		$this->password_changed( $id, $snap ? $snap['login'] : '#' . $id, false === $unchanged ? 'high' : 'medium', 'wp_set_password', null === $unchanged );
	}

	/**
	 * delete_user( $id ) fires BEFORE deletion: last chance to read the account.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public function on_before_delete( $user_id ) {
		$snap = $this->env->user_snapshot( self::to_id( $user_id ) );
		if ( $snap ) {
			$this->deleting[ self::to_id( $user_id ) ] = $snap;
		}
	}

	/**
	 * deleted_user( $id, $reassign ).
	 *
	 * @param int      $user_id  User id.
	 * @param int|null $reassign Reassign-to user id.
	 * @return void
	 */
	public function on_deleted( $user_id, $reassign = null ) {
		$id = self::to_id( $user_id );
		if ( $id <= 0 ) {
			return;
		}
		$snap = isset( $this->deleting[ $id ] ) ? $this->deleting[ $id ] : null;
		$raw  = $this->base( $id, $snap ? $snap['login'] : '#' . $id, 'deleted', $snap && $snap['roles'] ? implode( ', ', $snap['roles'] ) : null, null );

		$raw['metadata'] = array( 'reassigned_to' => self::to_id( $reassign ) > 0 ? self::to_id( $reassign ) : 'none' );
		$this->emit( $raw );
	}

	/**
	 * A role that arrived for an existing roleless user (no user_register followed).
	 *
	 * @return void
	 */
	public function on_shutdown() {
		foreach ( $this->pending_roles as $id => $changes ) {
			foreach ( $changes as $c ) {
				$this->role_event( (int) $id, $c[0], $c[1], $c[2], $c[3] );
			}
		}
		$this->pending_roles = array();
		foreach ( $this->initial_roles as $id => $role ) {
			$this->role_event( (int) $id, 'none', '' === $role ? 'none' : $role, 'set', $role );
		}
		$this->initial_roles = array();
	}

	/**
	 * @param int    $id     User id.
	 * @param string $before Roles before.
	 * @param string $after  Roles after.
	 * @param string $change set|added|removed.
	 * @param string $role   The role involved.
	 * @return void
	 */
	private function role_event( $id, $before, $after, $change, $role ) {
		$snap            = $this->env->user_snapshot( $id );
		$raw             = $this->base( $id, $snap ? $snap['login'] : '#' . $id, 'role_changed', $before, $after );
		$raw['metadata'] = array(
			'change' => $change,
			'role'   => $role,
		);
		$this->emit( $raw );
	}

	/**
	 * @param int    $id         User id.
	 * @param string $login      Login.
	 * @param string $confidence Confidence.
	 * @param string $via        Which hook observed it.
	 * @param bool   $uncertain  Whether a rehash could not be ruled out.
	 * @return void
	 */
	private function password_changed( $id, $login, $confidence, $via, $uncertain = false ) {
		$raw               = $this->base( $id, $login, 'password_changed', null, null );
		$raw['confidence'] = $confidence;
		$raw['metadata']   = array( 'via' => $via );
		if ( $uncertain ) {
			$raw['metadata']['note'] = 'A silent password rehash could not be ruled out on this WordPress version.';
		}
		$this->emit( $raw );

		// Record password change timestamp in Security Hygiene (timestamp only, NEVER passwords or tokens)
		if ( class_exists( '\SiteActivityTracker\Security\Security_Hygiene' ) ) {
			\SiteActivityTracker\Security\Security_Hygiene::record_password_change( $id );
		}
	}

	/**
	 * @param int         $id     User id.
	 * @param string      $login  Login.
	 * @param string      $action Action.
	 * @param mixed       $before Before.
	 * @param mixed       $after  After.
	 * @return array
	 */
	private function base( $id, $login, $action, $before, $after ) {
		return array(
			'event_type'   => 'user.' . $action,
			'object_type'  => 'user',
			'object_id'    => (string) $id,
			'object_name'  => $login,
			'action'       => $action,
			'before_value' => $before,
			'after_value'  => $after,
		);
	}
}
