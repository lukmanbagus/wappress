<?php
/**
 * WapPress Optimizer
 *
 * Provides all static site performance & asset optimization features:
 * - HTML Minification
 * - Async CSS Loading
 * - Google Fonts Optimization
 * - Defer JavaScript
 * - Cookie Consent Banner & Third-party Script Gating
 * - YouTube Lazy Loading
 * - CLS Optimization
 * - Cloudflare _headers Cache-Control Rules
 * - Custom Asset Paths
 * - External Asset Caching
 */

defined('ABSPATH') || exit;

class WapPress_Optimizer {

    /** @var string Export directory path */
    private $export_dir;

    /** @var string Plugin directory path */
    private $plugin_dir;

    /** @var callable Deploy log callback */
    private $log_callback;

    /**
     * Allowed static asset extensions for custom asset copying.
     *
     * @var string[]
     */
    private static $allowed_custom_extensions = [
        'css', 'js', 'mjs', 'json', 'xml', 'xsl', 'xslt', 'svg',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'bmp', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'mp4', 'webm', 'ogg', 'mp3', 'wav', 'aac',
        'pdf', 'txt', 'map', 'webmanifest',
    ];

    /**
     * @param string   $export_dir   Path to export directory.
     * @param string   $plugin_dir   Path to plugin directory.
     * @param callable $log_callback Callback for logging: function($type, $message).
     */
    public function __construct($export_dir, $plugin_dir, $log_callback) {
        $this->export_dir   = $this->normalize_dir_path($export_dir);
        $this->plugin_dir   = $this->normalize_dir_path($plugin_dir);
        $this->log_callback = $log_callback;
    }

    /**
     * Update export directory at runtime.
     *
     * @param string $export_dir Export directory path.
     */
    public function set_export_dir($export_dir) {
        $this->export_dir = $this->normalize_dir_path($export_dir);
    }

    /**
     * Cross-platform path normalizer (Windows, macOS, Linux).
     *
     * @param string $path File or directory path.
     * @return string
     */
    private function normalize_dir_path($path) {
        $path = (string) $path;
        if (function_exists('wp_normalize_path')) {
            $path = wp_normalize_path($path);
        } else {
            $path = str_replace('\\', '/', $path);
            $path = preg_replace('|(?<=.)/+|', '/', $path);
        }
        return rtrim($path, '/');
    }

    private function log($type, $message) {
        if (is_callable($this->log_callback)) {
            call_user_func($this->log_callback, $type, $message);
        }
    }

    // =========================================================================
    // MINIFY HTML
    // =========================================================================

