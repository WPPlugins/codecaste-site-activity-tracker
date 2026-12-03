# CodeCaste Site Activity Tracker — Privacy Policy & Data Handling

CodeCaste Site Activity Tracker is designed from the ground up with a privacy-first, on-premise architecture.

---

## 1. Local by Default; External Transfer Is Opt-In

- **No Remote Telemetry**: The plugin does not send analytics or usage metrics.
- **Self-Hosted by Default**: Audit events stay in the site's WordPress database (`wp_site_activity_tracker_events`) unless an administrator explicitly configures external log forwarding, an external hash anchor, or a notification integration.
- **Configured Receivers**: Forwarded audit batches contain recorded event summaries and event hashes. Daily anchors contain the blog ID, latest event ID, and chain hash. Requests are HTTPS-only, HMAC-signed, and delivered only to administrator-configured receivers. Those receivers have their own data-retention and privacy responsibilities.
- **Secret Handling**: Webhook URLs and shared secrets are encrypted at rest using keys derived from the WordPress authentication salt. If salts change, stored endpoints can no longer be decrypted and must be re-entered.

---

## 2. Zero Sensitive Information Storage

To prevent audit logs from becoming a security liability, Site Activity Tracker applies strict redaction and exclusion rules:

1. **Passwords**: Plaintext passwords, hashed passwords, password reset tokens, and authentication cookies are **never** logged.
2. **Email Masking**: Email addresses captured during configuration changes or user updates are masked before storage (e.g., `j***n@e*****e.com`).
3. **API Keys & Secrets**: Known token and key parameters in monitored option updates are excluded or masked.
4. **Form Submissions**: Form payloads and end-user credit card data are completely outside the scope of Site Activity Tracker.

---

## 3. Data Retention and Pruning

- Activity log records are retained according to the site's configured retention policy (options: 30 days, 60 days, 90 days, 180 days, 365 days, or indefinite).
- WordPress's personal-data export tools can include safe event summaries associated with a user. Event diffs and internal metadata are omitted from that export.
- Audit events are not automatically erased by the privacy eraser: deleting or rewriting actor references in the middle of a hash chain would undermine integrity verification. Site owners should configure an appropriate retention period and handle erasure requests under their applicable legal obligations.
- Pruning runs automatically via daily WordPress cron (`site_activity_tracker_daily_maintenance`).
- Pruning uses batched index-bounded queries to prevent database locking on high-traffic sites.

---

## 4. Plugin Deactivation and Uninstallation

- **Standard Deactivation / Removal**: By default, deleting the plugin preserves the activity log database table and options, preventing accidental loss of historical records.
- **Clean Uninstall**: If the administrator explicitly toggles "Delete data on uninstall" in **Settings**, all tables and option records are permanently dropped when uninstalled through the WordPress Plugins screen.

---

## 5. Regulatory Compliance

- **GDPR (Regulation EU 2016/679)**: Personal data captured is restricted to administrative activity records. Site owners remain responsible for identifying their lawful basis, configuring retention, and responding to access/erasure requests.
- **CCPA / CPRA**: No personal data is collected for sale or marketing purposes.
