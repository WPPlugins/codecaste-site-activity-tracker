<?php
/**
 * Plain-language "why did this happen?" for a stored event.
 *
 * Rule-based and honest about certainty: the summary is a LIKELY cause built from recorded
 * evidence (source, call-stack origin, request screen, event type). It is an inference, not
 * proof, and the evidence used is returned so it can be shown next to the conclusion.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Root_Cause
 */
class Root_Cause {

	/**
	 * @param array $e Hydrated event (event_type, object_name, before_value, after_value, source, metadata).
	 * @return array array( 'summary' => string, 'evidence' => array( array( label, value ) ), 'routine' => bool )
	 */
	public static function explain( array $e ) {
		$type   = isset( $e['event_type'] ) ? (string) $e['event_type'] : '';
		$source = isset( $e['source'] ) ? (string) $e['source'] : '';
		$meta   = isset( $e['metadata'] ) && is_array( $e['metadata'] ) ? $e['metadata'] : array();
		$before = isset( $e['before_value'] ) ? (string) $e['before_value'] : '';
		$after  = isset( $e['after_value'] ) ? (string) $e['after_value'] : '';
		$name   = isset( $e['object_name'] ) ? (string) $e['object_name'] : '';

		$o_type = isset( $meta['origin_type'] ) ? (string) $meta['origin_type'] : '';
		$o_slug = isset( $meta['origin_slug'] ) ? (string) $meta['origin_slug'] : '';
		$o_file = isset( $meta['origin_file'] ) ? (string) $meta['origin_file'] : '';
		$screen = isset( $meta['request_screen'] ) ? (string) $meta['request_screen'] : '';

		$evidence = array();
		if ( '' !== $o_type && '' !== $o_slug ) {
			$evidence[] = array( __( 'Triggered by code in', 'codecaste-site-activity-tracker' ), self::origin_label( $o_type, $o_slug ) . ( '' !== $o_file ? ' (' . $o_file . ')' : '' ) );
		}
		if ( '' !== $screen ) {
			$evidence[] = array( __( 'Request', 'codecaste-site-activity-tracker' ), $screen );
		}

		$by      = self::origin_label( $o_type, $o_slug );
		$routine = false;

		// 1. Known test / installer tooling.
		if ( 'plugin' === $o_type && 'plugin-check' === $o_slug ) {
			$summary = __( 'Created by the Plugin Check plugin while it ran its checks in a temporary test environment. Not a real change to this site.', 'codecaste-site-activity-tracker' );
			return array( 'summary' => $summary, 'evidence' => $evidence, 'routine' => true );
		}

		// 2. Cron scheduling is WordPress housekeeping.
		if ( 0 === strpos( $type, 'cron.' ) ) {
			$routine = true;
			if ( 'plugin' === $o_type || 'theme' === $o_type || 'mu-plugin' === $o_type ) {
				/* translators: 1: task hook, 2: plugin or theme. */
				$summary = sprintf( __( 'The task "%1$s" was registered or removed by code in %2$s. Recurring tasks re-register themselves, so this is normally routine.', 'codecaste-site-activity-tracker' ), $name, $by );
			} elseif ( 'cron.job_removed' === $type ) {
				/* translators: %s: task hook. */
				$summary = sprintf( __( 'The task "%s" was removed from the WordPress schedule, for example after it ran as a one-off or when its owner was deactivated.', 'codecaste-site-activity-tracker' ), $name );
			} else {
				/* translators: %s: task hook. */
				$summary = sprintf( __( 'WordPress registered or re-registered the background task "%s". Core and plugins do this automatically each time a recurring task runs, so it is routine rather than a manual change.', 'codecaste-site-activity-tracker' ), $name );
			}
			return array( 'summary' => $summary, 'evidence' => $evidence, 'routine' => $routine );
		}

		// 3. First-time write of an option with no real value change.
		if ( isset( $meta['option'] ) && 'WPLANG' === $meta['option'] && '' === $after && ( '' === $before || '(not set)' === $before ) ) {
			return array(
				'summary'  => __( 'WordPress writes the language option the first time Settings > General is saved. An empty value means English (US), so the language itself did not change.', 'codecaste-site-activity-tracker' ),
				'evidence' => $evidence,
				'routine'  => true,
			);
		}

		// 4. Attribution by source.
		switch ( $source ) {
			case 'automatic_update':
				$summary = __( 'WordPress ran a background automatic update. No one clicked anything.', 'codecaste-site-activity-tracker' );
				break;
			case 'wp_cli':
				$summary = __( 'Made from the command line with WP-CLI, usually by a developer or a deployment script.', 'codecaste-site-activity-tracker' );
				break;
			case 'scheduled_task':
				$summary = __( 'Made by a scheduled WP-Cron task running in the background.', 'codecaste-site-activity-tracker' );
				break;
			case 'rest_api':
				$summary = __( 'Made through the REST API, for example by the block editor, an app or an external integration.', 'codecaste-site-activity-tracker' );
				break;
			case 'admin':
				if ( 'plugin' === $o_type || 'theme' === $o_type || 'mu-plugin' === $o_type ) {
					/* translators: 1: plugin or theme, 2: request screen. */
					$summary = sprintf( __( 'A logged-in user was in wp-admin and the change was made by code in %1$s%2$s. It may be a side effect of using that plugin or theme, not a direct edit.', 'codecaste-site-activity-tracker' ), $by, '' !== $screen ? ' (' . $screen . ')' : '' );
				} else {
					/* translators: %s: request screen. */
					$summary = sprintf( __( 'A logged-in user made this change in the WordPress admin%s.', 'codecaste-site-activity-tracker' ), '' !== $screen ? ' (' . $screen . ')' : '' );
				}
				break;
			default:
				$summary = __( 'The cause could not be identified from the information available when the change happened.', 'codecaste-site-activity-tracker' );
		}

		return array( 'summary' => $summary, 'evidence' => $evidence, 'routine' => false );
	}

	/**
	 * @param string $type origin_type.
	 * @param string $slug origin_slug.
	 * @return string
	 */
	public static function origin_label( $type, $slug ) {
		switch ( $type ) {
			case 'plugin':
				return sprintf( /* translators: %s: plugin slug. */ __( 'plugin "%s"', 'codecaste-site-activity-tracker' ), $slug );
			case 'mu-plugin':
				return sprintf( /* translators: %s: plugin slug. */ __( 'must-use plugin "%s"', 'codecaste-site-activity-tracker' ), $slug );
			case 'theme':
				return sprintf( /* translators: %s: theme slug. */ __( 'theme "%s"', 'codecaste-site-activity-tracker' ), $slug );
			case 'core':
				return __( 'WordPress core', 'codecaste-site-activity-tracker' );
		}
		return '';
	}
}
