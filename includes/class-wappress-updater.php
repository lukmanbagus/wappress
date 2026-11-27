<?php
/**
 * WapPress GitHub Release Updater
 *
 * Integrates WapPress with WordPress's native plugin update system using
 * GitHub Releases (https://github.com/lukmanbagus/wappress/releases).
 */

defined('ABSPATH') || exit;

class WapPress_Updater {

    const GITHUB_REPO      = 'lukmanbagus/wappress';
    const TRANSIENT_KEY    = 'wappress_github_latest_release';
    const CACHE_TTL        = 21600; // 6 hours.

    /** @var string Plugin basename (e.g. wappress/wappress.php) */
    private $plugin_basename;

    /** @var string Plugin slug */
    private $slug = 'wappress';

    /** @var string Current installed version */
    private $version;

    /** @var string Last error message during update check */
    private $last_error = '';

    /**
     * @param string $plugin_file Absolute path to main plugin file.
     * @param string $version     Current plugin version.
     */
    public function __construct($plugin_file, $version) {
        $this->plugin_basename = plugin_basename($plugin_file);
        $this->version         = (string) $version;

        add_filter('pre_set_site_transient_update_plugins', [$this, 'check_for_update']);
        add_filter('plugins_api', [$this, 'plugin_info'], 20, 3);
        add_filter('upgrader_source_selection', [$this, 'fix_source_directory'], 10, 4);
        add_action('upgrader_process_complete', [$this, 'clear_cache_after_update'], 10, 2);
        add_filter('plugin_row_meta', [$this, 'add_check_update_link'], 10, 2);
        add_action('admin_init', [$this, 'handle_manual_update_check']);
        add_action('admin_notices', [$this, 'render_manual_check_notice']);
    }

    /**
     * Fetch latest release metadata from GitHub (cached for 6 hours).
     * Automatically falls back to GitHub web redirect when the REST API hits rate limits (HTTP 403).
     *
     * @param bool $force_refresh Bypass transient cache when true.
     * @return array|false
     */
    public function get_latest_release($force_refresh = false) {
        $this->last_error = '';

        if (!$force_refresh) {
            $cached = get_transient(self::TRANSIENT_KEY);
            if ($cached !== false) {
                return is_array($cached) ? $cached : false;
            }
        }

        $repo    = trim((string) apply_filters('wappress_github_updater_repo', self::GITHUB_REPO), '/');
        $release = $this->fetch_latest_release_via_api($repo);

        if (!$release) {
            // Fallback to GitHub web redirect (not subject to the 60 req/hr unauthenticated API limit).
            $release = $this->fetch_latest_release_via_redirect($repo);
        }

        if (!$release) {
            // Cache failure briefly (5 minutes) to avoid hammering GitHub on outages.
            set_transient(self::TRANSIENT_KEY, 'error', 5 * MINUTE_IN_SECONDS);
            return false;
        }

        set_transient(self::TRANSIENT_KEY, $release, self::CACHE_TTL);

        return $release;
    }

    /**
     * Fetch latest release metadata from GitHub REST API.
     *
     * @param string $repo Repository slug (owner/name).
     * @return array|false
     */
    private function fetch_latest_release_via_api($repo) {
        $api_url = 'https://api.github.com/repos/' . $repo . '/releases/latest';

        $headers = [
            'Accept'     => 'application/vnd.github+json',
            'User-Agent' => 'WapPress/' . $this->version . '; ' . home_url('/'),
        ];

        $token = apply_filters('wappress_github_updater_token', '');
        if (is_string($token) && trim($token) !== '') {
            $headers['Authorization'] = 'Bearer ' . trim($token);
        }

        $response = wp_remote_get($api_url, [
            'timeout' => 12,
            'headers' => $headers,
        ]);

        if (is_wp_error($response)) {
            $this->last_error = $response->get_error_message();
            return false;
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $this->last_error = 'GitHub API returned HTTP ' . $status_code;
            return false;
        }

        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($data) || empty($data['tag_name'])) {
            $this->last_error = 'Invalid GitHub release payload';
            return false;
        }

        $version     = ltrim((string) $data['tag_name'], "vV \t\n\r");
        $package_url = $this->resolve_package_url($data);

        if ($version === '' || $package_url === '') {
            $this->last_error = 'Release asset package URL not found';
            return false;
        }

