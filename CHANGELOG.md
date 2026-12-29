# Changelog

All notable changes to **WapPress** are documented in this file.

## [v0.4.0] - 2026-12-29

### Added
- **Cloudflare R2 Image Storage Offload (`WapPress_R2`):** Separates all exported image assets (`.jpg`, `.jpeg`, `.png`, `.gif`, `.webp`, `.avif`, `.svg`, `.ico`, `.bmp`, filterable via `wappress_r2_image_extensions`) into a Cloudflare R2 bucket while keeping **100% identical public URLs** (`/wp-content/uploads/...`) via Cloudflare Worker `r2_bucket` binding (`WAPPRESS_R2`).
- **Cloudflare Edge Caching & HTTP Compliance for R2 Images:** Serves offloaded images via the Worker with `caches.default` edge caching, `Content-Type`, `ETag` + conditional `If-None-Match` (`304 Not Modified`), `HEAD`, `Cache-Control`, `X-WapPress-Asset-Source: r2`, and `*.workers.dev` `X-Robots-Tag: noindex, nofollow` support. Sets `not_found_handling: "none"` when R2 is active so direct image tab navigations (`Sec-Fetch-Mode: navigate`) and `og:image` crawlers resolve cleanly from R2 while true 404 pages still render `/404.html`.
- **Dual R2 Upload Auth & SHA-256 Deduplication:** Supports both the existing **Cloudflare API Token** (Cloudflare REST API) and optional **R2 S3 API Credentials** (pure-PHP AWS SigV4 with zero external dependencies), optional multi-site **Object Key Prefix**, automatic exponential-backoff retry (`429`/`5xx`), and incremental local SHA-256 deduplication manifest (`wp-content/uploads/wappress-cache/r2-manifest.json`).
- **Zero-Downtime Upgrade & Migration for Existing Users:** Opt-in by default (`wappress_r2_enabled = 0`); uploads all images to R2 *before* modifying Workers Static Assets or the Worker script (aborting cleanly on error so live images stay intact); automatically upgrades initial Auto Deploy and MCP `skip_export` runs to a full export/sync on first R2 activation or bucket change; adds optional **Also sync all images from `wp-content/uploads/`** (`wappress_r2_include_all_uploads`) and Dashboard **Force Sync R2 & Deploy** mode.
- **Settings, Dashboard & MCP Support for R2:** Added **Settings → Cloudflare R2 (Images)** with 1-click **Load Buckets**, **Create Bucket**, **Test R2 Connection**, and **Reset Sync Cache** actions; Dashboard R2 status & migration notices; and MCP `wappress_get_status`, `wappress_get_settings`, `wappress_update_settings`, and `wappress_deploy` (`force_r2_sync`) support.

### Fixed
- **MCP Multilingual Status Reporting:** Updated `WapPress_MCP::tool_get_status()` to read active multilingual plugin label and languages via `WapPress_Multilingual::get_status_summary()`.

## [v0.3.0] - 2026-12-06

### Added
- **Built-in MCP (Model Context Protocol) Server (`WapPress_MCP`):** Exposes a Streamable HTTP JSON-RPC 2.0 MCP endpoint at `/wp-json/wappress/v1/mcp` (supporting protocol versions `2025-06-18`, `2025-03-26`, and `2024-11-05`) so AI agents (Claude Desktop, Claude Code, Cursor, Antigravity, VS Code, Windsurf, etc.) can inspect, configure, export, and deploy WapPress sites directly.
- **Dual MCP Authentication:** Opt-in (disabled by default via `wappress_mcp_enabled`) with support for both dedicated **WapPress MCP Bearer Tokens** (`Authorization: Bearer wpmcp_...` or `X-WapPress-Token`, stored as a SHA-256 hash) and **WordPress Administrator Application Passwords** (HTTP Basic Auth for `manage_options`).
- **12 MCP Tools, 3 Resources & 2 Prompts:**
  - Tools: `wappress_get_status`, `wappress_get_settings`, `wappress_update_settings`, `wappress_list_exportable_content`, `wappress_export_static`, `wappress_deploy`, `wappress_deploy_post`, `wappress_get_deploy_logs`, `wappress_list_cloudflare_projects`, `wappress_attach_custom_domain`, `wappress_test_form_email`, and `wappress_get_headers_preview` (with all sensitive API secrets redacted).
  - Resources: `wappress://status`, `wappress://settings`, `wappress://deploy-logs`.
  - Prompts: `deploy-and-verify`, `audit-seo-and-performance`.
- **Settings UI for MCP Server (AI):** Added a dedicated **Settings → MCP Server (AI)** section with an enable toggle, one-click endpoint URL copy, Generate/Regenerate/Revoke Bearer Token actions (shown once on creation), and a ready-to-paste JSON client config snippet.

