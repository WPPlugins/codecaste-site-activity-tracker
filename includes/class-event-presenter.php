<?php
/**
 * Turns stored events into display data: labels, actor, change text, grouping by day,
 * and the detail view fields. Pure (no WordPress calls beyond i18n), so it is unit-tested.
 *
 * Nothing here escapes output: escaping is the view's job, at the point of printing.
 *
 * @package SiteActivityTracker
 */

namespace SiteActivityTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Class Event_Presenter
 */
class Event_Presenter {

	/** Metadata keys that may be shown, with labels. Anything else is never displayed. */
	const META_LABELS = array(
		'slug'                  => 'Slug',
		'post_type'             => 'Content type',
		'changed_fields'        => 'Changed fields',
		'stage'                 => 'Detected at stage',
		'error_code'            => 'Error code',
		'error'                 => 'Error',
		'reason'                => 'Reason',
		'note'                  => 'Note',
		'active_before'         => 'Active before',
		'active_after'          => 'Active after',
		'started_at'            => 'Started (UTC)',
		'completed_at'          => 'Completed (UTC)',
		'network_wide'          => 'Network wide',
		'version'               => 'Version',
		'previous_theme'        => 'Previous theme',
		'previous_version'      => 'Previous version',
		'reassigned_to'         => 'Content reassigned to user',
		'role'                  => 'Role',
		'change'                => 'Change',
		'group'                 => 'Settings group',
		'option'                => 'Option',
		'item_count'            => 'Items',
		'item_id'               => 'Menu item id',
		'target'                => 'Target',
		'permanent'             => 'Permanent',
		'scheduled'             => 'Scheduled',
		'published'             => 'Published at creation',
		'site_editor'           => 'Site editor',
		'attached_to'           => 'Attached to post',
		'title'                 => 'Title',
		'duplicates_suppressed' => 'Duplicate reports merged',
		'observed_by'           => 'Observed by',
		'via'                   => 'Detected via',
		'reinstall'             => 'Reinstall of same version',
		'form_plugin'           => 'Form plugin',
		'addon_plugin'          => 'Plugin',
		'seo_plugin'            => 'SEO plugin',
		'affects_indexing'      => 'Affects search indexing',
		'area'                  => 'Widget area',
		'added'                 => 'Added',
		'removed'               => 'Removed',
		'reordered'             => 'Only reordered',
	);

	/** @var \DateTimeZone */
	private $tz;
	/** @var string */
	private $date_format;
	/** @var string */
	private $time_format;

	/**
	 * @param \DateTimeZone $tz          Site timezone.
	 * @param string        $date_format PHP date format.
	 * @param string        $time_format PHP date format.
	 */
	public function __construct( \DateTimeZone $tz, $date_format = 'j F Y', $time_format = 'g:i A' ) {
		$this->tz          = $tz;
		$this->date_format = $date_format;
		$this->time_format = $time_format;
	}

	/**
	 * @return \DateTimeZone
	 */
	public function timezone() {
		return $this->tz;
	}

	/**
	 * Timeline row (spec section 26).
	 *
	 * @param array $e     Hydrated event.
	 * @param array $users Map of user id => display name.
	 * @return array
	 */
	public function present( array $e, array $users = array() ) {
		$when       = ( new \DateTimeImmutable( '@' . $e['created_ts'] ) )->setTimezone( $this->tz );
		$user_label = $this->user_label( $e['user_id'], $users );
		$classified = '' !== $e['impact_reason'];

		return array(
			'id'                => $e['id'],
			'ts'                => $e['created_ts'],
			'iso'               => gmdate( 'c', $e['created_ts'] ),
			'time'              => $when->format( $this->time_format ),
			'day_key'           => $when->format( 'Y-m-d' ),
			'title'             => self::type_label( $e['event_type'], $e['action'], $e['metadata'] ),
			'object'            => $e['object_name'],
			'change'            => $this->change_text( $e ),
			'actor'             => $this->actor( $e, $user_label ),
			'source'            => $e['source'],
			'source_label'      => self::source_label( $e['source'] ),
			'source_confidence' => $e['source_confidence'],
			'impact'            => $classified ? $e['impact_level'] : '',
			'impact_reason'     => $classified ? $e['impact_reason'] : '',
			'event_type'        => $e['event_type'],
			'category'          => (string) strtok( $e['event_type'], '.' ),
			'group_id'          => $e['correlation_id'],
			'anomalies'         => Anomaly_Flagger::flags( $e ),
		);
	}

