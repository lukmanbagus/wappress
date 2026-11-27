# WapPress — Developer Documentation

## Plugin Overview

- **Plugin Name:** WapPress
- **Main File:** `wappress.php`
- **Description:** Export WordPress pages as static HTML and deploy directly to Cloudflare Workers Static Assets with an automated setup wizard.
- **Version:** 0.1.4-beta
- **Author:** Lukman Bagus
- **Author URI:** https://lukmanbagus.com
- **License:** GPL v2
- **Text Domain:** wappress

---

## Architecture

WapPress is organized into 4 focused classes orchestrated by the `WapPress` singleton in `wappress.php`. All optimization features are built directly into the core plugin with no Free/Pro split or license gating.

| File | Class | Responsibility |
|---|---|---|
| `wappress.php` | `WapPress` | Bootstrap, constants, activation/deactivation hooks, singleton orchestrator, logging |
| `includes/class-wappress-cloudflare.php` | `WapPress_Cloudflare` | Cloudflare API client, Worker creation/selection, custom domain attachment, 4-step Static Assets Direct Upload |
| `includes/class-wappress-exporter.php` | `WapPress_Exporter` | URL discovery (posts, pages, CPTs, public taxonomy archives), HTML & asset processing, 404/robots/sitemap/`_redirects` generation |
| `includes/class-wappress-optimizer.php` | `WapPress_Optimizer` | All 10 optimization features (Minify HTML, Async CSS, Google Fonts, Defer JS, Cookie Consent, YouTube Lazy Load, CLS, `_headers`, Custom Asset Paths, External Asset Cache) |
| `includes/class-wappress-forms.php` | `WapPress_Forms` | Static Form Handler: form detection/interception, Honeypot & Turnstile injection, Cloudflare Worker `POST /_wappress/form` script & `secret_text` bindings, and provider test email |
| `includes/class-wappress-multilingual.php` | `WapPress_Multilingual` | Automatic multilingual URL discovery & Auto Deploy integration for Polylang, WPML, and TranslatePress, plus `hreflang` URL extraction |
| `includes/class-wappress-admin.php` | `WapPress_Admin` | Admin menus, Settings API registration, script/style enqueues, AJAX handlers, Auto Deploy hook |
| `includes/class-wappress-updater.php` | `WapPress_Updater` | Native WordPress plugin update integration powered by GitHub Releases (`lukmanbagus/wappress`) |

---

## Constants

| Constant | Value |
|---|---|
| `WAPPRESS_VERSION` | `'0.1.4-beta'` |
| `WAPPRESS_PLUGIN_FILE` | `__FILE__` |
| `WAPPRESS_PLUGIN_DIR` | `plugin_dir_path(__FILE__)` |
| `WAPPRESS_PLUGIN_URL` | `plugin_dir_url(__FILE__)` |
| `WAPPRESS_SLUG` | `'wappress'` |

---

## Settings Reference

All options are registered under the `wappress_settings` group.

| Option | Default | Type |
|---|---|---|
| `wappress_cloudflare_token` | `''` | string |
| `wappress_cloudflare_account_id` | `''` | string |
| `wappress_cloudflare_project` | `''` | string |
| `wappress_workers_subdomain` | `''` | string |
| `wappress_cloudflare_preview_url` | `''` | string |
| `wappress_custom_domain` | `''` | string |
| `wappress_setup_completed` | `0` | int |
| `wappress_auto_deploy_enabled` | `0` | int |
| `wappress_deploy_logs` | `[]` | array |
| `wappress_not_found_target_type` | `'404'` | string (`'404'`/`'home'`/`'page'`) |
| `wappress_not_found_target_page_id` | `0` | int |
| `wappress_minify_html_enabled` | `1` | int |
| `wappress_async_css_enabled` | `0` | int |
| `wappress_google_fonts_enabled` | `1` | int |
| `wappress_defer_js_enabled` | `0` | int |
| `wappress_cookie_consent_enabled` | `0` | int |
| `wappress_youtube_lazy_enabled` | `0` | int |
| `wappress_cls_optimize_enabled` | `1` | int |
| `wappress_cache_headers_enabled` | `1` | int |
| `wappress_custom_asset_paths` | `''` | string |
| `wappress_external_cache_enabled` | `1` | int |
| `wappress_external_cache_domains` | `''` | string |

---

## Cloudflare Workers Asset Upload Protocol

1. **Manifest Hashing:**
   `hash = substr(hash('sha256', base64_encode($content) . $ext), 0, 32)`
   Manifest paths require a leading slash (e.g. `"/index.html"`).
2. **Upload Session:**
   `POST /accounts/{id}/workers/scripts/{name}/assets-upload-session`
   Returns `result.jwt` (upload token) and `result.buckets` (arrays of uncached file hashes).
3. **Bucket Upload:**
   `POST /accounts/{id}/workers/assets/upload?base64=true`
   Multipart form keyed by file hash. HTTP `201` on the final bucket returns the completion JWT.
4. **Worker Script Deployment:**
   `PUT /accounts/{id}/workers/scripts/{name}`
   Uploads `metadata` (with `assets.jwt = completion_jwt`) and `main.js` ES module proxying requests to `env.ASSETS`.

---

## Hooks & Filters

- `wappress_export_urls` — Filter the array of discovered URLs before static export.
- `wappress_external_cache_expiry` — Filter the external asset cache TTL in seconds (default: `DAY_IN_SECONDS`).

---

## Auto-Deploy Lock

A transient `wappress_auto_deploy_lock` (TTL: 15 minutes) prevents concurrent auto-deploy runs. If no full export exists in the export directory yet (`index.html` missing), auto-deploy automatically runs a full export first so existing site pages are preserved.
