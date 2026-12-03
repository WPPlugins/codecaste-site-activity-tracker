<?php
/**
 * Widget area changes (which widgets sit in which sidebar / footer area).
 *
 * Only real saves are recorded. WordPress also rewrites the "sidebars_widgets" option
 * by itself when a theme is switched or when a widget screen is merely opened (it
 * re-maps orphaned widgets), so those writes are ignored.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Widget_Detector
 */
class Widget_Detector extends Detector {

	/** Option keys inside "sidebars_widgets" that are not real widget areas. */
	const SKIPPED_AREAS = array( 'array_version', 'wp_inactive_widgets' );

	/** One save can touch many areas; bound the number of events it can create. */
	const MAX_AREAS = 20;

	/**
	 * @return string
	 */
	public function id() {
		return 'widget_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'update_option_sidebars_widgets', 'on_changed', 10, 2 );
	}

	/**
	 * update_option_sidebars_widgets( $old_value, $value ).
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 * @return void
	 */
	public function on_changed( $old = null, $new = null ) {
		if ( ! is_array( $new ) || $this->env->installing() || did_action( 'switch_theme' ) || ! $this->is_write_request() ) {
			return;
		}
		$old   = is_array( $old ) ? $old : array();
		$count = 0;
		foreach ( $new as $area => $widgets ) {
			if ( ! is_string( $area ) || in_array( $area, self::SKIPPED_AREAS, true ) || ! is_array( $widgets ) ) {
				continue;
			}
			$before = self::clean_ids( isset( $old[ $area ] ) ? $old[ $area ] : array() );
			$after  = self::clean_ids( $widgets );
			if ( $before === $after ) {
				continue;
			}
			if ( ++$count > self::MAX_AREAS ) {
				break;
			}
			$this->emit_area( $area, $before, $after );
		}
	}

	/**
	 * @param string   $area   Widget area id.
	 * @param string[] $before Widget ids before.
	 * @param string[] $after  Widget ids after.
	 * @return void
	 */
	private function emit_area( $area, array $before, array $after ) {
		$added   = array_values( array_diff( $after, $before ) );
		$removed = array_values( array_diff( $before, $after ) );
		$meta    = array( 'area' => $area );
		if ( $added ) {
			$meta['added'] = implode( ', ', array_map( array( __CLASS__, 'widget_label' ), $added ) );
		}
		if ( $removed ) {
			$meta['removed'] = implode( ', ', array_map( array( __CLASS__, 'widget_label' ), $removed ) );
		}
		if ( ! $added && ! $removed ) {
			$meta['reordered'] = 'yes';
		}
		$this->emit(
			array(
				'event_type'   => 'widget.area_changed',
				'object_type'  => 'widget_area',
				'object_id'    => $area,
				'object_name'  => $this->area_name( $area ),
				'action'       => 'changed',
				'before_value' => self::describe( $before ),
				'after_value'  => self::describe( $after ),
				'metadata'     => $meta,
			)
		);
	}

	/**
	 * @return bool True for a save (POST, REST, WP-CLI); false for a plain page load.
	 */
	protected function is_write_request() {
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			return true;
		}
		return ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * @param string $area Widget area id.
	 * @return string Registered sidebar name, or a readable form of the id.
	 */
	private function area_name( $area ) {
		$sidebars = isset( $GLOBALS['wp_registered_sidebars'] ) && is_array( $GLOBALS['wp_registered_sidebars'] ) ? $GLOBALS['wp_registered_sidebars'] : array();
		if ( isset( $sidebars[ $area ]['name'] ) && is_string( $sidebars[ $area ]['name'] ) && '' !== $sidebars[ $area ]['name'] ) {
			return $sidebars[ $area ]['name'];
		}
		return ucwords( trim( str_replace( array( '-', '_' ), ' ', $area ) ) );
	}

	/**
	 * @param mixed $list Raw widget id list.
	 * @return string[] Ordered list of widget ids.
	 */
	private static function clean_ids( $list ) {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $id ) {
			if ( is_string( $id ) && '' !== $id ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * @param string[] $ids Widget ids.
	 * @return string
	 */
	private static function describe( array $ids ) {
		return $ids ? implode( ', ', array_map( array( __CLASS__, 'widget_label' ), $ids ) ) : '(empty)';
	}

	/**
	 * "text-3" => "Text #3", "block-12" => "Block #12", "custom_html-2" => "Custom Html #2".
	 *
	 * @param string $id Widget instance id.
	 * @return string
	 */
	public static function widget_label( $id ) {
		$id = (string) $id;
		if ( 1 === preg_match( '/^(.+)-(\d+)$/', $id, $m ) ) {
			return ucwords( trim( str_replace( array( '-', '_' ), ' ', $m[1] ) ) ) . ' #' . $m[2];
		}
		return ucwords( trim( str_replace( array( '-', '_' ), ' ', $id ) ) );
	}
}
