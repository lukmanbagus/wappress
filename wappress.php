<?php
/**
 * Plugin Name: WapPress
 * Description: Export WordPress pages as static HTML and deploy directly to Cloudflare Workers Static Assets with an automated setup wizard.
 * Version: 0.4.0
 * Author: Lukman Bagus
 * Author URI: https://lukmanbagus.com
 * License: GPL v2
 * Text Domain: wappress
 */

defined('ABSPATH') || exit;

define('WAPPRESS_VERSION', '0.4.0');
define('WAPPRESS_PLUGIN_FILE', __FILE__);
define('WAPPRESS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WAPPRESS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WAPPRESS_SLUG', 'wappress');

require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-optimizer.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-forms.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-multilingual.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-r2.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-cloudflare.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-exporter.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-mcp.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-admin.php';
require_once WAPPRESS_PLUGIN_DIR . 'includes/class-wappress-updater.php';

/**
 * Render shared plugin header template.
 *
 * @param string $subtitle Subtitle text.
 */
function wappress_render_plugin_header($subtitle = '') {
    $subtitle_text = is_string($subtitle) ? trim($subtitle) : '';
    $dashboard_url = admin_url('admin.php?page=wappress');
    $settings_url  = admin_url('admin.php?page=wappress-settings');

    include WAPPRESS_PLUGIN_DIR . 'templates/inc/header.php';
}

register_activation_hook(__FILE__, function () {
    // Clean up any legacy license verification cron from previous versions.
    wp_clear_scheduled_hook('wappress_verify_license_event');

    // Enable safe performance & SEO optimizations by default on fresh installs.
    add_option('wappress_minify_html_enabled', 1);
    add_option('wappress_google_fonts_enabled', 1);
    add_option('wappress_cls_optimize_enabled', 1);
    add_option('wappress_cache_headers_enabled', 1);
    add_option('wappress_noindex_workers_dev', 1);
    add_option('wappress_external_cache_enabled', 1);

    // Theme/UX-sensitive optimizations remain off by default so users can opt in safely.
    add_option('wappress_async_css_enabled', 0);
    add_option('wappress_defer_js_enabled', 0);
    add_option('wappress_cookie_consent_enabled', 0);
    add_option('wappress_youtube_lazy_enabled', 0);
    add_option('wappress_mcp_enabled', 0);
    add_option('wappress_r2_enabled', 0);
    add_option('wappress_r2_auth_mode', 'api_token');
    add_option('wappress_r2_include_all_uploads', 0);
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('wappress_verify_license_event');
    delete_transient('wappress_auto_deploy_lock');
});

/**
 * Main WapPress plugin orchestrator.
 */
class WapPress {

    /** @var WapPress|null */
    private static $instance = null;

    /** @var WapPress_Optimizer */
    private $optimizer;

    /** @var WapPress_Forms */
    private $forms;

    /** @var WapPress_Multilingual */
    private $multilingual;

    /** @var WapPress_R2 */
    private $r2;

    /** @var WapPress_Cloudflare */
    private $cloudflare;

    /** @var WapPress_Exporter */
    private $exporter;

    /** @var WapPress_MCP */
    private $mcp;

    /** @var WapPress_Admin */
    private $admin;

    /** @var WapPress_Updater */
    private $updater;

    /**
     * Get singleton instance.
     *
     * @return WapPress
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        $export_dir   = $this->get_export_dir();
        $log_callback = [$this, 'add_deploy_log'];

        $this->optimizer    = new WapPress_Optimizer($export_dir, WAPPRESS_PLUGIN_DIR, $log_callback);
        $this->forms        = new WapPress_Forms($log_callback);
        $this->multilingual = new WapPress_Multilingual($log_callback);
        $this->r2           = new WapPress_R2($log_callback);
        $this->cloudflare   = new WapPress_Cloudflare(WAPPRESS_PLUGIN_DIR, $log_callback, $this->forms, $this->r2);
        $this->exporter     = new WapPress_Exporter($this->optimizer, $this->cloudflare, $log_callback, $this->forms, $this->multilingual, $this->r2);
        $this->mcp          = new WapPress_MCP($this);
        $this->admin        = new WapPress_Admin($this);
        $this->updater      = new WapPress_Updater(WAPPRESS_PLUGIN_FILE, WAPPRESS_VERSION);
    }

    /**
     * Get configured export directory path.
     *
     * @return string
     */
    public function get_export_dir() {
        $upload_dir = wp_upload_dir();
        $default    = rtrim(wp_normalize_path($upload_dir['basedir']), '/') . '/wappress-export';
        $dir        = get_option('wappress_export_dir', '');

        if (!is_string($dir) || trim($dir) === '') {
            return $default;
        }

        return rtrim(wp_normalize_path($dir), '/');
    }

    /**
     * Append a log entry to deployment logs.
     *
     * @param string $type    Log level: info, success, warning, error.
     * @param string $message Log message.
     */
    public function add_deploy_log($type, $message) {
        $logs = get_option('wappress_deploy_logs', []);
        if (!is_array($logs)) {
            $logs = [];
        }

        $logs[] = [
            'type'      => (string) $type,
            'message'   => (string) $message,
            'timestamp' => time(),
        ];

        update_option('wappress_deploy_logs', $logs, false);
    }

    /**
     * Clear stored deployment logs.
     */
    public function clear_deploy_logs() {
        delete_option('wappress_deploy_logs');
    }

    /**
     * @return WapPress_Optimizer
     */
    public function optimizer() {
        return $this->optimizer;
    }

    /**
     * @return WapPress_Forms
     */
    public function forms() {
        return $this->forms;
    }

    /**
     * @return WapPress_Multilingual
     */
    public function multilingual() {
        return $this->multilingual;
    }

    /**
     * @return WapPress_R2
     */
    public function r2() {
        return $this->r2;
    }

    /**
     * @return WapPress_Cloudflare
     */
    public function cloudflare() {
        return $this->cloudflare;
    }

    /**
     * @return WapPress_Exporter
     */
    public function exporter() {
        return $this->exporter;
    }

    /**
     * @return WapPress_MCP
     */
    public function mcp() {
        return $this->mcp;
    }

    /**
     * @return WapPress_Admin
     */
    public function admin() {
        return $this->admin;
    }
}

WapPress::get_instance();
