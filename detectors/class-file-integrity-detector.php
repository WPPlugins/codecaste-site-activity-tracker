<?php
/**
 * Bounded integrity checks for WordPress core and PHP files in wp-content.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * Class File_Integrity_Detector
 */
class File_Integrity_Detector extends Detector {

	const HOOK                    = 'site_activity_tracker_file_scan';
	const CONTINUE_HOOK           = 'site_activity_tracker_file_scan_continue';
	const BASELINE_OPTION         = 'site_activity_tracker_file_baseline';
	const CURSOR_OPTION           = 'site_activity_tracker_file_scan_cursor';
	const BASELINE_READY_OPTION   = 'site_activity_tracker_file_baseline_ready';
	const TIME_BUDGET             = 2.0;

	/** @var array|null Injected scan roots, keyed by a short display label. */
	private $test_roots;

	/** @var callable */
	private $clock;

	/**
	 * @param \SiteActivityTracker\Event_Manager $events Event manager.
	 * @param \SiteActivityTracker\Context       $context Request context.
	 * @param \SiteActivityTracker\Environment   $env Environment reader.
	 * @param array|null                   $roots Optional roots for tests.
	 * @param callable|null                $clock Optional clock for tests.
	 */
	public function __construct( $events, $context, $env, $roots = null, $clock = null ) {
		parent::__construct( $events, $context, $env );
		$this->test_roots = is_array( $roots ) ? $roots : null;
		$this->clock      = $clock ? $clock : static function () {
			return microtime( true );
		};
	}

	/**
	 * @return string
	 */
	public function id() {
		return 'file_integrity_detector';
	}

	/**
	 * @return void
	 */
	public function register() {
		$this->listen( 'init', 'check_critical_files', 1, 0 );
		$this->listen( self::HOOK, 'run_scan', 10, 0 );
		$this->listen( self::CONTINUE_HOOK, 'run_scan', 10, 0 );
		$this->listen( 'upgrader_process_complete', 'on_upgrader_complete', 10, 2 );
		self::ensure_scheduled();
	}

