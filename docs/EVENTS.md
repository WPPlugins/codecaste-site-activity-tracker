# CodeCaste Site Activity Tracker — Event Catalog

This document describes all standard events monitored by CodeCaste Site Activity Tracker, their triggers, payload formats, and default impact levels.

---

## Event Schema

Every event is recorded with the following normalized structure:

| Field | Type | Description | Example |
|---|---|---|---|
| `event_uuid` | string | UUIDv4 identifier | `550e8400-e29b-41d4-a716-446655440000` |
| `blog_id` | int | Site ID (multisite support) | `1` |
| `event_type` | string | Category and verb | `plugin.updated` |
| `object_type` | string | Target type | `plugin` |
| `object_id` | string | Target identifier | `woocommerce/woocommerce.php` |
| `object_name` | string | Human-readable name | `WooCommerce` |
| `action` | string | Normalized action | `updated` |
| `user_id` | int\|null | Causative user ID | `1` (or null for system/cron) |
| `source` | string | Origin channel | `admin`, `wp_cli`, `rest_api`, `automatic_update`, `cron` |
| `source_confidence` | string | Attribution certainty | `high`, `medium`, `low` |
| `confidence` | string | Event verification confidence | `high`, `medium`, `low` |
| `before_value` | string\|null | Prior state | `8.9.1` |
| `after_value` | string\|null | Resulting state | `9.0.0` |
| `impact_level` | string | Severity score | `high`, `medium`, `low`, `info` |
| `impact_reason` | string | Explanation of severity | `Major version update for active plugin` |
| `correlation_id` | string\|null | Multi-event grouping token | `bulk-plugins-67055a` |
| `metadata` | array | Sanitized contextual metadata | `{"slug":"woocommerce","version":"9.0.0"}` |
| `created_at` | string | ISO UTC timestamp | `2026-10-12 12:00:00` |

---

## 1. WordPress Core

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `core.updated` | `_core_updated_successfully` | `HIGH` | WordPress core version updated. |
| `core.auto_update_toggled` | `auto_update_core_major` option change | `MEDIUM` | Major automatic core update setting changed. |

---

## 2. Plugins

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `plugin.installed` | `upgrader_process_complete` (install) | `MEDIUM` | New plugin installed. |
| `plugin.updated` | `upgrader_process_complete` (update) | `HIGH` (if active) / `MEDIUM` | Plugin updated to a new version. |
| `plugin.activated` | `activated_plugin` | `HIGH` | Plugin activated on site or network. |
| `plugin.deactivated` | `deactivated_plugin` | `HIGH` | Plugin deactivated. |
| `plugin.deleted` | `deleted_plugin` | `HIGH` | Plugin files deleted from filesystem. |

---

## 3. Themes

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `theme.installed` | `upgrader_process_complete` (install) | `LOW` | New theme installed. |
| `theme.updated` | `upgrader_process_complete` (update) | `HIGH` (if active) / `LOW` | Theme updated to a new version. |
| `theme.switched` | `after_switch_theme` | `HIGH` | Active site theme changed. |
| `theme.deleted` | `deleted_theme` | `MEDIUM` | Theme deleted from filesystem. |

---

## 4. Users

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `user.created` | `user_register` | `MEDIUM` (`HIGH` if admin) | New user account created. |
| `user.deleted` | `deleted_user` | `HIGH` | User account deleted. |
| `user.role_changed` | `set_user_role` / `add_user_role` | `HIGH` (if admin) / `MEDIUM` | User roles modified. |
| `user.email_changed` | `profile_update` (email diff) | `HIGH` (for admin) / `MEDIUM` | User email address modified (masked). |
| `user.password_changed` | `password_reset` / `wp_set_password` | `MEDIUM` | Password updated (never captures plaintext). |
| `user.profile_updated` | `profile_update` (display name/meta) | `LOW` | Profile display information edited. |

---

## 5. Content (Posts & Pages)

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `content.created` | `wp_after_insert_post` (new item) | `LOW` | New post, page, or custom post type created. |
| `content.updated` | `wp_after_insert_post` (existing) | `LOW` | Content or title modified. |
| `content.published` | `transition_post_status` to publish | `MEDIUM` | Draft or pending item published live. |
| `content.trashed` | `wp_trash_post` | `LOW` | Content moved to trash. |
| `content.restored` | `untrashed_post` | `LOW` | Content restored from trash. |
| `content.deleted` | `deleted_post` | `MEDIUM` | Content permanently deleted. |