	/**
	 * Detail view (spec sections 29-30).
	 *
	 * @param array $e     Hydrated event.
	 * @param array $users Map of user id => display name.
	 * @return array
	 */
	public function detail( array $e, array $users = array() ) {
		$when       = ( new \DateTimeImmutable( '@' . $e['created_ts'] ) )->setTimezone( $this->tz );
		$user_label = $this->user_label( $e['user_id'], $users );
		$meta       = $e['metadata'];
		$rows       = array();

		$versioned = in_array( $e['object_type'], array( 'plugin', 'theme', 'core' ), true ) && ( null !== $e['before_value'] || null !== $e['after_value'] );
		if ( $versioned ) {
			if ( null !== $e['before_value'] ) {
				$rows[] = array( __( 'Previous Version', 'codecaste-site-activity-tracker' ), $e['before_value'] );
			}
			if ( null !== $e['after_value'] ) {
				$rows[] = array( __( 'New Version', 'codecaste-site-activity-tracker' ), $e['after_value'] );
			}
		}

		$rows[] = array( __( 'Changed By', 'codecaste-site-activity-tracker' ), $this->actor( $e, $user_label ) );
		$source = self::source_label( $e['source'] );
		if ( isset( $meta['source_reason'] ) && '' !== $meta['source_reason'] ) {
			$source .= ' - ' . $meta['source_reason'];
		}
		$rows[] = array( __( 'Source', 'codecaste-site-activity-tracker' ), $source );
		$rows[] = array( __( 'Source Confidence', 'codecaste-site-activity-tracker' ), ucfirst( $e['source_confidence'] ) );
		$cause  = Root_Cause::explain( $e );
		$rows[] = array( __( 'Likely Cause', 'codecaste-site-activity-tracker' ), $cause['summary'] . ' ' . __( '(Inferred from the evidence below; not proof.)', 'codecaste-site-activity-tracker' ) );
		foreach ( $cause['evidence'] as $evidence_row ) {
			$rows[] = array( $evidence_row[0], $evidence_row[1] );
		}
		if ( 'high' !== $e['confidence'] ) {
			$rows[] = array( __( 'Event Confidence', 'codecaste-site-activity-tracker' ), ucfirst( $e['confidence'] ) );
		}
		if ( '' !== $e['impact_reason'] ) {
			$rows[] = array( __( 'Impact', 'codecaste-site-activity-tracker' ), strtoupper( $e['impact_level'] ) );
			$rows[] = array( __( 'Why?', 'codecaste-site-activity-tracker' ), $e['impact_reason'] );
		} else {
			$rows[] = array( __( 'Impact', 'codecaste-site-activity-tracker' ), __( 'Not classified', 'codecaste-site-activity-tracker' ) );
		}
		$rows[] = array( __( 'Date', 'codecaste-site-activity-tracker' ), $when->format( $this->date_format ) );
		$rows[] = array( __( 'Time', 'codecaste-site-activity-tracker' ), $when->format( $this->time_format ) );
		if ( isset( $meta['status'] ) ) {
			$rows[] = array( __( 'Status', 'codecaste-site-activity-tracker' ), 'success' === $meta['status'] ? __( 'Successful', 'codecaste-site-activity-tracker' ) : ( 'failed' === $meta['status'] ? __( 'Failed', 'codecaste-site-activity-tracker' ) : ucfirst( (string) $meta['status'] ) ) );
		}

		$shown = array();
		foreach ( self::META_LABELS as $key => $label ) {
			if ( isset( $meta[ $key ] ) && '' !== $meta[ $key ] && ! ( 'status' === $key ) ) {
				$shown[] = array( $label, is_scalar( $meta[ $key ] ) ? (string) $meta[ $key ] : '' );
			}
		}

		return array(
			'id'       => $e['id'],
			'title'    => self::type_label( $e['event_type'], $e['action'], $meta ),
			'object'   => $e['object_name'],
			'rows'     => $rows,
			'diff'     => $versioned ? array( 'type' => 'none' ) : Value_Diff::compare( $e['before_value'], $e['after_value'] ),
			'metadata' => $shown,
			'links'    => Event_Links::for_event( $e ),
			'group_id' => $e['correlation_id'],
			'uuid'     => $e['event_uuid'],
			'anomalies' => Anomaly_Flagger::flags( $e ),
		);
	}