	/**
	 * Ensures the daily scan exists. Called at registration and activation.
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::HOOK );
		}
	}

	/**
	 * Stops file scans on deactivation.
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK );
	}

	/**
	 * Continues a scan shortly when the current invocation used its full budget.
	 *
	 * @return void
	 */
	public static function schedule_continuation() {
		if ( ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::CONTINUE_HOOK );
		}
	}

	/**
	 * Checks wp-config.php and .htaccess independently of the batched scan.
	 *
	 * @return void
	 */
	public function check_critical_files() {
		$baseline = get_option( self::BASELINE_OPTION, array() );
		$baseline = is_array( $baseline ) ? $baseline : array();
		$files    = array(
			'wp-config.php' => $this->config_file(),
			'.htaccess'     => \SiteActivityTracker\Paths::home_file( '.htaccess' ),
		);
		$changed  = false;

		foreach ( $files as $name => $path ) {
			$key = '@critical/' . $name;
			if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) ) {
				if ( ! isset( $baseline[ $key ] ) || 'missing' !== $baseline[ $key ] ) {
					$changed = true;
					if ( isset( $baseline[ $key ] ) ) {
						$this->emit(
							array(
								'event_type'   => 'file.config_changed',
								'object_type'  => 'file',
								'object_id'    => $name,
								'object_name'  => $name,
								'action'       => 'config_changed',
								'before_value' => substr( $baseline[ $key ], 0, 12 ),
								'after_value'  => 'missing',
								'metadata'     => array( 'file' => $name ),
							)
						);
					}
					$baseline[ $key ] = 'missing';
				}
				continue;
			}
			$hash = hash_file( 'sha256', $path );
			if ( false === $hash ) {
				$this->report_error( 'Could not hash critical file: ' . $name );
				continue;
			}

			if ( ! isset( $baseline[ $key ] ) || $baseline[ $key ] !== $hash ) {
				$changed = true;
				if ( isset( $baseline[ $key ] ) ) {
					if ( 'missing' !== $baseline[ $key ] ) {
						$this->emit(
							array(
								'event_type'   => 'file.config_changed',
								'object_type'  => 'file',
								'object_id'    => $name,
								'object_name'  => $name,
								'action'       => 'config_changed',
								'before_value' => substr( $baseline[ $key ], 0, 12 ),
								'after_value'  => substr( $hash, 0, 12 ),
								'metadata'     => array( 'file' => $name ),
							)
						);
					} elseif ( 'missing' === $baseline[ $key ] ) {
						$this->emit(
							array(
								'event_type'   => 'file.config_changed',
								'object_type'  => 'file',
								'object_id'    => $name,
								'object_name'  => $name,
								'action'       => 'config_changed',
								'before_value' => 'missing',
								'after_value'  => substr( $hash, 0, 12 ),
								'metadata'     => array( 'file' => $name ),
							)
						);
					}
				}
				$baseline[ $key ] = $hash;
			}
		}

		if ( $changed ) {
			update_option( self::BASELINE_OPTION, $baseline, false );
		}
	}

	/**
	 * Checks wp-config.php in either supported WordPress location.
	 *
	 * @return string|null
	 */
	private function config_file() {
		$candidates = array(
			rtrim( ABSPATH, '/\\' ) . DIRECTORY_SEPARATOR . 'wp-config.php',
			dirname( rtrim( ABSPATH, '/\\' ) ) . DIRECTORY_SEPARATOR . 'wp-config.php',
		);
		foreach ( $candidates as $candidate ) {
			if ( is_file( $candidate ) && is_readable( $candidate ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Resumes a PHP-file scan for no more than the configured time budget.
	 *
	 * @param float $time_budget Seconds; capped at the product limit.
	 * @return array Scan status.
	 */
	public function run_scan( $time_budget = self::TIME_BUDGET ) {
		$started    = (float) call_user_func( $this->clock );
		$time_budget = max( 0.05, min( self::TIME_BUDGET, (float) $time_budget ) );
		$roots      = $this->scan_roots();
		$baseline   = get_option( self::BASELINE_OPTION, array() );
		$baseline   = is_array( $baseline ) ? $baseline : array();
		$ready      = (bool) get_option( self::BASELINE_READY_OPTION, false );
		$state      = get_option( self::CURSOR_OPTION, array() );

		if ( ! is_array( $state ) || ! isset( $state['complete'] ) || $state['complete'] ) {
			$state = array(
				'pending'      => array_values( $roots ),
				'current'      => '',
				'after'        => '',
				'initializing' => ! $ready,
				'complete'     => false,
			);
		}
		if ( ! isset( $state['pending'] ) || ! is_array( $state['pending'] ) ) {
			$state['pending'] = array_values( $roots );
		}
		if ( ! isset( $state['current'] ) || ! is_string( $state['current'] ) ) {
			$state['current'] = '';
		}
		if ( ! isset( $state['after'] ) || ! is_string( $state['after'] ) ) {
			$state['after'] = '';
		}
		$initializing = ! empty( $state['initializing'] );
		$processed    = 0;
		$finished     = false;

		while ( true ) {
			if ( '' === $state['current'] ) {
				if ( empty( $state['pending'] ) ) {
					$finished = true;
					break;
				}
				$state['current'] = (string) array_shift( $state['pending'] );
				$state['after']   = '';
			}

			if ( ! $this->inside_scan_root( $state['current'], $roots ) ) {
				$this->report_error( 'Discarded an invalid file scan cursor directory.' );
				$state['current'] = '';
				$state['after']   = '';
				continue;
			}

			$entries = @scandir( $state['current'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $entries ) {
				$this->report_error( 'Could not read a directory during file integrity scan.' );
				$state['current'] = '';
				$state['after']   = '';
				continue;
			}
			sort( $entries, SORT_STRING );
			$paused = false;

			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry || $entry <= $state['after'] ) {
					continue;
				}
				$path = $state['current'] . DIRECTORY_SEPARATOR . $entry;
				if ( is_link( $path ) ) {
				} elseif ( is_dir( $path ) ) {
					if ( $this->inside_scan_root( $path, $roots ) ) {
						$state['pending'][] = $path;
					}
				} elseif ( is_file( $path ) && 'php' === strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) ) ) {
					$this->inspect_php_file( $path, $roots, $baseline, $initializing );
					++$processed;
				}

				$state['after'] = $entry;
				if ( (float) call_user_func( $this->clock ) - $started >= $time_budget ) {
					$paused = true;
					break;
				}
			}

			if ( ! $paused ) {
				$state['current'] = '';
				$state['after']   = '';
			} else {
				break;
			}
		}

		update_option( self::BASELINE_OPTION, $baseline, false );
		if ( $finished ) {
			update_option( self::BASELINE_READY_OPTION, true, false );
			update_option(
				self::CURSOR_OPTION,
				array( 'complete' => true ),
				false
			);
			wp_clear_scheduled_hook( self::CONTINUE_HOOK );
		} else {
			$state['complete'] = false;
			update_option( self::CURSOR_OPTION, $state, false );
			self::schedule_continuation();
		}

		return array(
			'processed' => $processed,
			'finished'  => $finished,
		);
	}

	/**
	 * Records a newly discovered or changed PHP file and advances its baseline.
	 *
	 * @param string $path File path.
	 * @param array  $roots Scan roots.
	 * @param array  $baseline Baseline, updated by reference.
	 * @param bool   $initializing Whether the initial baseline is still being built.
	 * @return void
	 */
	private function inspect_php_file( $path, array $roots, array &$baseline, $initializing ) {
		$real = realpath( $path );
		if ( false === $real || ! $this->inside_scan_root( $real, $roots ) ) {
			return;
		}
		$relative = $this->relative_file_name( $real, $roots );
		if ( '' === $relative ) {
			return;
		}
		$hash = hash_file( 'sha256', $real );
		if ( false === $hash ) {
			$this->report_error( 'Could not hash PHP file during integrity scan: ' . $relative );
			return;
		}

		if ( ! isset( $baseline[ $relative ] ) ) {
			if ( ! $initializing ) {
				$this->emit_file_event( 'file.unknown_php_detected', $relative, 'unknown_php_detected', null, $hash );
			}
			$baseline[ $relative ] = $hash;
			return;
		}
		if ( $baseline[ $relative ] !== $hash ) {
			if ( ! $initializing ) {
				$this->emit_file_event( 'file.editor_changed', $relative, 'editor_changed', $baseline[ $relative ], $hash );
			}
			$baseline[ $relative ] = $hash;
		}
	}

	/**
	 * @param string      $type Event type.
	 * @param string      $relative Relative path.
	 * @param string      $action Event action.
	 * @param string|null $before Old SHA-256.
	 * @param string      $after New SHA-256.
	 * @return void
	 */
	private function emit_file_event( $type, $relative, $action, $before, $after ) {
		$this->emit(
			array(
				'event_type'   => $type,
				'object_type'  => 'file',
				'object_id'    => $relative,
				'object_name'  => $relative,
				'action'       => $action,
				'before_value' => null === $before ? null : substr( $before, 0, 12 ),
				'after_value'  => substr( $after, 0, 12 ),
				'metadata'     => array( 'file' => $relative ),
			)
		);
	}

	/**
	 * Fetches WordPress.org checksums after a core update and checks local core files.
	 *
	 * @param mixed $upgrader Upgrader instance.
	 * @param mixed $hook_extra Update context.
	 * @return void
	 */
	public function on_upgrader_complete( $upgrader, $hook_extra ) {
		unset( $upgrader );
		if ( ! is_array( $hook_extra ) || ! isset( $hook_extra['type'] ) || 'core' !== $hook_extra['type'] ) {
			return;
		}

		$update_file = rtrim( ABSPATH, '/\\' ) . '/wp-admin/includes/update.php';
		if ( ! function_exists( 'get_core_checksums' ) && is_readable( $update_file ) ) {
			require_once $update_file;
		}
		if ( ! function_exists( 'get_core_checksums' ) ) {
			$this->report_error( 'WordPress core checksum API is unavailable.' );
			return;
		}

		$version  = $this->env->core_version();
		$locale   = function_exists( 'get_locale' ) ? get_locale() : 'en_US';
		$checksums = get_core_checksums( $version, $locale );
		if ( ! is_array( $checksums ) ) {
			$this->report_error( 'Could not retrieve WordPress core checksums.' );
			return;
		}
		$this->verify_core_checksums( $checksums );
	}

	/**
	 * Compares supplied WordPress.org MD5 checksums with local core files.
	 *
	 * @param array $checksums Relative core file paths => expected checksums.
	 * @return int Number of modified or missing files.
	 */
	public function verify_core_checksums( array $checksums ) {
		$root      = realpath( ABSPATH );
		$modified  = 0;
		if ( false === $root ) {
			$this->report_error( 'WordPress root is not available for checksum verification.' );
			return 0;
		}

		foreach ( $checksums as $relative => $expected ) {
			if ( ! is_string( $relative ) || ! is_string( $expected ) || '' === $relative
				|| false !== strpos( $relative, '..' ) || false !== strpos( $relative, '\\' )
				|| '/' === $relative[0] || 1 !== preg_match( '/^[A-Za-z0-9_\.\/-]+\z/', $relative )
				|| 1 !== preg_match( '/^[a-f0-9]{32}\z/i', $expected )
				|| 0 === strpos( $relative, 'wp-content/' ) ) {
				continue;
			}
			$path = realpath( $root . DIRECTORY_SEPARATOR . $relative );
			$inside_root = false !== $path && 0 === strpos( $path, rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR );
			$actual      = $inside_root && is_file( $path ) ? md5_file( $path ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_md5
			if ( false !== $actual && strtolower( $expected ) === strtolower( $actual ) ) {
				continue;
			}
			$this->emit(
				array(
					'event_type'   => 'file.core_modified',
					'object_type'  => 'file',
					'object_id'    => $relative,
					'object_name'  => $relative,
					'action'       => 'core_modified',
					'before_value' => strtolower( $expected ),
					'after_value'  => false === $actual ? 'missing' : strtolower( $actual ),
					'metadata'     => array( 'file' => $relative ),
				)
			);
			++$modified;
		}
		return $modified;
	}

	/**
	 * Gets the PHP-bearing WordPress content roots.
	 *
	 * @return array Label => canonical directory.
	 */
	private function scan_roots() {
		if ( null !== $this->test_roots ) {
			$candidates = $this->test_roots;
		} else {
			$content    = \SiteActivityTracker\Paths::content_dir();
			$candidates = array(
				'plugins' => \SiteActivityTracker\Paths::plugins_dir(),
				'themes'  => function_exists( 'get_theme_root' ) ? get_theme_root() : $content . '/themes',
				'uploads' => $content . '/uploads',
			);
			if ( function_exists( 'wp_upload_dir' ) ) {
				$uploads = wp_upload_dir( null, false );
				if ( is_array( $uploads ) && ! empty( $uploads['basedir'] ) ) {
					$candidates['uploads'] = $uploads['basedir'];
				}
			}
		}

		$roots = array();
		foreach ( $candidates as $label => $candidate ) {
			if ( ! is_string( $candidate ) || ! is_dir( $candidate ) ) {
				continue;
			}
			$real = realpath( $candidate );
			if ( false !== $real ) {
				$roots[ sanitize_key( (string) $label ) ] = rtrim( $real, '/\\' );
			}
		}
		return $roots;
	}

	/**
	 * @param string $path Candidate directory.
	 * @param array  $roots Permitted roots.
	 * @return bool
	 */
	private function inside_scan_root( $path, array $roots ) {
		$real = realpath( $path );
		if ( false === $real ) {
			return false;
		}
		foreach ( $roots as $root ) {
			if ( $real === $root || 0 === strpos( $real, rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $path Canonical file path.
	 * @param array  $roots Permitted roots.
	 * @return string Relative path prefixed by its root label.
	 */
	private function relative_file_name( $path, array $roots ) {
		foreach ( $roots as $label => $root ) {
			$prefix = rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR;
			if ( 0 === strpos( $path, $prefix ) ) {
				return $label . '/' . str_replace( DIRECTORY_SEPARATOR, '/', substr( $path, strlen( $prefix ) ) );
			}
		}
		return '';
	}

	/**
	 * @param string $message Error message.
	 * @return void
	 */
	private function report_error( $message ) {
		do_action( 'site_activity_tracker_error', new \RuntimeException( $message ) );
	}
}
