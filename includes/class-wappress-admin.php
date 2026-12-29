<?php
/**
 * WapPress Admin Controller
 *
 * Registers admin menus, settings, assets, AJAX endpoints, and auto-deploy hooks.
 */

defined('ABSPATH') || exit;

class WapPress_Admin {

    /** @var WapPress */
    private $plugin;

    /** @var bool Prevents duplicate auto-deploy in the same request */
    private $auto_deploy_triggered = false;

    /**
     * @param WapPress $plugin Main plugin instance.
     */
    public function __construct(WapPress $plugin) {
        $this->plugin = $plugin;

        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);

        // AJAX endpoints.
        add_action('wp_ajax_wappress_run_setup', [$this, 'ajax_run_setup_wizard']);
        add_action('wp_ajax_wappress_stream_deploy', [$this, 'ajax_stream_deploy']);
        add_action('wp_ajax_wappress_get_deploy_logs', [$this, 'ajax_get_deploy_logs']);
        add_action('wp_ajax_wappress_add_custom_domain', [$this, 'ajax_add_custom_domain']);
        add_action('wp_ajax_wappress_update_token', [$this, 'ajax_update_token']);
        add_action('wp_ajax_wappress_get_cloudflare_projects', [$this, 'ajax_get_cloudflare_projects']);
        add_action('wp_ajax_wappress_test_form_email', [$this, 'ajax_test_form_email']);
        add_action('wp_ajax_wappress_generate_mcp_token', [$this, 'ajax_generate_mcp_token']);
        add_action('wp_ajax_wappress_revoke_mcp_token', [$this, 'ajax_revoke_mcp_token']);
        add_action('wp_ajax_wappress_r2_list_buckets', [$this, 'ajax_r2_list_buckets']);
        add_action('wp_ajax_wappress_r2_create_bucket', [$this, 'ajax_r2_create_bucket']);
        add_action('wp_ajax_wappress_r2_test_connection', [$this, 'ajax_r2_test_connection']);
        add_action('wp_ajax_wappress_r2_reset_cache', [$this, 'ajax_r2_reset_cache']);

