<p align="center">
  <img src="assets/banner.png" alt="WapPress — WordPress to Cloudflare Workers Static Assets" width="100%" />
</p>

<h1 align="center">WapPress</h1>

<p align="center">
  <strong>Export WordPress to ultra-fast static HTML and deploy directly to Cloudflare Workers Static Assets — no GitHub, Node.js, or Wrangler required.</strong>
</p>

<p align="center">
  <a href="https://github.com/lukmanbagus/wappress/releases/latest">
    <img src="https://img.shields.io/github/v/release/lukmanbagus/wappress?style=flat-square&color=07A3FF&label=Release" alt="Latest Release" />
  </a>
  <img src="https://img.shields.io/badge/WordPress-5.0%2B-21759B?style=flat-square&logo=wordpress&logoColor=white" alt="WordPress 5.0+" />
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 7.4+" />
  <img src="https://img.shields.io/badge/Cloudflare-Workers%20Static%20Assets-F38020?style=flat-square&logo=cloudflare&logoColor=white" alt="Cloudflare Workers Static Assets" />
  <img src="https://img.shields.io/badge/License-GPLv2%2B-22C55E?style=flat-square" alt="License GPLv2+" />
</p>

---

## Preview

### Dashboard & Live Deployment Terminal
<p align="center">
  <img src="assets/wappress-dash.png" alt="WapPress Dashboard & Live Deployment Terminal" width="100%" />
</p>

### Build Locally in WordPress, Publish Globally on Cloudflare Edge
<p align="center">
  <img src="assets/local-wp.png" alt="Local WordPress to Cloudflare Static Site Workflow" width="100%" />
</p>

---

## Overview

**WapPress** converts your WordPress site — pages, posts, custom post types, taxonomy archives, Elementor assets, sitemaps, `robots.txt`, and `404.html` — into clean static HTML and deploys it directly to **Cloudflare Workers Static Assets** via the Cloudflare REST API.

Design and manage your content anywhere (including **LocalWP** on your laptop), then publish globally to Cloudflare's edge network in a single click.

---

## Key Features

### Deployment & Workflow
- **2-Step Automated Setup Wizard** — Connect your Cloudflare API Token and create or select a Worker in seconds.
- **Direct Upload with Deduplication** — Uses Cloudflare Workers Static Assets 4-step hash-based upload so only changed files are transferred, with automatic exponential-backoff retry on transient `429`/`5xx` errors.
- **Custom Domain Attachment** — Attach your Cloudflare-managed custom domain directly to the Worker.
- **One-Click Push to Live, Force Sync R2, or Generate Static Only** — Monitor progress in a real-time deployment terminal with persistent log history.
- **Auto Deploy** — Automatically export and redeploy whenever posts, pages, or CPTs are published or updated.
- **Cloudflare R2 Image Storage (Same Public URLs)** — Separate all exported image assets (`.jpg`, `.jpeg`, `.png`, `.gif`, `.webp`, `.avif`, `.svg`, `.ico`, `.bmp`) into a Cloudflare R2 bucket while keeping **100% identical public URLs** (`/wp-content/uploads/...`) via Worker `r2_bucket` binding and Cloudflare Edge Cache (`ETag`/`304`, `HEAD`, `Cache-Control`).
  - Supports both **existing Cloudflare API Token** (REST API) and **R2 S3 API Credentials** (pure-PHP AWS SigV4), plus optional multi-site **Object Key Prefix** and SHA-256 deduplication.
  - **Zero-Downtime Upgrade Migration:** Uploads all images to R2 *before* switching Workers Static Assets, automatically upgrades first-time Auto Deploy to a full export/sync, and optionally includes all `wp-content/uploads/` Media Library images so existing users never lose an image.
- **Built-in MCP Server (AI Agent Integration)** — Opt-in Streamable HTTP JSON-RPC 2.0 MCP endpoint (`/wp-json/wappress/v1/mcp`) with 12 tools, 3 resources, and 2 prompts for Claude, Cursor, Antigravity, VS Code, and Windsurf.
- **SEO Protection for `*.workers.dev`** — Automatically sends `X-Robots-Tag: noindex, nofollow` on `*.workers.dev` URLs while keeping your custom domain 100% indexable.
- **Native GitHub Auto-Updater** — Receive update notifications and 1-click updates directly inside **WordPress Admin → Plugins**.

