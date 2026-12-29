# WapPress — Developer Documentation

## Plugin Overview

- **Plugin Name:** WapPress
- **Main File:** `wappress.php`
- **Description:** Export WordPress pages as static HTML and deploy directly to Cloudflare Workers Static Assets with an automated setup wizard.
- **Version:** 0.4.0
- **Author:** Lukman Bagus
- **Author URI:** https://lukmanbagus.com
- **License:** GPL v2
- **Text Domain:** wappress

---

## Architecture

WapPress is organized into focused modular classes orchestrated by the `WapPress` singleton in `wappress.php`. All optimization, R2 storage, forms, multilingual, and MCP features are built directly into the core plugin with no Free/Pro split or license gating.

| File | Class | Responsibility |
|---|---|---|
| `wappress.php` | `WapPress` | Bootstrap, constants, activation/deactivation hooks, singleton orchestrator, logging |
| `includes/class-wappress-cloudflare.php` | `WapPress_Cloudflare` | Cloudflare API client, Worker creation/selection, custom domain attachment, 4-step Static Assets Direct Upload, R2 + `_headers` bindings |
| `includes/class-wappress-r2.php` | `WapPress_R2` | Cloudflare R2 image asset offload, bucket list/create/verify, Cloudflare REST API & pure-PHP AWS SigV4 S3 upload, SHA-256 deduplication manifest, zero-downtime migration state |
| `includes/class-wappress-exporter.php` | `WapPress_Exporter` | URL discovery (posts, pages, CPTs, public taxonomy archives), HTML & asset processing, Elementor runtime bundling, 404/robots/sitemap/`_redirects` generation, R2 initial migration auto-upgrade |
| `includes/class-wappress-optimizer.php` | `WapPress_Optimizer` | All 10 optimization features + `*.workers.dev` `X-Robots-Tag` noindex & `_headers` builder |
| `includes/class-wappress-forms.php` | `WapPress_Forms` | Static Form Handler: form detection/interception, Honeypot & Turnstile injection, Cloudflare Worker script (`POST /_wappress/form` + R2 image serving + 404 routing), `secret_text` bindings, and provider test email |
| `includes/class-wappress-multilingual.php` | `WapPress_Multilingual` | Automatic multilingual URL discovery & Auto Deploy integration for Polylang, WPML, and TranslatePress, plus `hreflang` URL extraction |
| `includes/class-wappress-mcp.php` | `WapPress_MCP` | Built-in Streamable HTTP JSON-RPC 2.0 MCP server (`/wp-json/wappress/v1/mcp`) with Bearer token & WP Application Password auth, 12 tools, 3 resources, and 2 prompts |
| `includes/class-wappress-admin.php` | `WapPress_Admin` | Admin menus, Settings API registration, script/style enqueues, AJAX handlers (deploy, R2, MCP, forms, domains), Auto Deploy hook |
| `includes/class-wappress-updater.php` | `WapPress_Updater` | Native WordPress plugin update integration powered by GitHub Releases (`lukmanbagus/wappress`) |

---

## Constants

| Constant | Value |
|---|---|
| `WAPPRESS_VERSION` | `'0.4.0'` |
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
| `wappress_noindex_workers_dev` | `1` | int |
| `wappress_custom_asset_paths` | `''` | string |
| `wappress_external_cache_enabled` | `1` | int |
| `wappress_external_cache_domains` | `''` | string |
| `wappress_forms_enabled` | `0` | int |
| `wappress_forms_provider` | `'resend'` | string (`'resend'`/`'brevo'`/`'mailgun'`/`'webhook'`) |
| `wappress_forms_api_key` | `''` | string |
| `wappress_forms_webhook_url` | `''` | string |
| `wappress_forms_mailgun_domain` | `''` | string |
| `wappress_forms_mailgun_region` | `'us'` | string (`'us'`/`'eu'`) |
| `wappress_forms_to_email` | `''` | string |
| `wappress_forms_from_email` | `''` | string |
| `wappress_forms_from_name` | `''` | string |
| `wappress_forms_subject` | `'New Form Submission'` | string |
| `wappress_forms_success_message` | `'Thank you! Your message has been sent.'` | string |
| `wappress_forms_error_message` | `'Sorry, something went wrong. Please try again.'` | string |
| `wappress_forms_turnstile_site_key` | `''` | string |
| `wappress_forms_turnstile_secret` | `''` | string |
| `wappress_mcp_enabled` | `0` | int |
| `wappress_mcp_token_hash` | `''` | string (SHA-256 hash) |
| `wappress_mcp_token_prefix` | `''` | string |
| `wappress_r2_enabled` | `0` | int |
| `wappress_r2_bucket` | `''` | string |
| `wappress_r2_auth_mode` | `'api_token'` | string (`'api_token'`/`'s3_keys'`) |
| `wappress_r2_access_key_id` | `''` | string |
| `wappress_r2_secret_access_key` | `''` | string |
| `wappress_r2_key_prefix` | `''` | string |
| `wappress_r2_include_all_uploads` | `0` | int |
| `wappress_r2_synced_bucket` | `''` | string (internal sync target ID) |
| `wappress_r2_last_sync_at` | `0` | int (Unix timestamp) |
| `wappress_r2_synced_count` | `0` | int |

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
   Uploads `metadata` (with `assets.jwt = completion_jwt`, `assets.config._headers`, and `r2_bucket` binding when R2 is enabled) and `main.js` ES module proxying static files to `env.ASSETS`, image assets to `env.WAPPRESS_R2`, and form posts to `/_wappress/form`.

