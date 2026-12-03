# CodeCaste Site Activity Tracker — Security Policy & Guidelines

Security and privacy are core architectural foundations of CodeCaste Site Activity Tracker.

## Key Security Controls

1. **Zero Sensitive Storage**:
   - Passwords and password hashes are NEVER stored.
   - Reset tokens, keys, and session cookies are NEVER captured or logged.
   - API keys, authentication tokens, and authorization headers are scrubbed.
   - Form submission payloads are never saved in full.

2. **Strict Capabilities & Permissions**:
   - Operations use custom WordPress capabilities (`view_site_activity_tracker`, `manage_site_activity_tracker_settings`, etc.) evaluated via `current_user_can()`. Role name checks are never used.
   - Unauthenticated REST API requests are strictly rejected with 403 Forbidden.

3. **Input Sanitization & Escaping**:
   - All input parameters are sanitized using native WordPress functions (`sanitize_text_field`, `sanitize_key`, `absint`).
   - Prepared SQL statements (`$wpdb->prepare()`) are enforced on every dynamic database query.
   - UI outputs use strict escaping (`esc_html`, `esc_attr`, `esc_url`).

4. **Tamper-Evident Hash Chaining**:
   - Every stored event contains a deterministic SHA-256 HMAC hash (`event_hash`) and link to the previous event (`previous_event_hash`).
   - Administrators can verify cryptographic database integrity directly from the Security Hygiene dashboard.

5. **No Frontend Impact**:
   - Monitoring detectors and admin code load exclusively in backend contexts or during valid event hooks. Frontend execution footprint is strictly zero.
