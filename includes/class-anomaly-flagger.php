<?php
/**
 * Deterministic review flags for events that warrant extra attention.
 *
 * These are heuristics for triage, not claims that an account or site was compromised.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

class Anomaly_Flagger {

	const EVENT_RULES = array(
		'user.brute_force_detected' => array( 'authentication_burst', 'Repeated failed sign-ins were detected in a short period.' ),
		'user.app_password_created' => array( 'new_api_credential', 'A new application password was created; confirm that the account owner requested it.' ),
		'security.option_changed' => array( 'security_setting', 'A security-sensitive site setting changed; confirm that the change was authorized.' ),
		'file.config_changed' => array( 'server_configuration', 'A server configuration file changed; verify the change with your hosting or deployment records.' ),
		'file.core_modified' => array( 'core_file_integrity', 'A WordPress core file differs from its expected checksum.' ),
		'plugin.auto_update_failed' => array( 'update_failure', 'A plugin update failed and may need attention.' ),
		'theme.auto_update_failed' => array( 'update_failure', 'A theme update failed and may need attention.' ),
		'core.auto_update_failed' => array( 'update_failure', 'A WordPress core update failed and may need attention.' ),
	);

	/**
	 * Returns named flags derived only from the recorded event.
	 *
	 * @param array $event Hydrated event row.
	 * @return array[] Each flag has a stable code and plain-language explanation.
	 */
	public static function flags( array $event ) {
		$type  = isset( $event['event_type'] ) ? (string) $event['event_type'] : '';
		$flags = array();
		if ( isset( self::EVENT_RULES[ $type ] ) ) {
			$flags[] = array( 'code' => self::EVENT_RULES[ $type ][0], 'label' => self::EVENT_RULES[ $type ][1] );
		}

		if ( ! empty( $event['impact_level'] ) && 'high' === $event['impact_level'] && isset( $event['confidence'] ) && 'low' === $event['confidence'] ) {
			$flags[] = array(
				'code'  => 'high_impact_low_confidence',
				'label' => 'This high-impact event has low detection confidence; verify the underlying change independently.',
			);
		}
		return $flags;
	}
}
