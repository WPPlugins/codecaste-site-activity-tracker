# CodeCaste Site Activity Tracker — Architectural Overview

This document outlines the architecture, data structures, and execution flow of the CodeCaste Site Activity Tracker plugin.

---

## 1. System Overview

Site Activity Tracker operates on a passive event-driven architecture. It listens to standard WordPress action and filter hooks, translates raw system transitions into strongly typed immutable events, deduplicates duplicate hook firings within the request lifecycle, scores event severity, chains cryptographic hashes for tamper evidence, and persists audit records to a dedicated database table (`wp_site_activity_tracker_events`).

---

## 2. Component Pipeline

```
[ WordPress Core Hooks / Third-Party Hooks ]
                     │
                     ▼
             [ Event Detectors ]
     (Plugin/Theme, User, Content, Settings, etc.)
                     │
                     ▼
          [ Event_Manager::record() ]
  ┌──────────────────┴──────────────────┐
  │ 1. Normalization (Event_Normalizer) │
  │ 2. Deduplication (Deduplicator)    │
  │ 3. Source Attribution (Source)     │
  │ 4. Impact Scoring (Classifier)     │
  │ 5. Correlation ID (Correlator)     │
  └──────────────────┬──────────────────┘
                     │ (buffered until shutdown or batch threshold)
                     ▼
          [ Event_Manager::flush() ]
                     │
                     ▼
       [ Plugin::process_before_store() ]
  ┌─────────────────────────────────────┐
  │ 1. Category Filter Check            │
  │ 2. Integrity Manager Hashing        │
  │    - Fetch latest hash for blog_id  │
  │    - Compute SHA-256 HMAC hash      │
  │    - Set event_hash & prev_hash     │
  └──────────────────┬──────────────────┘
                     │
                     ▼
          [ Database / Event_Store ]
  ┌─────────────────────────────────────┐
  │ INSERT INTO wp_site_activity_tracker_events│
  └──────────────────┬──────────────────┘
                     │
                     ▼
       [ do_action('...events_stored') ]
                     │
                     ▼
         [ Notification_Manager ]
      (runs under Manager suppression)
                     │
                     ├── immediate: Notification_Channel adapters
                     └── digest / quiet-hours: Notification_Scheduler queue
       [ Audit_Forwarder ] ── signed HTTPS event batches / daily chain anchors
       [ Scheduled_Reports ] ── bounded daily clock / report email
```

---

## 3. Core Class Responsibilities

| Class | Namespace | Responsibility |
|---|---|---|
| `Plugin` | `SiteActivityTracker` | Main orchestration singleton; handles bootstrap, activations, dependency wiring, and shutdown hooks. |
| `Autoloader` | `SiteActivityTracker` | PSR-4 style compliant class autoloader for all plugin namespaces. |
| `Event_Manager` | `SiteActivityTracker` | Central event intake and flush coordinator; manages buffering, recursion suppression, and deduplication. |
| `Event_Normalizer` | `SiteActivityTracker` | Validates event schemas, masks sensitive attributes (emails, passwords), and standardizes payloads. |
| `Event_Deduplicator` | `SiteActivityTracker` | Eliminates repeated hook firings within the same request lifecycle using deterministic fingerprints. |
| `Source_Detector` | `SiteActivityTracker` | Inspects execution environment (`WP_CLI`, REST requests, CRON, logged-in user, auto-updates) to attribute causality. |
| `Impact_Classifier` | `SiteActivityTracker` | Applies heuristic rules to compute severity (`HIGH`, `MEDIUM`, `LOW`, `INFO`) and provides human-readable reasons. |
| `Event_Correlator` | `SiteActivityTracker` | Generates correlation IDs to group multi-event bulk updates and batch operations. |
| `Integrity_Manager` | `SiteActivityTracker` | Computes canonical SHA-256 hashes and validates linear hash chains across event sequences. |
| `Database` | `SiteActivityTracker` | Manages SQL table creation, schema upgrades, partitioning/indexing, and row insertion. |
| `Event_Repository` | `SiteActivityTracker` | Read query engine; provides pagination, bounded counts, search, and statistical aggregations. |
| `Investigation_Engine` | `SiteActivityTracker` | Evaluates incident time windows, applies relevance ranking, and separates FACT from INFERENCE. |
| `Notification_Manager` | `SiteActivityTracker` | Applies impact/category eligibility, correlates events, and dispatches through configured notification channels. |
| `Notification_Channel` | `SiteActivityTracker` | Contract implemented by the email adapter. |
| `Notification_Scheduler` | `SiteActivityTracker` | Queues eligible event fields and schedules daily/weekly digest or quiet-hours delivery. |
| `Secret_Store` | `SiteActivityTracker` | Authenticates and encrypts saved webhook endpoints and audit receiver secrets using keys derived from the WordPress auth salt. |
| `Scheduled_Reports` | `SiteActivityTracker` | Sends bounded daily/weekly email summaries using aggregate counts and at most 25 event summaries. |
| `Audit_Forwarder` | `SiteActivityTracker` | Queues bounded event batches, sends signed HTTPS requests, retries failed deliveries, and externally anchors the current chain head. |
| `Anomaly_Flagger` | `SiteActivityTracker` | Adds deterministic, explanatory triage flags without changing event severity or asserting compromise. |
| `Incident_Report` | `SiteActivityTracker` | Produces a redacted evidence report omitting user identifiers, event values, and internal metadata. |
| `Privacy_Integration` | `SiteActivityTracker` | Registers a paginated WordPress personal-data exporter for safe audit-event summaries. |
| `CLI_Command` | `SiteActivityTracker` | Exposes capability-checked WP-CLI commands, including optional network-wide listing and integrity verification. |
| `Security_Hygiene` | `SiteActivityTracker\Security` | Audits password freshness timestamps, inactive administrative accounts, and 2FA provider status. |
| `REST_Controller` | `SiteActivityTracker\API` | Exposes REST endpoints with granular capability checks. |
| `Developer_API` | `SiteActivityTracker` | Provides public API endpoints for third-party detectors and custom event logging. |

