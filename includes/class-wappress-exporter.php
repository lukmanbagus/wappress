<?php
/**
 * WapPress Static Site Exporter
 *
 * Discovers public WordPress URLs, fetches rendered HTML, processes and copies
 * static assets, applies all WapPress optimizations, and generates auxiliary
 * files (404.html, robots.txt, sitemaps, _redirects, _headers).
 */

defined('ABSPATH') || exit;

class WapPress_Exporter {

    /** @var WapPress_Optimizer */
    private $optimizer;

    /** @var WapPress_Cloudflare */
    private $cloudflare;

    /** @var callable */
    private $log_callback;

    /** @var WapPress_Forms|null */
    private $forms;

    /** @var WapPress_Multilingual|null */
    private $multilingual;

    /** @var WapPress_R2|null */
    private $r2;

    /** @var string */
    private $export_dir = '';

    /** @var string[] Extra hreflang URLs discovered while fetching pages */
    private $discovered_hreflang_urls = [];

    /**
     * @param WapPress_Optimizer         $optimizer    Optimizer instance.
     * @param WapPress_Cloudflare        $cloudflare   Cloudflare client instance.
     * @param callable                   $log_callback Log callback function($type, $message).
     * @param WapPress_Forms|null        $forms        Static forms handler instance.
     * @param WapPress_Multilingual|null $multilingual Multilingual handler instance.
     * @param WapPress_R2|null           $r2           Cloudflare R2 image offload handler instance.
     */
    public function __construct(WapPress_Optimizer $optimizer, WapPress_Cloudflare $cloudflare, $log_callback, $forms = null, $multilingual = null, $r2 = null) {
        $this->optimizer    = $optimizer;
        $this->cloudflare   = $cloudflare;
        $this->log_callback = $log_callback;
        $this->forms        = $forms;
        $this->multilingual = $multilingual;
        $this->r2           = $r2;
    }

    private function log($type, $message) {
        if (is_callable($this->log_callback)) {
            call_user_func($this->log_callback, $type, $message);
        }
    }

