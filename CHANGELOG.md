# Changelog

All notable changes to **WapPress** are documented in this file.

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