        return [
            'version'      => $version,
            'tag_name'     => (string) $data['tag_name'],
            'name'         => (string) ($data['name'] ?? ('WapPress ' . $data['tag_name'])),
            'body'         => (string) ($data['body'] ?? ''),
            'html_url'     => (string) ($data['html_url'] ?? ('https://github.com/' . $repo . '/releases')),
            'published_at' => (string) ($data['published_at'] ?? ''),
            'package'      => $package_url,
        ];
    }

    /**
     * Fallback: resolve latest release tag & package URL via GitHub's /releases/latest HTTP 302 redirect.
     * Works reliably even when the unauthenticated GitHub REST API rate limit (60 req/hr) is exceeded.
     *
     * @param string $repo Repository slug (owner/name).
     * @return array|false
     */
    private function fetch_latest_release_via_redirect($repo) {
        $latest_url = 'https://github.com/' . $repo . '/releases/latest';
        $headers    = [
            'User-Agent' => 'WapPress/' . $this->version . '; ' . home_url('/'),
        ];

        $response = wp_remote_head($latest_url, [
            'timeout'     => 12,
            'redirection' => 0,
            'headers'     => $headers,
        ]);

        if (is_wp_error($response)) {
            $this->last_error = $response->get_error_message();
            return false;
        }

        $location = (string) wp_remote_retrieve_header($response, 'location');
        if ($location === '' || !preg_match('~/releases/tag/([^/?#]+)~', $location, $matches)) {
            $this->last_error = 'Could not resolve latest release tag from GitHub';
            return false;
        }

        $tag_name = rawurldecode(trim($matches[1]));
        $version  = ltrim($tag_name, "vV \t\n\r");
        if ($version === '') {
            return false;
        }

        // Prefer the attached wappress-{version}.zip release asset; fall back to GitHub tag archive.
        $asset_url   = 'https://github.com/' . $repo . '/releases/download/' . rawurlencode($tag_name) . '/wappress-' . rawurlencode($version) . '.zip';
        $asset_check = wp_remote_head($asset_url, [
            'timeout'     => 10,
            'redirection' => 0,
            'headers'     => $headers,
        ]);

        $asset_code  = !is_wp_error($asset_check) ? (int) wp_remote_retrieve_response_code($asset_check) : 0;
        $package_url = in_array($asset_code, [200, 301, 302], true)
            ? $asset_url
            : ('https://github.com/' . $repo . '/archive/refs/tags/' . rawurlencode($tag_name) . '.zip');

        return [
            'version'      => $version,
            'tag_name'     => $tag_name,
            'name'         => 'WapPress ' . $tag_name,
            'body'         => '',
            'html_url'     => 'https://github.com/' . $repo . '/releases/tag/' . rawurlencode($tag_name),
            'published_at' => '',
            'package'      => $package_url,
        ];
    }

    /**
     * Prefer the attached wappress-[version].zip release asset; fall back to zipball_url.
     *
     * @param array $release_data Raw GitHub release JSON.
     * @return string
     */
    private function resolve_package_url(array $release_data) {
        if (!empty($release_data['assets']) && is_array($release_data['assets'])) {
            $fallback_zip = '';
            foreach ($release_data['assets'] as $asset) {
                $name = strtolower((string) ($asset['name'] ?? ''));
                $url  = (string) ($asset['browser_download_url'] ?? '');
                if ($url === '' || substr($name, -4) !== '.zip') {
                    continue;
                }
                if (strpos($name, 'wappress-') === 0 || $name === 'wappress.zip') {
                    return $url;
                }
                if ($fallback_zip === '') {
                    $fallback_zip = $url;
                }
            }
            if ($fallback_zip !== '') {
                return $fallback_zip;
            }
        }

        return (string) ($release_data['zipball_url'] ?? '');
    }

    /**
     * Inject update info into WordPress's update_plugins transient.
     *
     * @param object $transient Update transient.
     * @return object
     */
    public function check_for_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) {
            return $transient;
        }

        $force   = !empty($_GET['force-check']);
        $release = $this->get_latest_release($force);

        if (!$release) {
            return $transient;
        }

        $item = (object) [
            'id'           => 'https://github.com/' . self::GITHUB_REPO,
            'slug'         => $this->slug,
            'plugin'       => $this->plugin_basename,
            'new_version'  => $release['version'],
            'url'          => $release['html_url'],
            'package'      => $release['package'],
            'tested'       => '6.9',
            'requires'     => '5.0',
            'requires_php' => '7.4',
        ];

        if (version_compare($release['version'], $this->version, '>')) {
            $transient->response[$this->plugin_basename] = $item;
            unset($transient->no_update[$this->plugin_basename]);
        } else {
            $transient->no_update[$this->plugin_basename] = $item;
            unset($transient->response[$this->plugin_basename]);
        }

        return $transient;
    }

    /**
     * Provide plugin details for the WordPress "View version details" modal.
     *
     * @param false|object|array $result Default result.
     * @param string             $action API action.
     * @param object             $args   API arguments.
     * @return false|object|array
     */
    public function plugin_info($result, $action, $args) {
        if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== $this->slug) {
            return $result;
        }

        $release = $this->get_latest_release();
        if (!$release) {
            return $result;
        }

        $changelog_html = $this->format_markdown_notes($release['body']);

        return (object) [
            'name'          => 'WapPress',
            'slug'          => $this->slug,
            'version'       => $release['version'],
            'author'        => '<a href="https://lukmanbagus.com">Lukman Bagus</a>',
            'homepage'      => 'https://github.com/' . self::GITHUB_REPO,
            'requires'      => '5.0',
            'tested'        => '6.9',
            'requires_php'  => '7.4',
            'last_updated'  => $release['published_at'],
            'download_link' => $release['package'],
            'sections'      => [
                'description' => '<p>Export WordPress pages as static HTML and deploy directly to Cloudflare Workers Static Assets with an automated setup wizard and Serverless Static Form Handler.</p>',
                'changelog'   => $changelog_html !== '' ? $changelog_html : '<p>See full release notes on <a href="' . esc_url($release['html_url']) . '" target="_blank" rel="noopener noreferrer">GitHub</a>.</p>',
            ],
        ];
    }

    /**
     * Ensure extracted upgrade directory is named "wappress" (handles GitHub zipball fallback).
     *
     * @param string      $source        Path to extracted directory.
     * @param string      $remote_source Remote temp directory.
     * @param WP_Upgrader $upgrader      Upgrader instance.
     * @param array       $hook_extra    Extra arguments.
     * @return string|WP_Error
     */
    public function fix_source_directory($source, $remote_source, $upgrader, $hook_extra) {
        global $wp_filesystem;

        if (empty($hook_extra['plugin']) || $hook_extra['plugin'] !== $this->plugin_basename) {
            return $source;
        }

        if (!$wp_filesystem) {
            return $source;
        }

        $normalized_source = rtrim(wp_normalize_path($source), '/');
        $current_dirname   = basename($normalized_source);

        if ($current_dirname === $this->slug) {
            return $source;
        }

        $corrected_source = trailingslashit(dirname($normalized_source)) . $this->slug;

        if ($wp_filesystem->move($source, $corrected_source, true)) {
            return trailingslashit($corrected_source);
        }

        return new WP_Error(
            'wappress_rename_failed',
            __('Unable to rename the extracted WapPress update directory.', 'wappress')
        );
    }

    /**
     * Clear cached release transient after a plugin upgrade finishes.
     *
     * @param WP_Upgrader $upgrader Upgrader instance.
     * @param array       $options  Upgrade options.
     */
    public function clear_cache_after_update($upgrader, $options) {
        if (
            isset($options['action'], $options['type']) &&
            $options['action'] === 'update' &&
            $options['type'] === 'plugin'
        ) {
            delete_transient(self::TRANSIENT_KEY);
        }
    }

    /**
     * Add a "Check for updates" link on the Plugins list row.
     *
     * @param string[] $links Existing row meta links.
     * @param string   $file  Plugin basename.
     * @return string[]
     */
    public function add_check_update_link($links, $file) {
        if ($file !== $this->plugin_basename || !current_user_can('update_plugins')) {
            return $links;
        }

        $url = wp_nonce_url(
            admin_url('plugins.php?wappress_check_update=1'),
            'wappress_check_update_nonce'
        );

        $links[] = '<a href="' . esc_url($url) . '">' . esc_html__('Check for updates', 'wappress') . '</a>';

        return $links;
    }

    /**
     * Handle manual "Check for updates" click from the Plugins page.
     */
    public function handle_manual_update_check() {
        if (empty($_GET['wappress_check_update']) || !current_user_can('update_plugins')) {
            return;
        }

        check_admin_referer('wappress_check_update_nonce');

        delete_transient(self::TRANSIENT_KEY);
        $release = $this->get_latest_release(true);

        delete_site_transient('update_plugins');
        wp_update_plugins();

        $query_args = [];
        if (!$release) {
            $query_args['wappress_update_status'] = 'error';
            if ($this->last_error !== '') {
                set_transient('wappress_update_check_error', $this->last_error, 60);
            }
        } elseif (version_compare($release['version'], $this->version, '>')) {
            $query_args['wappress_update_status'] = 'available';
            $query_args['wappress_latest']        = $release['version'];
        } else {
            $query_args['wappress_update_status'] = 'up_to_date';
            $query_args['wappress_latest']        = $release['version'];
        }

        wp_safe_redirect(add_query_arg($query_args, admin_url('plugins.php')));
        exit;
    }

    /**
     * Render feedback notice on the Plugins page after clicking "Check for updates".
     */
    public function render_manual_check_notice() {
        if (empty($_GET['wappress_update_status']) || !current_user_can('update_plugins')) {
            return;
        }

        $status = sanitize_key(wp_unslash($_GET['wappress_update_status']));
        $latest = isset($_GET['wappress_latest']) ? sanitize_text_field(wp_unslash($_GET['wappress_latest'])) : '';

        if ($status === 'available' && $latest !== '') {
            echo '<div class="notice notice-info is-dismissible"><p>'
                . sprintf(
                    /* translators: 1: Latest version, 2: Current version */
                    esc_html__('WapPress v%1$s is available! You are currently running v%2$s. Click "update now" below the plugin to install.', 'wappress'),
                    esc_html($latest),
                    esc_html($this->version)
                )
                . '</p></div>';
        } elseif ($status === 'up_to_date') {
            $ver = $latest !== '' ? $latest : $this->version;
            echo '<div class="notice notice-success is-dismissible"><p>'
                . sprintf(
                    /* translators: %s: Installed version */
                    esc_html__('WapPress is up to date (v%s).', 'wappress'),
                    esc_html($ver)
                )
                . '</p></div>';
        } elseif ($status === 'error') {
            $err = (string) get_transient('wappress_update_check_error');
            delete_transient('wappress_update_check_error');
            $detail = $err !== '' ? (' (' . $err . ')') : '';
            echo '<div class="notice notice-warning is-dismissible"><p>'
                . esc_html__('Could not check for WapPress updates from GitHub right now.', 'wappress')
                . esc_html($detail)
                . '</p></div>';
        }
    }

    /**
     * Convert basic GitHub release Markdown into safe HTML for the changelog modal.
     *
     * @param string $markdown Raw markdown body.
     * @return string
     */
    private function format_markdown_notes($markdown) {
        $markdown = trim((string) $markdown);
        if ($markdown === '') {
            return '';
        }

        $lines  = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $html   = '';
        $in_ul  = false;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                if ($in_ul) {
                    $html .= '</ul>';
                    $in_ul = false;
                }
                continue;
            }

            if (preg_match('/^###\s+(.+)$/', $trimmed, $m)) {
                if ($in_ul) {
                    $html .= '</ul>';
                    $in_ul = false;
                }
                $html .= '<h4>' . esc_html($m[1]) . '</h4>';
                continue;
            }

            if (preg_match('/^##\s+(.+)$/', $trimmed, $m)) {
                if ($in_ul) {
                    $html .= '</ul>';
                    $in_ul = false;
                }
                $html .= '<h3>' . esc_html($m[1]) . '</h3>';
                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/', $trimmed, $m)) {
                if (!$in_ul) {
                    $html .= '<ul>';
                    $in_ul = true;
                }
                $item  = esc_html($m[1]);
                $item  = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $item);
                $item  = preg_replace('/`([^`]+)`/', '<code>$1</code>', $item);
                $html .= '<li>' . $item . '</li>';
                continue;
            }

            if ($in_ul) {
                $html .= '</ul>';
                $in_ul = false;
            }
            $para  = esc_html($trimmed);
            $para  = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $para);
            $para  = preg_replace('/`([^`]+)`/', '<code>$1</code>', $para);
            $html .= '<p>' . $para . '</p>';
        }

        if ($in_ul) {
            $html .= '</ul>';
        }

        return $html;
    }
}
