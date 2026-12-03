<?php
/**
 * Admin Dashboard page: summary numbers, the list of manual changes, and single-event detail.
 *
 * The list only shows changes made by a person. Automatic updates, WP-Cron runs and other
 * system activity are still stored (kept for the audit trail and the REST API) but are not listed here.
 * All request input is parsed by Event_Filters (whitelists + strict parsing); all output is
 * escaped in the templates at the point of printing.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Admin\Pages;

use SiteActivityTracker\Admin\Rollback;
use SiteActivityTracker\Capabilities;
use SiteActivityTracker\Event_Filters;
use SiteActivityTracker\Event_Presenter;
use SiteActivityTracker\Event_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Class Dashboard_Page
 */
class Dashboard_Page {

	const SLUG = 'site-activity-tracker';

	/** Changes shown per page. */
	const PER_PAGE = 20;

	/** @var Event_Repository */
	private $repo;
	/** @var Event_Presenter */
	private $presenter;
	/** @var callable */
	private $user_names;
	/** @var callable string $capability => bool */
	private $can;

	/**
	 * @param Event_Repository $repo       Repository.
	 * @param Event_Presenter  $presenter  Presenter.
	 * @param callable         $user_names Resolves user ids to display names.
	 * @param callable|null    $can        Capability check (defaults to current_user_can).
	 */
	public function __construct( Event_Repository $repo, Event_Presenter $presenter, callable $user_names, $can = null ) {
		$this->repo       = $repo;
		$this->presenter  = $presenter;
		$this->user_names = $user_names;
		$this->can        = $can ? $can : 'current_user_can';
	}

	/**
	 * Admin URL for this page with the given query args.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Menu callback.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! call_user_func( $this->can, Capabilities::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view Site Activity Tracker.', 'codecaste-site-activity-tracker' ), '', array( 'response' => 403 ) );
		}
		$input = isset( $_GET ) ? wp_unslash( $_GET ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing; every value is whitelisted by Event_Filters.
		$input = is_array( $input ) ? $input : array();

		// Only the page number and a single event id are honoured; the period and size are fixed.
		$request = array(
			'range'    => '7d',
			'per_page' => self::PER_PAGE,
			'paged'    => isset( $input['paged'] ) ? $input['paged'] : 1,
			'event'    => isset( $input['event'] ) ? $input['event'] : 0,
		);
		$filters = Event_Filters::from_request( $request, $this->presenter->timezone(), time() )->with_human_only();

		if ( $filters->event_id() ) {
			$this->render_detail( $filters );
			return;
		}
		$this->render_list( $filters );
	}

	/**
	 * @param Event_Filters $filters Filters (last 7 days, manual changes only).
	 * @return void
	 */
	private function render_list( Event_Filters $filters ) {
		$now    = time();
		$tz     = $this->presenter->timezone();
		$today  = Event_Filters::from_request( array( 'range' => 'today' ), $tz, $now )->with_human_only();

		$today_summary = $this->repo->summary( $today );
		$week_summary  = $this->repo->summary( $filters );
		$result        = $this->repo->query( $filters );

		$ids = array();
		foreach ( $result['items'] as $item ) {
			if ( null !== $item['user_id'] ) {
				$ids[ $item['user_id'] ] = $item['user_id'];
			}
		}
		$names   = (array) call_user_func( $this->user_names, array_values( $ids ) );
		$present = array();
		foreach ( $result['items'] as $item ) {
			$present[] = $this->presenter->present( $item, $names );
		}
		$groups   = $this->presenter->group_by_day( $present, $now );
		$page     = $filters->page();
		$has_more = $result['has_more'];
		$url      = array( __CLASS__, 'url' );

		$this->template(
			'dashboard',
			compact( 'today_summary', 'week_summary', 'groups', 'page', 'has_more', 'url' )
		);
	}

	/**
	 * @param Event_Filters $filters Filters.
	 * @return void
	 */
	private function render_detail( Event_Filters $filters ) {
		$url = array( __CLASS__, 'url' );
		if ( ! call_user_func( $this->can, Capabilities::DETAILS ) ) {
			$this->template( 'event-detail', array( 'denied' => true, 'url' => $url ) );
			return;
		}
		$event = $this->repo->find( $filters->event_id() );
		if ( null === $event ) {
			$this->template( 'event-detail', array( 'missing' => true, 'url' => $url ) );
			return;
		}
		$names = (array) call_user_func( $this->user_names, null !== $event['user_id'] ? array( $event['user_id'] ) : array() );
		$this->template(
			'event-detail',
			array(
				'url'               => $url,
				'detail'            => $this->presenter->detail( $event, $names ),
				'rollback_event_id' => call_user_func( $this->can, Capabilities::MANAGE ) && call_user_func( $this->can, 'manage_options' ) && Rollback::is_supported_event( $event ) ? (int) $event['id'] : 0,
			)
		);
	}

	/**
	 * Includes a view with the given variables in an isolated scope.
	 *
	 * @param string $name Template name.
	 * @param array  $vars Variables.
	 * @return void
	 */
	private function template( $name, array $vars ) {
		( static function ( $__file, $__vars ) {
			extract( $__vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- template scope only.
			include $__file;
		} )( SITE_ACTIVITY_TRACKER_DIR . 'admin/views/' . $name . '.php', $vars );
	}
}