---

## Cloudflare R2 Image Offload Architecture

When `wappress_r2_enabled` is enabled with a configured bucket:

1. **Zero-Downtime Upload Ordering:** During `WapPress_Cloudflare::deploy()`, exported files are partitioned into non-image static assets (`env.ASSETS`) and image assets (`.jpg`, `.jpeg`, `.png`, `.gif`, `.webp`, `.avif`, `.svg`, `.ico`, `.bmp`). All image assets are uploaded to R2 **first** (deduplicated via SHA-256 hashes stored in `wp-content/uploads/wappress-cache/r2-manifest.json`). If any upload fails, the deployment aborts before Workers Static Assets or the Worker script are modified.
2. **Unchanged Public URLs:** Images are uploaded using their exact relative path as the object key (with optional `wappress_r2_key_prefix`), and excluded from the Workers Static Assets manifest. The Worker attaches `{ "type": "r2_bucket", "name": "WAPPRESS_R2", "bucket_name": "<bucket>" }` and sets `assets.config.not_found_handling = "none"` so both embedded `<img>` requests and direct browser navigations (`Sec-Fetch-Mode: navigate`) invoke the Worker to serve from `env.WAPPRESS_R2` with `caches.default` edge caching, `ETag`/`304`, `HEAD`, and `X-WapPress-Asset-Source: r2`.
3. **Dual Upload Authentication:**
   - `api_token` (default): Uses the existing Cloudflare API Token via `PUT /accounts/{id}/r2/buckets/{bucket}/objects/{key}` (requires `Account → Workers R2 Storage → Edit`).
   - `s3_keys`: Uses pure-PHP AWS Signature Version 4 against `https://{account_id}.r2.cloudflarestorage.com/{bucket}/{key}` with R2 Access Key ID + Secret Access Key (recommended for large media libraries or bucket-scoped tokens).
4. **Safe Upgrade from Older Versions:** `WapPress_R2::needs_initial_migration()` detects newly enabled or changed buckets. Both Auto Deploy (`export_single_post()`) and MCP `wappress_deploy(skip_export: true)` automatically upgrade to a full static export and full R2 upload before switching the Worker. Optionally enabling `wappress_r2_include_all_uploads` also syncs unlinked Media Library images directly from `wp-content/uploads/`.

---

## Hooks & Filters

- `wappress_export_urls` — Filter the array of discovered URLs before static export.
- `wappress_external_cache_expiry` — Filter the external asset cache TTL in seconds (default: `DAY_IN_SECONDS`).
- `wappress_r2_image_extensions` — Filter the array of file extensions offloaded to Cloudflare R2 (default: `['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp']`).
- `wappress_github_updater_repo` / `wappress_github_updater_token` — Customize GitHub repository or token for the native updater.

---

## Auto-Deploy Lock

A transient `wappress_auto_deploy_lock` (TTL: 15 minutes) prevents concurrent auto-deploy runs. If no full export exists in the export directory yet (`index.html` missing) or Cloudflare R2 requires an initial migration for a newly configured bucket, auto-deploy automatically runs a full export first so existing site pages and images are preserved.