	/**
	 * Groups presented rows by site-timezone day with Today / Yesterday labels.
	 *
	 * @param array[] $items Presented rows (newest first).
	 * @param int     $now   Unix time.
	 * @return array[] Each: array( label, day_key, items )
	 */
	public function group_by_day( array $items, $now ) {
		$today     = ( new \DateTimeImmutable( '@' . (int) $now ) )->setTimezone( $this->tz )->format( 'Y-m-d' );
		$yesterday = ( new \DateTimeImmutable( '@' . (int) $now ) )->setTimezone( $this->tz )->modify( '-1 day' )->format( 'Y-m-d' );
		$groups    = array();
		foreach ( $items as $item ) {
			$key = $item['day_key'];
			if ( ! isset( $groups[ $key ] ) ) {
				if ( $key === $today ) {
					$label = __( 'Today', 'codecaste-site-activity-tracker' );
				} elseif ( $key === $yesterday ) {
					$label = __( 'Yesterday', 'codecaste-site-activity-tracker' );
				} else {
					$label = ( new \DateTimeImmutable( $key . ' 12:00:00', $this->tz ) )->format( $this->date_format );
				}
				$groups[ $key ] = array( 'label' => $label, 'day_key' => $key, 'items' => array() );
			}
			$groups[ $key ]['items'][] = $item;
		}
		return array_values( $groups );
	}

