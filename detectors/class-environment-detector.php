<?php
/**
 * Server environment changes that can break a working site without anyone touching
 * WordPress: today, a change of the PHP version (usually a hosting-panel upgrade).
 *
 * Detection compares one stored value; there is no polling or scanning. The check runs
 * only in admin, cron and WP-CLI requests so public page views never pay for it.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class Environment_Detector
 */
class Environment_Detector extends Detector {

	/** Internal option (site_activity_tracker_ prefix, so it is never monitored itself). Autoloaded: no extra query. */
	const OPTION = 'site_activity_tracker_php_version';

	/**
	 * @return string
	 */
	public function id() {
		return 'environment_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'init', 'check_php_version', 20, 0 );
	}

	/**
	 * @return void
	 */
	public function check_php_version() {
		if ( $this->env->installing() || ! $this->should_check() ) {
			return;
		}
		$current = $this->current_php_version();
		$stored  = get_option( self::OPTION, '' );

		if ( ! is_string( $stored ) || '' === $stored ) {
			update_option( self::OPTION, $current, true ); // First run: remember a baseline, report nothing.
			return;
		}
		if ( $stored === $current ) {
			return;
		}
		update_option( self::OPTION, $current, true );

		$downgrade = version_compare( $current, $stored, '<' );
		$this->emit(
			array(
				'event_type'        => 'environment.php_version_changed',
				'object_type'       => 'server',
				'object_id'         => 'php',
				'object_name'       => 'PHP',
				'action'            => 'updated',
				'before_value'      => $stored,
				'after_value'       => $current,
				'source'            => 'system',
				'source_confidence' => 'medium',
				'metadata'          => array(
					'change' => $downgrade ? 'Downgrade' : 'Upgrade',
					'kind'   => self::same_branch( $stored, $current ) ? 'patch' : 'version',
				),
			)
		);
	}

	/**
	 * @return string "8.3.6" (no distribution suffix such as "-1ubuntu2").
	 */
	protected function current_php_version() {
		return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
	}

	/**
	 * @return bool
	 */
	protected function should_check() {
		return ( function_exists( 'is_admin' ) && is_admin() )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * @param string $a Version.
	 * @param string $b Version.
	 * @return bool True when only the patch number differs (8.3.5 vs 8.3.6).
	 */
	private static function same_branch( $a, $b ) {
		$pa = explode( '.', $a );
		$pb = explode( '.', $b );
		return isset( $pa[0], $pa[1], $pb[0], $pb[1] ) && $pa[0] === $pb[0] && $pa[1] === $pb[1];
	}
}
