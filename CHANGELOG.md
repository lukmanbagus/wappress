# Changelog

All notable changes to **WapPress** are documented in this file.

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
