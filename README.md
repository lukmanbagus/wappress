=== WapPress ===
Contributors: lukmanbagus
Tags: static site, cloudflare, cloudflare workers, export, deploy, html
Requires at least: 5.0
Tested up to: 6.9
Stable tag: 0.1.4-beta
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export WordPress pages as static HTML and deploy directly to Cloudflare Workers Static Assets with an automated 2-step setup wizard.

== Description ==

WapPress converts your WordPress site (pages, posts, custom post types, taxonomy archives, sitemaps, `robots.txt`, and static assets) into static HTML files and deploys them directly to **Cloudflare Workers Static Assets** via the Cloudflare REST API — no GitHub, Node.js, or Wrangler required.

== Features ==

- **2-Step Automated Setup Wizard** — Connect Cloudflare API Token and create or select a Cloudflare Worker
- **Direct Upload to Cloudflare Workers Static Assets** — Hash-based deduplication uploads only changed files
- **Custom Domain Attachment** — Attach custom domains directly to your Cloudflare Worker
- **One-Click Push to Live or Generate Static Only** — Real-time deployment terminal logs
- **Auto Deploy** — Automatically export and redeploy when posts/pages are published or updated
- **Not Found Redirects** — Generate `404.html` and `_redirects` rules (404 page, homepage, or specific page)
- **Static Form Handler (Cloudflare Worker + Email API)** — Keep Contact Form 7, WPForms, Elementor, Fluent Forms, Gravity Forms, and HTML forms working on static sites via `POST /_wappress/form` using Resend, Brevo, Mailgun, or Custom Webhook, with Honeypot + optional Cloudflare Turnstile anti-spam
- **Multilingual / Bilingual Support (Zero-Config)** — Automatically detects **Polylang**, **WPML**, and **TranslatePress** (directory URL mode `/en/`, `/id/`), exports homepages/posts/archives for every language, preserves SEO `hreflang` tags, and refreshes translated pages on Auto Deploy
- **Built-in Performance Optimizations (All Included)**:
  - HTML Minification
  - Async CSS Loading
  - Google Fonts Optimization (`display=swap`, preconnect, preload)
  - Defer JavaScript
  - Cookie Consent Banner & Third-Party Script Gating
  - YouTube Lazy Loading (click-to-play thumbnails)
  - CLS Optimization (image `aspect-ratio`, responsive video/iframe wrappers, `font-display: swap`)
  - Static Asset Cache Headers (`_headers`)
  - Custom Asset Paths
  - External Asset Cache (self-host CDN resources on Cloudflare Edge)

== Requirements ==

- WordPress 5.0 or newer
- PHP 7.4 or newer (PHP 8.1+ recommended)
- Cloudflare API Token with permissions:
  - `Account > Workers Scripts > Edit`
  - `Account > Account Settings > Read`
  - `Zone > Zone > Read` & `Zone > Workers Routes > Edit` (for custom domains)

== File Structure ==

```
wappress/
├── wappress.php                            # Main plugin bootstrap
├── uninstall.php                           # Clean up options & export/cache directories
├── includes/
│   ├── class-wappress-admin.php            # Admin menus, settings, AJAX & hooks
│   ├── class-wappress-cloudflare.php       # Cloudflare Workers Static Assets API client
│   ├── class-wappress-exporter.php         # Static HTML & asset exporter
│   └── class-wappress-optimizer.php        # All performance & asset optimizations
├── templates/
│   ├── inc/header.php                      # Shared admin header
│   ├── wizard-page.php                     # 2-step setup wizard
│   ├── admin-page.php                      # Dashboard & live deployment terminal
│   ├── settings-page.php                   # Settings & optimization controls
│   └── worker-index.html                   # Initial Worker placeholder page
└── assets/
    ├── admin.js                            # Admin UI & AJAX interactions
    ├── tailwind.css                        # Compiled Tailwind CSS
    ├── icon.svg                            # Header logo
    └── wappress-icon.svg                   # Sidebar menu icon
```

== Export Location ==

Static files are exported to:
```
/wp-content/uploads/wappress-export/
```

Cached external CDN assets are stored in:
```
/wp-content/uploads/wappress-cache/
```

== License ==

GPL v2 or later
