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
    }

    /**
     * Fetch latest release metadata from GitHub (cached for 6 hours).
     *
     * @param bool $force_refresh Bypass transient cache when true.
     * @return array|false
     */
    public function get_latest_release($force_refresh = false) {
        if (!$force_refresh) {
            $cached = get_transient(self::TRANSIENT_KEY);
            if ($cached !== false) {
                return is_array($cached) ? $cached : false;
            }
        }

        $repo    = apply_filters('wappress_github_updater_repo', self::GITHUB_REPO);
        $api_url = 'https://api.github.com/repos/' . trim((string) $repo, '/') . '/releases/latest';

        $headers = [
            'Accept'     => 'application/vnd.github+json',
            'User-Agent' => 'WapPress/' . $this->version . '; ' . home_url('/'),
        ];

        $token = apply_filters('wappress_github_updater_token', '');
        if (is_string($token) && trim($token) !== '') {
            $headers['Authorization'] = 'Bearer ' . trim($token);
        }

        $response = wp_remote_get($api_url, [
            'timeout' => 15,
            'headers' => $headers,
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            // Cache failure briefly (15 minutes) to avoid hammering GitHub on outages.
            set_transient(self::TRANSIENT_KEY, 'error', 15 * MINUTE_IN_SECONDS);
            return false;
        }

        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($data) || empty($data['tag_name'])) {
            set_transient(self::TRANSIENT_KEY, 'error', 15 * MINUTE_IN_SECONDS);
            return false;
        }

        $version     = ltrim((string) $data['tag_name'], "vV \t\n\r");
        $package_url = $this->resolve_package_url($data);

        if ($version === '' || $package_url === '') {
            set_transient(self::TRANSIENT_KEY, 'error', 15 * MINUTE_IN_SECONDS);
            return false;
        }

        $release = [
            'version'      => $version,
            'tag_name'     => (string) $data['tag_name'],
            'name'         => (string) ($data['name'] ?? ('WapPress ' . $data['tag_name'])),
            'body'         => (string) ($data['body'] ?? ''),
            'html_url'     => (string) ($data['html_url'] ?? ('https://github.com/' . $repo . '/releases')),
            'published_at' => (string) ($data['published_at'] ?? ''),
            'package'      => $package_url,
        ];

        set_transient(self::TRANSIENT_KEY, $release, self::CACHE_TTL);

        return $release;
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
        delete_site_transient('update_plugins');
        wp_update_plugins();

        wp_safe_redirect(admin_url('plugins.php'));
        exit;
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