    private function get_wp_filesystem() {
        global $wp_filesystem;

        if (isset($wp_filesystem) && is_object($wp_filesystem)) {
            return $wp_filesystem;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';

        if (!WP_Filesystem()) {
            return false;
        }

        return $wp_filesystem;
    }

    /**
     * Full static export pipeline.
     *
     * @param string $export_dir Target export directory.
     * @throws Exception On failure.
     */
    public function export_to_static($export_dir) {
        $this->export_dir = rtrim(wp_normalize_path((string) $export_dir), '/');
        if ($this->export_dir === '') {
            throw new Exception('Export directory is not configured');
        }

        $this->optimizer->set_export_dir($this->export_dir);

        $this->log('info', 'Initializing static export directory: ' . basename($this->export_dir));

        if (!is_dir($this->export_dir)) {
            wp_mkdir_p($this->export_dir);
        }

        $this->clean_export_dir();
        $this->log('info', 'Cleaned export directory');

        $urls_to_fetch = $this->discover_urls();
        $this->log('info', 'Found ' . count($urls_to_fetch) . ' URLs to export');

        $queue          = array_values($urls_to_fetch);
        $visited        = [];
        $exported_count = 0;

        while (!empty($queue)) {
            $url = array_shift($queue);
            $key = untrailingslashit((string) $url);
            if ($key === '' || isset($visited[$key])) {
                continue;
            }
            $visited[$key]                  = true;
            $this->discovered_hreflang_urls = [];

            if ($this->fetch_url($url)) {
                $exported_count++;
                if ($exported_count % 10 === 0) {
                    $this->log('info', "Fetched {$exported_count} URLs...");
                }

                // Queue any newly discovered same-origin hreflang URLs.
                foreach ($this->discovered_hreflang_urls as $alt_url) {
                    $alt_key = untrailingslashit((string) $alt_url);
                    if ($alt_key !== '' && !isset($visited[$alt_key])) {
                        $queue[] = $alt_url;
                    }
                }
            }
        }

        $this->export_not_found_artifacts();
        $this->process_external_plugin_files();
        $this->optimizer->export_headers_file();

        $this->log('success', "Generated {$exported_count} static pages");
    }

    /**
     * Export a single post/page (plus homepage & sitemap) and deploy for Auto Deploy.
     * Falls back to a full export if the export directory has not been built yet.
     *
     * @param int    $post_id    Post ID.
     * @param string $export_dir Export directory path.
     */
    public function export_single_post($post_id, $export_dir) {
        if (!$this->acquire_auto_deploy_lock()) {
            return;
        }

        try {
            $this->export_dir = rtrim(wp_normalize_path((string) $export_dir), '/');
            $this->optimizer->set_export_dir($this->export_dir);

            if (!is_dir($this->export_dir)) {
                wp_mkdir_p($this->export_dir);
            }

            // If no full export exists yet OR R2 was newly enabled/changed bucket, perform a full export first
            // so we never wipe Workers Static Assets or lose existing site images during R2 migration.
            $needs_r2_migration = ($this->r2 instanceof WapPress_R2 && $this->r2->needs_initial_migration());
            if (!file_exists($this->export_dir . '/index.html') || $needs_r2_migration) {
                $this->log(
                    'info',
                    $needs_r2_migration
                        ? 'Auto deploy: Cloudflare R2 needs initial full sync — running full export so all existing images are migrated safely to R2...'
                        : 'Auto deploy: no prior export found, running full export...'
                );
                $this->export_to_static($this->export_dir);
            } else {
                $urls_to_refresh = ($this->multilingual instanceof WapPress_Multilingual && $this->multilingual->is_active())
                    ? $this->multilingual->get_urls_for_single_post($post_id)
                    : array_values(array_unique(array_filter([get_permalink($post_id), home_url('/')])));

                if (empty($urls_to_refresh)) {
                    throw new Exception('Failed to resolve permalink for post ID: ' . intval($post_id));
                }

                $this->log('info', 'Auto deploy triggered for ' . count($urls_to_refresh) . ' URL(s)');

                $fetched_any = false;
                foreach ($urls_to_refresh as $refresh_url) {
                    if ($this->fetch_url($refresh_url)) {
                        $fetched_any = true;
                    }
                }

                if (!$fetched_any) {
                    throw new Exception('Failed to export updated post URLs for post ID: ' . intval($post_id));
                }

                $this->export_sitemap_xml();
                $this->optimizer->export_headers_file();
            }

            $this->cloudflare->deploy($this->export_dir);
        } catch (Exception $e) {
            $this->log('error', 'Auto deploy failed: ' . $e->getMessage());
        } finally {
            $this->release_auto_deploy_lock();
        }
    }

    private function acquire_auto_deploy_lock() {
        if (get_transient('wappress_auto_deploy_lock')) {
            return false;
        }
        set_transient('wappress_auto_deploy_lock', 1, 15 * MINUTE_IN_SECONDS);
        return true;
    }

    private function release_auto_deploy_lock() {
        delete_transient('wappress_auto_deploy_lock');
    }

    /**
     * Discover all public URLs to export (home, posts, pages, CPTs, public taxonomy archives).
     *
     * @return string[]
     */
    private function discover_urls() {
        $urls   = [];
        $urls[] = home_url('/');

        $post_types = get_post_types(['public' => true], 'names');
        if (!is_array($post_types)) {
            $post_types = ['page', 'post'];
        }

        $excluded_types = ['attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request'];
        foreach ($excluded_types as $excluded) {
            unset($post_types[$excluded]);
        }

        $post_types = array_values($post_types);

        // Public taxonomy archives (categories, tags, public custom taxonomies with published posts).
        $taxonomies = get_taxonomies(['public' => true], 'names');
        unset($taxonomies['post_format']);
        $taxonomies = is_array($taxonomies) ? array_values($taxonomies) : [];

        // Delegate to multilingual discovery when Polylang, WPML, or TranslatePress is active.
        if ($this->multilingual instanceof WapPress_Multilingual && $this->multilingual->is_active()) {
            $summary    = $this->multilingual->get_status_summary();
            $lang_label = !empty($summary['languages']) ? implode(', ', $summary['languages']) : 'auto';
            $this->log('info', 'Multilingual detected: ' . $summary['label'] . ' (' . $lang_label . ')');

            $urls = $this->multilingual->discover_urls($post_types, $taxonomies);
            return apply_filters('wappress_export_urls', $urls);
        }

        $post_ids = get_posts([
            'post_type'              => $post_types,
            'post_status'            => 'publish',
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);

        foreach ($post_ids as $post_id) {
            $permalink = get_permalink($post_id);
            if (is_string($permalink) && $permalink !== '') {
                $urls[] = $permalink;
            }
        }

        if (!empty($taxonomies)) {
            $terms = get_terms([
                'taxonomy'   => $taxonomies,
                'hide_empty' => true,
            ]);
            if (!is_wp_error($terms) && is_array($terms)) {
                foreach ($terms as $term) {
                    $term_link = get_term_link($term);
                    if (!is_wp_error($term_link) && is_string($term_link) && $term_link !== '') {
                        $urls[] = $term_link;
                    }
                }
            }
        }

        $urls = array_values(array_unique($urls));

        return apply_filters('wappress_export_urls', $urls);
    }

    /**
     * Fetch a single URL, process HTML/assets/optimizations, and write to export directory.
     *
     * @param string $url URL to fetch.
     * @return bool
     */
    private function fetch_url($url) {
        $this->log('info', 'Fetching URL: ' . $url);

        $response = wp_remote_get($url, [
            'timeout'    => 30,
            'sslverify'  => false,
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        ]);

        if (is_wp_error($response)) {
            $this->log('error', 'Failed to fetch URL: ' . $response->get_error_message());
            return false;
        }

        $content_type = (string) wp_remote_retrieve_header($response, 'content-type');
        $content      = (string) wp_remote_retrieve_body($response);
        $status_code  = (int) wp_remote_retrieve_response_code($response);

        if ($status_code !== 200) {
            $this->log('warning', "URL returned status {$status_code}: {$url}");
            return false;
        }

        $html = $content;
        if (stripos($content_type, 'text/html') !== false) {
            if ($this->multilingual instanceof WapPress_Multilingual) {
                $this->discovered_hreflang_urls = $this->multilingual->extract_hreflang_urls($html);
            }
            $html = $this->process_html_document($html);
        }

        $filename = $this->get_filename_from_url($url);
        $filepath = $this->export_dir . '/' . $filename;
        $dirpath  = dirname($filepath);

        if (!is_dir($dirpath)) {
            wp_mkdir_p($dirpath);
        }

        if (file_put_contents($filepath, $html) === false) {
            $this->log('error', "Failed to write file: {$filepath}");
            return false;
        }

        $this->log('info', "Created: {$filename}");
        return true;
    }

    /**
     * Full HTML processing & optimization pipeline shared across pages and 404.html.
     *
     * @param string $html Raw HTML string.
     * @return string
     */
    private function process_html_document($html) {
        // Add display=swap to Google Fonts URLs before external caching rewrites them.
        $html = $this->optimizer->add_google_fonts_display_swap($html);

        // Rewrite & fetch static assets (local & cached external).
        $html = $this->process_static_assets($html);

        // Replace WordPress origin URLs with target deployment domain.
        $html = $this->replace_wordpress_urls($html);

        // Apply all HTML optimizations in optimal order.
        $html = $this->optimizer->optimize_google_fonts($html);
        $html = $this->optimizer->optimize_async_css($html);
        $html = $this->optimizer->optimize_defer_js($html);
        $html = $this->optimizer->optimize_youtube_embeds(
            $html,
            [$this->optimizer, 'fetch_external_asset'],
            [$this->optimizer, 'get_export_path_for_external_url']
        );
        $html = $this->optimizer->optimize_cls($html);
        $html = $this->optimizer->inject_cookie_consent($html);
        if ($this->forms instanceof WapPress_Forms) {
            $html = $this->forms->process_html($html);
        }
        $html = $this->optimizer->minify_html($html);

        return $html;
    }

    private function export_not_found_artifacts() {
        $type = get_option('wappress_not_found_target_type', '404');
        $type = is_string($type) ? $type : '404';
        if (!in_array($type, ['404', 'home', 'page'], true)) {
            $type = '404';
        }

        $page_id = intval(get_option('wappress_not_found_target_page_id', 0));

        $this->export_404_html();
        $this->export_robots_txt();
        $this->export_sitemap_xml();
        $this->export_redirects_file($type, $page_id);
    }

    private function export_404_html() {
        $this->log('info', 'Generating 404.html using theme template...');

        // Try a non-existent pretty path first (triggers 404.php / Elementor 404 template reliably),
        // then fall back to query-string candidates for plain permalinks.
        $candidates = [
            home_url('/wappress-404-not-found-' . substr(md5(home_url('/')), 0, 8) . '/'),
            home_url('/?p=999999999'),
            home_url('/?p=-1'),
        ];

        $selected_html = '';
        $fallback_html = '';

        foreach ($candidates as $url) {
            $response = wp_remote_get($url, [
                'timeout'     => 30,
                'sslverify'   => false,
                'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                'redirection' => 3,
            ]);

            if (is_wp_error($response)) {
                continue;
            }

            $status_code  = (int) wp_remote_retrieve_response_code($response);
            $content_type = (string) wp_remote_retrieve_header($response, 'content-type');
            $html         = (string) wp_remote_retrieve_body($response);

            if (trim($html) === '' || stripos($content_type, 'text/html') === false) {
                continue;
            }

            if ($status_code === 404) {
                $selected_html = $html;
                break;
            }

            if ($fallback_html === '') {
                $fallback_html = $html;
            }
        }

        $html = $selected_html !== '' ? $selected_html : $fallback_html;
        if (trim($html) === '') {
            $this->log('warning', 'Failed to generate 404.html: invalid or empty HTML response');
            return false;
        }

        $html = $this->process_html_document($html);
        $path = $this->export_dir . '/404.html';

        if (file_put_contents($path, $html) === false) {
            $this->log('warning', 'Failed to write 404.html to export directory');
            return false;
        }

        $this->log('success', 'Created: 404.html');
        return true;
    }

    private function export_robots_txt() {
        $url = home_url('/robots.txt');
        $this->log('info', 'Fetching robots.txt...');

        $response = wp_remote_get($url, [
            'timeout'     => 30,
            'sslverify'   => false,
            'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'redirection' => 5,
        ]);

        if (is_wp_error($response)) {
            $this->log('warning', 'Failed to fetch robots.txt: ' . $response->get_error_message());
            return false;
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $this->log('warning', 'robots.txt not available (HTTP ' . $status_code . ')');
            return false;
        }

        $content = (string) wp_remote_retrieve_body($response);
        if (trim($content) === '') {
            $this->log('warning', 'robots.txt is empty or not available');
            return false;
        }

        $content = $this->replace_wordpress_urls($content);
        $path    = $this->export_dir . '/robots.txt';

        if (file_put_contents($path, $content) === false) {
            $this->log('warning', 'Failed to write robots.txt to export directory');
            return false;
        }

        $this->log('success', 'Created: robots.txt');
        return true;
    }

    private function export_sitemap_xml() {
        $this->log('info', 'Exporting sitemap XML files...');
        $exported_count = 0;

        $wp_sitemap_url = home_url('/wp-sitemap.xml');
        if ($this->fetch_and_save_sitemap($wp_sitemap_url, 'wp-sitemap.xml')) {
            $exported_count++;
            $this->fetch_child_sitemaps($wp_sitemap_url);
        }

        $yoast_sitemap_url = home_url('/sitemap_index.xml');
        if ($this->fetch_and_save_sitemap($yoast_sitemap_url, 'sitemap_index.xml')) {
            $exported_count++;
            $this->fetch_child_sitemaps($yoast_sitemap_url);
        }

        $simple_sitemap_url = home_url('/sitemap.xml');
        if ($this->fetch_and_save_sitemap($simple_sitemap_url, 'sitemap.xml')) {
            $exported_count++;
        }

        if ($exported_count > 0) {
            $this->log('success', 'Exported sitemap files');
        } else {
            $this->log('warning', 'No sitemap files found');
        }

        return $exported_count > 0;
    }

    private function fetch_and_save_sitemap($url, $filename) {
        $response = wp_remote_get($url, [
            'timeout'     => 30,
            'sslverify'   => false,
            'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'redirection' => 5,
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }

        $content_type = (string) wp_remote_retrieve_header($response, 'content-type');
        if (stripos($content_type, 'xml') === false && stripos($content_type, 'text/') === false) {
            return false;
        }

        $content = (string) wp_remote_retrieve_body($response);
        if (trim($content) === '') {
            return false;
        }

        $path = $this->export_dir . '/' . ltrim($filename, '/');
        $dir  = dirname($path);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $content = $this->replace_wordpress_urls($content);

        if (file_put_contents($path, $content) === false) {
            return false;
        }

        $this->log('info', 'Created: ' . $filename);
        return true;
    }

    private function fetch_child_sitemaps($index_url) {
        $response = wp_remote_get($index_url, [
            'timeout'     => 30,
            'sslverify'   => false,
            'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'redirection' => 5,
        ]);

        if (is_wp_error($response)) {
            return;
        }

        $content = (string) wp_remote_retrieve_body($response);
        if (trim($content) === '') {
            return;
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($content);
        libxml_clear_errors();
        if ($xml === false) {
            return;
        }

        $home_url   = home_url('/');
        $namespaces = $xml->getNamespaces(true);
        $seen       = [];

        $sitemaps = $xml->sitemap ?? [];
        foreach ($sitemaps as $sitemap) {
            $loc = (string) ($sitemap->loc ?? '');
            if ($loc !== '' && strpos($loc, $home_url) === 0 && !isset($seen[$loc])) {
                $seen[$loc]    = true;
                $relative_path = ltrim(str_replace($home_url, '', $loc), '/');
                if ($relative_path !== '' && strpos($relative_path, 'sitemap') !== false) {
                    $this->fetch_and_save_sitemap($loc, $relative_path);
                }
            }
        }

        if (isset($namespaces['']) || isset($namespaces['wp'])) {
            foreach ($xml->children() as $child) {
                if ($child->getName() === 'sitemap') {
                    $loc = (string) ($child->loc ?? '');
                    if ($loc !== '' && strpos($loc, $home_url) === 0 && !isset($seen[$loc])) {
                        $seen[$loc]    = true;
                        $relative_path = ltrim(str_replace($home_url, '', $loc), '/');
                        if ($relative_path !== '') {
                            $this->fetch_and_save_sitemap($loc, $relative_path);
                        }
                    }
                }
            }
        }
    }

    private function export_redirects_file($type, $page_id) {
        $path = $this->export_dir . '/_redirects';

        if ($type === 'home') {
            $rule = "/* /index.html 200\n";
        } elseif ($type === 'page' && $page_id > 0) {
            $target = 'index.html';
            $post   = get_post($page_id);
            if ($post instanceof WP_Post && $post->post_type === 'page' && $post->post_status === 'publish') {
                $permalink = get_permalink($page_id);
                $filename  = ltrim((string) $this->get_filename_from_url($permalink), '/');
                if ($filename !== '') {
                    $target = $filename;
                }
            }
            $rule = "/* /{$target} 200\n";
        } else {
            $rule = "/* /404.html 404\n";
        }

        if (file_put_contents($path, $rule) === false) {
            $this->log('warning', 'Failed to write _redirects file');
            return false;
        }

        $this->log('success', 'Created: _redirects (' . trim($rule) . ')');
        return true;
    }

    private function process_external_plugin_files() {
        $processed_count      = 0;
        $copied_assets        = [];
        $scannable_extensions = ['xml', 'html', 'htm', 'css', 'js', 'json', 'xsl', 'xslt'];
        $files_to_check       = [];

        // Copy Elementor / Elementor Pro frontend runtime JS/CSS chunks if active.
        $this->copy_elementor_runtime_assets();

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->export_dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
                if (in_array($ext, $scannable_extensions, true)) {
                    $norm_path        = wp_normalize_path($file->getPathname());
                    $files_to_check[] = [
                        'path'      => $norm_path,
                        'relative'  => ltrim(str_replace($this->export_dir, '', $norm_path), '/'),
                        'extension' => $ext,
                    ];
                }
            }
        }

        foreach ($files_to_check as $file_info) {
            $content = file_get_contents($file_info['path']);
            if ($content === false) {
                continue;
            }

            if ($file_info['extension'] === 'xml') {
                $stylesheet_urls = $this->extract_xml_stylesheet_urls($content);
                foreach ($stylesheet_urls as $stylesheet_url) {
                    if ($this->fetch_xml_stylesheet($stylesheet_url)) {
                        $copied_assets[] = $stylesheet_url;
                    }
                }
            }

            $asset_urls = $this->extract_asset_urls($content);
            foreach ($asset_urls as $asset_url) {
                if (!in_array($asset_url, $copied_assets, true)) {
                    if ($this->copy_local_asset($asset_url)) {
                        $copied_assets[] = $asset_url;
                    }
                }
            }

            $content = $this->replace_wordpress_urls($content);
            file_put_contents($file_info['path'], $content);
            $processed_count++;
        }

        // Copy user-defined custom asset paths.
        $custom_asset_paths = $this->optimizer->get_custom_asset_paths();
        foreach ($custom_asset_paths as $asset_path) {
            if (!in_array($asset_path, $copied_assets, true)) {
                if ($this->optimizer->copy_custom_asset_path($asset_path)) {
                    $copied_assets[] = $asset_path;
                }
            }
        }

        if ($processed_count > 0 || count($copied_assets) > 0) {
            $this->log('success', 'Processed ' . $processed_count . ' files, copied ' . count($copied_assets) . ' assets');
        }
    }

    /**
     * Copy Elementor and Elementor Pro frontend runtime JS/CSS chunks and libraries
     * loaded dynamically via webpack.runtime.min.js (not directly referenced in HTML).
     */
    private function copy_elementor_runtime_assets() {
        $plugins_dir = rtrim(wp_normalize_path(WP_PLUGIN_DIR), '/');
        $elementor_active = defined('ELEMENTOR_VERSION') || is_dir($plugins_dir . '/elementor/assets');
        if (!$elementor_active) {
            return;
        }

        $allowed_ext = ['js', 'css', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'json'];
        $skip_prefix = ['admin', 'editor', 'app', 'dev-tools', 'import-export', 'kit-library', 'notes', 'onboarding', 'qux', 'packages'];

        $targets = [
            'elementor/assets/js',
            'elementor/assets/css/conditionals',
            'elementor/assets/lib/swiper',
            'elementor/assets/lib/eicons',
            'elementor/assets/lib/font-awesome',
            'elementor/assets/lib/animations',
            'elementor/assets/lib/dialog',
            'elementor/assets/lib/waypoints',
            'elementor/assets/lib/share-link',
            'elementor-pro/assets/js',
            'elementor-pro/assets/css/conditionals',
        ];

        $copied = 0;

        foreach ($targets as $rel_dir) {
            $src_dir = $plugins_dir . '/' . $rel_dir;
            if (!is_dir($src_dir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($src_dir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $filename = $file->getFilename();
                $ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                if (!in_array($ext, $allowed_ext, true)) {
                    continue;
                }

                // Skip source maps and admin/editor-only scripts.
                if (substr($filename, -4) === '.map') {
                    continue;
                }
                $lower_name = strtolower($filename);
                $is_admin_asset = false;
                foreach ($skip_prefix as $prefix) {
                    if (strpos($lower_name, $prefix) === 0) {
                        $is_admin_asset = true;
                        break;
                    }
                }
                if ($is_admin_asset) {
                    continue;
                }

                $src_norm   = wp_normalize_path($file->getPathname());
                $rel_plugin = ltrim(str_replace($plugins_dir, '', $src_norm), '/');
                $dest_path  = $this->export_dir . '/wp-content/plugins/' . $rel_plugin;

                if (file_exists($dest_path)) {
                    continue;
                }

                $dest_dir = dirname($dest_path);
                if (!is_dir($dest_dir)) {
                    wp_mkdir_p($dest_dir);
                }

                if (@copy($src_norm, $dest_path)) {
                    $copied++;
                }
            }
        }

        if ($copied > 0) {
            $this->log('info', "Copied {$copied} Elementor runtime frontend assets");
        }
    }

    private function extract_asset_urls($content) {
        $urls     = [];
        $home_url = home_url('/');

        // Normalize a scan copy so JSON-escaped (\/) and HTML-encoded (&quot;) URLs in Elementor configs & data-settings are discovered.
        $scan_content = html_entity_decode((string) $content, ENT_QUOTES, 'UTF-8');
        $scan_content = str_replace(['\\/', '\\\\/'], '/', $scan_content);

        $patterns = [
            '/(?:https?:)?\/\/[^\s"\'\)>\\\\]+\/wp-content\/(?:plugins|themes|uploads)\/[^\s"\'\)>\\\\]+/i',
            '/(?:https?:)?\/\/[^\s"\'\)>\\\\]+\/wp-includes\/[^\s"\'\)>\\\\]+/i',
            '/["\'\(]\s*(\/wp-content\/(?:plugins|themes|uploads)\/[^\s"\'\)>\\\\]+)/i',
            '/["\'\(]\s*(\/wp-includes\/[^\s"\'\)>\\\\]+)/i',
            '/(?:href|src|data-src|data-lazy-src|data-bg)\s*=\s*["\']([^"\']*\/wp-content\/(?:plugins|themes|uploads)\/[^"\']+)["\']/i',
            '/(?:href|src|data-src|data-lazy-src|data-bg)\s*=\s*["\']([^"\']*\/wp-includes\/[^"\']+)["\']/i',
            '/url\s*\(\s*["\']?([^"\')\s]*\/wp-content\/(?:plugins|themes|uploads)\/[^"\')\s]+)["\']?\s*\)/i',
            '/url\s*\(\s*["\']?([^"\')\s]*\/wp-includes\/[^"\')\s]+)["\']?\s*\)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $scan_content, $matches)) {
                $group = $matches[1] ?? $matches[0];
                foreach ($group as $url) {
                    $url = trim((string) $url);
                    if ($url === '') {
                        continue;
                    }
                    $url = preg_replace('/^["\'\(\s]+/', '', $url);
                    $url = preg_replace('/["\'\)\s,;\}]+$/', '', $url);

                    if (strpos($url, 'wp-content') === false && strpos($url, 'wp-includes') === false) {
                        continue;
                    }

                    // Skip directory-only references (e.g. elementorFrontendConfig.urls.assets ending with /).
                    $clean_no_query = $this->strip_url_query_and_fragment($url);
                    if (substr($clean_no_query, -1) === '/' || pathinfo($clean_no_query, PATHINFO_EXTENSION) === '') {
                        continue;
                    }

                    if (strpos($url, '//') === 0) {
                        $url = 'https:' . $url;
                    }

                    if (preg_match('/^\/wp-/', $url)) {
                        $url = rtrim($home_url, '/') . $url;
                    }

                    if ($url !== '') {
                        $urls[] = $url;
                    }
                }
            }
        }

        return array_unique($urls);
    }

    private function copy_local_asset($url) {
        $parsed_url = wp_parse_url($url);
        if (!$parsed_url || !isset($parsed_url['path'])) {
            return false;
        }

        $path = ltrim($parsed_url['path'], '/');
        if (strpos($path, 'wp-content/') !== 0 && strpos($path, 'wp-includes/') !== 0) {
            return false;
        }

        $save_path = $this->export_dir . '/' . $path;
        if (file_exists($save_path)) {
            return true;
        }

        $save_dir = dirname($save_path);
        if (!is_dir($save_dir) && !wp_mkdir_p($save_dir)) {
            return false;
        }

        $local_file = null;
        if (preg_match('/^wp-content\/plugins\/(.+)$/', $path, $matches)) {
            $local_file = WP_PLUGIN_DIR . '/' . $matches[1];
        } elseif (preg_match('/^wp-content\/themes\/(.+)$/', $path, $matches)) {
            $local_file = WP_CONTENT_DIR . '/themes/' . $matches[1];
        } elseif (preg_match('/^wp-includes\/(.+)$/', $path, $matches)) {
            $local_file = ABSPATH . 'wp-includes/' . $matches[1];
        } elseif (preg_match('/^wp-content\/uploads\/(.+)$/', $path, $matches)) {
            $local_file = WP_CONTENT_DIR . '/uploads/' . $matches[1];
        }

        if ($local_file && is_file($local_file)) {
            if (copy($local_file, $save_path)) {
                $this->log('success', 'Copied asset: ' . $path);
                return true;
            }
        }

        return $this->fetch_asset_via_http($url, $save_path, $path);
    }

    private function fetch_asset_via_http($url, $save_path, $relative_path) {
        $local_url = $this->convert_to_local_url($url);

        $response = wp_remote_get($local_url, [
            'timeout'     => 30,
            'sslverify'   => false,
            'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'redirection' => 5,
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }

        $content = (string) wp_remote_retrieve_body($response);
        if (trim($content) === '') {
            return false;
        }

        $bytes_written = file_put_contents($save_path, $content);
        if ($bytes_written !== false) {
            $this->log('success', 'Fetched asset: ' . $relative_path . ' (' . $bytes_written . ' bytes)');
            return true;
        }

        return false;
    }

    private function extract_xml_stylesheet_urls($xml_content) {
        $urls = [];
        preg_match_all('/<\?xml-stylesheet\s*[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*\?>/i', $xml_content, $matches);

        if (!empty($matches[1]) && is_array($matches[1])) {
            foreach ($matches[1] as $url) {
                $url = trim((string) $url);
                if ($url === '') {
                    continue;
                }
                if (strpos($url, '//') === 0) {
                    $url = 'https:' . $url;
                }
                if (preg_match('/^https?:\/\//i', $url)) {
                    $urls[] = $url;
                } elseif (strpos($url, '/') === 0) {
                    $urls[] = home_url($url);
                }
            }
        }

        return array_unique($urls);
    }

    private function fetch_xml_stylesheet($url) {
        $parsed_url = wp_parse_url($url);
        if (!$parsed_url || !isset($parsed_url['path'])) {
            return false;
        }

        $path      = ltrim($parsed_url['path'], '/');
        $save_path = $this->export_dir . '/' . $path;

        if (file_exists($save_path)) {
            return true;
        }

        $save_dir = dirname($save_path);
        if (!is_dir($save_dir) && !wp_mkdir_p($save_dir)) {
            return false;
        }

        if (preg_match('/^wp-content\/plugins\/(.+)$/', $path, $matches)) {
            $local = WP_PLUGIN_DIR . '/' . $matches[1];
            if (is_file($local) && copy($local, $save_path)) {
                return true;
            }
        } elseif (preg_match('/^wp-content\/themes\/(.+)$/', $path, $matches)) {
            $local = WP_CONTENT_DIR . '/themes/' . $matches[1];
            if (is_file($local) && copy($local, $save_path)) {
                return true;
            }
        } elseif (preg_match('/^wp-includes\/(.+)$/', $path, $matches)) {
            $local = ABSPATH . 'wp-includes/' . $matches[1];
            if (is_file($local) && copy($local, $save_path)) {
                return true;
            }
        }

        return $this->fetch_asset_via_http($url, $save_path, $path);
    }

    private function convert_to_local_url($url) {
        $parsed_url = wp_parse_url($url);
        if (!$parsed_url || !isset($parsed_url['path'])) {
            return $url;
        }

        return home_url($parsed_url['path']);
    }

    private function get_filename_from_url($url) {
        $home_url   = home_url('/');
        $parsed_url = wp_parse_url($url);
        $url_path   = $parsed_url['path'] ?? '/';

        if ($url_path === '/' || $url_path === $home_url || rtrim($url_path, '/') === rtrim($home_url, '/')) {
            return 'index.html';
        }

        $path = str_replace($home_url, '', $url);
        $path = trim($this->strip_url_query_and_fragment($path), '/');

        if ($path === '') {
            return 'index.html';
        }

        $path_info = pathinfo($path);
        if (empty($path_info['extension'])) {
            return $path . '/index.html';
        }

        return $path;
    }

    private function get_image_dimensions($src) {
        if (empty($src)) {
            return false;
        }

        $local_path = $this->get_local_path_from_url($src);
        if ($local_path && is_file($local_path)) {
            $size = @getimagesize($local_path);
            if ($size && isset($size[0], $size[1])) {
                return [
                    'width'  => $size[0],
                    'height' => $size[1],
                ];
            }
        }

        $site_url = site_url('/');
        $home_url = home_url('/');

        if (strpos($src, $site_url) === 0 || strpos($src, $home_url) === 0 || strpos($src, '/') === 0) {
            $cache_key = 'wappress_img_dim_' . md5($src);
            $cached    = get_transient($cache_key);
            if ($cached !== false) {
                return $cached;
            }

            $target = strpos($src, '/') === 0 ? home_url($src) : $src;
            $size   = @getimagesize($target);
            if ($size && isset($size[0], $size[1])) {
                $dimensions = [
                    'width'  => $size[0],
                    'height' => $size[1],
                ];
                set_transient($cache_key, $dimensions, HOUR_IN_SECONDS);
                return $dimensions;
            }
        }

        return false;
    }

    /**
     * Parse HTML DOM, rewrite asset URLs, fetch referenced assets, and clean WP clutter.
     *
     * @param string $html HTML string.
     * @return string
     */
    private function process_static_assets($html) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);

        // PHP 8.2+ compatible UTF-8 encoding for DOMDocument::loadHTML().
        $encoded_html = function_exists('mb_encode_numericentity')
            ? mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, ~0], 'UTF-8')
            : $html;

        @$dom->loadHTML($encoded_html);
        libxml_clear_errors();

        $xpath           = new DOMXPath($dom);
        $site_url        = site_url('/');
        $home_url        = home_url('/');
        $assets_to_fetch = [];

        $attr_map = [
            'link'        => ['query' => '//link[@href]',                'attr' => 'href'],
            'script'      => ['query' => '//script[@src]',               'attr' => 'src'],
            'video'       => ['query' => '//video[@poster]',             'attr' => 'poster'],
            'audio'       => ['query' => '//audio[@src]',                'attr' => 'src'],
            'iframe'      => ['query' => '//iframe[@src]',               'attr' => 'src'],
            'embed'       => ['query' => '//embed[@src]',                'attr' => 'src'],
            'object'      => ['query' => '//object[@data]',              'attr' => 'data'],
            'input'       => ['query' => '//input[@src]',                'attr' => 'src'],
            'track'       => ['query' => '//track[@src]',                'attr' => 'src'],
            'data_src'    => ['query' => '//*[@data-src]',               'attr' => 'data-src'],
            'data_lazy'   => ['query' => '//*[@data-lazy-src]',          'attr' => 'data-lazy-src'],
            'data_bg'     => ['query' => '//*[@data-bg]',                'attr' => 'data-bg'],
            'data_bg_img' => ['query' => '//*[@data-background-image]',  'attr' => 'data-background-image'],
        ];

        foreach ($attr_map as $spec) {
            $nodes = $xpath->query($spec['query']);
            if (!$nodes) {
                continue;
            }
            foreach ($nodes as $node) {
                if (!($node instanceof DOMElement)) {
                    continue;
                }
                $val = $node->getAttribute($spec['attr']);
                if ($this->should_fetch_asset($val)) {
                    $new_path = $this->get_export_asset_path_from_url($val);
                    if ($new_path) {
                        $node->setAttribute($spec['attr'], '/' . $new_path);
                        $assets_to_fetch[] = $val;
                    }
                }
            }
        }

        // Images (with LCP fetchpriority + width/height dimensions + srcset).
        $imgs      = $xpath->query('//img[@src]');
        $first_img = true;
        if ($imgs) {
            foreach ($imgs as $img) {
                if (!($img instanceof DOMElement)) {
                    continue;
                }

                if ($first_img) {
                    $img->setAttribute('fetchpriority', 'high');
                    $first_img = false;
                }

                $src        = $img->getAttribute('src');
                $has_width  = $img->getAttribute('width');
                $has_height = $img->getAttribute('height');

                if (empty($has_width) || empty($has_height)) {
                    $dimensions = $this->get_image_dimensions($src);
                    if ($dimensions) {
                        if (empty($has_width)) {
                            $img->setAttribute('width', (string) $dimensions['width']);
                        }
                        if (empty($has_height)) {
                            $img->setAttribute('height', (string) $dimensions['height']);
                        }
                    }
                }

                if ($this->should_fetch_asset($src)) {
                    $new_path = $this->get_export_asset_path_from_url($src);
                    if ($new_path) {
                        $img->setAttribute('src', '/' . $new_path);
                        $assets_to_fetch[] = $src;
                    }
                }

                $srcset = $img->getAttribute('srcset');
                if ($srcset && $this->should_fetch_asset($srcset)) {
                    $new_srcset = $this->process_srcset($srcset);
                    if ($new_srcset) {
                        $img->setAttribute('srcset', $new_srcset);
                        $assets_to_fetch = array_merge($assets_to_fetch, $this->extract_urls_from_srcset($srcset));
                    }
                }
            }
        }

        // <source> elements (src + srcset).
        $sources = $xpath->query('//source[@src or @srcset]');
        if ($sources) {
            foreach ($sources as $source) {
                if (!($source instanceof DOMElement)) {
                    continue;
                }
                $src = $source->getAttribute('src');
                if ($src && $this->should_fetch_asset($src)) {
                    $new_path = $this->get_export_asset_path_from_url($src);
                    if ($new_path) {
                        $source->setAttribute('src', '/' . $new_path);
                        $assets_to_fetch[] = $src;
                    }
                }

                $srcset = $source->getAttribute('srcset');
                if ($srcset && $this->should_fetch_asset($srcset)) {
                    $new_srcset = $this->process_srcset($srcset);
                    if ($new_srcset) {
                        $source->setAttribute('srcset', $new_srcset);
                        $assets_to_fetch = array_merge($assets_to_fetch, $this->extract_urls_from_srcset($srcset));
                    }
                }
            }
        }

        // Inline <style> tags.
        $style_tags = $xpath->query('//style');
        if ($style_tags) {
            foreach ($style_tags as $style) {
                $style_content = $style->nodeValue;
                $new_style     = $this->process_css_urls($style_content);
                if ($new_style !== $style_content) {
                    $style->nodeValue = $new_style;
                }
                $assets_to_fetch = array_merge($assets_to_fetch, $this->extract_css_urls($style_content));
            }
        }

        // Inline style="" attributes.
        $elements_with_style = $xpath->query('//*[@style]');
        if ($elements_with_style) {
            foreach ($elements_with_style as $element) {
                if (!($element instanceof DOMElement)) {
                    continue;
                }
                $style = $element->getAttribute('style');
                if ($style) {
                    $new_style = $this->process_css_urls($style);
                    if ($new_style !== $style) {
                        $element->setAttribute('style', $new_style);
                    }
                    $assets_to_fetch = array_merge($assets_to_fetch, $this->extract_css_urls($style));
                }
            }
        }

        // Open Graph & Twitter image meta tags.
        $meta_tags = $xpath->query('//meta[@property] | //meta[@name]');
        if ($meta_tags) {
            foreach ($meta_tags as $meta) {
                if (!($meta instanceof DOMElement)) {
                    continue;
                }
                $property = $meta->getAttribute('property');
                $name     = $meta->getAttribute('name');
                $content  = $meta->getAttribute('content');

                if (
                    in_array($property, ['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image'], true) ||
                    in_array($name, ['msapplication-TileImage', 'msapplication-square70x70logo', 'msapplication-square150x150logo', 'msapplication-wide310x150logo', 'msapplication-square310x310logo', 'msapplication-notification'], true)
                ) {
                    if ($this->should_fetch_asset($content)) {
                        $new_path = $this->get_export_asset_path_from_url($content);
                        if ($new_path) {
                            $meta->setAttribute('content', '/' . $new_path);
                            $assets_to_fetch[] = $content;
                        }
                    }
                }
            }
        }

        $html = (string) $dom->saveHTML();

        $html = preg_replace_callback('/@import\s+(?:url\()?[\'"]?([^\'")]+)[\'"]?\)?;?/i', function ($matches) {
            $url = trim($matches[1]);
            if ($this->should_fetch_asset($url)) {
                $new_path = $this->get_export_asset_path_from_url($url);
                if ($new_path) {
                    return '@import url("/' . $new_path . '");';
                }
            }
            return $matches[0];
        }, $html);

        $html = $this->cleanup_wordpress_elements($html);

        $html = str_replace($site_url, '/', $html);
        $html = str_replace($home_url, '/', $html);

        $assets_to_fetch = array_unique(array_filter($assets_to_fetch, function ($url) {
            return !empty($url) && $this->should_fetch_asset($url);
        }));

        $fetched_count = 0;
        foreach ($assets_to_fetch as $asset_url) {
            if ($this->fetch_asset($asset_url)) {
                $fetched_count++;
            }
        }

        if ($fetched_count > 0) {
            $this->log('info', "Fetched {$fetched_count} assets");
        }

        return $html;
    }

