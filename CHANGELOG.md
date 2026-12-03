# Changelog

All notable changes to CodeCaste Site Activity Tracker will be documented in this file.

## [Unreleased]

### Changed
- The Dashboard now lists the recent manual changes (grouped by day, with what changed and who did it) and opens the event detail page. It only shows changes made by a person: automatic updates, WP-Cron runs, WordPress internals and system checks are still stored for Investigations but are no longer listed or counted.
- WP-Cron jobs are only recorded when a person schedules or removes one (admin POST request or WP-CLI). Jobs that WordPress or plugins schedule on their own are no longer logged.
- The Dashboard widget, alert emails and reports link to the Dashboard.

### Removed
- The Investigations screen ("What Changed?" and "Investigate an Issue") and its incident report download. The `/investigations` REST endpoint is unchanged.
- The Slack and Discord notification channels, their webhook URL settings and the delivery-channel checkboxes. Email is now the only alert channel; any saved Slack or Discord URLs are discarded the next time settings are saved.
- The Changes tab and screen, including its search, filters, range links, view toggle and export form.
- The Quick Setup and Privacy tabs under Settings. Monitoring is the single place to choose monitored areas; Notifications holds the alert settings.

### Fixed
- Stored history and saved webhook secrets no longer depend on WordPress authentication keys or salts; a random per-site secret is used instead.
- Posted settings are sanitized on receipt; time and page-slug checks no longer accept a trailing newline.
- File locations are resolved without hard-coded WordPress path constants; `.htaccess` is found via the home path.
- The events table index fits older MySQL/InnoDB limits, and the schema version is only saved once the table exists.
- The readme now documents every optional external service.

### Removed
- The Microsoft Teams notification channel (class, settings fields and webhook URL). A Teams URL saved by older versions is deleted the next time settings are saved.
- The generic "Signed JSON webhook" notification channel (and its URL and signing secret fields). Email, Slack and Discord remain. Values saved by older versions are deleted the next time settings are saved. Audit-log forwarding and hash anchoring (Security tab) are separate features and are unchanged.

### Changed
- Remove buttons: saved webhook URLs and secrets now have a "Remove URL" / "Remove secret" button next to the field instead of a checkbox. Removing a URL while its channel is selected now turns that channel off instead of rejecting the save.
- Scheduled Reports: the "Weekly on" day picker is only shown when the frequency is Weekly. Dropdowns no longer clip their text.

### Added
- Switching between simple and detailed view no longer reloads the page; it switches instantly (the link still works as a normal link when JavaScript is off).
- Export by period: the Changes screen now has an Export box with Today, Last 2 days, Last 7 days, Last 30 days or a particular day, as CSV or JSON. The previous "export current filtered view" link is still there.
- Simple feed: the Changes screen now opens as a compact one-line-per-change feed with Today / 7 days / 30 days quick links and the search box on top. The type, user, source, impact and date filters are folded under "More filters" (they unfold automatically when in use). A "Detailed view" switch restores the previous full layout.
- Dashboard widget: a "Recent Changes" box on the WordPress Dashboard (latest 6 changes from the last 30 days). Hide it from Screen Options or with the `site_activity_tracker_show_dashboard_widget` filter.
- Third-party plugin settings: about 35 popular plugins (WP Rocket, LiteSpeed Cache, WP Fastest Cache, Autoptimize, Smush, Imagify, Solid Security, All In One WP Security, Really Simple Security, WPS Hide Login, Akismet, UpdraftPlus, WP Mail SMTP, Post SMTP, FluentSMTP, Contact Form 7, Redirection, Polylang, MonsterInsights, Jetpack modules, WooCommerce payment/tax/checkout settings, Easy Digital Downloads, MemberPress, The Events Calendar, Astra, GeneratePress, Divi). One event per plugin per save; only the names of changed settings are stored. Extend with the `site_activity_tracker_addon_options` filter.
- WooCommerce coupons and Elementor templates are now tracked as content. The list of tracked content types can be changed with the `site_activity_tracker_monitored_post_types` filter.
- Forms: Contact Form 7, WPForms and Fluent Forms are now tracked (created, updated, moved to trash, restored, deleted). Form content and submissions are never read. Fluent Forms support is best effort (hook names not verified against a live install).
- SEO: site-wide settings for Rank Math, All in One SEO, SEOPress and Yoast SEO. Only the names of changed settings are stored, never values (they can contain keys and tokens). Indexing/robots changes are rated HIGH.
- Widgets: changes to which widgets sit in which widget area; automatic re-mapping by WordPress (theme switch, opening the widget screen) is ignored.
- Server: PHP version changes (upgrade or downgrade) are recorded as a system event; a minor/major change is HIGH, a patch release LOW.
- Incident Investigation now recognises what is wrong from the problem description (checkout, login, speed, layout, links, forms/email, SEO, errors) and ranks matching kinds of change first. It only reorders results; nothing is hidden.
- New filter categories on the Changes screen: Forms, SEO, Widgets, Server.

