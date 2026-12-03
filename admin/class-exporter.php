<?php
/**
 * Streaming CSV and JSON exports.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Admin;

use SiteActivityTracker\Capabilities;
use SiteActivityTracker\Event_Filters;
use SiteActivityTracker\Event_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Class Exporter
 */
class Exporter {

	const ACTION      = 'site_activity_tracker_export';
	const NONCE_ACTION = 'site_activity_tracker_export';
	const BATCH_SIZE  = 500;
	const COLUMNS     = array(
		'id',
		'event_uuid',
		'blog_id',
		'event_type',
		'object_type',
		'object_id',
		'object_name',
		'action',
		'user_id',
		'source',
		'source_confidence',
		'confidence',
		'before_value',
		'after_value',
		'impact_level',
		'impact_reason',
		'correlation_id',
		'metadata',
		'event_hash',
		'previous_event_hash',
		'created_at',
	);

	/** @var Event_Repository */
	private $repo;

	/**
	 * @param Event_Repository $repo Event repository.
	 */
	public function __construct( Event_Repository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Builds a nonce-protected export URL preserving normalized filters.
	 *
	 * @param array  $filters Filter args.
	 * @param string $format Export format.
	 * @return string
	 */
	public static function url( array $filters = array(), $format = 'csv' ) {
		$url = add_query_arg(
			array_merge(
				array(
					'action' => self::ACTION,
					'format' => $format,
				),
				$filters
			),
			admin_url( 'admin-post.php' )
		);
		return wp_nonce_url( $url, self::NONCE_ACTION );
	}

	/**
	 * Handles a protected administrator export request.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( Capabilities::EXPORT ) ) {
			wp_die( esc_html__( 'You do not have permission to export Site Activity Tracker records.', 'codecaste-site-activity-tracker' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		$input  = isset( $_GET ) ? wp_unslash( $_GET ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$input  = is_array( $input ) ? $input : array();
		$format = isset( $input['format'] ) ? sanitize_key( $input['format'] ) : '';
		if ( ! in_array( $format, array( 'csv', 'json' ), true ) ) {
			wp_die( esc_html__( 'The requested export format is not supported.', 'codecaste-site-activity-tracker' ), '', array( 'response' => 400 ) );
		}
		unset( $input['action'], $input['format'], $input['_wpnonce'], $input['_wp_http_referer'] );
		if ( isset( $input['range'] ) && 'custom' === $input['range'] && empty( $input['from'] ) && empty( $input['to'] ) ) {
			wp_die( esc_html__( 'Pick a day to export, or choose a different period.', 'codecaste-site-activity-tracker' ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		$filters = Event_Filters::from_request( $input, wp_timezone(), time() );

		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Disposition: attachment; filename="site-activity-tracker-' . $filters->range() . '-' . gmdate( 'Y-m-d-His' ) . '.' . $format . '"' );
			header( 'csv' === $format ? 'Content-Type: text/csv; charset=utf-8' : 'Content-Type: application/json; charset=utf-8' );
		}
		$this->stream( $filters, $format, static function ( $chunk ) {
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated export data.
		} );
		exit;
	}

	/**
	 * Streams all matching events in bounded batches.
	 *
	 * @param Event_Filters $filters Validated filter set.
	 * @param string        $format csv|json.
	 * @param callable      $write  Receives the next output chunk.
	 * @return int Number of exported rows.
	 */
	public function stream( Event_Filters $filters, $format, $write ) {
		if ( ! in_array( $format, array( 'csv', 'json' ), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported Site Activity Tracker export format.' );
		}
		if ( ! is_callable( $write ) ) {
			throw new \InvalidArgumentException( 'Export output callback must be callable.' );
		}

		$count  = 0;
		$offset = 0;
		$first  = true;
		$max_id = $this->repo->latest_id();
		if ( 'csv' === $format ) {
			call_user_func( $write, $this->csv_line( self::COLUMNS ) );
		} else {
			call_user_func( $write, '[' );
		}

		while ( true ) {
			$rows = $this->repo->query_batch( $filters, self::BATCH_SIZE, $offset, $max_id );
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				if ( 'csv' === $format ) {
					$values = array();
					foreach ( self::COLUMNS as $column ) {
						$value = array_key_exists( $column, $row ) ? $row[ $column ] : null;
						if ( 'metadata' === $column ) {
							$value = $this->encode_json( $value );
						}
						$values[] = self::csv_safe_cell( $value );
					}
					call_user_func( $write, $this->csv_line( $values ) );
				} else {
					$json = $this->encode_json( $row );
					call_user_func( $write, ( $first ? '' : ',' ) . $json );
					$first = false;
				}
				++$count;
			}
			$offset += count( $rows );
			if ( count( $rows ) < self::BATCH_SIZE ) {
				break;
			}
		}

		if ( 'json' === $format ) {
			call_user_func( $write, ']' );
		}
		return $count;
	}

	/**
	 * Prefixes spreadsheet-formula cells with a space.
	 *
	 * @param mixed $value CSV cell.
	 * @return string
	 */
	public static function csv_safe_cell( $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			$value = $value ? '1' : '0';
		} elseif ( ! is_scalar( $value ) ) {
			$value = self::encode_scalar_json( $value );
		}
		$value = (string) $value;
		if ( 1 === preg_match( '/^[\x00-\x20]*[=+\-@]/', $value ) ) {
			$value = ' ' . $value;
		}
		return $value;
	}

	/**
	 * Builds a single RFC-4180 CSV line in memory without any filesystem calls.
	 *
	 * @param array $cells CSV cells.
	 * @return string
	 */
	private function csv_line( array $cells ) {
		$parts = array();
		foreach ( $cells as $cell ) {
			$cell    = (string) $cell;
			$cell    = str_replace( '"', '""', $cell );
			$parts[] = '"' . $cell . '"';
		}
		return implode( ',', $parts ) . "\n";
	}

	/**
	 * @param mixed $value Value to encode.
	 * @return string
	 */
	private function encode_json( $value ) {
		$json = wp_json_encode( $value );
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'Could not encode Site Activity Tracker export data as JSON.' );
		}
		return $json;
	}

	/**
	 * @param mixed $value Value to encode.
	 * @return string
	 */
	private static function encode_scalar_json( $value ) {
		$json = wp_json_encode( $value );
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'Could not encode a Site Activity Tracker export cell.' );
		}
		return $json;
	}
}
