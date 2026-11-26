<?php
/**
 * Plugin header template.
 *
 * @param string $subtitle_text Subtitle text to display next to the plugin name.
 * @param string $dashboard_url URL for the Dashboard menu link.
 * @param string $settings_url  URL for the Settings menu link.
 */

defined('ABSPATH') || exit;
?>

<style>
/* Hide WordPress admin notices inside our plugin pages — we relocate them below the header */
#wappress-settings-root > .notice,
#wappress-settings-root > .updated,
#wappress-settings-root > .error,
.wrap > .notice:not(#wappress-relocated-notices *),
.wrap > .updated:not(#wappress-relocated-notices *),
.wrap > .error:not(#wappress-relocated-notices *) {
    display: none !important;
}
</style>

<header class="bg-white border-b border-slate-200 sticky top-0 z-10">
    <div class="max-w-7xl mx-auto px-6 py-5 flex items-center justify-between gap-4 z-50">
        <div class="w-full flex items-center justify-between gap-3">
            <img src="<?php echo esc_url(WAPPRESS_PLUGIN_URL . 'assets/icon.svg'); ?>" class="w-48" alt="WapPress">
            <div class="text-xs">
                <div class="inline-flex items-center gap-2">
                    <span class="inline-flex items-center rounded bg-gray-100/60 px-2 py-1 font-medium text-gray-500">
                        Version <?php echo esc_html(WAPPRESS_VERSION); ?>
                    </span>
                </div>
            </div>
        </div>
    </div>
</header>

<!-- Placeholder: WordPress notices will be moved here (below header) via JS -->
<div id="wappress-relocated-notices" class="max-w-7xl mx-auto px-6 pt-4"></div>

<script>
(function () {
    function relocateNotices() {
        var target = document.getElementById('wappress-relocated-notices');
        if (!target) return;
        var selectors = [
            '.wrap > .notice',
            '.wrap > .updated',
            '.wrap > .error',
            '.wrap > .update-nag'
        ];
        selectors.forEach(function (sel) {
            document.querySelectorAll(sel).forEach(function (el) {
                if (target.contains(el)) return;
                el.style.display = '';
                target.appendChild(el);
            });
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', relocateNotices);
    } else {
        relocateNotices();
    }
    window.addEventListener('load', relocateNotices);
})();
</script>