## [v0.2.2] - 2026-12-05

### Added
- **SEO Protection for `*.workers.dev` (`X-Robots-Tag: noindex, nofollow`):** Prevents search engines from indexing default `*.workers.dev` preview/subdomain URLs so they never duplicate or compete with your custom domain in search results. Enabled by default (`wappress_noindex_workers_dev`) with a dedicated toggle in **Settings → Workers.dev SEO**, applied at Cloudflare Edge via Static Assets `_headers` rules (`https://:project.:subdomain.workers.dev/*` & `https://:worker.workers.dev/*`) plus Worker script fallback (`WAPPRESS_NOINDEX_WORKERS_DEV`) for 404/redirect/form responses while keeping custom domains 100% indexable.
- **Static Forms File Upload Attachments:** Added `multipart/form-data` file upload support to the Cloudflare Worker form handler (`POST /_wappress/form`) with safety limits (up to 5 files, 5 MB per file, 10 MB total), filename sanitization, and blocked executable extension filtering across Resend, Brevo, Mailgun, and Custom Webhook providers.
- **Manual Update Check Notice:** Added clear WordPress Admin notice feedback when manually clicking **Check for updates** on the Plugins page.

### Fixed
- **Cloudflare Workers Static Assets `_headers` Deployment:** Attached `_headers` content to `metadata.assets.config._headers` during Direct Upload API deployment (and excluded `/_headers` from the public asset manifest) so both `Cache-Control` and `X-Robots-Tag` rules are properly enforced by Cloudflare Edge rather than served as a plain static file. Also refreshes `_headers` automatically during single-post Auto Deploy.
- **GitHub Auto-Updater Rate-Limit Fallback:** Added a GitHub `/releases/latest` redirect fallback in `WapPress_Updater` when unauthenticated GitHub REST API requests encounter rate limits.

### Documentation
- Refreshed `README.md` with updated overview and plugin screenshots.

## [v0.2.1] - 2026-11-27

### Fixed
- **Default Theme 404 Page & Not Found Redirect Routing on Cloudflare Workers:** Always attaches the `ASSETS` binding to the deployed Worker script (even when Static Forms is disabled) and passes `WAPPRESS_NOT_FOUND_TYPE` / `WAPPRESS_NOT_FOUND_TARGET` bindings so **Not Found Redirect** (`404.html` theme page, `Home page`, and `Specific page`) works reliably on Cloudflare Workers Static Assets without relying on `_redirects`.
- **Worker 404 Handling:** Updated the Worker script to inspect `assetRes.status === 404` and serve the theme's `/404.html` (HTTP 404), `/index.html`, or custom target page for HTML navigation requests while preserving plain HTTP 404 responses for missing static assets (`.js`, `.css`, images, fonts).
- **Reliable Theme 404 Template Export:** Improved `export_404_html()` to request a guaranteed non-existent path first (with query-string fallbacks) and verify an HTTP `404` HTML response instead of relying solely on `/?p=-1`.

## [v0.2.0] - 2026-11-27

Stable release bringing full **Multilingual / Bilingual support**, **Elementor & `.local` URL fixes**, and **Cloudflare API auto-retry**.

### Added
- **Elementor & Elementor Pro Dynamic Runtime Asset Bundling:** Automatically copies frontend webpack JS/CSS chunks, Swiper, eicons, Font Awesome, animations, dialog, and waypoints libraries so dynamic Elementor widgets work out of the box on static hosting (without copying admin/editor files).
- **Lazy-Load & JSON Asset Extraction:** Extracts and rewrites assets from `data-src`, `data-lazy-src`, `data-bg`, `data-background-image`, HTML-encoded `data-settings`, and `wp-content/uploads/` (including Elementor generated CSS and slideshow images), plus `.json` scanning.
- **Multilingual / Bilingual Support (`WapPress_Multilingual`):** Full zero-config support for **Polylang**, **WPML**, and **TranslatePress** (directory URL mode `/en/`, `/id/`), including localized homepages, posts/archives, multilingual Auto Deploy, `hreflang` URL discovery, and SEO `hreflang` tag preservation.
- **Cloudflare API Auto-Retry & 25 MiB Guard:** Automatic exponential backoff retries (3×) on transient Cloudflare API errors (`429/5xx`) and clean error formatting in Live Deployment Logs.

### Fixed
- **Remaining `.local` / `localhost` URLs in Elementor Configs:** Upgraded `replace_wordpress_urls()` to replace plain, JSON-escaped (`https:\/\/`), double-escaped (`https:\\/\\/`), and URL-encoded (`https%3A%2F%2F`) origin URLs across HTML, CSS, JS, and JSON files (including `elementorFrontendConfig` and `data-settings`).

