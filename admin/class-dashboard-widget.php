<?php
/**
 * "Recent changes" box for the main WordPress Dashboard (wp-admin/index.php).
 *
 * A short, clean feed: what changed, who did it, when. It needs no setup and can be hidden
 * from Screen Options like any dashboard box. Disable it with:
 *
 *   add_filter( 'site_activity_tracker_show_dashboard_widget', '__return_false' );
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker\Admin;

use SiteActivityTracker\Admin\Pages\Dashboard_Page;
use SiteActivityTracker\Capabilities;
use SiteActivityTracker\Event_Filters;
use SiteActivityTracker\Event_Presenter;
use SiteActivityTracker\Event_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Class Dashboard_Widget
 */
class Dashboard_Widget {

	const ID    = 'site_activity_tracker_recent';
	const LIMIT = 6;

	/** @var Event_Repository */
	private $repo;
	/** @var Event_Presenter */
	private $presenter;
	/** @var callable */
	private $user_names;
	/** @var callable */
	private $can;

	/**
	 * @param Event_Repository $repo       Repository.
	 * @param Event_Presenter  $presenter  Presenter.
	 * @param callable         $user_names Resolves user ids to display names.
	 * @param callable|null    $can        Capability check (defaults to current_user_can).
	 */
	public function __construct( Event_Repository $repo, Event_Presenter $presenter, $user_names, $can = null ) {
		$this->repo       = $repo;
		$this->presenter  = $presenter;
		$this->user_names = $user_names;
		$this->can        = $can ? $can : 'current_user_can';
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'wp_dashboard_setup', array( $this, 'add_widget' ) );
	}

	/**
	 * @return void
	 */
	public function add_widget() {
		if ( ! call_user_func( $this->can, Capabilities::VIEW ) || ! apply_filters( 'site_activity_tracker_show_dashboard_widget', true ) ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, __( 'Recent Changes', 'codecaste-site-activity-tracker' ), array( $this, 'render' ) );
	}

	/**
	 * Prints the box body.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! call_user_func( $this->can, Capabilities::VIEW ) ) {
			return;
		}
		$now     = time();
		$filters = Event_Filters::from_request( array( 'range' => '30d', 'per_page' => self::LIMIT ), $this->presenter->timezone(), $now )->with_human_only();
		$page    = $this->repo->query( $filters );

		$ids = array();
		foreach ( $page['items'] as $item ) {
			if ( null !== $item['user_id'] ) {
				$ids[ $item['user_id'] ] = $item['user_id'];
			}
		}
		$names = (array) call_user_func( $this->user_names, array_values( $ids ) );


		if ( ! $page['items'] ) {
			echo '<p>' . esc_html__( 'No manual changes recorded in the last 30 days.', 'codecaste-site-activity-tracker' ) . '</p>';
		} else {
			echo '<ul class="cm-widget-list">';
			foreach ( $page['items'] as $event ) {
				$row   = $this->presenter->present( $event, $names );
				$class = '' !== $row['impact'] ? ' cm-widget-' . sanitize_html_class( $row['impact'] ) : '';
				echo '<li class="cm-widget-item' . esc_attr( $class ) . '"><span class="cm-widget-dot" aria-hidden="true"></span><div class="cm-widget-main">';
				echo '<strong>' . esc_html( $row['title'] ) . '</strong>';
				if ( '' !== $row['object'] ) {
					echo ' - ' . esc_html( $row['object'] );
				}
				if ( '' !== $row['change'] ) {
					echo ' <span class="cm-widget-change">' . esc_html( $row['change'] ) . '</span>';
				}
				echo '<span class="cm-widget-meta">' . esc_html( $row['actor'] . ' · ' . $this->ago( (int) $row['ts'], $now ) ) . '</span>';
				echo '</div></li>';
			}
			echo '</ul>';
		}
		echo '<p class="cm-widget-foot"><a href="' . esc_url( Dashboard_Page::url() ) . '">' . esc_html__( 'View all changes', 'codecaste-site-activity-tracker' ) . ' &rarr;</a></p>';
	}

	/**
	 * @param int $ts  Event time.
	 * @param int $now Now.
	 * @return string "3 hours ago"
	 */
	private function ago( $ts, $now ) {
		if ( function_exists( 'human_time_diff' ) ) {
			/* translators: %s: human readable time difference, e.g. "3 hours" */
			return sprintf( __( '%s ago', 'codecaste-site-activity-tracker' ), human_time_diff( $ts, $now ) );
		}
		return gmdate( 'Y-m-d H:i', $ts ) . ' UTC';
	}
}
