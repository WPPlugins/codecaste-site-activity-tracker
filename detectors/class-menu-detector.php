<?php
/**
 * Navigation menus: created, deleted, renamed/updated, items added/removed, reordered.
 *
 * Why this is not a plain hook-per-event detector:
 *  - In the admin, wp_update_nav_menu fires twice per save and wp_update_nav_menu_item
 *    fires for EVERY item whether or not it changed. Reacting to those would be pure noise.
 *  - So the hooks only mark a menu as "touched". At shutdown each touched menu is compared
 *    against a stored baseline of its structure, and events describe the real difference.
 *  - Reordering is detected from the RELATIVE order of items that exist in both versions,
 *    so adding an item (which re-numbers positions) is not mistaken for a reorder.
 *  - Deleting a whole menu produces one menu.deleted, not an event per item.
 *
 * The baseline is seeded on activation and kept current by this detector. A menu that is
 * changed while the plugin is inactive is reported once, as low confidence, without a diff.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

use SiteActivityTracker\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Class Menu_Detector
 */
class Menu_Detector extends Detector {

	const STATE_KEY       = 'menu_baseline';
	const MAX_ITEM_EVENTS = 10;

	/** @var array menu id => true */
	private $touched = array();
	/** @var array menu id => name from the creation hook */
	private $created = array();
	/** @var array menu id => true */
	private $deleted = array();

	/**
	 * @return string
	 */
	public function id() {
		return 'menu_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'wp_create_nav_menu', 'on_create', 10, 2 );
		$this->listen( 'wp_update_nav_menu', 'on_touch', 10, 1 );
		$this->listen( 'wp_add_nav_menu_item', 'on_touch', 10, 1 );
		$this->listen( 'wp_update_nav_menu_item', 'on_touch', 10, 1 );
		$this->listen( 'wp_delete_nav_menu', 'on_delete', 10, 1 );
		// An item deleted on its own (REST, customizer) triggers no menu-level hook.
		$this->listen( 'before_delete_post', 'on_before_delete_post', 10, 2 );
		$this->listen( 'shutdown', 'on_shutdown', 9990, 0 );
	}

	/**
	 * Seeds the baseline for all current menus (activation).
	 *
	 * @param Environment $env Environment.
	 * @return void
	 */
	public static function seed_baseline( Environment $env ) {
		$all = array();
		foreach ( $env->menu_ids() as $id ) {
			$state = $env->menu_state( $id );
			if ( $state ) {
				$all[ $id ] = $state;
			}
		}
		$env->state_set( self::STATE_KEY, $all );
	}

	/**
	 * wp_create_nav_menu( $term_id, $menu_data ).
	 *
	 * @param int   $menu_id   Menu id.
	 * @param mixed $menu_data Menu data.
	 * @return void
	 */
	public function on_create( $menu_id, $menu_data = array() ) {
		$id = self::to_id( $menu_id );
		if ( $id > 0 ) {
			$name                = is_array( $menu_data ) && isset( $menu_data['menu-name'] ) ? (string) $menu_data['menu-name'] : '';
			$this->created[ $id ] = $name;
		}
	}

	/**
	 * Any hook whose first argument is a menu id: mark the menu for comparison.
	 *
	 * @param int $menu_id Menu id.
	 * @return void
	 */
	public function on_touch( $menu_id ) {
		if ( self::to_id( $menu_id ) > 0 ) {
			$this->touched[ self::to_id( $menu_id ) ] = true;
		}
	}

	/**
	 * @param int $menu_id Menu id.
	 * @return void
	 */
	public function on_delete( $menu_id ) {
		if ( self::to_id( $menu_id ) > 0 ) {
			$this->deleted[ self::to_id( $menu_id ) ] = true;
		}
	}

	/**
	 * before_delete_post( $post_id, $post ): menu membership is still readable here.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $post    Post.
	 * @return void
	 */
	public function on_before_delete_post( $post_id, $post = null ) {
		$info = $this->env->menu_item_info( self::to_id( $post_id ) );
		if ( $info && $info['menu_id'] > 0 ) {
			$this->touched[ (int) $info['menu_id'] ] = true;
		}
	}