    private function should_fetch_asset($url) {
        if (!is_string($url) || trim($url) === '') {
            return false;
        }

        if (preg_match('#^data:#i', $url)) {
            return false;
        }

        if (preg_match('#^https?://#i', $url)) {
            if (strpos($url, home_url()) !== false) {
                return true;
            }
            if ($this->optimizer->is_allowed_external_domain($url)) {
                return true;
            }
            return false;
        }

        return strpos($url, '/') === 0;
    }

    private function is_external_url($url) {
        if (!is_string($url) || !preg_match('#^https?://#i', $url)) {
            return false;
        }
        return strpos($url, home_url()) === false;
    }

    private function is_valid_asset_file($path) {
        $extension          = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $allowed_extensions = [
            'css', 'js', 'mjs', 'json', 'xml', 'svg',
            'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'bmp', 'ico',
            'woff', 'woff2', 'ttf', 'otf', 'eot',
            'mp4', 'webm', 'ogg', 'mp3', 'wav', 'aac',
            'pdf', 'zip', 'tar', 'gz', 'txt', 'map', 'webmanifest',
        ];

        return in_array($extension, $allowed_extensions, true);
    }

    /**
     * Fetch and copy a single local or external asset into the export directory.
     *
     * @param string $url Asset URL.
     * @return bool
     */
    public function fetch_asset($url) {
        if (!$this->should_fetch_asset($url)) {
            return false;
        }

        if (preg_match('#^https?://#i', $url) && $this->is_external_url($url)) {
            return $this->optimizer->fetch_external_asset(
                $url,
                [$this, 'process_css_for_export'],
                [$this, 'fetch_asset']
            );
        }

        $url = $this->strip_url_query_and_fragment($url);

        if (strpos($url, 'http') !== 0) {
            $url = home_url('/') . ltrim($url, '/');
        }

        $source_path = $this->get_local_path_from_url($url);
        if (!$source_path || !is_file($source_path) || !$this->is_valid_asset_file($source_path)) {
            return false;
        }

        $export_path = $this->get_export_asset_path_from_url($url);
        if (!$export_path) {
            return false;
        }

        $dest_path = $this->export_dir . '/' . $export_path;
        $dir       = dirname($dest_path);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        if (file_exists($dest_path)) {
            return true;
        }

        $extension = strtolower(pathinfo($source_path, PATHINFO_EXTENSION));

        if ($extension === 'css') {
            $css = @file_get_contents($source_path);
            if ($css === false) {
                return false;
            }

            $result            = $this->process_css_for_export($css, $url);
            $processed_css     = (string) ($result['css'] ?? $css);
            $referenced_assets = is_array($result['assets'] ?? null) ? $result['assets'] : [];

            if (@file_put_contents($dest_path, $processed_css) === false) {
                return false;
            }

            $referenced_assets = array_unique(array_filter($referenced_assets, function ($u) {
                return is_string($u) && $u !== '';
            }));

            foreach ($referenced_assets as $asset_url) {
                $this->fetch_asset($asset_url);
            }

            return true;
        }

        return (bool) @copy($source_path, $dest_path);
    }

