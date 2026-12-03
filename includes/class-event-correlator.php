<?php
/**
 * Change Correlation Engine.
 *
 * Groups related events occurring within explicit execution contexts or close time windows
 * into logical change sessions.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Correlator
 */
class Event_Correlator {

	/** Default correlation window in seconds (5 minutes). */
	const SESSION_WINDOW = 300;

	/** @var array|null Active explicit correlation context. */
	private static $active_context = null;

	/** @var string|null Request-scoped correlation ID for bulk operations. */
	private static $request_session_id = null;

	/**
	 * Starts an explicit correlation context for an operation.
	 *
	 * @param string $operation Operation description or type.
	 * @return string Newly generated correlation ID.
	 */
	public static function start_context( $operation = 'update' ) {
		$uuid = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
		$id   = 'session-' . $uuid;

		self::$active_context = array(
			'id'        => $id,
			'operation' => $operation,
			'started'   => time(),
		);

		return $id;
	}

	/**
	 * Ends the current correlation context.
	 *
	 * @param string|null $context_id Optional context ID to match before ending.
	 * @return void
	 */
	public static function end_context( $context_id = null ) {
		if ( null === $context_id || ( isset( self::$active_context['id'] ) && self::$active_context['id'] === $context_id ) ) {
			self::$active_context = null;
		}
	}

	/**
	 * Gets current active correlation context ID if present.
	 *
	 * @return string|null
	 */
	public static function get_active_context_id() {
		return isset( self::$active_context['id'] ) ? self::$active_context['id'] : null;
	}

	/**
	 * Assigns correlation_id to an event if part of an explicit or detectable maintenance session.
	 * Avoids arbitrary hourly grouping.
	 *
	 * @param Event $event Event.
	 * @return Event
	 */
	public static function process( Event $event ) {
		if ( $event->get( 'correlation_id' ) ) {
			return $event;
		}

		// 1. Explicit operation context established by caller
		$active_id = self::get_active_context_id();
		if ( $active_id ) {
			return $event->with( array( 'correlation_id' => $active_id ) );
		}

		// 2. Detect genuine bulk or multi-step AJAX update operation
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( 0 === strpos( $action, 'update-' ) || 0 === strpos( $action, 'install-' ) ) {
				if ( null === self::$request_session_id ) {
					$uuid = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
					self::$request_session_id = 'session-' . $uuid;
				}
				return $event->with( array( 'correlation_id' => self::$request_session_id ) );
			}
		}

		// 3. Core/Plugin/Theme updates executing in WP-CLI or Web Upgrader
		$type = (string) $event->get( 'event_type' );
		$upgrade_types = array( 'plugin.updated', 'plugin.installed', 'theme.updated', 'theme.installed' );
		if ( 0 === strpos( $type, 'core.updated' ) || 0 === strpos( $type, 'update.' ) || in_array( $type, $upgrade_types, true ) ) {
			if ( null === self::$request_session_id ) {
				$uuid = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
				self::$request_session_id = 'session-' . $uuid;
			}
			return $event->with( array( 'correlation_id' => self::$request_session_id ) );
		}

		return $event;
	}

	/**
	 * Groups an array of hydrated event rows into correlation sessions.
	 * Unrelated events remain standalone.
	 *
	 * @param array $events Hydrated event arrays.
	 * @return array array( 'sessions' => array[], 'standalone' => array[] )
	 */
	public static function group_sessions( array $events ) {
		$by_corr    = array();
		$standalone = array();

		foreach ( $events as $e ) {
			$corr_id = ! empty( $e['correlation_id'] ) ? (string) $e['correlation_id'] : null;
			if ( $corr_id ) {
				if ( ! isset( $by_corr[ $corr_id ] ) ) {
					$by_corr[ $corr_id ] = array();
				}
				$by_corr[ $corr_id ][] = $e;
			} else {
				$standalone[] = $e;
			}
		}

		$sessions = array();
		foreach ( $by_corr as $corr_id => $group ) {
			// If a group only has 1 event, it is treated as standalone
			if ( 1 === count( $group ) ) {
				$standalone[] = $group[0];
				continue;
			}

			// Sort group by created_ts ASC
			usort( $group, static function ( $a, $b ) {
				$ta = isset( $a['created_ts'] ) ? (int) $a['created_ts'] : 0;
				$tb = isset( $b['created_ts'] ) ? (int) $b['created_ts'] : 0;
				return $ta <=> $tb;
			} );

			// Determine primary event: prefer HIGH impact, then earliest update/install action
			$primary = $group[0];
			foreach ( $group as $item ) {
				if ( isset( $item['impact_level'] ) && 'high' === $item['impact_level'] ) {
					$primary = $item;
					break;
				}
			}

			$start_time = isset( $group[0]['created_ts'] ) ? $group[0]['created_ts'] : time();
			$end_time   = isset( $group[ count( $group ) - 1 ]['created_ts'] ) ? $group[ count( $group ) - 1 ]['created_ts'] : $start_time;
			$category   = isset( $primary['event_type'] ) ? (string) strtok( $primary['event_type'], '.' ) : 'system';

			$sessions[] = array(
				'correlation_id' => $corr_id,
				'start_time'     => $start_time,
				'end_time'       => $end_time,
				'primary_event'  => $primary,
				'related_events' => $group,
				'category'       => $category,
				'summary'        => sprintf( '%s Maintenance Session (%d changes)', ucfirst( $category ), count( $group ) ),
			);
		}

		return array(
			'sessions'   => $sessions,
			'standalone' => $standalone,
		);
	}
}