	/**
	 * Headline for a timeline row, e.g. "Plugin Updated" or "Page Published".
	 *
	 * @param string $type   Event type.
	 * @param string $action Action.
	 * @param array  $meta   Metadata (post_type for content).
	 * @return string
	 */
	public static function type_label( $type, $action = '', array $meta = array() ) {
		if ( 0 === strpos( $type, 'content.' ) ) {
			$kind  = self::content_kind( isset( $meta['post_type'] ) ? (string) $meta['post_type'] : '' );
			$verbs = array(
				'created'        => __( 'Created', 'codecaste-site-activity-tracker' ),
				'updated'        => __( 'Updated', 'codecaste-site-activity-tracker' ),
				'published'      => __( 'Published', 'codecaste-site-activity-tracker' ),
				'unpublished'    => __( 'Unpublished', 'codecaste-site-activity-tracker' ),
				'status_changed' => __( 'Status Changed', 'codecaste-site-activity-tracker' ),
				'restored'       => __( 'Restored', 'codecaste-site-activity-tracker' ),
				'trashed'        => __( 'Moved to Trash', 'codecaste-site-activity-tracker' ),
				'deleted'        => __( 'Deleted', 'codecaste-site-activity-tracker' ),
			);
			$verb  = isset( $verbs[ $action ] ) ? $verbs[ $action ] : self::humanize( $action );
			/* translators: 1: content type (Page, Post...), 2: what happened (Updated, Published...) */
			return sprintf( __( '%1$s %2$s', 'codecaste-site-activity-tracker' ), $kind, $verb );
		}
		$labels = array(
			'core.updated'                => __( 'WordPress Core Updated', 'codecaste-site-activity-tracker' ),
			'core.update_failed'          => __( 'WordPress Core Update Failed', 'codecaste-site-activity-tracker' ),
			'core.auto_update_enabled'    => __( 'Core Auto-Updates Enabled', 'codecaste-site-activity-tracker' ),
			'core.auto_update_disabled'   => __( 'Core Auto-Updates Disabled', 'codecaste-site-activity-tracker' ),
			'plugin.installed'            => __( 'Plugin Installed', 'codecaste-site-activity-tracker' ),
			'plugin.activated'            => __( 'Plugin Activated', 'codecaste-site-activity-tracker' ),
			'plugin.deactivated'          => __( 'Plugin Deactivated', 'codecaste-site-activity-tracker' ),
			'plugin.deleted'              => __( 'Plugin Deleted', 'codecaste-site-activity-tracker' ),
			'plugin.updated'              => __( 'Plugin Updated', 'codecaste-site-activity-tracker' ),
			'plugin.update_failed'        => __( 'Plugin Update Failed', 'codecaste-site-activity-tracker' ),
			'plugin.auto_update_enabled'  => __( 'Plugin Auto-Update Enabled', 'codecaste-site-activity-tracker' ),
			'plugin.auto_update_disabled' => __( 'Plugin Auto-Update Disabled', 'codecaste-site-activity-tracker' ),
			'theme.installed'             => __( 'Theme Installed', 'codecaste-site-activity-tracker' ),
			'theme.activated'             => __( 'Theme Activated', 'codecaste-site-activity-tracker' ),
			'theme.deleted'               => __( 'Theme Deleted', 'codecaste-site-activity-tracker' ),
			'theme.updated'               => __( 'Theme Updated', 'codecaste-site-activity-tracker' ),
			'theme.update_failed'         => __( 'Theme Update Failed', 'codecaste-site-activity-tracker' ),
			'theme.auto_update_enabled'   => __( 'Theme Auto-Update Enabled', 'codecaste-site-activity-tracker' ),
			'theme.auto_update_disabled'  => __( 'Theme Auto-Update Disabled', 'codecaste-site-activity-tracker' ),
			'user.created'                => __( 'User Created', 'codecaste-site-activity-tracker' ),
			'user.deleted'                => __( 'User Deleted', 'codecaste-site-activity-tracker' ),
			'user.role_changed'           => __( 'User Role Changed', 'codecaste-site-activity-tracker' ),
			'user.email_changed'          => __( 'User Email Changed', 'codecaste-site-activity-tracker' ),
			'user.password_changed'       => __( 'Password Changed', 'codecaste-site-activity-tracker' ),
			'user.updated'                => __( 'User Profile Updated', 'codecaste-site-activity-tracker' ),
			'setting.changed'             => __( 'Setting Changed', 'codecaste-site-activity-tracker' ),
			'menu.created'                => __( 'Menu Created', 'codecaste-site-activity-tracker' ),
			'menu.deleted'                => __( 'Menu Deleted', 'codecaste-site-activity-tracker' ),
			'menu.updated'                => __( 'Menu Updated', 'codecaste-site-activity-tracker' ),
			'menu.item_added'             => __( 'Menu Item Added', 'codecaste-site-activity-tracker' ),
			'menu.item_removed'           => __( 'Menu Item Removed', 'codecaste-site-activity-tracker' ),
			'menu.reordered'              => __( 'Menu Reordered', 'codecaste-site-activity-tracker' ),
			'media.uploaded'              => __( 'Media Uploaded', 'codecaste-site-activity-tracker' ),
			'media.updated'               => __( 'Media Updated', 'codecaste-site-activity-tracker' ),
			'media.deleted'               => __( 'Media Deleted', 'codecaste-site-activity-tracker' ),
			'form.created'                => __( 'Form Created', 'codecaste-site-activity-tracker' ),
			'form.updated'                => __( 'Form Updated', 'codecaste-site-activity-tracker' ),
			'form.trashed'                => __( 'Form Moved to Trash', 'codecaste-site-activity-tracker' ),
			'form.restored'               => __( 'Form Restored', 'codecaste-site-activity-tracker' ),
			'form.deleted'                => __( 'Form Deleted', 'codecaste-site-activity-tracker' ),
			'acf.field_group_saved'       => __( 'ACF Field Group Saved', 'codecaste-site-activity-tracker' ),
			'acf.field_group_activated'   => __( 'ACF Field Group Activated', 'codecaste-site-activity-tracker' ),
			'acf.field_group_deactivated' => __( 'ACF Field Group Deactivated', 'codecaste-site-activity-tracker' ),
			'acf.field_group_deleted'     => __( 'ACF Field Group Deleted', 'codecaste-site-activity-tracker' ),
			'addon.settings_changed'      => __( 'Plugin Settings Changed', 'codecaste-site-activity-tracker' ),
			'widget.area_changed'         => __( 'Widget Area Changed', 'codecaste-site-activity-tracker' ),
			'seo.settings_changed'        => __( 'SEO Settings Changed', 'codecaste-site-activity-tracker' ),
			'environment.php_version_changed' => __( 'PHP Version Changed', 'codecaste-site-activity-tracker' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : self::humanize( $type );
	}

	/**
	 * @param string $source Stored source.
	 * @return string
	 */
	public static function source_label( $source ) {
		$labels = array(
			'admin'            => __( 'Admin', 'codecaste-site-activity-tracker' ),
			'user'             => __( 'Logged-in user', 'codecaste-site-activity-tracker' ),
			'rest_api'         => __( 'REST API', 'codecaste-site-activity-tracker' ),
			'wp_cli'           => __( 'WP-CLI', 'codecaste-site-activity-tracker' ),
			'automatic_update' => __( 'WordPress Auto Update', 'codecaste-site-activity-tracker' ),
			'scheduled_task'   => __( 'Scheduled task (WP-Cron)', 'codecaste-site-activity-tracker' ),
			'wordpress'        => __( 'WordPress', 'codecaste-site-activity-tracker' ),
			'system'           => __( 'System', 'codecaste-site-activity-tracker' ),
			'unknown'          => __( 'System / Unknown', 'codecaste-site-activity-tracker' ),
		);
		return isset( $labels[ $source ] ) ? $labels[ $source ] : $labels['unknown'];
	}

	/**
	 * "Changed by John" when a user is known, otherwise the source (never a guess).
	 *
	 * @param array  $e          Event.
	 * @param string $user_label User display name or ''.
	 * @return string
	 */
	private function actor( array $e, $user_label ) {
		if ( '' === $user_label ) {
			return self::source_label( $e['source'] );
		}
		if ( in_array( $e['source'], array( 'rest_api', 'wp_cli' ), true ) ) {
			/* translators: 1: user name, 2: channel (REST API, WP-CLI) */
			return sprintf( __( '%1$s (via %2$s)', 'codecaste-site-activity-tracker' ), $user_label, self::source_label( $e['source'] ) );
		}
		return $user_label;
	}

	/**
	 * @param int|null $user_id User id.
	 * @param array    $users   id => name.
	 * @return string '' when the event has no user.
	 */
	private function user_label( $user_id, array $users ) {
		if ( null === $user_id ) {
			return '';
		}
		/* translators: %d: user id of an account that no longer exists */
		return isset( $users[ $user_id ] ) && '' !== $users[ $user_id ] ? $users[ $user_id ] : sprintf( __( 'Deleted user #%d', 'codecaste-site-activity-tracker' ), $user_id );
	}

	/**
	 * One line summarizing what changed, e.g. "8.9.1 → 9.0.0" or "Changed: title, content".
	 *
	 * @param array $e Event.
	 * @return string
	 */
	private function change_text( array $e ) {
		$meta   = $e['metadata'];
		$before = $e['before_value'];
		$after  = $e['after_value'];

		// Maps (e.g. title/slug edits) read better as the changed-fields list.
		if ( null !== Value_Diff::parse_map( $before ) || null !== Value_Diff::parse_map( $after ) ) {
			if ( ! empty( $meta['changed_fields'] ) ) {
				/* translators: %s: comma-separated field names */
				return sprintf( __( 'Changed: %s', 'codecaste-site-activity-tracker' ), $meta['changed_fields'] );
			}
			return '';
		}
		if ( null !== $before && null !== $after ) {
			return $before . ' → ' . $after;
		}
		if ( ! empty( $meta['changed_fields'] ) ) {
			/* translators: %s: comma-separated field names */
			return sprintf( __( 'Changed: %s', 'codecaste-site-activity-tracker' ), $meta['changed_fields'] );
		}
		if ( null !== $after ) {
			return $after;
		}
		return null !== $before ? $before : '';
	}

	/**
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function content_kind( $post_type ) {
		$map  = array(
			'page'             => __( 'Page', 'codecaste-site-activity-tracker' ),
			'post'             => __( 'Post', 'codecaste-site-activity-tracker' ),
			'wp_template'      => __( 'Template', 'codecaste-site-activity-tracker' ),
			'wp_template_part' => __( 'Template Part', 'codecaste-site-activity-tracker' ),
			'wp_block'         => __( 'Reusable Block', 'codecaste-site-activity-tracker' ),
			'wp_navigation'    => __( 'Navigation', 'codecaste-site-activity-tracker' ),
			'wp_global_styles' => __( 'Global Styles', 'codecaste-site-activity-tracker' ),
			'custom_css'       => __( 'Additional CSS', 'codecaste-site-activity-tracker' ),
		);
		if ( isset( $map[ $post_type ] ) ) {
			return $map[ $post_type ];
		}
		return '' !== $post_type ? self::humanize( $post_type ) : __( 'Content', 'codecaste-site-activity-tracker' );
	}

	/**
	 * @param string $slug Machine name.
	 * @return string
	 */
	private static function humanize( $slug ) {
		return ucwords( trim( str_replace( array( '.', '_', '-' ), ' ', (string) $slug ) ) );
	}
}