## [v0.1.4-beta] - 2026-11-27

### Added
- **Multilingual / Bilingual Support (`WapPress_Multilingual`):** Automatic zero-config detection and full static export support for **Polylang**, **WPML**, and **TranslatePress** (directory URL mode `/en/`, `/id/`). Exports localized homepages, posts, pages, CPTs, and taxonomy archives for every active language, refreshes translated variants on Auto Deploy, discovers extra same-origin `hreflang` URLs automatically, and displays active languages in the Dashboard *Active Configuration* table.
- **Cloudflare API Auto-Retry with Exponential Backoff:** Automatically retries transient Cloudflare API & network errors (`429`, `500`, `502`, `503`, `504`, `520`, `522`, `524`, or connection timeouts) up to 3 times (`2s`, `4s`, `8s`) during deployment.
- **25 MiB File Size Guard:** Automatically skips files exceeding Cloudflare Workers Static Assets' 25 MiB per-file limit with a clear warning in deployment logs.

### Fixed
- **SEO `hreflang` Tag Preservation:** Fixed `cleanup_wordpress_elements()` so `<link rel="alternate" hreflang="...">` tags are preserved while RSS/Atom/oEmbed alternate links are still removed.
- **Clean Error Formatting in Live Terminal:** Extracts concise error titles/messages instead of dumping raw Cloudflare HTML error pages into deployment logs.

## [v0.1.3] - 2026-11-26

### Added
- **GitHub Release Auto-Updater (`WapPress_Updater`):** Native WordPress plugin update integration powered by GitHub Releases (`lukmanbagus/wappress`), including 6-hour transient caching, automatic `wappress-[version].zip` asset selection, "View version details" changelog modal, safe source directory renaming, and a 1-click **Check for updates** link on the Plugins page.
- **Persistent Deployment History:** Dashboard terminal now automatically loads the latest deployment logs on page open.

### Fixed
- **504 Gateway Timeout Resilience during Deployment:** Added `ignore_user_abort(true)`, `@set_time_limit(0)`, and server-side deployment state tracking (`wappress_deploy_state`). When a reverse proxy (Nginx/Cloudflare) times out a long-running deploy request (`504/502/524`), the Dashboard terminal now continues monitoring background logs until deployment completes instead of reporting a false failure.

## [v0.1.0] - 2026-11-26

Initial public release of **WapPress** — 100% Pro unlocked, zero license keys, native Cloudflare Workers Static Assets deployment, and Serverless Static Form Handler.

### Highlights
- **100% Full Pro Out of the Box:** Removed all Free/Pro gating, SDP license server checks, anti-piracy guard, and license activation UI. All 10 performance optimizations are unlocked directly.
- **Modular WordPress Architecture:** Refactored into clean, focused classes (`WapPress`, `WapPress_Admin`, `WapPress_Cloudflare`, `WapPress_Exporter`, `WapPress_Optimizer`, `WapPress_Forms`) with `wappress.php` as the main plugin entry point.
- **Direct Cloudflare Workers Static Assets Deployment:** 2-step Setup Wizard with SHA-256 hash deduplication, live streaming deployment logs, automatic custom domain attachment, and Auto Deploy on post publish.
- **Serverless Static Form Handler (`POST /_wappress/form`):** Automatically intercepts Contact Form 7, WPForms, Elementor, Fluent Forms, Gravity Forms, and standard HTML forms and routes them through the Cloudflare Worker using encrypted `secret_text` bindings. Supports **Resend**, **Brevo**, **Mailgun (US/EU)**, and **Custom JSON Webhooks**, plus built-in Honeypot, optional Cloudflare Turnstile, and an Admin **Send Test Email** button.
- **Built-in Performance & SEO Pipeline:** HTML Minification, Google Fonts Optimization, CLS & LCP Optimization, Static Asset `_headers` Cache-Control, External Asset Cache, Async CSS, Defer JS, YouTube Lazy Loading, Cookie Consent, Custom Asset Paths, `404.html`, `robots.txt`, Yoast & WP Core XML Sitemaps, taxonomy archives, and `_redirects`.
- **Cross-Platform Compatibility:** Full support for **macOS**, **Linux**, and **Windows** via `wp_normalize_path()`, case-insensitive Windows `realpath()` checks, CRLF handling, and safe directory handle cleanup.
- **Security & Bug Fixes:** Blocked path traversal and non-static extensions in Custom Asset Paths, added explicit `manage_options` capability guards, fixed PHP 8.2+ `DOMDocument` UTF-8 encoding, fixed `.workers.dev` preview/target domain resolution with account subdomains, and cleaned up all legacy branding.
