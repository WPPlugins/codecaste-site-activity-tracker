# CodeCaste Site Activity Tracker — Developer API & Hooks Reference

This guide provides technical reference for extending CodeCaste Site Activity Tracker, logging custom domain events, building custom detectors, and integrating with external systems.

---

## 1. Global Helper Functions

### `site_activity_tracker_log_event( array $event_data ): bool`

Queues a custom audit event to be recorded by the Site Activity Tracker pipeline.

```php
site_activity_tracker_log_event( array(
    'event_type'   => 'crm.contact_synced',
    'object_type'  => 'crm_contact',
    'object_id'    => '1402',
    'object_name'  => 'Acme Corp Lead',
    'action'       => 'synced',
    'user_id'      => get_current_user_id(),
    'before_value' => 'pending',
    'after_value'  => 'synced',
    'impact_level' => 'low',
    'impact_reason'=> 'Contact details updated from external webhook',
    'metadata'     => array(
        'provider'   => 'HubSpot',
        'remote_id'  => 'hs-9941',
    ),
) );
```

### `site_activity_tracker_register_event_detector( string $id, array $args ): bool`

Registers a third-party event detector with the plugin.

```php
add_action( 'init', function() {
    site_activity_tracker_register_event_detector( 'my_custom_detector', array(
        'name'        => 'Custom Payment Monitor',
        'description' => 'Tracks payment gateway credential modifications',
        'event_types' => array( 'payment_gateway.updated' ),
        'callback'    => 'my_detector_callback_init',
    ) );
} );
```

---

## 2. Action Hooks

### `site_activity_tracker_events_stored`

Fired after a batch of events has been stored to the database and assigned cryptographic hashes.

```php
add_action( 'site_activity_tracker_events_stored', function( array $events, $blog_id ) {
    foreach ( $events as $event ) {
        if ( 'high' === $event['impact_level'] ) {
            // Forward high-impact security events to an external SIEM
            My_Webhook_Client::send( $event );
        }
    }
}, 10, 2 );
```

### `site_activity_tracker_after_retention_prune`

Fired after historical records are pruned according to configured retention policy.

```php
add_action( 'site_activity_tracker_after_retention_prune', function( $deleted_count, $blog_id ) {
    error_log( sprintf( 'Site Activity Tracker pruned %d records on blog %d.', $deleted_count, $blog_id ) );
}, 10, 2 );
```

### `site_activity_tracker_flush_stats`

Fired when buffered events are committed to the database.

```php
add_action( 'site_activity_tracker_flush_stats', function( array $stats ) {
    // $stats: array( 'attempted' => int, 'deduped' => int, 'stored' => int, 'errors' => int )
} );
```

---

## 3. Filter Hooks

### `site_activity_tracker_category_enabled`

Controls whether an event category is active for monitoring.

```php
add_filter( 'site_activity_tracker_category_enabled', function( bool $enabled, string $category ) {
    // Dynamically disable content tracking in staging environments
    if ( 'content' === $category && defined( 'WP_ENV' ) && 'staging' === WP_ENV ) {
        return false;
    }
    return $enabled;
}, 10, 2 );
```

### `site_activity_tracker_event_impact`

Allows overriding the deterministic impact classification of any event before storage.

```php
add_filter( 'site_activity_tracker_event_impact', function( array $impact, array $event ) {
    // Escalate any change to critical user 'security_bot' to high severity
    if ( isset( $event['object_name'] ) && 'security_bot' === $event['object_name'] ) {
        return array(
            'level'  => 'high',
            'reason' => 'Security bot configuration altered',
        );
    }
    return $impact;
}, 10, 2 );
```

### `site_activity_tracker_notification_recipients`

Filters the list of recipient emails for automated incident notifications.

```php
add_filter( 'site_activity_tracker_notification_recipients', function( array $recipients, array $event ) {
    if ( 'user.role_changed' === $event['event_type'] ) {
        $recipients[] = 'ciso@example.com';
    }
    return array_unique( $recipients );
}, 10, 2 );
```

---

## 4. REST API Endpoints

All endpoints are registered under namespace `site-activity-tracker/v1/`:

| Method | Endpoint | Required Capability | Description |
|---|---|---|---|
| `GET` | `/site-activity-tracker/v1/changes` | `view_site_activity_tracker` | List paginated events with optional filters. |
| `GET` | `/site-activity-tracker/v1/changes/{id}` | `view_site_activity_tracker_details` | Retrieve complete details for a single event. |
| `GET` | `/site-activity-tracker/v1/summary` | `view_site_activity_tracker` | Retrieve aggregated totals by category, type, and impact. |
| `GET` | `/site-activity-tracker/v1/investigations` | `view_site_activity_tracker_details` | Perform incident window investigation and relevance ranking. |
