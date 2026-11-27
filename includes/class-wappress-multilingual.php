<?php
/**
 * WapPress Multilingual Support
 *
 * Automatic zero-config integration for the top 3 WordPress multilingual plugins:
 * - Polylang (Free & Pro)
 * - WPML (WordPress Multilingual Plugin)
 * - TranslatePress (Free & Pro)
 *
 * Also provides hreflang URL discovery for secondary/custom language links.
 */

defined('ABSPATH') || exit;

class WapPress_Multilingual {

    /** @var callable|null */
    private $log_callback;

    /**
     * @param callable|null $log_callback Log callback function($type, $message).
     */
    public function __construct($log_callback = null) {
        $this->log_callback = $log_callback;
    }

    private function log($type, $message) {
        if (is_callable($this->log_callback)) {
            call_user_func($this->log_callback, $type, $message);
        }
    }

    /**
     * Detect active multilingual plugin.
     *
     * @return string polylang|wpml|translatepress|none
     */
    public function detect_plugin() {
        if (function_exists('pll_languages_list') && function_exists('pll_home_url')) {
            return 'polylang';
        }

        if (defined('ICL_SITEPRESS_VERSION') && has_filter('wpml_active_languages')) {
            return 'wpml';
        }

        if (class_exists('TRP_Translate_Press')) {
            return 'translatepress';
        }

        return 'none';
    }

    /**
     * Check whether any supported multilingual plugin is active.
     *
     * @return bool
     */
    public function is_active() {
        return $this->detect_plugin() !== 'none';
    }

    /**
     * Return human-readable summary of detected multilingual plugin & active languages.
     *
     * @return array{key: string, label: string, languages: string[]}
     */
    public function get_status_summary() {
        $key = $this->detect_plugin();

        if ($key === 'polylang') {
            $langs = pll_languages_list(['fields' => 'slug']);
            return [
                'key'       => 'polylang',
                'label'     => 'Polylang',
                'languages' => is_array($langs) ? array_values(array_filter(array_map('strval', $langs))) : [],
            ];
        }

        if ($key === 'wpml') {
            $active = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
            $codes  = [];
            if (is_array($active)) {
                foreach ($active as $code => $info) {
                    $codes[] = (string) ($info['code'] ?? $code);
                }
            }
            return [
                'key'       => 'wpml',
                'label'     => 'WPML',
                'languages' => array_values(array_filter($codes)),
            ];
        }

        if ($key === 'translatepress') {
            $settings = $this->get_translatepress_settings();
            $langs    = [];
            if (!empty($settings['publish-languages']) && is_array($settings['publish-languages'])) {
                $slugs = is_array($settings['url-slugs'] ?? null) ? $settings['url-slugs'] : [];
                foreach ($settings['publish-languages'] as $lang_code) {
                    $langs[] = (string) ($slugs[$lang_code] ?? $lang_code);
                }
            }
            return [
                'key'       => 'translatepress',
                'label'     => 'TranslatePress',
                'languages' => array_values(array_filter($langs)),
            ];
        }

        return [
            'key'       => 'none',
            'label'     => '',
            'languages' => [],
        ];
    }

    /**
     * Discover all public URLs across all active languages.
     *
     * @param string[] $post_types Public viewable post types.
     * @param string[] $taxonomies Public taxonomies.
     * @return string[]
     */
    public function discover_urls(array $post_types, array $taxonomies) {
        $plugin = $this->detect_plugin();

        if ($plugin === 'polylang') {
            $urls = $this->discover_polylang_urls($post_types, $taxonomies);
        } elseif ($plugin === 'wpml') {
            $urls = $this->discover_wpml_urls($post_types, $taxonomies);
        } elseif ($plugin === 'translatepress') {
            $urls = $this->discover_translatepress_urls($post_types, $taxonomies);
        } else {
            return [];
        }

        return $this->sanitize_discovered_urls($urls);
    }

