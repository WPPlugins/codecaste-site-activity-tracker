<?php
/**
 * REST API Controller for Site Activity Tracker.
 *
 * Exposes endpoints:
 *  GET /wp-json/site-activity-tracker/v1/changes
 *  GET /wp-json/site-activity-tracker/v1/changes/{id}
 *  GET /wp-json/site-activity-tracker/v1/summary
 *  GET /wp-json/site-activity-tracker/v1/investigations
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\API;

use SiteActivityTracker\Event_Repository;
use SiteActivityTracker\Event_Filters;
use SiteActivityTracker\Investigation_Engine;
use SiteActivityTracker\Capabilities;
use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class REST_Controller
 */
class REST_Controller extends WP_REST_Controller {

	/** @var string Namespace */
	protected $namespace = 'site-activity-tracker/v1';

	/** @var Event_Repository */
	private $repo;

	/** @var Investigation_Engine */
	private $investigator;

	/**
	 * @param Event_Repository $repo Repository.
	 */
	public function __construct( Event_Repository $repo ) {
		$this->repo         = $repo;
		$this->investigator = new Investigation_Engine( $repo );
	}

	/**
	 * Registers REST routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/changes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_changes' ),
					'permission_callback' => array( $this, 'check_view_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/changes/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_change' ),
					'permission_callback' => array( $this, 'check_details_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/summary',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_summary' ),
					'permission_callback' => array( $this, 'check_view_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/investigations',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_investigation' ),
					'permission_callback' => array( $this, 'check_details_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/export',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_export' ),
					'permission_callback' => array( $this, 'check_export_permission' ),
				),
			)
		);
	}

	/**
	 * Permission check: requires `view_site_activity_tracker` capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function check_view_permission( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'Authentication is required to access Site Activity Tracker data.', 'codecaste-site-activity-tracker' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( Capabilities::VIEW ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to view Site Activity Tracker records.', 'codecaste-site-activity-tracker' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Permission check: requires `view_site_activity_tracker_details` capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function check_details_permission( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'Authentication is required to access Site Activity Tracker details.', 'codecaste-site-activity-tracker' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( Capabilities::DETAILS ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to view detailed Site Activity Tracker records or investigations.', 'codecaste-site-activity-tracker' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Permission check for event exports.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function check_export_permission( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'Authentication is required to export Site Activity Tracker data.', 'codecaste-site-activity-tracker' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( Capabilities::EXPORT ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to export Site Activity Tracker records.', 'codecaste-site-activity-tracker' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Backward compatibility alias.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function check_permission( $request ) {
		return $this->check_view_permission( $request );
	}

	/**
	 * GET /changes
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_changes( $request ) {
		$params  = $request->get_params();
		$filters = Event_Filters::from_request( array(
			'range'    => isset( $params['range'] ) ? sanitize_text_field( $params['range'] ) : 'today',
			'category' => isset( $params['category'] ) ? sanitize_text_field( $params['category'] ) : '',
			'user'     => isset( $params['user'] ) ? sanitize_text_field( $params['user'] ) : '',
			'source'   => isset( $params['source'] ) ? sanitize_text_field( $params['source'] ) : '',
			'impact'   => isset( $params['impact'] ) ? sanitize_text_field( $params['impact'] ) : '',
			's'        => isset( $params['s'] ) ? sanitize_text_field( $params['s'] ) : '',
			'paged'    => isset( $params['page'] ) ? (int) $params['page'] : 1,
			'per_page' => isset( $params['per_page'] ) ? (int) $params['per_page'] : 25,
		), wp_timezone(), time() );

		$result = $this->repo->query( $filters );
		if ( ! current_user_can( Capabilities::DETAILS ) && isset( $result['items'] ) && is_array( $result['items'] ) ) {
			$result['items'] = array_map( array( __CLASS__, 'redact_details' ), $result['items'] );
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Removes detail-only fields (values, metadata, hashes) for users who may list but not inspect events.
	 *
	 * @param array $item Event row.
	 * @return array
	 */
	public static function redact_details( $item ) {
		if ( ! is_array( $item ) ) {
			return $item;
		}
		foreach ( array( 'before_value', 'after_value', 'metadata', 'event_hash', 'previous_event_hash', 'impact_reason', 'correlation_id' ) as $field ) {
			unset( $item[ $field ] );
		}
		return $item;
	}

	/**
	 * GET /changes/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_change( $request ) {
		$id    = (int) $request['id'];
		$event = $this->repo->find( $id );
		if ( ! $event ) {
			return new WP_Error(
				'rest_event_not_found',
				__( 'Event not found.', 'codecaste-site-activity-tracker' ),
				array( 'status' => 404 )
			);
		}
		return new WP_REST_Response( $event, 200 );
	}

	/**
	 * GET /summary
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_summary( $request ) {
		$params  = $request->get_params();
		$filters = Event_Filters::from_request( array(
			'range' => isset( $params['range'] ) ? sanitize_text_field( $params['range'] ) : 'today',
		), wp_timezone(), time() );

		$summary = $this->repo->summary( $filters );
		return new WP_REST_Response( $summary, 200 );
	}

	/**
	 * GET /investigations
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_investigation( $request ) {
		$params   = $request->get_params();
		$problem  = isset( $params['problem'] ) ? sanitize_text_field( $params['problem'] ) : '';
		$working  = isset( $params['working_ts'] ) ? (int) $params['working_ts'] : ( time() - 86400 );
		$detected = isset( $params['detected_ts'] ) ? (int) $params['detected_ts'] : time();

		$analysis = $this->investigator->investigate_incident( $problem, $working, $detected );
		return new WP_REST_Response( $analysis, 200 );
	}

	/**
	 * GET /export (JSON only; pagination remains bounded by Event_Filters).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_export( $request ) {
		$params  = $request->get_params();
		$filters = Event_Filters::from_request(
			array(
				'range'    => isset( $params['range'] ) ? sanitize_text_field( $params['range'] ) : 'today',
				'from'     => isset( $params['from'] ) ? sanitize_text_field( $params['from'] ) : '',
				'to'       => isset( $params['to'] ) ? sanitize_text_field( $params['to'] ) : '',
				'category' => isset( $params['category'] ) ? $params['category'] : array(),
				'user'     => isset( $params['user'] ) ? sanitize_text_field( $params['user'] ) : 'all',
				'source'   => isset( $params['source'] ) ? $params['source'] : array(),
				'impact'   => isset( $params['impact'] ) ? $params['impact'] : array(),
				's'        => isset( $params['s'] ) ? sanitize_text_field( $params['s'] ) : '',
				'paged'    => isset( $params['page'] ) ? $params['page'] : 1,
				'per_page' => isset( $params['per_page'] ) ? $params['per_page'] : Event_Filters::MAX_PER_PAGE,
			),
			wp_timezone(),
			time()
		);
		return new WP_REST_Response( $this->repo->query( $filters ), 200 );
	}
}