    private function strip_url_query_and_fragment($url) {
        $url = (string) $url;
        return $url === '' ? '' : (string) preg_replace('/[?#].*$/', '', $url);
    }

    private function resolve_asset_url_relative_to_url($base_url, $maybe_relative_url) {
        $base_url           = (string) $base_url;
        $maybe_relative_url = trim((string) $maybe_relative_url);

        if ($maybe_relative_url === '' || $maybe_relative_url[0] === '#' || preg_match('#^data:#i', $maybe_relative_url)) {
            return '';
        }

        if (strpos($maybe_relative_url, '//') === 0) {
            $parsed_base = wp_parse_url($base_url);
            $scheme      = !empty($parsed_base['scheme']) ? $parsed_base['scheme'] : 'https';
            return $scheme . ':' . $maybe_relative_url;
        }

        if (preg_match('#^https?://#i', $maybe_relative_url)) {
            return $maybe_relative_url;
        }

        if (strpos($maybe_relative_url, '/') === 0) {
            return home_url('/') . ltrim($maybe_relative_url, '/');
        }

        $base_url   = $this->strip_url_query_and_fragment($base_url);
        $base_parts = wp_parse_url($base_url);
        if (empty($base_parts['scheme']) || empty($base_parts['host']) || empty($base_parts['path'])) {
            return '';
        }

        $base_dir        = rtrim(str_replace('\\', '/', dirname($base_parts['path'])), '/');
        $combined_path   = $base_dir . '/' . ltrim($maybe_relative_url, '/');
        $normalized_path = $this->normalize_url_path($combined_path);

        $port = !empty($base_parts['port']) ? (':' . $base_parts['port']) : '';
        return $base_parts['scheme'] . '://' . $base_parts['host'] . $port . $normalized_path;
    }

