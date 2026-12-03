<?php
/**
 * What Changed & Incident Investigation Engine.
 *
 * Provides deterministic timeline investigation and evidence-oriented incident analysis.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Investigation_Engine
 */
class Investigation_Engine {

	const RELEVANCE_HIGHLY     = 'highly_relevant';
	const RELEVANCE_RELEVANT   = 'relevant';
	const RELEVANCE_POTENTIAL  = 'potentially_relevant';
	const RELEVANCE_LOW        = 'low_relevance';

	/** @var Event_Repository */
	private $repo;

	/**
	 * @param Event_Repository $repo Repository.
	 */
	public function __construct( Event_Repository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * Mode 1: What Changed Investigation.
	 *
	 * @param Event_Filters $filters Filters for range, category, user, source, impact.
	 * @return array array( 'summary' => array, 'events' => array, 'sessions' => array )
	 */
	public function investigate_changes( Event_Filters $filters ) {
		$summary = $this->repo->summary( $filters );
		$page    = $this->repo->query( $filters );
		$grouped = Event_Correlator::group_sessions( $page['items'] );

		return array(
			'summary'     => $summary,
			'events'      => $page['items'],
			'has_more'    => $page['has_more'],
			'sessions'    => $grouped['sessions'],
			'standalone'  => $grouped['standalone'],
		);
	}

	/**
	 * Mode 2: Incident Investigation.
	 *
	 * Analyzes events occurring between last known working time and problem detected time.
	 *
	 * @param string $problem_description Human description of issue (e.g. "Checkout broken").
	 * @param int    $working_ts          Unix timestamp of last known working time.
	 * @param int    $detected_ts         Unix timestamp of problem detected time.
	 * @return array array( 'incident' => array, 'relevant_changes' => array[] )
	 */
	public function investigate_incident( $problem_description, $working_ts, $detected_ts, $analysis_limit = 100 ) {
		$analysis_limit = max( 1, (int) $analysis_limit );
		$working_ts     = max( 0, (int) $working_ts );
		$detected_ts    = max( 0, (int) $detected_ts );

		// Validate timestamps and safely handle reversed ranges
		if ( $working_ts > $detected_ts ) {
			$temp        = $working_ts;
			$working_ts  = $detected_ts;
			$detected_ts = $temp;
		}

		// Use the existing factory for exact window query [working_ts, detected_ts)
		$filters = Event_Filters::for_window( $working_ts, $detected_ts, array(
			'per_page' => $analysis_limit,
		) );

		// Empty window check: when working_ts === detected_ts
		if ( $working_ts === $detected_ts ) {
			return array(
				'incident' => array(
					'problem'        => $problem_description,
					'working_time'   => gmdate( 'Y-m-d H:i:s', $working_ts ) . ' UTC',
					'detected_time'  => gmdate( 'Y-m-d H:i:s', $detected_ts ) . ' UTC',
					'working_ts'     => $working_ts,
					'detected_ts'    => $detected_ts,
					'total_changes'  => 0,
					'total_matching' => 0,
					'analyzed_count' => 0,
					'is_truncated'   => false,
					'analysis_limit' => $analysis_limit,
				),
				'relevant_changes' => array(),
			);
		}

		$page         = $this->repo->query( $filters );
		$events       = $page['items'];
		$count_data   = $this->repo->count( $filters, Event_Repository::COUNT_CAP );
		$total_count  = $count_data['count'];
		$is_capped    = $count_data['capped'];
		$is_truncated = count( $events ) < $total_count || $is_capped || ! empty( $page['has_more'] );

		$ranked   = array();
		$desc     = strtolower( (string) $problem_description );
		$symptoms = Symptom_Matcher::detect( $desc );

		foreach ( $events as $event ) {
			$rank     = self::rank_relevance( $event, $desc, $working_ts, $detected_ts, $symptoms );
			$ranked[] = array(
				'event'           => $event,
				'relevance_tier'  => $rank['tier'],
				'relevance_label' => $rank['label'],
				'reason'          => $rank['reason'],
				'fact'            => self::format_fact( $event ),
				'inference'       => sprintf( '%s change occurred %s before issue detection.', ucfirst( $event['object_type'] ), self::format_time_diff( $event['created_ts'], $detected_ts ) ),
			);
		}

		// Sort ranked events: Highly Relevant -> Relevant -> Potentially Relevant -> Low Relevance
		$tier_order = array(
			self::RELEVANCE_HIGHLY    => 1,
			self::RELEVANCE_RELEVANT  => 2,
			self::RELEVANCE_POTENTIAL => 3,
			self::RELEVANCE_LOW       => 4,
		);

		usort( $ranked, static function ( $a, $b ) use ( $tier_order ) {
			$ta = isset( $tier_order[ $a['relevance_tier'] ] ) ? $tier_order[ $a['relevance_tier'] ] : 5;
			$tb = isset( $tier_order[ $b['relevance_tier'] ] ) ? $tier_order[ $b['relevance_tier'] ] : 5;
			if ( $ta !== $tb ) {
				return $ta <=> $tb;
			}
			return $b['event']['created_ts'] <=> $a['event']['created_ts'];
		} );

		return array(
			'incident' => array(
				'problem'        => $problem_description,
				'working_time'   => gmdate( 'Y-m-d H:i:s', $working_ts ) . ' UTC',
				'detected_time'  => gmdate( 'Y-m-d H:i:s', $detected_ts ) . ' UTC',
				'working_ts'     => $working_ts,
				'detected_ts'    => $detected_ts,
				'total_changes'  => $total_count,
				'total_matching' => $total_count,
				'analyzed_count' => count( $events ),
				'is_truncated'   => $is_truncated,
				'is_capped'      => $is_capped,
				'analysis_limit' => $analysis_limit,
			),
			'relevant_changes' => $ranked,
		);
	}

	/**
	 * Computes deterministic relevance rank for an event relative to the problem description.
	 *
	 * @param array  $event       Event array.
	 * @param string $problem_kw  Lowercase problem keyword.
	 * @param int    $working_ts  Working timestamp.
	 * @param int    $detected_ts Detected timestamp.
	 * @return array array( 'tier' => string, 'label' => string, 'reason' => string )
	 */
	private static function rank_relevance( array $event, $problem_kw, $working_ts, $detected_ts, array $symptoms = array() ) {
		$type   = $event['event_type'];
		$name   = strtolower( $event['object_name'] );
		$impact = $event['impact_level'];

		// Direct domain matches
		$is_checkout = false !== strpos( $problem_kw, 'checkout' ) || false !== strpos( $problem_kw, 'payment' ) || false !== strpos( $problem_kw, 'order' ) || false !== strpos( $problem_kw, 'cart' );
		$is_homepage = false !== strpos( $problem_kw, 'home' ) || false !== strpos( $problem_kw, 'front' ) || false !== strpos( $problem_kw, 'layout' );

		if ( $is_checkout && ( 0 === strpos( $type, 'woocommerce.' ) || false !== strpos( $name, 'woocommerce' ) || false !== strpos( $name, 'stripe' ) || false !== strpos( $name, 'paypal' ) ) ) {
			return array(
				'tier'   => self::RELEVANCE_HIGHLY,
				'label'  => 'Highly Relevant',
				'reason' => 'This change directly affects commerce or checkout functionality.',
			);
		}

		if ( $is_homepage && ( 'theme.updated' === $type || 'theme.activated' === $type || 'homepage' === $name ) ) {
			return array(
				'tier'   => self::RELEVANCE_HIGHLY,
				'label'  => 'Highly Relevant',
				'reason' => 'This change directly affects front page templates or active theme layout.',
			);
		}

		$symptom = $symptoms ? Symptom_Matcher::match_event( $symptoms, $event ) : null;
		if ( null !== $symptom && $symptom['direct'] ) {
			return array(
				'tier'   => self::RELEVANCE_HIGHLY,
				'label'  => 'Highly Relevant',
				'reason' => sprintf( 'This kind of change is directly tied to the reported problem area (%s).', $symptom['label'] ),
			);
		}

		if ( 'high' === $impact || 0 === strpos( $type, 'core.' ) || 'setting.changed' === $type ) {
			return array(
				'tier'   => self::RELEVANCE_HIGHLY,
				'label'  => 'Highly Relevant',
				'reason' => 'High-impact system change executed within the incident window.',
			);
		}

		if ( null !== $symptom ) {
			return array(
				'tier'   => self::RELEVANCE_RELEVANT,
				'label'  => 'Relevant',
				'reason' => sprintf( 'The name of the changed item suggests a link to the reported problem area (%s).', $symptom['label'] ),
			);
		}

		if ( 0 === strpos( $type, 'plugin.' ) || 0 === strpos( $type, 'theme.' ) || 'medium' === $impact ) {
			return array(
				'tier'   => self::RELEVANCE_RELEVANT,
				'label'  => 'Relevant',
				'reason' => 'Plugin or theme state change occurred during the incident window.',
			);
		}

		if ( 0 === strpos( $type, 'content.' ) || 0 === strpos( $type, 'user.' ) ) {
			return array(
				'tier'   => self::RELEVANCE_POTENTIAL,
				'label'  => 'Potentially Relevant',
				'reason' => 'Content edit or user action recorded before problem was detected.',
			);
		}

		return array(
			'tier'   => self::RELEVANCE_LOW,
			'label'  => 'Low Relevance',
			'reason' => 'Low impact site activity.',
		);
	}

	/**
	 * Formats factual description of an event.
	 *
	 * @param array $event Event array.
	 * @return string
	 */
	private static function format_fact( array $event ) {
		$name = $event['object_name'] ?: $event['object_type'];
		if ( $event['before_value'] && $event['after_value'] ) {
			return sprintf( '%s was %s (%s → %s) by %s.', $name, $event['action'], $event['before_value'], $event['after_value'], $event['source'] );
		}
		return sprintf( '%s was %s by %s.', $name, $event['action'], $event['source'] );
	}

	/**
	 * Formats human readable time difference.
	 *
	 * @param int $ts1 Start timestamp.
	 * @param int $ts2 End timestamp.
	 * @return string
	 */
	private static function format_time_diff( $ts1, $ts2 ) {
		$diff = abs( $ts2 - $ts1 );
		if ( $diff < 60 ) {
			return sprintf( '%d seconds', $diff );
		}
		if ( $diff < 3600 ) {
			return sprintf( '%d minutes', floor( $diff / 60 ) );
		}
		return sprintf( '%.1f hours', $diff / 3600 );
	}
}
