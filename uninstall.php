<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once ABSPATH . 'wp-admin/includes/file.php';

global $wp_filesystem;

if (!isset($wp_filesystem)) {
    WP_Filesystem();
}

// Clear scheduled hooks & transients.
wp_clear_scheduled_hook('wappress_verify_license_event');
delete_transient('wappress_auto_deploy_lock');
delete_transient('wappress_github_latest_release');

$wappress_custom_export_dir = (string) get_option('wappress_export_dir', '');

$wappress_options = [
    'wappress_cloudflare_token',
    'wappress_cloudflare_account_id',
    'wappress_cloudflare_project',
    'wappress_cloudflare_project_id',
    'wappress_workers_subdomain',
    'wappress_cloudflare_pages_host',
    'wappress_cloudflare_preview_url',
    'wappress_custom_domain',
    'wappress_cloudflare_bucket',
    'wappress_enable_cloudflare',
    'wappress_setup_completed',
    'wappress_auto_deploy',
    'wappress_auto_deploy_enabled',
    'wappress_deploy_logs',
    'wappress_deploy_state',
    'wappress_export_dir',
    'wappress_not_found_target_type',
    'wappress_not_found_target_page_id',
    // Optimization options
    'wappress_minify_html_enabled',
    'wappress_async_css_enabled',
    'wappress_google_fonts_enabled',
    'wappress_external_cache_enabled',
    'wappress_external_cache_domains',
    'wappress_defer_js_enabled',
    'wappress_cookie_consent_enabled',
    'wappress_youtube_lazy_enabled',
    'wappress_cls_optimize_enabled',
    'wappress_cache_headers_enabled',
    'wappress_noindex_workers_dev',
    'wappress_custom_asset_paths',
    // Static Forms options
    'wappress_forms_enabled',
    'wappress_forms_provider',
    'wappress_forms_api_key',
    'wappress_forms_webhook_url',
    'wappress_forms_mailgun_domain',
    'wappress_forms_mailgun_region',
    'wappress_forms_to_email',
    'wappress_forms_from_email',
    'wappress_forms_from_name',
    'wappress_forms_subject',
    'wappress_forms_success_message',
    'wappress_forms_error_message',
    'wappress_forms_turnstile_site_key',
    'wappress_forms_turnstile_secret',
    // MCP Server options
    'wappress_mcp_enabled',
    'wappress_mcp_token_hash',
    'wappress_mcp_token_prefix',
    // Cloudflare R2 Image Offload options
    'wappress_r2_enabled',
    'wappress_r2_bucket',
    'wappress_r2_auth_mode',
    'wappress_r2_access_key_id',
    'wappress_r2_secret_access_key',
    'wappress_r2_key_prefix',
    'wappress_r2_include_all_uploads',
    'wappress_r2_synced_bucket',
    'wappress_r2_last_sync_at',
    'wappress_r2_synced_count',
    // Legacy options from older versions
    'wappress_pro_license',
    'wappress_license_key',
    'wappress_license_status',
    'wappress_domain_hash',
    'wappress_last_verified',
    'wappress_integrity_sig',
];

foreach ($wappress_options as $wappress_option) {
    delete_option($wappress_option);
}

$wappress_upload_base = rtrim(wp_normalize_path(wp_upload_dir()['basedir']), '/');
$wappress_dirs_to_remove = array_unique(array_filter([
    $wappress_custom_export_dir !== '' ? rtrim(wp_normalize_path($wappress_custom_export_dir), '/') : '',
    $wappress_upload_base . '/wappress-export',
    $wappress_upload_base . '/wappress-cache',
]));

foreach ($wappress_dirs_to_remove as $wappress_dir) {
    if (!is_dir($wappress_dir)) {
        continue;
    }

    $wappress_file_paths = [];
    $wappress_dir_paths  = [];

    $wappress_files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($wappress_dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($wappress_files as $wappress_file) {
        $wappress_path = $wappress_file->getRealPath();
        if (!$wappress_path) {
            continue;
        }
        if ($wappress_file->isDir()) {
            $wappress_dir_paths[] = $wappress_path;
        } else {
            $wappress_file_paths[] = $wappress_path;
        }
    }

    // Release directory handles before removing directories (required on Windows).
    unset($wappress_files);

    foreach ($wappress_file_paths as $wappress_path) {
        if ($wp_filesystem) {
            $wp_filesystem->delete($wappress_path);
        } else {
            @unlink($wappress_path);
        }
    }

    foreach ($wappress_dir_paths as $wappress_path) {
        if ($wp_filesystem) {
            $wp_filesystem->rmdir($wappress_path);
        } else {
            @rmdir($wappress_path);
        }
    }

    if ($wp_filesystem) {
        $wp_filesystem->rmdir($wappress_dir);
    } else {
        @rmdir($wappress_dir);
    }
}