    /**
     * Return all URLs (post + translated variants + localized homepage) to refresh during Auto Deploy.
     *
     * @param int $post_id Updated post ID.
     * @return string[]
     */
    public function get_urls_for_single_post($post_id) {
        $post_id = (int) $post_id;
        $plugin  = $this->detect_plugin();
        $urls    = [];

        $permalink = get_permalink($post_id);
        if (is_string($permalink) && $permalink !== '') {
            $urls[] = $permalink;
        }

        if ($plugin === 'polylang') {
            if (function_exists('pll_get_post_language')) {
                $lang = pll_get_post_language($post_id, 'slug');
                if (is_string($lang) && $lang !== '') {
                    $lang_home = pll_home_url($lang);
                    if (is_string($lang_home) && $lang_home !== '') {
                        $urls[] = $lang_home;
                    }
                }
            }
            $urls[] = home_url('/');
            return $this->sanitize_discovered_urls($urls);
        }

        if ($plugin === 'wpml') {
            $details = apply_filters('wpml_post_language_details', null, $post_id);
            $lang    = is_array($details) ? (string) ($details['language_code'] ?? '') : '';
            if ($lang !== '') {
                $active = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
                if (is_array($active) && !empty($active[$lang]['url'])) {
                    $urls[] = (string) $active[$lang]['url'];
                }
            }
            $urls[] = home_url('/');
            return $this->sanitize_discovered_urls($urls);
        }

        if ($plugin === 'translatepress') {
            $base_urls = array_filter([$permalink, home_url('/')]);
            $expanded  = $this->expand_translatepress_urls($base_urls);
            return $this->sanitize_discovered_urls($expanded);
        }

        $urls[] = home_url('/');
        return $this->sanitize_discovered_urls($urls);
    }