### Fixed
- Plugin, theme and core updates (and installs) were missing from the Changes list. These events get a `session-<uuid>` correlation ID (44 characters) but the `correlation_id` column held only 36, so MySQL in strict mode rejected the row and the event was lost without any message. The column is now `varchar(64)` (database version 2, upgraded automatically on the next admin page load) and a rejected insert now raises the `site_activity_tracker_error` action instead of failing silently. Updates that were lost before the upgrade cannot be recovered.
- The "invalid custom range" notice now correctly says the last 2 days are shown (the real default).
- Changing the site timezone to a named zone no longer records a second, duplicate "UTC offset" setting change.

### Added (earlier)
- Root cause on every event: a call-stack scan identifies the plugin, theme or core file that triggered a change, and the event detail shows a plain-language "Likely Cause" with its evidence (marked as inferred, not proof).

### Changed
- Merged `README.md` into a single `readme.txt` with full plugin details.
- Redesigned the whole admin UI: shared branded header and navigation, stat cards, colour-coded impact badges, card-based settings with grouped sections, and a sticky save bar.
- Fully responsive layout (phone, tablet, desktop): tables stack into labelled rows on small screens, filters collapse into a grid, tap targets are larger, inputs avoid iOS zoom.
- Replaced inline styles with a single scoped stylesheet (`.cm-wrap`); respects reduced-motion and keeps visible focus outlines.
- Settings > Security: the integrity-verification button now has its own form instead of being nested inside the settings form.
- Removed the dashboard "Welcome / Start quick setup" notice; Quick Setup remains available under Settings.

### Fixed
- Events produced by temporary environments (WordPress installer, Plugin Check's sandbox: `plugincheck` user, "Plugin Check" title, discouraged indexing, default cron jobs) are no longer recorded. Filter: `site_activity_tracker_is_temporary_environment`.

## [1.0.0] - 2026-10-09

### Added
- Core Event Engine: Normalization, Source Attribution, Deterministic Deduplication.
- Impact Classifier Engine: Rule-based severity scoring (`HIGH`, `MEDIUM`, `LOW`, `INFO`) with human-readable rationale explanations.
- Change Correlation Engine: Session grouping for related multi-event maintenance windows.
- What Changed Investigation Mode & Incident Evidence View: Timeline gap analysis with relevance ranking (`Highly Relevant`, `Relevant`, `Potentially Relevant`, `Low Relevance`) and strict `FACT` vs `INFERENCE` separation.
- Security Hygiene Auditor: Password age tracking (timestamp only), inactive administrator account detection, and 2FA detection.
- Tamper-Evident History: Cryptographic SHA-256 hash chaining (`event_hash`, `previous_event_hash`) and integrity verification routine.
- Modular WooCommerce Integration: Product creation, update, price change (`$450 → $500`), stock change, and deletion monitoring.
- REST API Controller: Endpoints under `/wp-json/site-activity-tracker/v1/` with capability checks.
- Developer API: Custom detector registration (`site_activity_tracker_register_event_detector`) and event logging (`site_activity_tracker_log_event`).
- Full Admin UI: Dashboard, Changes Timeline, Investigations, Security Hygiene, and Settings screens.
- Automated Test Suite: 267 unit tests covering all detectors, integrity hash chaining, incident investigations, security hygiene, and core engine components.