	/**
	 * Compares touched menus with the baseline and reports real differences.
	 *
	 * @return void
	 */
	public function on_shutdown() {
		if ( ! $this->touched && ! $this->created && ! $this->deleted ) {
			return;
		}
		$original = (array) $this->env->state_get( self::STATE_KEY, array() );
		$baseline = $original;

		foreach ( array_keys( $this->deleted ) as $id ) {
			$name = isset( $baseline[ $id ]['name'] ) ? $baseline[ $id ]['name'] : 'Menu #' . $id;
			$this->emit( $this->event( 'deleted', $id, $name, $name, null ) );
			unset( $baseline[ $id ], $this->touched[ $id ], $this->created[ $id ] );
		}

		foreach ( $this->created as $id => $hook_name ) {
			$state = $this->env->menu_state( $id );
			$name  = $state ? $state['name'] : $hook_name;
			$raw   = $this->event( 'created', $id, '' !== $name ? $name : 'Menu #' . $id, null, '' !== $name ? $name : null );
			$raw['metadata'] = array( 'item_count' => $state ? count( $state['items'] ) : 0 );
			$this->emit( $raw );
			if ( $state ) {
				$baseline[ $id ] = $state;
			}
			unset( $this->touched[ $id ] );
		}

		foreach ( array_keys( $this->touched ) as $id ) {
			$state = $this->env->menu_state( $id );
			if ( ! $state ) {
				continue;
			}
			if ( ! isset( $baseline[ $id ] ) ) {
				$raw               = $this->event( 'updated', $id, $state['name'], null, null );
				$raw['confidence'] = 'low';
				$raw['metadata']   = array( 'note' => 'Menu changed but no earlier snapshot exists, so what changed is unknown.' );
				$this->emit( $raw );
			} else {
				$this->diff( $id, $baseline[ $id ], $state );
			}
			$baseline[ $id ] = $state;
		}

		if ( $baseline !== $original ) {
			$this->env->state_set( self::STATE_KEY, $baseline );
		}
		$this->touched = $this->created = $this->deleted = array();
	}

	/**
	 * @param int   $id    Menu id.
	 * @param array $base  Baseline state.
	 * @param array $state Current state.
	 * @return void
	 */
	private function diff( $id, array $base, array $state ) {
		$name = $state['name'];

		if ( $base['name'] !== $name ) {
			$raw           = $this->event( 'updated', $id, $name, $base['name'], $name );
			$raw['action'] = 'renamed';
			$this->emit( $raw );
		}

		$added   = array_diff_key( $state['items'], $base['items'] );
		$removed = array_diff_key( $base['items'], $state['items'] );
		$this->item_events( 'item_added', $id, $name, $added, 'after' );
		$this->item_events( 'item_removed', $id, $name, $removed, 'before' );

		$common = array_intersect_key( $state['items'], $base['items'] );
		$edited = array();
		foreach ( $common as $item_id => $item ) {
			if ( $item['title'] !== $base['items'][ $item_id ]['title'] || $item['target'] !== $base['items'][ $item_id ]['target'] ) {
				$edited[ $item_id ] = array( $base['items'][ $item_id ]['title'], $item['title'] );
			}
		}
		if ( $edited ) {
			$raw           = $this->event( 'updated', $id, $name, array_column( $edited, 0 ), array_column( $edited, 1 ) );
			$raw['action'] = 'items_changed';
			$this->emit( $raw );
		}

		// Relative order of items present in BOTH versions, plus nesting.
		$old_order = array_values( array_filter( $base['order'], static function ( $i ) use ( $common ) { return isset( $common[ $i ] ); } ) );
		$new_order = array_values( array_filter( $state['order'], static function ( $i ) use ( $common ) { return isset( $common[ $i ] ); } ) );
		$reparented = false;
		foreach ( $common as $item_id => $item ) {
			if ( $item['parent'] !== $base['items'][ $item_id ]['parent'] ) {
				$reparented = true;
				break;
			}
		}
		if ( $old_order !== $new_order || $reparented ) {
			$titles = static function ( array $order, array $items ) {
				return array_map( static function ( $i ) use ( $items ) { return $items[ $i ]['title']; }, $order );
			};
			$this->emit( $this->event( 'reordered', $id, $name, $titles( $old_order, $base['items'] ), $titles( $new_order, $state['items'] ) ) );
		}
	}

	/**
	 * Per-item events, capped; the overflow becomes one summary event.
	 *
	 * @param string $type  item_added|item_removed.
	 * @param int    $id    Menu id.
	 * @param string $name  Menu name.
	 * @param array  $items Items keyed by id.
	 * @param string $side  Which value carries the title: before|after.
	 * @return void
	 */
	private function item_events( $type, $id, $name, array $items, $side ) {
		$count = 0;
		foreach ( $items as $item_id => $item ) {
			if ( ++$count > self::MAX_ITEM_EVENTS ) {
				$raw           = $this->event( 'updated', $id, $name, null, ( count( $items ) - self::MAX_ITEM_EVENTS ) . ' more items ' . ( 'item_added' === $type ? 'added' : 'removed' ) );
				$raw['action'] = 'items_summary';
				$this->emit( $raw );
				return;
			}
			$raw             = $this->event( $type, $id, $name, 'before' === $side ? $item['title'] : null, 'after' === $side ? $item['title'] : null );
			$raw['metadata'] = array(
				'item_id' => $item_id,
				'target'  => $item['target'],
			);
			$this->emit( $raw );
		}
	}

	/**
	 * @param string $type   created|updated|deleted|reordered|item_added|item_removed.
	 * @param int    $id     Menu id.
	 * @param string $name   Menu name.
	 * @param mixed  $before Before.
	 * @param mixed  $after  After.
	 * @return array
	 */
	private function event( $type, $id, $name, $before, $after ) {
		return array(
			'event_type'   => 'menu.' . $type,
			'object_type'  => 'menu',
			'object_id'    => (string) $id,
			'object_name'  => $name,
			'action'       => $type,
			'before_value' => $before,
			'after_value'  => $after,
		);
	}
}