        // Auto-deploy hook.
        add_action('save_post', [$this, 'trigger_on_post_save'], 20, 3);
    }

    public function add_admin_menu() {
        $icon_svg = @file_get_contents(WAPPRESS_PLUGIN_DIR . 'assets/wappress-icon.svg');
        $icon_url = $icon_svg ? 'data:image/svg+xml;base64,' . base64_encode($icon_svg) : 'dashicons-cloud';

        add_menu_page(
            'WapPress',
            'WapPress',
            'manage_options',
            'wappress',
            [$this, 'render_admin_page'],
            $icon_url,
            30
        );

        add_submenu_page(
            'wappress',
            'Settings',
            'Settings',
            'manage_options',
            'wappress-settings',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting('wappress_settings', 'wappress_auto_deploy_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_cloudflare_token', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_cloudflare_account_id', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_cloudflare_project', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_workers_subdomain', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_custom_domain', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_setup_completed', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_deploy_logs', [
            'default'           => [],
            'sanitize_callback' => function ($logs) {
                return is_array($logs) ? $logs : [];
            },
        ]);
        register_setting('wappress_settings', 'wappress_not_found_target_type', ['default' => '404', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_not_found_target_page_id', ['default' => 0, 'sanitize_callback' => 'intval']);

        // Optimization settings (all unlocked directly).
        register_setting('wappress_settings', 'wappress_minify_html_enabled', ['default' => 1, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_async_css_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_google_fonts_enabled', ['default' => 1, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_defer_js_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_cookie_consent_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_youtube_lazy_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_cls_optimize_enabled', ['default' => 1, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_cache_headers_enabled', ['default' => 1, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_noindex_workers_dev', ['default' => 1, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_custom_asset_paths', ['default' => '', 'sanitize_callback' => 'sanitize_textarea_field']);
        register_setting('wappress_settings', 'wappress_external_cache_enabled', ['default' => 1, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_external_cache_domains', ['default' => '', 'sanitize_callback' => 'sanitize_textarea_field']);

        // Static Forms settings.
        register_setting('wappress_settings', 'wappress_forms_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_forms_provider', ['default' => 'resend', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_api_key', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_webhook_url', ['default' => '', 'sanitize_callback' => 'esc_url_raw']);
        register_setting('wappress_settings', 'wappress_forms_mailgun_domain', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_mailgun_region', ['default' => 'us', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_to_email', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_from_email', ['default' => '', 'sanitize_callback' => 'sanitize_email']);
        register_setting('wappress_settings', 'wappress_forms_from_name', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_subject', ['default' => 'New Form Submission', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_success_message', ['default' => 'Thank you! Your message has been sent.', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_error_message', ['default' => 'Sorry, something went wrong. Please try again.', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_turnstile_site_key', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_forms_turnstile_secret', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);

        // MCP Server settings.
        register_setting('wappress_settings', 'wappress_mcp_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);

        // Cloudflare R2 Image Offload settings.
        register_setting('wappress_settings', 'wappress_r2_enabled', ['default' => 0, 'sanitize_callback' => 'intval']);
        register_setting('wappress_settings', 'wappress_r2_bucket', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_r2_auth_mode', ['default' => 'api_token', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_r2_access_key_id', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_r2_secret_access_key', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_r2_key_prefix', ['default' => '', 'sanitize_callback' => 'sanitize_text_field']);
        register_setting('wappress_settings', 'wappress_r2_include_all_uploads', ['default' => 0, 'sanitize_callback' => 'intval']);
    }

    public function enqueue_scripts($hook) {
        if (strpos((string) $hook, 'wappress') === false) {
            return;
        }

        wp_enqueue_style('wappress-tailwind', WAPPRESS_PLUGIN_URL . 'assets/tailwind.css', [], WAPPRESS_VERSION);
        wp_enqueue_style('wappress-fonts', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap', [], WAPPRESS_VERSION);
        wp_enqueue_style('wappress-material-symbols', 'https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap', [], WAPPRESS_VERSION);

        wp_enqueue_script('wappress-admin', WAPPRESS_PLUGIN_URL . 'assets/admin.js', ['jquery'], WAPPRESS_VERSION, true);

        $cf            = $this->plugin->cloudflare();
        $preview_url   = $cf->get_preview_url();
        $live_url      = $cf->get_live_url();
        $custom_domain = (string) get_option('wappress_custom_domain', '');
        $has_project   = !empty(get_option('wappress_cloudflare_project'));

        wp_localize_script('wappress-admin', 'wappressAjax', [
            'ajaxurl'                => admin_url('admin-ajax.php'),
            'nonce'                  => wp_create_nonce('wappress_nonce'),
            'autoDeploy'             => get_option('wappress_auto_deploy_enabled') ? 1 : 0,
            'cloudflareToken'        => get_option('wappress_cloudflare_token') ? 1 : 0,
            'cloudflareProject'      => $has_project ? 1 : 0,
            'cloudflareConnected'    => (get_option('wappress_cloudflare_token') && get_option('wappress_cloudflare_account_id')) ? 1 : 0,
            'cloudflareProjectReady' => $has_project ? 1 : 0,
            'cloudflarePreviewUrl'   => $preview_url,
            'cloudflareUrl'          => $live_url,
            'customDomain'           => $custom_domain,
            'mcpEndpointUrl'         => WapPress_MCP::get_endpoint_url(),
        ]);
    }

    public function render_admin_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'wappress'));
        }

        if (!get_option('wappress_setup_completed')) {
            require_once WAPPRESS_PLUGIN_DIR . 'templates/wizard-page.php';
            return;
        }

        if (isset($_POST['wappress_export'])) {
            check_admin_referer('wappress_export_nonce');
            $this->handle_sync_export_and_deploy();
        }

        if (isset($_POST['wappress_disconnect'])) {
            check_admin_referer('wappress_disconnect_nonce');
            $this->plugin->cloudflare()->disconnect();
            $redirect_url = admin_url('admin.php?page=wappress');
            echo '<script>window.location.href = "' . esc_url($redirect_url) . '";</script>';
            echo '<noscript><meta http-equiv="refresh" content="0;url=' . esc_url($redirect_url) . '"></noscript>';
            exit;
        }

        require_once WAPPRESS_PLUGIN_DIR . 'templates/admin-page.php';
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'wappress'));
        }

        if (isset($_POST['wappress_save_all_settings'])) {
            check_admin_referer('wappress_all_settings_nonce');

            $enabled = isset($_POST['wappress_auto_deploy_enabled']) ? 1 : 0;
            update_option('wappress_auto_deploy_enabled', $enabled);

            $type = isset($_POST['wappress_not_found_target_type'])
                ? sanitize_text_field(wp_unslash($_POST['wappress_not_found_target_type']))
                : '404';
            if (!in_array($type, ['404', 'home', 'page'], true)) {
                $type = '404';
            }

            $page_id = isset($_POST['wappress_not_found_target_page_id']) ? intval($_POST['wappress_not_found_target_page_id']) : 0;
            if ($type !== 'page') {
                $page_id = 0;
            } else {
                $post = $page_id > 0 ? get_post($page_id) : null;
                if (!($post instanceof WP_Post) || $post->post_type !== 'page' || $post->post_status !== 'publish') {
                    $page_id = 0;
                }
            }

            update_option('wappress_not_found_target_type', $type);
            update_option('wappress_not_found_target_page_id', $page_id);

            $custom_assets  = isset($_POST['wappress_custom_asset_paths']) ? sanitize_textarea_field(wp_unslash($_POST['wappress_custom_asset_paths'])) : '';
            $custom_domains = isset($_POST['wappress_external_cache_domains']) ? sanitize_textarea_field(wp_unslash($_POST['wappress_external_cache_domains'])) : '';

            update_option('wappress_custom_asset_paths', $custom_assets);
            update_option('wappress_minify_html_enabled', isset($_POST['wappress_minify_html_enabled']) ? 1 : 0);
            update_option('wappress_async_css_enabled', isset($_POST['wappress_async_css_enabled']) ? 1 : 0);
            update_option('wappress_google_fonts_enabled', isset($_POST['wappress_google_fonts_enabled']) ? 1 : 0);
            update_option('wappress_external_cache_enabled', isset($_POST['wappress_external_cache_enabled']) ? 1 : 0);
            update_option('wappress_external_cache_domains', $custom_domains);
            update_option('wappress_defer_js_enabled', isset($_POST['wappress_defer_js_enabled']) ? 1 : 0);
            update_option('wappress_cookie_consent_enabled', isset($_POST['wappress_cookie_consent_enabled']) ? 1 : 0);
            update_option('wappress_youtube_lazy_enabled', isset($_POST['wappress_youtube_lazy_enabled']) ? 1 : 0);
            update_option('wappress_cls_optimize_enabled', isset($_POST['wappress_cls_optimize_enabled']) ? 1 : 0);
            update_option('wappress_cache_headers_enabled', isset($_POST['wappress_cache_headers_enabled']) ? 1 : 0);
            update_option('wappress_noindex_workers_dev', isset($_POST['wappress_noindex_workers_dev']) ? 1 : 0);

            // Static Forms settings.
            update_option('wappress_forms_enabled', isset($_POST['wappress_forms_enabled']) ? 1 : 0);

            $forms_provider = isset($_POST['wappress_forms_provider']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_provider'])) : 'resend';
            if (!in_array($forms_provider, ['resend', 'brevo', 'mailgun', 'webhook'], true)) {
                $forms_provider = 'resend';
            }
            update_option('wappress_forms_provider', $forms_provider);

            $forms_api_key = isset($_POST['wappress_forms_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['wappress_forms_api_key']))) : '';
            if ($forms_api_key !== '') {
                update_option('wappress_forms_api_key', $forms_api_key);
            }

            $forms_webhook_url = isset($_POST['wappress_forms_webhook_url']) ? esc_url_raw(wp_unslash($_POST['wappress_forms_webhook_url'])) : '';
            update_option('wappress_forms_webhook_url', $forms_webhook_url);

            $forms_mailgun_domain = isset($_POST['wappress_forms_mailgun_domain']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_mailgun_domain'])) : '';
            update_option('wappress_forms_mailgun_domain', $forms_mailgun_domain);

            $forms_mailgun_region = isset($_POST['wappress_forms_mailgun_region']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_mailgun_region'])) : 'us';
            if (!in_array($forms_mailgun_region, ['us', 'eu'], true)) {
                $forms_mailgun_region = 'us';
            }
            update_option('wappress_forms_mailgun_region', $forms_mailgun_region);

            $forms_to_email = isset($_POST['wappress_forms_to_email']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_to_email'])) : '';
            update_option('wappress_forms_to_email', $forms_to_email);

            $forms_from_email = isset($_POST['wappress_forms_from_email']) ? sanitize_email(wp_unslash($_POST['wappress_forms_from_email'])) : '';
            update_option('wappress_forms_from_email', $forms_from_email);

            $forms_from_name = isset($_POST['wappress_forms_from_name']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_from_name'])) : '';
            update_option('wappress_forms_from_name', $forms_from_name);

            $forms_subject = isset($_POST['wappress_forms_subject']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_subject'])) : 'New Form Submission';
            update_option('wappress_forms_subject', $forms_subject !== '' ? $forms_subject : 'New Form Submission');

            $forms_success_msg = isset($_POST['wappress_forms_success_message']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_success_message'])) : '';
            update_option('wappress_forms_success_message', $forms_success_msg !== '' ? $forms_success_msg : 'Thank you! Your message has been sent.');

            $forms_error_msg = isset($_POST['wappress_forms_error_message']) ? sanitize_text_field(wp_unslash($_POST['wappress_forms_error_message'])) : '';
            update_option('wappress_forms_error_message', $forms_error_msg !== '' ? $forms_error_msg : 'Sorry, something went wrong. Please try again.');

            $turnstile_site_key = isset($_POST['wappress_forms_turnstile_site_key']) ? trim(sanitize_text_field(wp_unslash($_POST['wappress_forms_turnstile_site_key']))) : '';
            update_option('wappress_forms_turnstile_site_key', $turnstile_site_key);

            $turnstile_secret = isset($_POST['wappress_forms_turnstile_secret']) ? trim(sanitize_text_field(wp_unslash($_POST['wappress_forms_turnstile_secret']))) : '';
            if ($turnstile_secret !== '') {
                update_option('wappress_forms_turnstile_secret', $turnstile_secret);
            }

            // MCP Server settings.
            update_option('wappress_mcp_enabled', isset($_POST['wappress_mcp_enabled']) ? 1 : 0);

            // Cloudflare R2 Image Offload settings.
            $r2         = $this->plugin->r2();
            $r2_enabled = isset($_POST['wappress_r2_enabled']) ? 1 : 0;
            $r2_bucket  = isset($_POST['wappress_r2_bucket'])
                ? $r2->normalize_bucket_name(sanitize_text_field(wp_unslash($_POST['wappress_r2_bucket'])))
                : '';
            $r2_mode    = isset($_POST['wappress_r2_auth_mode'])
                ? sanitize_text_field(wp_unslash($_POST['wappress_r2_auth_mode']))
                : 'api_token';
            if (!in_array($r2_mode, ['api_token', 's3_keys'], true)) {
                $r2_mode = 'api_token';
            }
            $r2_access_key = isset($_POST['wappress_r2_access_key_id'])
                ? trim(sanitize_text_field(wp_unslash($_POST['wappress_r2_access_key_id'])))
                : '';
            $r2_secret_key = isset($_POST['wappress_r2_secret_access_key'])
                ? trim(sanitize_text_field(wp_unslash($_POST['wappress_r2_secret_access_key'])))
                : '';
            $r2_prefix     = isset($_POST['wappress_r2_key_prefix'])
                ? $r2->normalize_key_prefix(sanitize_text_field(wp_unslash($_POST['wappress_r2_key_prefix'])))
                : '';
            $r2_all_uploads = isset($_POST['wappress_r2_include_all_uploads']) ? 1 : 0;

            update_option('wappress_r2_enabled', $r2_enabled);
            update_option('wappress_r2_bucket', $r2_bucket);
            update_option('wappress_r2_auth_mode', $r2_mode);
            update_option('wappress_r2_access_key_id', $r2_access_key);
            if ($r2_secret_key !== '') {
                update_option('wappress_r2_secret_access_key', $r2_secret_key);
            }
            update_option('wappress_r2_key_prefix', $r2_prefix);
            update_option('wappress_r2_include_all_uploads', $r2_all_uploads);

            echo wp_kses(
                '<div class="notice notice-success is-dismissible"><p>All settings saved!</p></div>',
                ['div' => ['class' => []], 'p' => []]
            );
        }

        require_once WAPPRESS_PLUGIN_DIR . 'templates/settings-page.php';
    }

    private function handle_sync_export_and_deploy() {
        try {
            $export_dir = $this->plugin->get_export_dir();
            $this->plugin->exporter()->export_to_static($export_dir);
            $this->plugin->cloudflare()->deploy($export_dir);

            echo wp_kses(
                '<div class="notice notice-success is-dismissible"><p>Export &amp; Deploy successful! Your site has been deployed to Cloudflare Workers.</p></div>',
                ['div' => ['class' => []], 'p' => []]
            );
        } catch (Exception $e) {
            echo wp_kses(
                '<div class="notice notice-error is-dismissible"><p>Error: ' . esc_html($e->getMessage()) . '</p></div>',
                ['div' => ['class' => []], 'p' => []]
            );
        }
    }

    public function trigger_on_post_save($post_id, $post, $update) {
        if ($this->auto_deploy_triggered || !get_option('wappress_auto_deploy_enabled', 0)) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        if (!($post instanceof WP_Post)) {
            $post = get_post($post_id);
        }

        if (!($post instanceof WP_Post) || $post->post_status !== 'publish') {
            return;
        }

        if (function_exists('is_post_type_viewable') && !is_post_type_viewable($post->post_type)) {
            return;
        }

        $this->auto_deploy_triggered = true;
        $this->plugin->exporter()->export_single_post($post_id, $this->plugin->get_export_dir());
    }

    // =========================================================================
    // AJAX HANDLERS
    // =========================================================================

    public function ajax_run_setup_wizard() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $step = isset($_POST['step']) ? intval($_POST['step']) : 1;

        try {
            switch ($step) {
                case 1:
                    $token  = isset($_POST['cloudflare_token']) ? sanitize_text_field(wp_unslash($_POST['cloudflare_token'])) : '';
                    $result = $this->plugin->cloudflare()->connect($token);
                    break;
                case 2:
                    $use_existing  = isset($_POST['use_existing_project']) && $_POST['use_existing_project'] === '1';
                    $custom_domain = isset($_POST['custom_domain']) ? sanitize_text_field(wp_unslash($_POST['custom_domain'])) : '';
                    if ($use_existing) {
                        $existing = isset($_POST['existing_project']) ? sanitize_text_field(wp_unslash($_POST['existing_project'])) : '';
                        $result   = $this->plugin->cloudflare()->use_existing_project($existing, $custom_domain);
                    } else {
                        $project_name = isset($_POST['project_name']) ? sanitize_text_field(wp_unslash($_POST['project_name'])) : '';
                        $result       = $this->plugin->cloudflare()->create_project($project_name, $custom_domain);
                    }
                    break;
                default:
                    throw new Exception('Invalid step');
            }

            wp_send_json_success($result);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_stream_deploy() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $export_mode   = isset($_POST['wappress_export_mode']) ? sanitize_text_field(wp_unslash($_POST['wappress_export_mode'])) : 'full';
        $static_only   = ($export_mode === 'static_only');
        $force_r2_sync = ($export_mode === 'r2_force_sync');

        // Keep PHP running even if Nginx/proxy hits a 504 Gateway Timeout before deploy finishes.
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $set_state = function ($status, $message = '') use ($export_mode) {
            update_option('wappress_deploy_state', [
                'status'     => (string) $status,
                'mode'       => $export_mode,
                'message'    => (string) $message,
                'updated_at' => time(),
            ], false);
        };

        try {
            $this->plugin->clear_deploy_logs();
            $set_state(
                'running',
                $static_only
                    ? 'Exporting static files...'
                    : ($force_r2_sync ? 'Migrating & force syncing images to Cloudflare R2...' : 'Deploying to Cloudflare Workers...')
            );

            $this->plugin->add_deploy_log(
                'info',
                $static_only
                    ? 'Starting static export (without deploy)...'
                    : ($force_r2_sync ? 'Starting full export & forced Cloudflare R2 image sync...' : 'Starting deployment...')
            );

            $export_dir = $this->plugin->get_export_dir();
            if (!is_dir($export_dir)) {
                wp_mkdir_p($export_dir);
            }

            $this->plugin->exporter()->export_to_static($export_dir);
            $this->plugin->add_deploy_log('success', 'Static files exported successfully');

            if ($static_only) {
                $this->plugin->add_deploy_log('success', 'Static export completed!');
                $this->plugin->add_deploy_log('info', 'Files are ready in: ' . basename($export_dir));
                $set_state('completed', 'Static export completed');
                wp_send_json_success(['message' => 'Static export completed']);
                return;
            }

            $this->plugin->cloudflare()->deploy($export_dir, ['force_r2_sync' => $force_r2_sync]);
            $this->plugin->add_deploy_log('success', 'Deployment completed successfully!');

            $live_url = $this->plugin->cloudflare()->get_live_url();
            if ($live_url !== '') {
                $this->plugin->add_deploy_log('info', 'URL: ' . $live_url);
            }

            $set_state('completed', 'Deployment completed');
            wp_send_json_success(['message' => 'Deployment completed']);
        } catch (Exception $e) {
            $this->plugin->add_deploy_log('error', 'Error: ' . $e->getMessage());
            $set_state('failed', $e->getMessage());
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_get_deploy_logs() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $logs  = get_option('wappress_deploy_logs', []);
        $state = get_option('wappress_deploy_state', ['status' => 'idle', 'message' => '', 'updated_at' => 0]);

        wp_send_json_success([
            'logs'  => is_array($logs) ? $logs : [],
            'state' => is_array($state) ? $state : ['status' => 'idle', 'message' => '', 'updated_at' => 0],
        ]);
    }

    public function ajax_get_cloudflare_projects() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        try {
            $projects = $this->plugin->cloudflare()->get_projects();
            wp_send_json_success(['projects' => $projects]);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_add_custom_domain() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $domain_raw = isset($_POST['domain']) ? sanitize_text_field(wp_unslash($_POST['domain'])) : '';
        $logs       = [];

        try {
            $cf     = $this->plugin->cloudflare();
            $domain = $cf->normalize_custom_domain($domain_raw);

            if ($domain === '') {
                throw new Exception('Domain is required');
            }

            $project_name = (string) get_option('wappress_cloudflare_project', '');
            if ($project_name === '') {
                throw new Exception('Cloudflare Worker project is not configured');
            }

            $logs[] = ['type' => 'info', 'message' => 'Attaching custom domain to Worker: ' . $project_name];
            $logs[] = ['type' => 'info', 'message' => 'Domain: ' . $domain];

            $cf->attach_custom_domain($domain, $project_name);

            update_option('wappress_custom_domain', $domain);
            $logs[] = ['type' => 'success', 'message' => 'Custom domain attached: https://' . $domain];
            $logs[] = ['type' => 'success', 'message' => 'Cloudflare manages DNS automatically for Workers.'];

            wp_send_json_success([
                'message'        => 'Custom domain added successfully',
                'custom_domain'  => $domain,
                'cloudflare_url' => 'https://' . $domain,
                'project_url'    => 'https://' . $domain,
                'logs'           => $logs,
            ]);
        } catch (Exception $e) {
            $logs[] = ['type' => 'error', 'message' => $e->getMessage()];
            wp_send_json_error([
                'message' => $e->getMessage(),
                'logs'    => $logs,
            ]);
        }
    }

    public function ajax_update_token() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $token_type = isset($_POST['token_type']) ? sanitize_text_field(wp_unslash($_POST['token_type'])) : '';
        $token      = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';

        try {
            if ($token_type !== 'cloudflare') {
                throw new Exception('Invalid token type');
            }
            $this->plugin->cloudflare()->update_token($token);
            wp_send_json_success(['message' => 'Cloudflare token updated']);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_test_form_email() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        try {
            $result = $this->plugin->forms()->send_test_email();
            wp_send_json_success($result);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_generate_mcp_token() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        try {
            $generated = WapPress_MCP::generate_token();
            wp_send_json_success([
                'message'  => 'New MCP Bearer token generated. Copy it now — it will only be shown once.',
                'token'    => $generated['token'],
                'masked'   => $generated['masked'],
                'endpoint' => WapPress_MCP::get_endpoint_url(),
            ]);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_revoke_mcp_token() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        WapPress_MCP::revoke_token();
        wp_send_json_success([
            'message'  => 'MCP Bearer token revoked.',
            'endpoint' => WapPress_MCP::get_endpoint_url(),
        ]);
    }

    public function ajax_r2_list_buckets() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        try {
            $buckets = $this->plugin->r2()->list_buckets();
            wp_send_json_success(['buckets' => $buckets]);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_r2_create_bucket() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $bucket_name = isset($_POST['bucket_name']) ? sanitize_text_field(wp_unslash($_POST['bucket_name'])) : '';

        try {
            $result = $this->plugin->r2()->create_bucket($bucket_name);
            wp_send_json_success($result);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_r2_test_connection() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $bucket_name = isset($_POST['bucket_name']) ? sanitize_text_field(wp_unslash($_POST['bucket_name'])) : '';

        try {
            $result = $this->plugin->r2()->verify_connection($bucket_name);
            wp_send_json_success($result);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    public function ajax_r2_reset_cache() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }
        check_ajax_referer('wappress_nonce', 'nonce', true);

        $this->plugin->r2()->clear_sync_cache();
        wp_send_json_success([
            'message' => 'Local R2 sync cache cleared. Your next deploy will re-upload all images to Cloudflare R2.',
        ]);
    }
}