    /**
     * Minify HTML content if minification is enabled.
     *
     * @param string $html HTML content.
     * @return string
     */
    public function minify_html($html) {
        if (!get_option('wappress_minify_html_enabled', 1)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        $preserved        = [];
        $counter          = 0;
        $placeholder_base = '<!--WAPPRESS_PRESERVE_%d-->';

        $preserve_patterns = [
            '/<pre[^>]*>.*?<\/pre>/is',
            '/<code[^>]*>.*?<\/code>/is',
            '/<script[^>]*>.*?<\/script>/is',
            '/<style[^>]*>.*?<\/style>/is',
            '/<textarea[^>]*>.*?<\/textarea>/is',
            '/<svg[^>]*>.*?<\/svg>/is',
            '/<!--\[if[^\]]*\]>.*?<!\[endif\]-->/is',
            '/<!--\[if[^\]]*\]>.*?-->/is',
        ];

        foreach ($preserve_patterns as $pattern) {
            $html = preg_replace_callback($pattern, function ($matches) use (&$preserved, &$counter, $placeholder_base) {
                $placeholder               = sprintf($placeholder_base, $counter);
                $preserved[$placeholder]   = $matches[0];
                $counter++;
                return $placeholder;
            }, $html);
        }

        $html = preg_replace('/<!--(?!WAPPRESS_PRESERVE_)(?!\[if)[^>]*-->/s', '', $html);
        $html = preg_replace('/[ \t]+/', ' ', $html);

        $block_tags = 'html|head|body|meta|link|title|base|div|p|h[1-6]|ul|ol|li|dl|dt|dd|table|thead|tbody|tfoot|tr|th|td|header|footer|main|section|article|aside|nav|figure|figcaption|form|fieldset|legend|hr|br|blockquote|address';

        $html = preg_replace('/\s+(<(?:' . $block_tags . ')[\s>])/i', '$1', $html);
        $html = preg_replace('/(<\/(?:' . $block_tags . ')>)\s+/i', '$1', $html);
        $html = preg_replace('/\n\s*/', ' ', $html);
        $html = preg_replace('/\r\s*/', ' ', $html);
        $html = preg_replace('/  +/', ' ', $html);
        $html = preg_replace('/(<\/(?:' . $block_tags . ')>)\s+(<(?:' . $block_tags . ')[\s>])/i', '$1$2', $html);
        $html = preg_replace('/(<(?:' . $block_tags . ')[^>]*>)\s+/i', '$1', $html);
        $html = preg_replace('/\s+(<\/(?:' . $block_tags . ')>)/i', '$1', $html);

        foreach ($preserved as $placeholder => $content) {
            $html = str_replace($placeholder, $content, $html);
        }

        return trim($html);
    }

    // =========================================================================
    // ASYNC CSS
    // =========================================================================

    /**
     * Optimize CSS loading by converting stylesheets to async loading.
     *
     * @param string $html HTML content.
     * @return string
     */
    public function optimize_async_css($html) {
        if (!get_option('wappress_async_css_enabled', 0)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        $pattern = '/<link([^>]*?)rel=["\']stylesheet["\']([^>]*?)>/is';

        $html = preg_replace_callback($pattern, function ($matches) {
            $before_rel = $matches[1];
            $after_rel  = $matches[2];
            $full_tag   = $matches[0];

            // Skip print-only or already-async stylesheets.
            if (preg_match('/media=["\'](?!all|screen)[^"\']*[\'"]/i', $full_tag)) {
                return $full_tag;
            }

            if (stripos($full_tag, 'onload=') !== false || strpos($full_tag, 'data-no-async') !== false) {
                return $full_tag;
            }

            $before_rel = preg_replace('/\s*media=["\'][^"\']*[\'"]/i', '', $before_rel);
            $after_rel  = preg_replace('/\s*media=["\'][^"\']*[\'"]/i', '', $after_rel);

            $async_link = '<link' . $before_rel . 'rel="stylesheet"' . $after_rel . ' media="print" onload="this.media=\'all\'">';
            $noscript   = '<noscript>' . $full_tag . '</noscript>';

            return $async_link . $noscript;
        }, $html);

        $preload_pattern     = '/<link[^>]*href=["\']([^"\']+\.css[^"\']*)["\'][^>]*rel=["\']stylesheet["\'][^>]*>/is';
        $preload_pattern_alt = '/<link[^>]*rel=["\']stylesheet["\'][^>]*href=["\']([^"\']+\.css[^"\']*)["\'][^>]*>/is';

        $preload_tags = [];

        preg_match_all($preload_pattern, $html, $matches1);
        preg_match_all($preload_pattern_alt, $html, $matches2);

        $css_urls = array_unique(array_merge($matches1[1] ?? [], $matches2[1] ?? []));

        foreach ($css_urls as $css_url) {
            if (strpos($css_url, '//') === 0 || strpos($css_url, 'http') === 0) {
                continue;
            }
            $preload_tags[] = '<link rel="preload" href="' . esc_attr($css_url) . '" as="style">';
        }

        if (!empty($preload_tags)) {
            $preload_html = implode("\n", $preload_tags) . "\n";
            $html         = preg_replace('/(<head[^>]*>)/i', '$1' . "\n" . $preload_html, $html, 1);
        }

        return $html;
    }

    // =========================================================================
    // GOOGLE FONTS OPTIMIZE
    // =========================================================================

    /**
     * Ensure Google Fonts URLs include display=swap before external caching.
     *
     * @param string $html HTML content.
     * @return string
     */
    public function add_google_fonts_display_swap($html) {
        if (!get_option('wappress_google_fonts_enabled', 1)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        if (!preg_match('#https?://fonts\.googleapis\.com#i', $html)) {
            return $html;
        }

        return preg_replace_callback(
            '/(href=["\']https?:\/\/[^"\']*fonts\.googleapis\.com\/css2?\?[^"\']*)/i',
            function ($matches) {
                $url = $matches[1];
                if (strpos($url, 'display=') !== false) {
                    return $url;
                }
                return $url . '&amp;display=swap';
            },
            $html
        );
    }

    /**
     * Optimize remaining external Google Fonts links with preconnect, preload & async loading.
     *
     * @param string $html HTML content.
     * @return string
     */
    public function optimize_google_fonts($html) {
        if (!get_option('wappress_google_fonts_enabled', 1)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        $has_google_fonts = (
            (bool) preg_match('#https?://fonts\.googleapis\.com#i', $html) ||
            (bool) preg_match('#https?://fonts\.gstatic\.com#i', $html)
        );

        if (!$has_google_fonts) {
            return $html;
        }

        $preconnect = '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
            . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';

        if (
            strpos($html, 'rel="preconnect"') === false ||
            strpos($html, 'href="https://fonts.googleapis.com"') === false
        ) {
            $html = preg_replace('/(<head[^>]*>)/i', '$1' . "\n" . $preconnect, $html, 1);
        }

        $html = $this->add_google_fonts_display_swap($html);

        $html = preg_replace_callback(
            '/<link([^>]*href=["\']https?:\/\/[^"\']*fonts\.googleapis\.com[^"\']*["\'][^>]*)>/is',
            function ($matches) {
                $attrs    = $matches[1];
                $full_tag = $matches[0];

                if (
                    strpos($attrs, 'rel="preload"') !== false ||
                    strpos($attrs, "rel='preload'") !== false ||
                    strpos($attrs, 'rel="preconnect"') !== false ||
                    strpos($attrs, "rel='preconnect'") !== false ||
                    strpos($attrs, 'media="print"') !== false ||
                    strpos($attrs, "media='print'") !== false
                ) {
                    return $full_tag;
                }

                preg_match('/href=["\']([^"\']+)["\']/', $attrs, $href_match);
                if (empty($href_match[1])) {
                    return $full_tag;
                }
                $href = $href_match[1];

                $preload    = '<link rel="preload" href="' . esc_attr($href) . '" as="style">';
                // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- exported static HTML output
                $async_link = '<link rel="stylesheet" href="' . esc_attr($href) . '" media="print" onload="this.media=\'all\'">';
                $noscript   = '<noscript>' . $full_tag . '</noscript>';

                return $preload . "\n" . $async_link . "\n" . $noscript;
            },
            $html
        );

        return $html;
    }

    // =========================================================================
    // DEFER JAVASCRIPT
    // =========================================================================

    /**
     * Add defer attribute to external script tags.
     *
     * @param string $html HTML content.
     * @return string
     */
    public function optimize_defer_js($html) {
        if (!get_option('wappress_defer_js_enabled', 0)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        return preg_replace_callback(
            '/<script([^>]*src=["\'][^"\']+["\'][^>]*)>/is',
            function ($matches) {
                $attrs    = $matches[1];
                $full_tag = $matches[0];

                if (preg_match('/\b(defer|async)\b/i', $attrs)) {
                    return $full_tag;
                }
                if (preg_match('/type=["\'](?!(?:text\/javascript|application\/javascript))[^"\']+[\'"]/i', $attrs)) {
                    return $full_tag;
                }
                if (strpos($attrs, 'data-no-defer') !== false) {
                    return $full_tag;
                }

                return '<script' . $attrs . ' defer>';
            },
            $html
        );
    }

    // =========================================================================
    // COOKIE CONSENT
    // =========================================================================

    /**
     * Inject cookie consent banner and gate third-party scripts.
     *
     * @param string $html HTML content.
     * @return string
     */
    public function inject_cookie_consent($html) {
        if (!get_option('wappress_cookie_consent_enabled', 0)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        $third_party_domains = [
            'googletagmanager.com',
            'google-analytics.com',
            'analytics.google.com',
            'connect.facebook.net',
            'facebook.net/signals',
            'hotjar.com',
            'intercom.io',
            'doubleclick.net',
            'platform.twitter.com',
            'disqus.com',
            'bat.bing.com',
        ];

        $html = preg_replace_callback(
            '/<script([^>]*src=["\']([^"\']+)["\'][^>]*)>/is',
            function ($matches) use ($third_party_domains) {
                $attrs    = $matches[1];
                $src      = $matches[2];
                $full_tag = $matches[0];

                if (strpos($attrs, 'data-cookieconsent') !== false) {
                    return $full_tag;
                }

                $is_third_party = false;
                foreach ($third_party_domains as $domain) {
                    if (strpos($src, $domain) !== false) {
                        $is_third_party = true;
                        break;
                    }
                }

                if (!$is_third_party) {
                    return $full_tag;
                }

                $new_attrs  = preg_replace('/\bsrc=["\'][^"\']*[\'"]/i', 'data-src="' . esc_attr($src) . '"', $attrs);
                $new_attrs  = preg_replace('/\btype=["\'][^"\']*[\'"]/i', '', $new_attrs);
                $new_attrs .= ' type="text/plain" data-cookieconsent="analytics"';

                return '<script' . $new_attrs . '>';
            },
            $html
        );

        $consent_html = $this->get_cookie_consent_html();
        $html         = preg_replace('/<\/body>/i', $consent_html . '</body>', $html, 1);

        return $html;
    }

    /**
     * Returns the cookie consent banner HTML + inline script.
     *
     * @return string
     */
    public function get_cookie_consent_html() {
        return '<div id="wappress-cookie-banner" style="position:fixed;bottom:0;left:0;right:0;background:#1f2937;color:#fff;padding:16px 24px;z-index:99999;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;box-shadow:0 -4px 24px rgba(0,0,0,.2);">'
            . '<p style="margin:0;font-size:14px;line-height:1.5;flex:1;min-width:200px;">Kami menggunakan cookie untuk meningkatkan pengalaman Anda. Dengan melanjutkan, Anda menyetujui penggunaan cookie termasuk analitik pihak ketiga.</p>'
            . '<div style="display:flex;gap:8px;flex-shrink:0;">'
            . '<button onclick="wappressConsent(false)" style="padding:8px 16px;background:transparent;border:1px solid rgba(255,255,255,.4);color:#fff;border-radius:6px;cursor:pointer;font-size:13px;">Tolak</button>'
            . '<button onclick="wappressConsent(true)" style="padding:8px 16px;background:#07A3FF;border:none;color:#fff;border-radius:6px;cursor:pointer;font-size:13px;font-weight:700;">Terima</button>'
            . '</div></div>'
            . '<script>'
            . '(function(){'
            . 'function wappressLoadConsentScripts(){document.querySelectorAll(\'script[data-cookieconsent][type="text/plain"]\').forEach(function(el){var s=document.createElement(\'script\');if(el.dataset.src)s.src=el.dataset.src;s.async=true;el.parentNode.insertBefore(s,el.nextSibling);});}'
            . 'window.wappressConsent=function(ok){localStorage.setItem(\'wappress_cookie_consent\',ok?\'1\':\'0\');document.getElementById(\'wappress-cookie-banner\').style.display=\'none\';if(ok)wappressLoadConsentScripts();};'
            . 'var c=localStorage.getItem(\'wappress_cookie_consent\');'
            . 'if(c===\'1\'){document.getElementById(\'wappress-cookie-banner\').style.display=\'none\';wappressLoadConsentScripts();}'
            . 'else if(c===\'0\'){document.getElementById(\'wappress-cookie-banner\').style.display=\'none\';}'
            . '})();'
            . '</script>';
    }

    // =========================================================================
    // YOUTUBE LAZY LOAD
    // =========================================================================

    /**
     * Replace YouTube iframes with click-to-play thumbnails.
     *
     * @param string   $html              HTML content.
     * @param callable $fetch_external_cb Callback: function($url) to fetch external asset.
     * @param callable $export_path_cb    Callback: function($url) to get export path.
     * @return string
     */
    public function optimize_youtube_embeds($html, $fetch_external_cb = null, $export_path_cb = null) {
        if (!get_option('wappress_youtube_lazy_enabled', 0)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        return preg_replace_callback(
            '/<iframe([^>]*)\bsrc=["\']([^"\']*(?:youtube\.com\/embed|youtube-nocookie\.com\/embed|youtu\.be)[^"\']*)["\']([^>]*)><\/iframe>/is',
            function ($matches) use ($fetch_external_cb, $export_path_cb) {
                $before_src = $matches[1];
                $src        = $matches[2];
                $after_src  = $matches[3];

                if (!preg_match('#(?:embed|v)[/=]([a-zA-Z0-9_-]{11})#', $src, $vid_match)) {
                    return $matches[0];
                }
                $video_id = $vid_match[1];

                $width  = 560;
                $height = 315;
                if (preg_match('/\bwidth=["\']?(\d+)["\']?/i', $before_src . $after_src, $wm)) {
                    $width = (int) $wm[1];
                }
                if (preg_match('/\bheight=["\']?(\d+)["\']?/i', $before_src . $after_src, $hm)) {
                    $height = (int) $hm[1];
                }

                $ratio_pct = ($width > 0 && $height > 0) ? round(($height / $width) * 100, 4) : 56.25;
                $thumb_url = "https://img.youtube.com/vi/{$video_id}/hqdefault.jpg";

                $thumb_src = esc_url($thumb_url);
                if (is_callable($export_path_cb) && is_callable($fetch_external_cb)) {
                    $local_thumb_path = call_user_func($export_path_cb, $thumb_url);
                    if ($local_thumb_path && call_user_func($fetch_external_cb, $thumb_url)) {
                        $thumb_src = '/' . ltrim($local_thumb_path, '/');
                    }
                }

                $safe_src   = esc_url($src);
                $video_id_e = esc_attr($video_id);
                $uid        = 'wappress-yt-' . $video_id_e . '-' . substr(md5($src), 0, 6);

                return '<div id="' . $uid . '" class="wappress-yt-wrap" style="position:relative;display:block;width:100%;padding-bottom:' . $ratio_pct . '%;background:#000;cursor:pointer;overflow:hidden;" onclick="(function(el){var f=document.createElement(' . "'iframe'" . ');f.src=' . "'" . $safe_src . "'" . ';f.width=' . "'100%'" . ';f.height=' . "'100%'" . ';f.style=' . "'position:absolute;top:0;left:0;width:100%;height:100%;border:0'" . ';f.allow=' . "'accelerometer;autoplay;clipboard-write;encrypted-media;gyroscope;picture-in-picture'" . ';f.allowFullscreen=true;el.innerHTML=' . "''" . ';el.style.cursor=' . "'default'" . ';el.appendChild(f);})(this)">' . "\n"
                    . '  <img src="' . $thumb_src . '" alt="YouTube video" loading="lazy" style="position:absolute;top:0;left:0;width:100%;height:100%;object-fit:cover;">' . "\n"
                    . '  <button type="button" aria-label="Play video" style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:rgba(255,0,0,.9);border:none;border-radius:50%;width:68px;height:68px;cursor:pointer;display:flex;align-items:center;justify-content:center;">' . "\n"
                    . '    <svg viewBox="0 0 24 24" width="30" height="30" fill="#fff"><polygon points="9,6 20,12 9,18"/></svg>' . "\n"
                    . '  </button>' . "\n"
                    . '</div>';
            },
            $html
        );
    }

    // =========================================================================
    // OPTIMIZE CLS
    // =========================================================================

    /**
     * Optimize Cumulative Layout Shift (CLS).
     *
     * @param string $html HTML content.
     * @return string
     */
    public function optimize_cls($html) {
        if (!get_option('wappress_cls_optimize_enabled', 1)) {
            return $html;
        }

        if (!is_string($html) || trim($html) === '') {
            return $html;
        }

        // 1. Add aspect-ratio / height:auto to img tags.
        $html = preg_replace_callback(
            '/<img([^>]*)>/is',
            function ($matches) {
                $attrs = $matches[1];

                $has_width  = (bool) preg_match('/\bwidth=["\']?(\d+)/i', $attrs, $wm);
                $has_height = (bool) preg_match('/\bheight=["\']?(\d+)/i', $attrs, $hm);

                if ($has_width && $has_height) {
                    $w = (int) $wm[1];
                    $h = (int) $hm[1];

                    if ($w > 0 && $h > 0) {
                        if (preg_match('/\bstyle=["\']([^"\']*)["\']/', $attrs, $sm)) {
                            $existing_style = $sm[1];
                            if (strpos($existing_style, 'aspect-ratio') === false) {
                                $new_style = rtrim($existing_style, '; ') . ";aspect-ratio:{$w}/{$h};height:auto";
                                $attrs     = str_replace($sm[0], 'style="' . $new_style . '"', $attrs);
                            }
                        } else {
                            $attrs .= " style=\"aspect-ratio:{$w}/{$h};height:auto\"";
                        }
                    }

                    return '<img' . $attrs . '>';
                }

                if (strpos($attrs, 'data-cls-fixed') === false) {
                    $attrs .= ' data-cls-fixed="1"';
                    if (preg_match('/\bstyle=["\']([^"\']*)["\']/', $attrs, $sm)) {
                        $existing_style = $sm[1];
                        if (strpos($existing_style, 'height') === false) {
                            $new_style = rtrim($existing_style, '; ') . ';height:auto';
                            $attrs     = str_replace($sm[0], 'style="' . $new_style . '"', $attrs);
                        }
                    } else {
                        $attrs .= ' style="height:auto"';
                    }
                }

                return '<img' . $attrs . '>';
            },
            $html
        );

        // 2. Wrap iframe/video elements while preserving inner child tags (e.g. <source>, <track>).
        $html = preg_replace_callback(
            '/<(iframe|video)([^>]*)>(.*?)<\/\1>/is',
            function ($matches) {
                $tag   = strtolower($matches[1]);
                $attrs = $matches[2];
                $inner = $matches[3];
                $full  = $matches[0];

                if (strpos($attrs, 'wappress-yt-wrap') !== false || strpos($attrs, 'data-cls-wrapped') !== false) {
                    return $full;
                }

                if (preg_match('/position\s*:\s*absolute/i', $attrs)) {
                    return $full;
                }

                $width  = 0;
                $height = 0;
                if (preg_match('/\bwidth=["\']?(\d+)/i', $attrs, $wm)) {
                    $width = (int) $wm[1];
                }
                if (preg_match('/\bheight=["\']?(\d+)/i', $attrs, $hm)) {
                    $height = (int) $hm[1];
                }

                $ratio_pct = ($width > 0 && $height > 0) ? round(($height / $width) * 100, 4) : 56.25;

                if (preg_match('/\bstyle=["\']([^"\']*)["\']/', $attrs, $sm)) {
                    $new_style = rtrim($sm[1], '; ') . ';position:absolute;top:0;left:0;width:100%;height:100%;border:0';
                    $attrs     = str_replace($sm[0], 'style="' . $new_style . '"', $attrs);
                } else {
                    $attrs .= ' style="position:absolute;top:0;left:0;width:100%;height:100%;border:0"';
                }

                $attrs .= ' data-cls-wrapped="1"';

                return '<div style="position:relative;width:100%;padding-bottom:' . $ratio_pct . '%;overflow:hidden;">'
                    . '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>'
                    . '</div>';
            },
            $html
        );

        // 3. Ensure font-display: swap on inline @font-face declarations.
        $html = preg_replace_callback(
            '/@font-face\s*\{([^}]*)\}/is',
            function ($matches) {
                $block = $matches[1];
                if (stripos($block, 'font-display') === false) {
                    $block = rtrim($block) . "\nfont-display:swap;";
                }
                return '@font-face {' . $block . '}';
            },
            $html
        );

        // 4. Global CSS fix.
        $cls_style = '<style id="wappress-cls-fix">img{height:auto}iframe,video{max-width:100%}</style>';
        if (strpos($html, 'id="wappress-cls-fix"') === false) {
            $html = preg_replace('/<\/head>/i', $cls_style . '</head>', $html, 1);
        }

        return $html;
    }

    // =========================================================================
    // CACHE & SEO HEADERS FILE
    // =========================================================================

    /**
     * Build Cloudflare _headers rules that send X-Robots-Tag: noindex, nofollow
     * exclusively on *.workers.dev URLs without affecting custom domains.
     *
     * @return string
     */
    public static function get_workers_dev_noindex_headers() {
        return '# Prevent search engine indexing on *.workers.dev URLs (protects custom domain SEO)' . "\n"
            . 'https://:project.:subdomain.workers.dev/*' . "\n"
            . '  X-Robots-Tag: noindex, nofollow' . "\n"
            . "\n"
            . 'https://:worker.workers.dev/*' . "\n"
            . '  X-Robots-Tag: noindex, nofollow' . "\n";
    }

    /**
     * Build the full Cloudflare _headers content based on current plugin settings.
     *
     * @return string Empty string when both cache headers and workers.dev noindex are disabled.
     */
    public static function build_headers_content() {
        $cache_enabled   = (bool) get_option('wappress_cache_headers_enabled', 1);
        $noindex_workers = (bool) get_option('wappress_noindex_workers_dev', 1);

        if (!$cache_enabled && !$noindex_workers) {
            return '';
        }

        $sections = [];

        if ($noindex_workers) {
            $sections[] = rtrim(self::get_workers_dev_noindex_headers());
        }

        if ($cache_enabled) {
            $sections[] = '# HTML pages — revalidate every 60 seconds, allow stale for up to 24h while revalidating' . "\n"
                . '/*.html' . "\n"
                . '  Cache-Control: public, max-age=60, stale-while-revalidate=86400' . "\n"
                . "\n"
                . '/' . "\n"
                . '  Cache-Control: public, max-age=60, stale-while-revalidate=86400' . "\n"
                . "\n"
                . '# JavaScript — 1 year' . "\n"
                . '/*.js' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . "\n"
                . '# CSS — 1 year' . "\n"
                . '/*.css' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . "\n"
                . '# Images — 1 year' . "\n"
                . '/*.jpg' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '/*.jpeg' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '/*.png' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '/*.gif' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '/*.webp' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '/*.avif' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '/*.svg' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '/*.ico' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . "\n"
                . '# Fonts — 1 year + CORS' . "\n"
                . '/*.woff' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '  Access-Control-Allow-Origin: *' . "\n"
                . '/*.woff2' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '  Access-Control-Allow-Origin: *' . "\n"
                . '/*.ttf' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '  Access-Control-Allow-Origin: *' . "\n"
                . '/*.otf' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '  Access-Control-Allow-Origin: *' . "\n"
                . '/*.eot' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '  Access-Control-Allow-Origin: *' . "\n"
                . "\n"
                . '# Cached external assets — 1 year' . "\n"
                . '/external-assets/*' . "\n"
                . '  Cache-Control: public, max-age=31536000, immutable' . "\n"
                . '  Access-Control-Allow-Origin: *' . "\n"
                . "\n"
                . '# JSON/XML data files — 1 hour' . "\n"
                . '/*.json' . "\n"
                . '  Cache-Control: public, max-age=3600' . "\n"
                . '/*.xml' . "\n"
                . '  Cache-Control: public, max-age=3600';
        }

        return implode("\n\n", $sections) . "\n";
    }

    /**
     * Generate Cloudflare _headers file with Cache-Control and/or *.workers.dev noindex rules.
     *
     * @return bool
     */
    public function export_headers_file() {
        $cache_enabled   = (bool) get_option('wappress_cache_headers_enabled', 1);
        $noindex_workers = (bool) get_option('wappress_noindex_workers_dev', 1);
        $path            = $this->export_dir . '/_headers';
        $rules           = self::build_headers_content();

        if ($rules === '') {
            if (file_exists($path)) {
                wp_delete_file($path);
            }
            return false;
        }

        if (file_put_contents($path, $rules) === false) {
            $this->log('warning', 'Failed to write _headers file');
            return false;
        }

        $features = [];
        if ($noindex_workers) {
            $features[] = '*.workers.dev X-Robots-Tag: noindex, nofollow';
        }
        if ($cache_enabled) {
            $features[] = 'Cache-Control rules for static assets';
        }

        $this->log('success', 'Created: _headers (' . implode(' + ', $features) . ')');
        return true;
    }

    // =========================================================================
    // CUSTOM ASSET PATHS
    // =========================================================================

    /**
     * Get sanitized custom asset paths from settings.
     *
     * @return string[]
     */
    public function get_custom_asset_paths() {
        $custom_assets = get_option('wappress_custom_asset_paths', '');
        if (!is_string($custom_assets) || trim($custom_assets) === '') {
            return [];
        }

        $paths = [];
        $lines = preg_split('/\r\n|\r|\n/', $custom_assets) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }
            $line = ltrim(str_replace('\\', '/', $line), '/');
            if ($line === '' || strpos($line, '..') !== false || strpos($line, "\0") !== false) {
                continue;
            }
            $paths[] = $line;
        }

        return array_unique($paths);
    }

    /**
     * Safely copy a user-defined custom asset path to the export directory.
     * Prevents directory traversal and blocks non-asset files (e.g. PHP, env).
     *
     * @param string $relative_path Relative path under wp-content/ or wp-includes/.
     * @return bool
     */
    public function copy_custom_asset_path($relative_path) {
        $relative_path = ltrim(str_replace('\\', '/', (string) $relative_path), '/');

        if ($relative_path === '' || strpos($relative_path, '..') !== false || strpos($relative_path, "\0") !== false) {
            $this->log('warning', 'Blocked unsafe custom asset path: ' . $relative_path);
            return false;
        }

        $extension = strtolower(pathinfo($relative_path, PATHINFO_EXTENSION));
        if ($extension === '' || !in_array($extension, self::$allowed_custom_extensions, true)) {
            $this->log('warning', 'Blocked disallowed custom asset extension: ' . $relative_path);
            return false;
        }

        $local_file = null;
        if (preg_match('/^wp-content\/plugins\/(.+)$/', $relative_path, $matches)) {
            $local_file = WP_PLUGIN_DIR . '/' . $matches[1];
        } elseif (preg_match('/^wp-content\/themes\/(.+)$/', $relative_path, $matches)) {
            $local_file = WP_CONTENT_DIR . '/themes/' . $matches[1];
        } elseif (preg_match('/^wp-includes\/(.+)$/', $relative_path, $matches)) {
            $local_file = ABSPATH . 'wp-includes/' . $matches[1];
        } elseif (preg_match('/^wp-content\/uploads\/(.+)$/', $relative_path, $matches)) {
            $local_file = WP_CONTENT_DIR . '/uploads/' . $matches[1];
        } elseif (preg_match('/^wp-content\/(.+)$/', $relative_path, $matches)) {
            $local_file = WP_CONTENT_DIR . '/' . $matches[1];
        }

        if (!$local_file || !is_file($local_file)) {
            $this->log('warning', 'Custom asset not found: ' . $relative_path);
            return false;
        }

        $real_abspath = realpath(ABSPATH);
        $real_source  = realpath($local_file);
        if (!$real_abspath || !$real_source) {
            $this->log('warning', 'Blocked custom asset outside WordPress directory: ' . $relative_path);
            return false;
        }

        $norm_abspath = $this->normalize_dir_path($real_abspath) . '/';
        $norm_source  = $this->normalize_dir_path($real_source);
        $is_windows   = (PHP_OS_FAMILY === 'Windows');
        $inside_wp    = $is_windows
            ? (stripos($norm_source, $norm_abspath) === 0)
            : (strpos($norm_source, $norm_abspath) === 0);

        if (!$inside_wp) {
            $this->log('warning', 'Blocked custom asset outside WordPress directory: ' . $relative_path);
            return false;
        }

        $save_path = $this->export_dir . '/' . $relative_path;
        if (file_exists($save_path)) {
            $this->log('info', 'Custom asset already exists, skipping: ' . $relative_path);
            return true;
        }

        $save_dir = dirname($save_path);
        if (!is_dir($save_dir) && !wp_mkdir_p($save_dir)) {
            $this->log('warning', 'Failed to create directory for custom asset: ' . $save_dir);
            return false;
        }

        if (copy($real_source, $save_path)) {
            $this->log('success', 'Copied custom asset: ' . $relative_path);
            return true;
        }

        $this->log('warning', 'Failed to copy custom asset: ' . $relative_path);
        return false;
    }

    // =========================================================================
    // EXTERNAL ASSET CACHE
    // =========================================================================

    /**
     * Get list of allowed external domains for caching.
     *
     * @return string[]
     */
    public function get_external_cache_domains() {
        $default_domains = [
            'fonts.googleapis.com',
            'fonts.gstatic.com',
            'cdnjs.cloudflare.com',
            'cdn.jsdelivr.net',
            'unpkg.com',
            'ajax.googleapis.com',
            'code.jquery.com',
            'stackpath.bootstrapcdn.com',
            'maxcdn.bootstrapcdn.com',
            'use.fontawesome.com',
            'kit.fontawesome.com',
            'pro.fontawesome.com',
            'cdn.tailwindcss.com',
            'img.youtube.com',
            'static.cloudflareinsights.com',
        ];

        $custom_domains = get_option('wappress_external_cache_domains', '');
        if (is_string($custom_domains) && trim($custom_domains) !== '') {
            $custom_list     = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $custom_domains) ?: []));
            $default_domains = array_merge($default_domains, $custom_list);
        }

        return array_unique($default_domains);
    }

    /**
     * Check if external URL is from an allowed domain for caching.
     *
     * @param string $url External URL.
     * @return bool
     */
    public function is_allowed_external_domain($url) {
        if (!get_option('wappress_external_cache_enabled', 1)) {
            return false;
        }

        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        $host = strtolower($host);

        foreach ($this->get_external_cache_domains() as $domain) {
            $domain = strtolower(trim($domain));
            if ($domain === '') {
                continue;
            }
            if ($host === $domain || substr($host, -strlen($domain) - 1) === '.' . $domain) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get cache directory for external assets.
     *
     * @return string
     */
    public function get_external_asset_cache_dir() {
        $upload_dir = wp_upload_dir();
        $cache_dir  = $this->normalize_dir_path($upload_dir['basedir']) . '/wappress-cache/external-assets';

        if (!is_dir($cache_dir)) {
            wp_mkdir_p($cache_dir);
        }

        return $cache_dir;
    }

    /**
     * Resolve cache file extension for an external URL.
     *
     * @param string $url External URL.
     * @return string
     */
    private function get_cache_extension_for_url($url) {
        $path      = (string) wp_parse_url($url, PHP_URL_PATH);
        $host      = (string) wp_parse_url($url, PHP_URL_HOST);
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        if ($extension === '') {
            if (strpos($host, 'fonts.googleapis.com') !== false || strpos($path, 'css') !== false) {
                return 'css';
            }
            return 'txt';
        }

        return $extension;
    }

    /**
     * Get cached external asset path if fresh.
     *
     * @param string $url External URL.
     * @return string|false
     */
    public function get_cached_external_asset($url) {
        $cache_dir  = $this->get_external_asset_cache_dir();
        $cache_file = $cache_dir . '/' . md5($url) . '.' . $this->get_cache_extension_for_url($url);

        if (file_exists($cache_file)) {
            $cache_time   = filemtime($cache_file);
            $cache_expiry = apply_filters('wappress_external_cache_expiry', DAY_IN_SECONDS);

            if ((time() - $cache_time) < $cache_expiry) {
                return $cache_file;
            }
        }

        return false;
    }

    /**
     * Cache external asset locally.
     *
     * @param string $url     External URL.
     * @param string $content File content.
     * @return string|false
     */
    public function cache_external_asset($url, $content) {
        $cache_dir  = $this->get_external_asset_cache_dir();
        $cache_file = $cache_dir . '/' . md5($url) . '.' . $this->get_cache_extension_for_url($url);

        if (file_put_contents($cache_file, $content) !== false) {
            return $cache_file;
        }

        return false;
    }

    /**
     * Fetch external asset with local caching.
     *
     * @param string $url External URL.
     * @return array|false
     */
    public function fetch_external_asset_with_cache($url) {
        $cached_path = $this->get_cached_external_asset($url);
        if ($cached_path) {
            $content = file_get_contents($cached_path);
            if ($content !== false) {
                $this->log('info', 'Using cached external asset: ' . basename($cached_path));
                return [
                    'content'    => $content,
                    'path'       => $cached_path,
                    'from_cache' => true,
                ];
            }
        }

        $this->log('info', "Fetching external asset: {$url}");

        $response = wp_remote_get($url, [
            'timeout'     => 30,
            'sslverify'   => true,
            'user-agent'  => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            'redirection' => 5,
        ]);

        if (is_wp_error($response)) {
            $this->log('warning', 'Failed to fetch external asset: ' . $response->get_error_message());
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $this->log('warning', "External asset returned HTTP {$status_code}: {$url}");
            return false;
        }

        $content = wp_remote_retrieve_body($response);
        if ($content === '') {
            $this->log('warning', "External asset returned empty content: {$url}");
            return false;
        }

        $cached_path = $this->cache_external_asset($url, $content);
        if ($cached_path) {
            $this->log('success', 'Cached external asset: ' . basename($cached_path));
        }

        return [
            'content'    => $content,
            'path'       => $cached_path,
            'from_cache' => false,
        ];
    }

    /**
     * Fetch and export external asset to export directory.
     *
     * @param string   $url            External URL.
     * @param callable $process_css_cb Callback: function($css, $url) => ['css'=>..., 'assets'=>[...]].
     * @param callable $fetch_asset_cb Callback: function($url).
     * @return bool
     */
    public function fetch_external_asset($url, $process_css_cb = null, $fetch_asset_cb = null) {
        $export_path = $this->get_export_path_for_external_url($url);

        if (!$export_path) {
            $this->log('warning', "Could not resolve export path for external: {$url}");
            return false;
        }

        $dest_path = $this->export_dir . '/' . $export_path;

        $dir = dirname($dest_path);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        if (file_exists($dest_path)) {
            $this->log('info', "External asset already exists: {$export_path}");
            return true;
        }

        $result = $this->fetch_external_asset_with_cache($url);
        if (!$result || empty($result['content'])) {
            return false;
        }

        $content   = $result['content'];
        $extension = strtolower(pathinfo($export_path, PATHINFO_EXTENSION));

        if ($extension === 'css' && is_callable($process_css_cb)) {
            $processed = call_user_func($process_css_cb, $content, $url);
            $content   = isset($processed['css']) ? (string) $processed['css'] : $content;

            if (isset($processed['assets']) && is_array($processed['assets']) && is_callable($fetch_asset_cb)) {
                foreach ($processed['assets'] as $asset_url) {
                    if (is_string($asset_url) && $asset_url !== '') {
                        call_user_func($fetch_asset_cb, $asset_url);
                    }
                }
            }
        }

        if (@file_put_contents($dest_path, $content) === false) {
            $this->log('error', "Failed to write external asset: {$export_path}");
            return false;
        }

        $this->log('success', "External asset saved: {$export_path}");
        return true;
    }

    /**
     * Get export path for an external URL.
     *
     * @param string $url External URL.
     * @return string|false
     */
    public function get_export_path_for_external_url($url) {
        $parsed = wp_parse_url($url);
        if (!$parsed || empty($parsed['host'])) {
            return false;
        }

        $host  = $parsed['host'];
        $path  = isset($parsed['path']) ? $parsed['path'] : '/';
        $query = isset($parsed['query']) ? $parsed['query'] : '';

        $path = ltrim($path, '/');
        if ($path === '') {
            $path = 'index';
        }

        $ext       = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $path_base = $ext !== '' ? substr($path, 0, -(strlen($ext) + 1)) : $path;

        if ($ext === '') {
            if (strpos($host, 'fonts.googleapis.com') !== false || strpos($path, 'css') !== false) {
                $ext = 'css';
            }
        }

        $query_suffix = $query !== '' ? ('-' . substr(md5($query), 0, 8)) : '';
        $filename     = $path_base . $query_suffix . ($ext !== '' ? '.' . $ext : '');

        return 'external-assets/' . $host . '/' . $filename;
    }
}