---

## 4. Tamper-Evident Hash Chaining

To guarantee activity log integrity, events are cryptographically chained per blog:

1. **Previous Hash Link**: When an event is prepared for insertion, `Plugin::process_before_store()` queries `Database::get_latest_event_hash( $blog_id )`.
2. **Canonical Payload Construction**: The hash is computed across a strictly sorted, normalized JSON payload containing:
   - `event_uuid`, `blog_id`, `event_type`, `object_type`, `object_id`, `object_name`, `action`, `user_id`, `source`, `source_confidence`, `confidence`, `before_value`, `after_value`, `impact_level`, `impact_reason`, `correlation_id`, `metadata`, `created_at`, `prev_hash`.
   - Primary key `id` and `event_hash` are excluded from the hash payload.
3. **Cryptographic Algorithm**: HMAC SHA-256 keyed with a random per-site secret stored by the plugin (independent of WordPress keys and salts).
4. **Verification**: `Integrity_Manager::verify_chain()` scans historical rows in ascending order, verifying both that each event's hash matches its canonical content and that `previous_event_hash` matches the preceding row. Discrepancies are flagged as `content_modified`, `chain_broken`, or `legacy_unverified`.

---

## 5. Recursion Suppression

A critical requirement of an audit monitor is avoiding infinite logging loops (e.g. sending an email or updating an internal option triggering another event):

- `Event_Manager::suppress( callable $callback )`: Temporarily increments an internal pause counter. Any events queued during this execution window are dropped.
- Internal plugin options are prefixed with `_cm_` and identified via `Event_Manager::is_internal_option()`, allowing settings detectors to bypass them.
- Notification dispatching executes inside `Event_Manager::suppress()`.

---

## 6. Database Schema

The plugin maintains a single optimized table: `{prefix}site_activity_tracker_events`.

Key columns:
- `id`: Bigint auto-increment primary key.
- `event_uuid`: Char(36) unique identifier.
- `blog_id`: Bigint multisite support.
- `event_type`: Varchar(64) dot-notated event type (e.g. `plugin.updated`).
- `object_type`, `object_id`, `object_name`, `action`: Standardized object metadata.
- `user_id`: Bigint nullable user reference.
- `source`, `source_confidence`: Varchar attribution descriptors.
- `before_value`, `after_value`: Longtext state transitions.
- `impact_level`, `impact_reason`: Varchar severity rating.
- `correlation_id`: Varchar(64) nullable grouping key.
- `event_hash`, `previous_event_hash`: Varchar(64) SHA-256 integrity tokens.
- `created_at`: Datetime UTC timestamp.

Optimized composite indexes:
- `(blog_id, created_at)`
- `(blog_id, event_type, created_at)`
- `(blog_id, user_id, created_at)`
- `(correlation_id)`
- `(fingerprint, created_at)`