    private function normalize_url_path($path) {
        $segments = explode('/', str_replace('\\', '/', (string) $path));
        $out      = [];

        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }

        return '/' . implode('/', $out);
    }

    /**
     * Rewrite @import and url() references inside a CSS string.
     *
     * @param string $css     CSS content.
     * @param string $css_url Source CSS URL.
     * @return array{css: string, assets: string[]}
     */
    public function process_css_for_export($css, $css_url) {
        $css     = (string) $css;
        $css_url = (string) $css_url;
        $assets  = [];

        $css = preg_replace_callback('/@import\s+(?:url\(\s*)?(?:[\'"])?([^\'"\)]+)(?:[\'"])?\s*\)?\s*;?/i', function ($matches) use ($css_url, &$assets) {
            $raw      = trim((string) ($matches[1] ?? ''));
            $resolved = $this->strip_url_query_and_fragment($this->resolve_asset_url_relative_to_url($css_url, $raw));

            if ($resolved !== '' && $this->should_fetch_asset($resolved)) {
                $assets[] = $resolved;
                $new_path = $this->get_export_asset_path_from_url($resolved);
                if ($new_path) {
                    return '@import url("/' . $new_path . '");';
                }
            }

            return $matches[0];
        }, $css);

        $css = preg_replace_callback('/url\(\s*(?:[\'"])?([^\'"\)]+)(?:[\'"])?\s*\)/i', function ($matches) use ($css_url, &$assets) {
            $raw      = trim((string) ($matches[1] ?? ''));
            $resolved = $this->strip_url_query_and_fragment($this->resolve_asset_url_relative_to_url($css_url, $raw));

            if ($resolved !== '' && $this->should_fetch_asset($resolved)) {
                $assets[] = $resolved;
                $new_path = $this->get_export_asset_path_from_url($resolved);
                if ($new_path) {
                    return 'url("/' . $new_path . '")';
                }
            }

            return $matches[0];
        }, $css);

        return [
            'css'    => $css,
            'assets' => $assets,
        ];
    }

    private function get_local_path_from_url($url) {
        $url             = $this->strip_url_query_and_fragment($url);
        $site_url        = site_url('/');
        $stylesheet_uri  = get_stylesheet_directory_uri();
        $template_uri    = get_template_directory_uri();
        $uploads         = wp_upload_dir();
        $uploads_url     = $uploads['baseurl'];

        // Child theme first (if different from parent).
        if (strpos($url, $stylesheet_uri) === 0) {
            return wp_normalize_path(str_replace($stylesheet_uri, get_stylesheet_directory(), $url));
        }

        if (strpos($url, $template_uri) === 0) {
            return wp_normalize_path(str_replace($template_uri, get_template_directory(), $url));
        }

        if (strpos($url, $uploads_url) === 0) {
            $relative_path = str_replace($uploads_url, '', $url);
            return wp_normalize_path(rtrim(wp_normalize_path($uploads['basedir']), '/') . '/' . ltrim($relative_path, '/'));
        }

        if (strpos($url, $site_url) === 0) {
            $relative_url = str_replace($site_url, '', $url);
            return wp_normalize_path(rtrim(wp_normalize_path(ABSPATH), '/') . '/' . ltrim($relative_url, '/'));
        }

        $relative_path = ltrim($url, '/');
        if (strpos($relative_path, 'wp-content/') === 0) {
            $relative_path = substr($relative_path, strlen('wp-content/'));
        }

        return wp_normalize_path(rtrim(wp_normalize_path(WP_CONTENT_DIR), '/') . '/' . ltrim($relative_path, '/'));
    }

    private function get_export_asset_path_from_url($url) {
        if ($this->is_external_url($url) && $this->optimizer->is_allowed_external_domain($url)) {
            $path = $this->optimizer->get_export_path_for_external_url($url);
            if ($path) {
                return $path;
            }
        }

        $url            = $this->strip_url_query_and_fragment($url);
        $site_url       = site_url('/');
        $stylesheet_uri = get_stylesheet_directory_uri();
        $template_uri   = get_template_directory_uri();
        $uploads_url    = wp_upload_dir()['baseurl'];
        $relative_path  = ltrim($url, '/');

        if (strpos($url, $stylesheet_uri) === 0) {
            return 'wp-content/themes/' . basename(get_stylesheet_directory()) . str_replace($stylesheet_uri, '', $url);
        }

        if (strpos($url, $template_uri) === 0) {
            return 'wp-content/themes/' . basename(get_template_directory()) . str_replace($template_uri, '', $url);
        }

        if (strpos($url, $uploads_url) === 0) {
            $clean_path = str_replace($uploads_url, '', $url);
            return 'wp-content/uploads/' . ltrim($clean_path, '/');
        }

        if (strpos($url, $site_url) === 0) {
            return ltrim(str_replace($site_url, '', $url), '/');
        }

        if (strpos($relative_path, 'wp-content/') === 0) {
            return $relative_path;
        }

        return 'wp-content/' . $relative_path;
    }

    private function process_srcset($srcset) {
        $entries   = explode(',', $srcset);
        $processed = [];

        foreach ($entries as $entry) {
            $parts      = preg_split('/\s+/', trim($entry), 2);
            $url        = $parts[0] ?? '';
            $descriptor = $parts[1] ?? '';

            if ($this->should_fetch_asset($url)) {
                $new_path = $this->get_export_asset_path_from_url($url);
                if ($new_path) {
                    $processed[] = '/' . $new_path . ($descriptor !== '' ? ' ' . $descriptor : '');
                    continue;
                }
            }
            $processed[] = trim($entry);
        }

        return implode(', ', $processed);
    }

    private function extract_urls_from_srcset($srcset) {
        $entries = explode(',', $srcset);
        $urls    = [];

        foreach ($entries as $entry) {
            $parts = preg_split('/\s+/', trim($entry), 2);
            $url   = $parts[0] ?? '';
            if ($this->should_fetch_asset($url)) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    private function process_css_urls($css) {
        return preg_replace_callback('/url\(["\']?([^)"\']+)["\']?\)/i', function ($matches) {
            $url = $matches[1];
            if ($this->should_fetch_asset($url)) {
                $new_path = $this->get_export_asset_path_from_url($url);
                if ($new_path) {
                    return 'url("/' . $new_path . '")';
                }
            }
            return $matches[0];
        }, $css);
    }

    private function extract_css_urls($css) {
        $urls = [];
        preg_match_all('/url\(["\']?([^)"\']+)["\']?\)/i', $css, $matches);

        if (!empty($matches[1])) {
            foreach ($matches[1] as $url) {
                if ($this->should_fetch_asset($url)) {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }

    /**
     * Clean all files inside the export directory (with safe fallback if WP_Filesystem is unavailable).
     *
     * @throws Exception On error.
     */
    private function clean_export_dir() {
        if (!is_dir($this->export_dir)) {
            return;
        }

        try {
            $wp_filesystem = $this->get_wp_filesystem();
            $file_paths    = [];
            $dir_paths     = [];

            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->export_dir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($files as $file) {
                $path = $file->getRealPath();
                if (!$path) {
                    continue;
                }
                if ($file->isDir()) {
                    $dir_paths[] = $path;
                } else {
                    $file_paths[] = $path;
                }
            }

            // Release directory handles before deleting (required on Windows).
            unset($files);

            foreach ($file_paths as $path) {
                if ($wp_filesystem) {
                    $wp_filesystem->delete($path);
                } else {
                    @unlink($path);
                }
            }

            foreach ($dir_paths as $path) {
                if ($wp_filesystem) {
                    $wp_filesystem->rmdir($path);
                } else {
                    @rmdir($path);
                }
            }
        } catch (Exception $e) {
            throw new Exception('Failed to clean export directory: ' . $e->getMessage());
        }
    }

    private function cleanup_wordpress_elements($html) {
        $patterns = [
            '/<script[^>]*>\s*var\s+ajaxurl[^<]*<\/script>/i',
            '/<script[^>]*>\s*var\s+_wpUtilSettings[^<]*<\/script>/i',
            '/<link[^>]*rel=["\']shortlink["\'][^>]*>/i',
            '/<link[^>]*rel=["\']edituri["\'][^>]*>/i',
            '/<link[^>]*rel=["\']wlwmanifest["\'][^>]*>/i',
            '/<link[^>]*rel=["\']oembed["\'][^>]*>/i',
            '/<link[^>]*rel=["\']restapi["\'][^>]*>/i',
            '/<meta[^>]*generator[^>]*>/i',
            '/<style[^>]*>\s*\.admin-bar[^<]*<\/style>/i',
            '/<style[^>]*>\s*html\s*\.admin-bar[^<]*<\/style>/i',
        ];

        $html = (string) preg_replace($patterns, '', $html);

        // Remove RSS/Atom/oEmbed alternate links while preserving multilingual SEO hreflang tags.
        $html = (string) preg_replace_callback(
            '/<link\b[^>]*rel=["\']alternate["\'][^>]*>/i',
            function ($matches) {
                $tag = $matches[0];
                if (preg_match('/\bhreflang=["\'][^"\']+["\']/i', $tag)) {
                    return $tag;
                }
                return '';
            },
            $html
        );

        return $html;
    }

    /**
     * Replace WordPress site/home URLs with the target Cloudflare deployment domain
     * across plain, JSON-escaped (\/), double-escaped (\\/), and URL-encoded formats.
     *
     * @param string $html HTML/CSS/JS/JSON/XML content.
     * @return string
     */
    private function replace_wordpress_urls($html) {
        $target_domain = $this->cloudflare->get_target_domain();
        if ($target_domain === '' || !is_string($html) || $html === '') {
            return $html;
        }

        $target_domain                = rtrim($target_domain, '/');
        $site_url                     = site_url();
        $home_url                     = home_url();
        $target_url                   = 'https://' . $target_domain;
        $target_url_protocol_relative = '//' . $target_domain;

        $urls_to_replace = array_unique(array_filter([
            trailingslashit($site_url),
            trailingslashit($home_url),
            untrailingslashit($site_url),
            untrailingslashit($home_url),
        ]));

        foreach ($urls_to_replace as $old_url) {
            $old_url_https             = preg_replace('/^http:/i', 'https:', $old_url);
            $old_url_http              = preg_replace('/^https:/i', 'http:', $old_url);
            $old_url_protocol_relative = preg_replace('/^https?:/i', '', $old_url);

            $has_trailing = (substr($old_url, -1) === '/');
            $target_abs   = $has_trailing ? trailingslashit($target_url) : untrailingslashit($target_url);
            $target_rel   = $has_trailing ? trailingslashit($target_url_protocol_relative) : untrailingslashit($target_url_protocol_relative);

            // 1. Plain URLs (https://, http://, //).
            $html = str_replace(
                [$old_url_https, $old_url_http, $old_url_protocol_relative],
                [$target_abs, $target_abs, $target_rel],
                $html
            );

            // 2. JSON-escaped URLs (https:\/\/, http:\/\/, \/\/) — e.g. Elementor elementorFrontendConfig & data-settings.
            $json_old_https  = str_replace('/', '\\/', $old_url_https);
            $json_old_http   = str_replace('/', '\\/', $old_url_http);
            $json_old_rel    = str_replace('/', '\\/', $old_url_protocol_relative);
            $json_target_abs = str_replace('/', '\\/', $target_abs);
            $json_target_rel = str_replace('/', '\\/', $target_rel);

            $html = str_replace(
                [$json_old_https, $json_old_http, $json_old_rel],
                [$json_target_abs, $json_target_abs, $json_target_rel],
                $html
            );

            // 3. Double-escaped URLs inside nested JS strings (https:\\/\\/).
            $dbl_old_https  = str_replace('/', '\\\\/', $old_url_https);
            $dbl_old_http   = str_replace('/', '\\\\/', $old_url_http);
            $dbl_target_abs = str_replace('/', '\\\\/', $target_abs);

            $html = str_replace(
                [$dbl_old_https, $dbl_old_http],
                [$dbl_target_abs, $dbl_target_abs],
                $html
            );

            // 4. URL-encoded URLs (https%3A%2F%2F, http%3A%2F%2F).
            $enc_old_https  = rawurlencode($old_url_https);
            $enc_old_http   = rawurlencode($old_url_http);
            $enc_target_abs = rawurlencode($target_abs);

            $html = str_ireplace(
                [$enc_old_https, $enc_old_http],
                [$enc_target_abs, $enc_target_abs],
                $html
            );
        }

        // Replace plain and JSON-escaped localhost / 127.0.0.1 references.
        $html = preg_replace(
            '/(https?:)?\/\/(localhost|127\.0\.0\.1)(:\d+)?/i',
            'https://' . $target_domain,
            $html
        );
        $html = preg_replace(
            '/(https?:)?\\\\\/\\\\\/(localhost|127\.0\.0\.1)(:\d+)?/i',
            'https:\\/\\/' . $target_domain,
            $html
        );

        return $html;
    }
}