### Dynamic Features on Static Hosting
- **Serverless Static Form Handler (`POST /_wappress/form`)** — Keeps Contact Form 7, WPForms, Elementor Forms, Fluent Forms, Gravity Forms, and standard HTML forms working on static sites using **Resend**, **Brevo**, **Mailgun (US/EU)**, or a **Custom Webhook**.
  - Supports **file upload attachments** (up to 5 files, 5 MB/file, 10 MB total) with dangerous-extension blocking.
  - Built-in **Honeypot** + optional **Cloudflare Turnstile** anti-spam protection.
  - Encrypted Cloudflare Worker `secret_text` bindings and 1-click **Send Test Email** verification.
- **Zero-Config Multilingual / Bilingual Support** — Automatically detects **Polylang**, **WPML**, and **TranslatePress** (directory URL mode `/en/`, `/id/`), exports localized homepages/posts/archives, preserves SEO `hreflang` tags, and refreshes translations on Auto Deploy.
- **Elementor & `.local` URL Handling** — Automatically rewrites plain, JSON-escaped (`https:\/\/`), and URL-encoded local/staging URLs in Elementor configs and bundles required Elementor/Elementor Pro frontend runtime chunks.
- **Smart Not Found Routing** — Serve your theme's `404.html` (HTTP 404), redirect to your homepage, or serve a specific page directly via Cloudflare Worker routing.

### Built-in Performance Optimizations
| Optimization | Description |
| :--- | :--- |
| **HTML Minification** | Strips unnecessary whitespace and comments while preserving `<pre>`, `<script>`, `<style>`, and `<textarea>`. |
| **Google Fonts Optimization** | Adds `preconnect` hints, `display=swap`, and self-hosts font assets on Cloudflare Edge. |
| **External Asset Cache** | Downloads and serves external CDN CSS/JS/font assets directly from your Cloudflare Worker. |
| **CLS Optimization** | Adds `aspect-ratio`, responsive video/iframe wrappers, and `font-display: swap`. |
| **Static Cache Headers** | Generates `_headers` with immutable long-term caching for static assets. |
| **Async CSS Loading** | Non-blocking stylesheet loading *(optional)*. |
| **Defer JavaScript** | Defers non-critical script execution *(optional)*. |
| **YouTube Lazy Loading** | Replaces heavy embeds with click-to-play thumbnails *(optional)*. |
| **Cookie Consent Banner** | Lightweight consent banner with third-party script gating *(optional)*. |
| **Custom Asset Paths** | Include additional custom files or folders in every export. |

---

## Requirements

- **WordPress** `5.0+`
- **PHP** `7.4+` (`8.1+` recommended)
- **Cloudflare API Token** with permissions:
  - `Account → Workers Scripts → Edit`
  - `Account → Account Settings → Read`
  - `Zone → Zone → Read` & `Zone → Workers Routes → Edit` *(required for custom domains)*
  - `Account → Workers R2 Storage → Edit` *(optional — required for Cloudflare R2 Image Storage in default API Token mode, or use R2 S3 API Credentials instead)*

---

## Quick Start

1. Download the latest `wappress-x.y.z.zip` from [GitHub Releases](https://github.com/lukmanbagus/wappress/releases/latest).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**, upload the ZIP, and activate **WapPress**.
3. Open **WapPress** in the sidebar and complete the **2-step Setup Wizard** (enter your Cloudflare API Token and create/select a Worker).
4. Click **Push to Live** — your static site is now live on Cloudflare Edge.

---

## File Structure

```text
wappress/
├── wappress.php                            # Main plugin bootstrap
├── uninstall.php                           # Clean up options, transients & export/cache dirs
├── includes/
│   ├── class-wappress-admin.php            # Admin menus, settings, AJAX & hooks
│   ├── class-wappress-cloudflare.php       # Cloudflare Workers Static Assets API client
│   ├── class-wappress-exporter.php         # Static HTML, Elementor & asset exporter
│   ├── class-wappress-forms.php            # Serverless Static Form Handler & Worker script
│   ├── class-wappress-mcp.php              # Built-in Streamable HTTP MCP Server for AI agents
│   ├── class-wappress-multilingual.php     # Polylang, WPML & TranslatePress integration
│   ├── class-wappress-optimizer.php        # Performance & asset optimizations
│   ├── class-wappress-r2.php               # Cloudflare R2 image offload & migration manager
│   └── class-wappress-updater.php          # Native GitHub Release auto-updater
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

---

## Export & Cache Directories

- **Static Export Output:** `/wp-content/uploads/wappress-export/`
- **External Asset Cache:** `/wp-content/uploads/wappress-cache/`

---

## Author & License

Created by **[Lukman Bagus](https://lukmanbagus.com)**.  
Licensed under **GPL v2 or later**.