    /**
     * Extract same-origin <link rel="alternate" hreflang="..." href="..."> URLs from HTML.
     * Used as a safety net so secondary language pages are never missed.
     *
     * @param string $html HTML document.
     * @return string[]
     */
    public function extract_hreflang_urls($html) {
        if (!is_string($html) || stripos($html, 'hreflang') === false) {
            return [];
        }

        $home_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $urls      = [];

        if (preg_match_all('/<link\b[^>]*>/i', $html, $matches)) {
            foreach ($matches[0] as $tag) {
                if (!preg_match('/\brel=["\'][^"\']*\balternate\b[^"\']*["\']/i', $tag)) {
                    continue;
                }
                if (!preg_match('/\bhreflang=["\'][^"\']+["\']/i', $tag)) {
                    continue;
                }
                if (!preg_match('/\bhref=["\']([^"\']+)["\']/i', $tag, $hm)) {
                    continue;
                }

                $href = html_entity_decode(trim($hm[1]), ENT_QUOTES, 'UTF-8');
                if ($href === '' || strpos($href, '?') !== false) {
                    continue;
                }

                if (strpos($href, '/') === 0 && strpos($href, '//') !== 0) {
                    $href = home_url($href);
                }

                $host = strtolower((string) wp_parse_url($href, PHP_URL_HOST));
                if ($host !== '' && $host === $home_host) {
                    $urls[] = $href;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    // =========================================================================
    // POLYLANG
    // =========================================================================

    private function discover_polylang_urls(array $post_types, array $taxonomies) {
        $urls  = [home_url('/')];
        $langs = pll_languages_list(['fields' => 'slug']);

        if (is_array($langs)) {
            foreach ($langs as $slug) {
                $lang_home = pll_home_url($slug);
                if (is_string($lang_home) && $lang_home !== '') {
                    $urls[] = $lang_home;
                }
            }
        }

        // lang => '' instructs Polylang to return posts across ALL languages.
        $post_ids = get_posts([
            'post_type'              => $post_types,
            'post_status'            => 'publish',
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'lang'                   => '',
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
                'lang'       => '',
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

        return $urls;
    }

    // =========================================================================
    // WPML
    // =========================================================================

    private function discover_wpml_urls(array $post_types, array $taxonomies) {
        $urls         = [home_url('/')];
        $active_langs = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
        $orig_lang    = apply_filters('wpml_current_language', null);

        if (!is_array($active_langs) || empty($active_langs)) {
            return $urls;
        }

        try {
            foreach ($active_langs as $code => $lang_info) {
                $lang_code = (string) ($lang_info['code'] ?? $code);
                if (!empty($lang_info['url'])) {
                    $urls[] = (string) $lang_info['url'];
                }

                do_action('wpml_switch_language', $lang_code);

                $post_ids = get_posts([
                    'post_type'              => $post_types,
                    'post_status'            => 'publish',
                    'posts_per_page'         => -1,
                    'fields'                 => 'ids',
                    'suppress_filters'       => false,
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
            }
        } finally {
            if ($orig_lang) {
                do_action('wpml_switch_language', $orig_lang);
            }
        }

        return $urls;
    }

    // =========================================================================
    // TRANSLATEPRESS
    // =========================================================================

    private function get_translatepress_settings() {
        if (class_exists('TRP_Translate_Press') && method_exists('TRP_Translate_Press', 'get_trp_instance')) {
            $trp = TRP_Translate_Press::get_trp_instance();
            if ($trp && method_exists($trp, 'get_component')) {
                $settings_component = $trp->get_component('settings');
                if ($settings_component && method_exists($settings_component, 'get_settings')) {
                    $settings = $settings_component->get_settings();
                    if (is_array($settings)) {
                        return $settings;
                    }
                }
            }
        }

        $opt = get_option('trp_settings', []);
        return is_array($opt) ? $opt : [];
    }

    private function discover_translatepress_urls(array $post_types, array $taxonomies) {
        $base_urls = [home_url('/')];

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
                $base_urls[] = $permalink;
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
                        $base_urls[] = $term_link;
                    }
                }
            }
        }

        return $this->expand_translatepress_urls($base_urls);
    }

    /**
     * Expand base URLs into all TranslatePress published languages.
     *
     * @param string[] $base_urls Base URLs in default language.
     * @return string[]
     */
    private function expand_translatepress_urls(array $base_urls) {
        $settings     = $this->get_translatepress_settings();
        $publish_list = is_array($settings['publish-languages'] ?? null) ? $settings['publish-languages'] : [];
        $default_lang = (string) ($settings['default-language'] ?? '');
        $url_slugs    = is_array($settings['url-slugs'] ?? null) ? $settings['url-slugs'] : [];
        $add_subdir   = (($settings['add-subdirectory-to-default-language'] ?? 'no') === 'yes');

        if (empty($publish_list)) {
            return $base_urls;
        }

        $url_converter = null;
        if (class_exists('TRP_Translate_Press') && method_exists('TRP_Translate_Press', 'get_trp_instance')) {
            $trp = TRP_Translate_Press::get_trp_instance();
            if ($trp && method_exists($trp, 'get_component')) {
                $conv = $trp->get_component('url_converter');
                if ($conv && method_exists($conv, 'get_url_for_language')) {
                    $url_converter = $conv;
                }
            }
        }

        $home_url = rtrim(home_url('/'), '/');
        $expanded = [];

        foreach ($base_urls as $url) {
            if (!is_string($url) || $url === '') {
                continue;
            }

            $expanded[] = $url;

            foreach ($publish_list as $lang_code) {
                if ($url_converter) {
                    $converted = $url_converter->get_url_for_language($lang_code, $url, '');
                    if (is_string($converted) && $converted !== '') {
                        $expanded[] = $converted;
                    }
                    continue;
                }

                // Fallback prefix builder if url_converter is unavailable.
                if ($lang_code === $default_lang && !$add_subdir) {
                    continue;
                }
                $slug = trim((string) ($url_slugs[$lang_code] ?? ''), '/');
                if ($slug === '') {
                    continue;
                }

                $rel = ltrim(str_replace($home_url, '', $url), '/');
                $expanded[] = $home_url . '/' . $slug . '/' . $rel;
            }
        }

        return $expanded;
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * Deduplicate URLs and warn if query-string language URLs (?lang=...) are detected.
     *
     * @param string[] $urls Raw discovered URLs.
     * @return string[]
     */
    private function sanitize_discovered_urls(array $urls) {
        $clean          = [];
        $warned_query   = false;

        foreach ($urls as $url) {
            if (!is_string($url) || trim($url) === '') {
                continue;
            }
            $url = trim($url);

            if (strpos($url, '?lang=') !== false || strpos($url, '&lang=') !== false) {
                if (!$warned_query) {
                    $this->log(
                        'warning',
                        'Detected query-string language URL (?lang=...). Static hosting requires directory URL mode (/en/, /id/) in your multilingual plugin settings.'
                    );
                    $warned_query = true;
                }
                continue;
            }

            $clean[] = $url;
        }

        return array_values(array_unique($clean));
    }
}
