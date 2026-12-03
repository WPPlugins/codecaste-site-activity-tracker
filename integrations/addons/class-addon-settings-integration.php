<?php
/**
 * Settings changes for popular third-party plugins (see Addon_Catalog).
 *
 * One event per plugin per request: saving a settings screen that touches ten options is
 * one change, not ten. Only the NAMES of the settings that changed are recorded, never their
 * values (they can hold API keys, passwords and tokens).
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Integrations\Addons;

use SiteActivityTracker\Context;
use SiteActivityTracker\Environment;
use SiteActivityTracker\Event_Manager;
use SiteActivityTracker\Integrations\SEO\SEO_Plugins_Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Class Addon_Settings_Integration
 */
class Addon_Settings_Integration {

	/** Keys that change on their own (counters, timestamps, dismissed notices). Unlike the SEO list, "cache" is a real setting here. */
	const NOISE_PATTERN = '/(version|timestamp|_time$|last_|activation|dismiss|notice|wizard|license|nonce)/i';

	const MAX_SHOWN = 10;

	/** @var Event_Manager */
	private $events;
	/** @var Context */
	private $context;
	/** @var Environment */
	private $env;
	/** @var array plugin label => array( entry, fields[] ) collected during this request */
	private $pending = array();

	/**
	 * @param Event_Manager $events  Event manager.
	 * @param Context       $context Request context.
	 * @param Environment   $env     Environment.
	 */
	public function __construct( Event_Manager $events, Context $context, Environment $env ) {
		$this->events  = $events;
		$this->context = $context;
		$this->env     = $env;
	}

	/**
	 * @return bool Always on: it costs one array lookup per saved option and records only catalog options.
	 */
	public static function is_active() {
		return true;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'updated_option', array( $this, 'on_updated' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'flush_pending' ), 1 ); // Before Event_Manager::flush (PHP_INT_MAX).
	}

	/**
	 * updated_option( $option, $old_value, $value ).
	 *
	 * @param mixed $option Option.
	 * @param mixed $old    Old value.
	 * @param mixed $new    New value.
	 * @return void
	 */
	public function on_updated( $option, $old = null, $new = null ) {
		if ( ! is_string( $option ) || $this->env->installing() || \SiteActivityTracker\Event_Manager::is_internal_option( $option ) ) {
			return;
		}
		try {
			$entry = Addon_Catalog::find( $option );
			if ( null === $entry ) {
				return;
			}
			$fields = 'list' === $entry['type'] ? self::list_changes( $old, $new ) : self::value_fields( $option, $entry, $old, $new );
			if ( ! $fields ) {
				return;
			}
			$label = $entry['plugin'];
			if ( ! isset( $this->pending[ $label ] ) ) {
				$this->pending[ $label ] = array( 'entry' => $entry, 'fields' => array() );
			}
			if ( 'high' === $entry['impact'] ) {
				$this->pending[ $label ]['entry']['impact'] = 'high';
			}
			$this->pending[ $label ]['fields'] = array_values( array_unique( array_merge( $this->pending[ $label ]['fields'], $fields ) ) );
		} catch ( \Throwable $e ) {
			do_action( 'site_activity_tracker_error', $e );
		}
	}

	/**
	 * Records the collected changes: one event per plugin.
	 *
	 * @return void
	 */
	public function flush_pending() {
		$pending       = $this->pending;
		$this->pending = array();
		foreach ( $pending as $label => $item ) {
			try {
				$this->emit( (string) $label, $item['entry'], $item['fields'] );
			} catch ( \Throwable $e ) {
				do_action( 'site_activity_tracker_error', $e );
			}
		}
	}

	/**
	 * @param string   $label  Plugin label.
	 * @param array    $entry  Catalog entry.
	 * @param string[] $fields Changed setting names.
	 * @return void
	 */
	private function emit( $label, array $entry, array $fields ) {
		$shown = array_slice( $fields, 0, self::MAX_SHOWN );
		$list  = implode( ', ', $shown ) . ( count( $fields ) > self::MAX_SHOWN ? ', … (+' . ( count( $fields ) - self::MAX_SHOWN ) . ' more)' : '' );
		$group = Addon_Catalog::GROUPS[ $entry['group'] ];
		$this->events->record(
			array(
				'event_type'  => 'addon.settings_changed',
				'object_type' => 'addon_settings',
				'object_id'   => sanitize_key( $label ),
				'object_name' => $label . ' settings',
				'action'      => 'changed',
				'after_value' => 'Changed: ' . $list,
				'metadata'    => array(
					'addon_plugin'   => $label,
					'group'          => $group[0],
					'group_id'       => $entry['group'],
					'impact_hint'    => $entry['impact'],
					'changed_fields' => $list,
					'item_count'     => (string) count( $fields ),
				),
			),
			'addon_settings_integration'
		);
	}

	/**
	 * @param string $option Option name.
	 * @param array  $entry  Catalog entry.
	 * @param mixed  $old    Old value.
	 * @param mixed  $new    New value.
	 * @return string[]
	 */
	private static function value_fields( $option, array $entry, $old, $new ) {
		$fields = SEO_Plugins_Integration::changed_fields( $old, $new, self::NOISE_PATTERN );
		$out    = array();
		foreach ( $fields as $field ) {
			// A plain (non-array) option has no inner names: use the option's own name.
			$out[] = '' === $field ? $entry['field'] : $field;
		}
		if ( $out && 1 === preg_match( self::NOISE_PATTERN, $entry['field'] ) && '' === (string) $fields[0] ) {
			return array(); // The whole option is noise (e.g. a stored timestamp).
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * For options that are a plain list of enabled items (e.g. Jetpack modules).
	 *
	 * @param mixed $old Old list.
	 * @param mixed $new New list.
	 * @return string[] "+item" for enabled, "-item" for disabled.
	 */
	private static function list_changes( $old, $new ) {
		$old = self::clean_list( $old );
		$new = self::clean_list( $new );
		$out = array();
		foreach ( array_diff( $new, $old ) as $item ) {
			$out[] = '+' . $item;
		}
		foreach ( array_diff( $old, $new ) as $item ) {
			$out[] = '-' . $item;
		}
		return $out;
	}

	/**
	 * @param mixed $list Raw list.
	 * @return string[]
	 */
	private static function clean_list( $list ) {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $item ) {
			if ( is_string( $item ) && '' !== $item && strlen( $item ) <= 64 ) {
				$out[] = $item;
			}
		}
		return $out;
	}
}