---

## 6. Settings & Options

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `setting.changed` | `update_option` for registered catalog | `HIGH` or `MEDIUM` | Site settings updated (e.g. `blog_public`, `admin_email`, permalinks). |

---

## 7. Menus

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `menu.created` | `wp_create_nav_menu` | `LOW` | Navigation menu created. |
| `menu.updated` | `wp_update_nav_menu` | `MEDIUM` | Menu items or hierarchy modified. |
| `menu.deleted` | `wp_delete_nav_menu` | `MEDIUM` | Navigation menu deleted. |

---

## 8. Media Library

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `media.uploaded` | `add_attachment` | `LOW` | Media file uploaded. |
| `media.updated` | `attachment_updated` | `LOW` | Media title, alt text, or caption edited. |
| `media.deleted` | `delete_attachment` | `LOW` | Media item deleted from library. |

---

## 10. Forms (Contact Form 7, WPForms, Fluent Forms)

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `form.created` | `wp_after_insert_post` (new form post); Fluent Forms `inserted_new_form` | `LOW` | A form was created. |
| `form.updated` | `wp_after_insert_post` (title/content/status changed), `wpcf7_after_update`; Fluent Forms settings save | `MEDIUM` | A form was edited. |
| `form.trashed` | `transition_post_status` to `trash` | `MEDIUM` | A form was moved to the trash. |
| `form.restored` | `transition_post_status` from `trash` | `LOW` | A form was restored. |
| `form.deleted` | `before_delete_post`; Fluent Forms form delete | `MEDIUM` | A form was permanently deleted. |

Metadata: `form_plugin`. Form fields, mail settings and submissions are never stored.

## 11. SEO Plugins (Site-wide Settings)

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `seo.settings_changed` | `updated_option` for Yoast SEO, Rank Math, All in One SEO and SEOPress options | `MEDIUM`, `HIGH` when an indexing/robots setting changed | Names of changed settings only. |

Metadata: `seo_plugin`, `option`, `changed_fields`, `item_count`, `affects_indexing` (when flagged).

## 12. Widgets

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `widget.area_changed` | `update_option_sidebars_widgets` on a save (POST, REST, WP-CLI) | `MEDIUM` | Widgets added, removed or reordered in one widget area. One event per area. |

Metadata: `area`, `added`, `removed`, `reordered`.

## 13. Server Environment

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `environment.php_version_changed` | Stored PHP version differs from the running one (checked in admin, cron and WP-CLI requests) | `HIGH`; `LOW` for a patch release | PHP upgraded or downgraded. Source is `system`. |

Metadata: `change` (Upgrade/Downgrade), `kind` (`version`/`patch`).

## 14. Third-Party Plugin Settings

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `addon.settings_changed` | `updated_option` for an option listed in the add-on catalog (`integrations/addons/class-addon-catalog.php`) | `MEDIUM`; `HIGH` for security, login URL and checkout/tax/payment settings | Settings of a popular plugin changed. One event per plugin per request. Names of changed settings only, never values. |

Metadata: `addon_plugin`, `group`, `group_id`, `impact_hint`, `changed_fields`, `item_count`.

Add your own plugin with the `site_activity_tracker_addon_options` filter:

```php
add_filter( 'site_activity_tracker_addon_options', function ( $entries ) {
    $entries['my_plugin_options'] = array( 'plugin' => 'My Plugin', 'group' => 'cache', 'impact' => 'medium' );
    return $entries;
} );
```

Groups: `cache`, `security`, `backup`, `email`, `redirects`, `multilingual`, `analytics`, `ecommerce`, `membership`, `events`, `theme`, `images`, `general`. For an option that is a plain list of enabled items, add `'type' => 'list'`.

## 9. WooCommerce (When Active)

| Event Type | Trigger | Default Impact | Description |
|---|---|---|---|
| `woocommerce.product_created` | `woocommerce_new_product` | `LOW` | New product created. |
| `woocommerce.product_updated` | `woocommerce_update_product` | `LOW` | Product details updated. |
| `woocommerce.price_changed` | `woocommerce_product_object_updated_props` | `HIGH` | Regular or sale price updated. |
| `woocommerce.stock_changed` | `woocommerce_product_set_stock` | `MEDIUM` | Inventory stock quantity changed. |
| `woocommerce.product_deleted` | `woocommerce_delete_product` | `HIGH` | Product deleted from store catalog. |
