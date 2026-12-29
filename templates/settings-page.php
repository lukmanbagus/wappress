<?php
defined('ABSPATH') || exit;

$wappress_cf                 = WapPress::get_instance()->cloudflare();
$wappress_setup_completed    = get_option('wappress_setup_completed') ? 1 : 0;
$wappress_account_id         = (string) get_option('wappress_cloudflare_account_id', '');
$wappress_project            = (string) get_option('wappress_cloudflare_project', '');
$wappress_custom_domain      = (string) get_option('wappress_custom_domain', '');
$wappress_preview_host       = $wappress_cf->get_preview_host();
$wappress_preview_url        = $wappress_cf->get_preview_url();

$wappress_not_found_type     = get_option('wappress_not_found_target_type', '404');
$wappress_not_found_type     = is_string($wappress_not_found_type) ? $wappress_not_found_type : '404';
$wappress_not_found_page_id  = intval(get_option('wappress_not_found_target_page_id', 0));
$wappress_auto_deploy_enabled = get_option('wappress_auto_deploy_enabled', 0) ? 1 : 0;

$wappress_settings_nav = [
    ['id' => 'section-config',         'label' => 'Configuration',          'icon' => 'settings'],
    ['id' => 'section-token',          'label' => 'Token',                  'icon' => 'key'],
    ['id' => 'section-auto-deploy',    'label' => 'Auto Deploy',            'icon' => 'sync'],
    ['id' => 'section-r2-storage',     'label' => 'Cloudflare R2 (Images)', 'icon' => 'photo_library'],
    ['id' => 'section-mcp-server',     'label' => 'MCP Server (AI)',        'icon' => 'smart_toy'],
    ['id' => 'section-static-forms',   'label' => 'Static Forms',         'icon' => 'mail'],
    ['id' => 'section-not-found',      'label' => 'Not Found Redirect',   'icon' => 'error_outline'],
    ['id' => 'section-workers-seo',    'label' => 'Workers.dev SEO',      'icon' => 'visibility_off'],
    ['id' => 'section-minify',         'label' => 'Minify HTML',          'icon' => 'compress'],
    ['id' => 'section-async-css',      'label' => 'Async CSS',            'icon' => 'style'],
    ['id' => 'section-google-fonts',   'label' => 'Google Fonts',         'icon' => 'font_download'],
    ['id' => 'section-defer-js',       'label' => 'Defer JavaScript',     'icon' => 'javascript'],
    ['id' => 'section-cookie-consent', 'label' => 'Cookie Consent',       'icon' => 'cookie'],
    ['id' => 'section-youtube',        'label' => 'YouTube Lazy Load',    'icon' => 'play_circle'],
    ['id' => 'section-cls',            'label' => 'Optimize CLS',         'icon' => 'format_size'],
    ['id' => 'section-cache-headers',  'label' => 'Cache Headers',        'icon' => 'speed'],
    ['id' => 'section-custom-assets',  'label' => 'Custom Assets',        'icon' => 'folder_open'],
    ['id' => 'section-ext-cache',      'label' => 'External Asset Cache', 'icon' => 'cloud_download'],
];
?>

<style>
#wappress-settings-nav a {
    border-left: 3px solid transparent;
    box-shadow: none !important;
    transition: all 0.15s;
}
#wappress-settings-nav a.wappress-nav-active {
    background: rgba(7, 163, 255, 0.12);
    color: #07A3FF;
    font-weight: 700;
    border-left-color: #07A3FF;
}
#wappress-settings-root select,
#wappress-settings-root input[type="text"],
#wappress-settings-root input[type="email"],
#wappress-settings-root input[type="url"],
#wappress-settings-root input[type="password"] {
    width: 100% !important;
    max-width: none !important;
    box-sizing: border-box;
}
</style>

<div class="wrap" id="wappress-settings-root">
    <div class="bg-[#f6f7f9] font-sans text-slate-900 min-h-screen -mx-5 -mt-2">
        <?php wappress_render_plugin_header('Settings'); ?>

        <div class="max-w-7xl mx-auto px-6 py-8 flex gap-8 items-start">

            <!-- SIDEBAR NAV -->
            <aside id="wappress-settings-nav" class="hidden lg:block w-56 shrink-0 sticky top-28 self-start">
                <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden py-2">
                    <?php foreach ($wappress_settings_nav as $wappress_item) : ?>
                    <a href="#<?php echo esc_attr($wappress_item['id']); ?>"
                       data-section="<?php echo esc_attr($wappress_item['id']); ?>"
                       class="flex items-center gap-2 px-4 py-2.5 text-xs text-slate-600 hover:bg-slate-50 hover:text-[#07A3FF] transition-colors">
                        <span class="material-symbols-outlined text-base leading-none"><?php echo esc_html($wappress_item['icon']); ?></span>
                        <span class="flex-1"><?php echo esc_html($wappress_item['label']); ?></span>
                    </a>
                    <?php endforeach; ?>
                    <div class="mx-4 my-2 border-t border-slate-100"></div>
                    <div class="px-4 py-2">
                        <button type="submit" form="wappress-settings-form"
                                class="w-full px-4 py-2.5 rounded-lg bg-[#07A3FF] text-white font-bold text-xs hover:bg-[#068FE0] transition-all flex items-center justify-center gap-1.5">
                            <span class="material-symbols-outlined text-sm">save</span>
                            Save All
                        </button>
                    </div>
                </div>
            </aside>

            <!-- MAIN CONTENT -->
            <div class="flex-1 min-w-0 space-y-8">

                <!-- NOTE BANNER -->
                <div class="rounded-2xl border border-[#07A3FF] bg-[#07A3FF]/10 px-6 py-5 text-[#07A3FF]">
                    <div class="font-bold mb-1">Note</div>
                    <div class="text-sm text-[#07A3FF]/80">
                        This plugin uses an automatic setup wizard for Cloudflare Workers configuration. Most settings are configured automatically during the initial setup.
                        To fully reset configuration, open the <a class="text-[#07A3FF] font-semibold hover:underline" href="<?php echo esc_url(admin_url('admin.php?page=wappress')); ?>">Dashboard</a> and click "Reset &amp; Disconnect".
                    </div>
                </div>

                <!-- ALL SETTINGS — single form -->
                <form method="post" id="wappress-settings-form">
                    <?php wp_nonce_field('wappress_all_settings_nonce'); ?>
                    <input type="hidden" name="wappress_save_all_settings" value="1">
                    <div class="space-y-8">

                    <!-- CURRENT CONFIGURATION -->
                    <section id="section-config" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Current Configuration</h3>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <tbody>
                                    <tr class="border-b border-slate-100">
                                        <td class="py-3 font-semibold text-slate-500 w-1/3">Cloudflare Account ID</td>
                                        <td class="py-3 text-slate-800 font-mono text-xs"><?php echo esc_html($wappress_account_id !== '' ? (substr($wappress_account_id, 0, 8) . '...') : '-'); ?></td>
                                    </tr>
                                    <tr class="border-b border-slate-100">
                                        <td class="py-3 font-semibold text-slate-500">Cloudflare Worker</td>
                                        <td class="py-3 text-slate-800">
                                            <?php if ($wappress_preview_url !== '') : ?>
                                                <a class="text-[#07A3FF] font-semibold hover:underline" href="<?php echo esc_url($wappress_preview_url); ?>" target="_blank" rel="noreferrer noopener"><?php echo esc_html($wappress_preview_host); ?></a>
                                            <?php else : ?>-<?php endif; ?>
                                        </td>
                                    </tr>
                                    <tr class="border-b border-slate-100">
                                        <td class="py-3 font-semibold text-slate-500">Custom Domain</td>
                                        <td class="py-3 text-slate-800">
                                            <?php if ($wappress_custom_domain !== '') : ?>
                                                <a class="text-[#07A3FF] font-semibold hover:underline" href="<?php echo esc_url('https://' . $wappress_custom_domain); ?>" target="_blank" rel="noreferrer noopener"><?php echo esc_html($wappress_custom_domain); ?></a>
                                            <?php else : ?>-<?php endif; ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="py-3 font-semibold text-slate-500">Setup Completed</td>
                                        <td class="py-3"><?php echo esc_html($wappress_setup_completed ? 'Yes' : 'No'); ?></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- TOKEN STATUS -->
                    <section id="section-token" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold mb-3">Token Status</h3>
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <div class="flex-none">
                                <svg class="w-8 h-8 text-[#f38020]" viewBox="0 0 24 24" fill="currentColor"><path d="M16.5088 16.8447c.1475-.5068.0908-.9707-.1553-1.2863-.2246-.2871-.5765-.4404-1.0098-.4619l-8.6914-.0786a.1876.1876 0 01-.1602-.0903.2894.2894 0 01-.0361-.1831c.0283-.0996.1204-.1757.2205-.1815l8.7904-.0787c.9903-.0518 2.0633-.8718 2.4314-1.8936l.4687-1.2863a.3845.3845 0 00.0244-.2198c-.3989-2.7877-2.7905-4.911-5.6826-4.911-2.5558 0-4.7217 1.6851-5.4524 4.0106-.4867-.3646-1.1049-.5765-1.7843-.5382-1.2359.0787-2.2302 1.0856-2.296 2.3254-.0189.3522.0273.6918.1182 1.0071-1.5189.0127-2.7401 1.2522-2.7401 2.789 0 .1471.0119.2908.0283.4345a.206.206 0 00.2001.1757h15.0056c.0983 0 .1931-.0631.2198-.1553l.2638-.7178c.0521-.1402.0483-.2929-.0035-.4321a.5073.5073 0 00-.3957-.2602z"/><path d="M19.4058 13.7467l-.3544-.9666c-.0908-.2488-.3117-.4177-.5765-.4177h-.1589c-.2166 0-.4091.1388-.4786.3512l-.0394.1188c-.1475.5069-.0908.9707.1553 1.2863.2246.2871.5765.4404 1.0097.4619l.3545.0315c.0981-.0031.1869-.0601.2237-.1553l.2638-.7178c.0521-.1402.0483-.2929-.0035-.4321a.5073.5073 0 00-.3957-.2602z"/></svg>
                            </div>
                            <div class="w-full flex items-center justify-between gap-3">
                                <div>
                                    <div class="text-xs font-bold uppercase tracking-widest text-slate-400">Cloudflare Token</div>
                                    <div class="text-sm font-semibold text-slate-800"><?php echo esc_html(get_option('wappress_cloudflare_token') ? 'Configured (stored securely)' : 'Not configured'); ?></div>
                                </div>
                                <button type="button" class="wappress-change-token-btn px-4 py-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 transition-colors font-semibold" data-token-type="cloudflare">Change</button>
                            </div>
                        </div>
                        <p class="text-xs text-slate-500 mt-4">Tokens are stored in the WordPress database. Tokens are not displayed for security reasons.</p>
                    </section>

                    <!-- AUTO DEPLOY -->
                    <section id="section-auto-deploy" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Auto Deploy</h3>
                        <p class="text-sm text-slate-500 mb-6">If enabled, every update to a published post/page/custom post type triggers export and push automatically.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_auto_deploy_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked($wappress_auto_deploy_enabled, 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable Auto Deploy</span>
                                <span class="block text-xs text-slate-500 mt-1">Default is manual deploy via "Push to Live".</span>
                            </span>
                        </label>
                    </section>

                    <?php
                    $wappress_r2_status          = WapPress::get_instance()->r2()->get_status_summary();
                    $wappress_r2_enabled         = $wappress_r2_status['enabled'] ? 1 : 0;
                    $wappress_r2_bucket          = (string) $wappress_r2_status['bucket'];
                    $wappress_r2_auth_mode       = (string) $wappress_r2_status['auth_mode'];
                    $wappress_r2_key_prefix      = (string) $wappress_r2_status['key_prefix'];
                    $wappress_r2_all_uploads     = $wappress_r2_status['include_all_uploads'] ? 1 : 0;
                    $wappress_r2_has_secret      = trim((string) get_option('wappress_r2_secret_access_key', '')) !== '';
                    $wappress_r2_access_key      = (string) get_option('wappress_r2_access_key_id', '');
                    $wappress_r2_default_bucket  = sanitize_title(get_option('wappress_cloudflare_project', 'wappress-site')) . '-images';
                    ?>
                    <!-- CLOUDFLARE R2 IMAGE STORAGE -->
                    <section id="section-r2-storage" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Cloudflare R2 Image Storage</h3>
                        <p class="text-sm text-slate-500 mb-6">Separate all exported image assets (<code class="bg-slate-100 px-1 rounded">.jpg</code>, <code class="bg-slate-100 px-1 rounded">.png</code>, <code class="bg-slate-100 px-1 rounded">.webp</code>, <code class="bg-slate-100 px-1 rounded">.avif</code>, <code class="bg-slate-100 px-1 rounded">.svg</code>, <code class="bg-slate-100 px-1 rounded">.gif</code>, <code class="bg-slate-100 px-1 rounded">.ico</code>) into a <strong>Cloudflare R2</strong> bucket while keeping <strong>exact same public URLs</strong> (e.g. <code class="bg-slate-100 px-1 rounded">/wp-content/uploads/...</code>) via Worker R2 binding and Edge Cache.</p>

                        <div class="space-y-5">
                            <?php if ($wappress_r2_enabled && $wappress_r2_bucket !== '') : ?>
                                <?php if ($wappress_r2_status['needs_migration']) : ?>
                                <div class="bg-amber-50 border border-amber-200 rounded-lg p-4">
                                    <p class="text-sm text-amber-800">
                                        <span class="font-bold">Initial R2 Migration Pending:</span>
                                        Save your settings, then go to <a class="text-amber-900 font-semibold underline" href="<?php echo esc_url(admin_url('admin.php?page=wappress')); ?>">Dashboard → Push to Live</a>.
                                        WapPress will upload all existing images to R2 <strong>first</strong> before updating the Worker so zero images are ever lost during migration.
                                    </p>
                                </div>
                                <?php else : ?>
                                <div class="bg-sky-50 border border-sky-200 rounded-lg p-4">
                                    <p class="text-sm text-sky-800">
                                        <span class="font-bold">R2 Active &amp; Synced:</span>
                                        Bucket <code class="bg-sky-100 px-1 rounded"><?php echo esc_html($wappress_r2_bucket); ?></code>
                                        — <strong><?php echo esc_html((string) $wappress_r2_status['synced_count']); ?></strong> image(s) served at original URLs<?php if (!empty($wappress_r2_status['last_sync_at'])) : ?> (last synced <?php echo esc_html(human_time_diff((int) $wappress_r2_status['last_sync_at'], time())); ?> ago)<?php endif; ?>.
                                    </p>
                                </div>
                                <?php endif; ?>
                            <?php endif; ?>

                            <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                                <input type="checkbox" name="wappress_r2_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked($wappress_r2_enabled, 1); ?>>
                                <span class="flex-1">
                                    <span class="block font-semibold text-slate-800">Enable Cloudflare R2 for Image Assets</span>
                                    <span class="block text-xs text-slate-500 mt-1">HTML, CSS, JS, and fonts stay on Cloudflare Workers Static Assets; images are stored in R2 (up to 300 MB/file, unlimited count) and served seamlessly at their original URLs.</span>
                                </span>
                            </label>

                            <!-- R2 Bucket Name + Quick Actions -->
                            <div>
                                <label for="wappress_r2_bucket" class="block text-xs font-bold text-slate-700 mb-2">Cloudflare R2 Bucket Name</label>
                                <div class="flex flex-col sm:flex-row gap-2">
                                    <input type="text" name="wappress_r2_bucket" id="wappress_r2_bucket"
                                           value="<?php echo esc_attr($wappress_r2_bucket); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !font-mono !leading-tight"
                                           placeholder="<?php echo esc_attr($wappress_r2_default_bucket); ?>">
                                    <button type="button" id="wappress-r2-load-buckets-btn"
                                            class="px-4 py-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs transition-colors inline-flex items-center justify-center gap-1.5 shrink-0">
                                        <span class="material-symbols-outlined text-sm">folder_open</span>
                                        Load Buckets
                                    </button>
                                    <button type="button" id="wappress-r2-create-bucket-btn"
                                            class="px-4 py-2.5 rounded-lg bg-[#07A3FF] text-white font-bold text-xs hover:bg-[#068FE0] transition-colors inline-flex items-center justify-center gap-1.5 shrink-0">
                                        <span class="material-symbols-outlined text-sm">add</span>
                                        Create Bucket
                                    </button>
                                </div>
                                <div id="wappress-r2-buckets-list" class="hidden mt-2 max-h-48 overflow-y-auto rounded-lg border border-slate-200 bg-white divide-y divide-slate-100"></div>
                                <p class="text-xs text-slate-500 mt-1">Lowercase letters, numbers, and hyphens only (3-63 chars). Use "Load Buckets" to pick an existing R2 bucket or "Create Bucket" to create one immediately.</p>
                            </div>

                            <!-- Auth Mode & Prefix -->
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label for="wappress_r2_auth_mode" class="block text-xs font-bold text-slate-700 mb-2">R2 Upload Authentication</label>
                                    <select name="wappress_r2_auth_mode" id="wappress_r2_auth_mode" class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight">
                                        <option value="api_token" <?php selected($wappress_r2_auth_mode, 'api_token'); ?>>Existing Cloudflare API Token (Default)</option>
                                        <option value="s3_keys" <?php selected($wappress_r2_auth_mode, 's3_keys'); ?>>R2 S3 API Credentials (Access Key + Secret)</option>
                                    </select>
                                    <p class="text-xs text-slate-500 mt-1">Default mode requires <code class="bg-slate-100 px-1 rounded">Account → Workers R2 Storage → Edit</code> on your Cloudflare token. S3 mode is ideal for large media libraries or bucket-scoped R2 tokens.</p>
                                </div>
                                <div>
                                    <label for="wappress_r2_key_prefix" class="block text-xs font-bold text-slate-700 mb-2">Object Key Prefix (Optional)</label>
                                    <input type="text" name="wappress_r2_key_prefix" id="wappress_r2_key_prefix"
                                           value="<?php echo esc_attr($wappress_r2_key_prefix); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !font-mono !leading-tight"
                                           placeholder="Leave empty for bucket root (e.g. mysite)">
                                    <p class="text-xs text-slate-500 mt-1">Optional folder prefix inside R2 if sharing one bucket across multiple sites. Public image URLs still stay unchanged.</p>
                                </div>
                            </div>

                            <!-- Optional S3 Credentials -->
                            <div id="wappress-r2-s3-fields" class="rounded-lg border border-slate-100 bg-slate-50 p-5 space-y-4 <?php echo $wappress_r2_auth_mode === 's3_keys' ? '' : 'hidden'; ?>">
                                <div>
                                    <div class="text-xs font-bold text-slate-700">R2 S3 API Credentials (AWS SigV4)</div>
                                    <p class="text-xs text-slate-500 mt-1">Create an R2 API Token with <strong>Object Read &amp; Write</strong> permission in Cloudflare Dashboard → R2 → Manage R2 API Tokens. These credentials are only used from WordPress to upload objects; the Worker reads via its native R2 binding.</p>
                                </div>
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label for="wappress_r2_access_key_id" class="block text-xs font-bold text-slate-700 mb-1">R2 Access Key ID</label>
                                        <input type="text" name="wappress_r2_access_key_id" id="wappress_r2_access_key_id"
                                               value="<?php echo esc_attr($wappress_r2_access_key); ?>"
                                               class="!w-full !rounded-lg !border !border-slate-200 !bg-white !px-3.5 !py-2.5 !text-sm !font-mono"
                                               placeholder="Access Key ID">
                                    </div>
                                    <div>
                                        <label for="wappress_r2_secret_access_key" class="block text-xs font-bold text-slate-700 mb-1">
                                            R2 Secret Access Key <?php if ($wappress_r2_has_secret) : ?><span class="text-emerald-600 font-semibold">(Configured)</span><?php endif; ?>
                                        </label>
                                        <input type="password" name="wappress_r2_secret_access_key" id="wappress_r2_secret_access_key" value="" autocomplete="new-password"
                                               class="!w-full !rounded-lg !border !border-slate-200 !bg-white !px-3.5 !py-2.5 !text-sm !font-mono"
                                               placeholder="<?php echo esc_attr($wappress_r2_has_secret ? 'Leave blank to keep existing secret' : 'Secret Access Key'); ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Migration Safety Option -->
                            <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                                <input type="checkbox" name="wappress_r2_include_all_uploads" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked($wappress_r2_all_uploads, 1); ?>>
                                <span class="flex-1">
                                    <span class="block font-semibold text-slate-800">Also sync all images from <code class="bg-slate-200 px-1 rounded">wp-content/uploads/</code> (Recommended for Migration)</span>
                                    <span class="block text-xs text-slate-500 mt-1">In addition to images referenced on exported pages, uploads any remaining Media Library images directly to R2 with SHA-256 deduplication so dynamically loaded or externally linked images never break.</span>
                                </span>
                            </label>

                            <!-- Safe Upgrade Explanation -->
                            <div class="bg-sky-50 border border-sky-200 rounded-lg p-4">
                                <p class="text-sm text-sky-800">
                                    <span class="font-bold">Safe Upgrade &amp; Zero Image Loss:</span>
                                    During every deploy, WapPress uploads all images to R2 <strong>before</strong> updating Cloudflare Workers Static Assets. If R2 upload fails, your live site stays untouched with its existing images. If Auto Deploy triggers before your first R2 sync completes, WapPress automatically runs a full export &amp; sync first. You can also turn R2 off anytime to move images back into Workers Static Assets.
                                </p>
                            </div>

                            <!-- Actions -->
                            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-2">
                                <p class="text-xs text-slate-500">Save settings first when changing auth mode or S3 keys, then verify your R2 connection.</p>
                                <div class="flex flex-wrap items-center gap-2 shrink-0">
                                    <button type="button" id="wappress-r2-test-btn" class="px-4 py-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs transition-colors inline-flex items-center gap-1.5">
                                        <span class="material-symbols-outlined text-sm">check_circle</span>
                                        Test R2 Connection
                                    </button>
                                    <button type="button" id="wappress-r2-reset-cache-btn" class="px-4 py-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs transition-colors inline-flex items-center gap-1.5">
                                        <span class="material-symbols-outlined text-sm">restart_alt</span>
                                        Reset Sync Cache
                                    </button>
                                </div>
                            </div>
                        </div>
                    </section>

                    <?php
                    $wappress_mcp_enabled      = WapPress_MCP::is_enabled() ? 1 : 0;
                    $wappress_mcp_endpoint     = WapPress_MCP::get_endpoint_url();
                    $wappress_mcp_has_token    = WapPress_MCP::has_token();
                    $wappress_mcp_masked_token = WapPress_MCP::get_masked_token();
                    $wappress_mcp_config_json  = wp_json_encode(
                        [
                            'mcpServers' => [
                                'wappress' => [
                                    'url'     => $wappress_mcp_endpoint,
                                    'headers' => [
                                        'Authorization' => 'Bearer YOUR_WAPPRESS_MCP_TOKEN',
                                    ],
                                ],
                            ],
                        ],
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                    );
                    $wappress_mcp_tools_list = [
                        'wappress_get_status',
                        'wappress_get_settings',
                        'wappress_update_settings',
                        'wappress_list_exportable_content',
                        'wappress_export_static',
                        'wappress_deploy',
                        'wappress_deploy_post',
                        'wappress_get_deploy_logs',
                        'wappress_list_cloudflare_projects',
                        'wappress_attach_custom_domain',
                        'wappress_test_form_email',
                        'wappress_get_headers_preview',
                    ];
                    ?>
                    <!-- MCP SERVER (AI AGENTS) -->
                    <section id="section-mcp-server" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">MCP Server (AI Agent Integration)</h3>
                        <p class="text-sm text-slate-500 mb-6">Expose a Streamable HTTP <strong>Model Context Protocol (MCP)</strong> server so AI agents (Claude, Cursor, Antigravity, VS Code, Windsurf) can inspect status, update settings, export static HTML, and deploy to Cloudflare Workers.</p>

                        <div class="space-y-5">
                            <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                                <input type="checkbox" name="wappress_mcp_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked($wappress_mcp_enabled, 1); ?>>
                                <span class="flex-1">
                                    <span class="block font-semibold text-slate-800">Enable WapPress MCP Server</span>
                                    <span class="block text-xs text-slate-500 mt-1">Activates the JSON-RPC 2.0 MCP endpoint. Supports both WapPress MCP Bearer Token and WordPress Administrator Application Passwords.</span>
                                </span>
                            </label>

                            <!-- Endpoint URL -->
                            <div>
                                <label for="wappress_mcp_endpoint" class="block text-xs font-bold text-slate-700 mb-2">MCP Endpoint URL (Streamable HTTP)</label>
                                <div class="flex flex-col sm:flex-row gap-2">
                                    <input type="text" id="wappress_mcp_endpoint" readonly value="<?php echo esc_attr($wappress_mcp_endpoint); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-xs !font-mono !leading-tight">
                                    <button type="button" class="wappress-copy-btn px-4 py-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs transition-colors inline-flex items-center justify-center gap-1.5 shrink-0" data-copy-target="#wappress_mcp_endpoint">
                                        <span class="material-symbols-outlined text-sm">content_copy</span>
                                        Copy URL
                                    </button>
                                </div>
                            </div>

                            <!-- Bearer Token Management -->
                            <div class="rounded-lg border border-slate-100 bg-slate-50 p-5 space-y-4">
                                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                    <div>
                                        <div class="text-xs font-bold uppercase tracking-widest text-slate-400">WapPress MCP Bearer Token</div>
                                        <div id="wappress-mcp-token-status" class="text-sm font-semibold text-slate-800 mt-1 font-mono">
                                            <?php echo esc_html($wappress_mcp_has_token ? $wappress_mcp_masked_token : 'Not generated'); ?>
                                        </div>
                                        <p class="text-xs text-slate-500 mt-1">Stored securely as a SHA-256 hash. You can also authenticate with a WordPress Administrator Application Password (HTTP Basic Auth).</p>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <button type="button" id="wappress-mcp-generate-token-btn"
                                                class="px-4 py-2.5 rounded-lg bg-[#07A3FF] text-white font-bold text-xs hover:bg-[#068FE0] transition-colors inline-flex items-center gap-1.5">
                                            <span class="material-symbols-outlined text-sm">key</span>
                                            <span id="wappress-mcp-generate-label"><?php echo esc_html($wappress_mcp_has_token ? 'Regenerate Token' : 'Generate Token'); ?></span>
                                        </button>
                                        <button type="button" id="wappress-mcp-revoke-token-btn"
                                                class="<?php echo $wappress_mcp_has_token ? '' : 'hidden'; ?> px-4 py-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 font-semibold text-xs transition-colors">
                                            Revoke
                                        </button>
                                    </div>
                                </div>

                                <!-- One-time revealed token -->
                                <div id="wappress-mcp-new-token-box" class="hidden rounded-lg border border-amber-200 bg-amber-50 p-4 space-y-2">
                                    <div class="text-xs font-bold text-amber-900">Copy your new MCP Bearer Token now — it will not be shown again:</div>
                                    <div class="flex flex-col sm:flex-row gap-2">
                                        <input type="text" id="wappress-mcp-new-token-input" readonly value=""
                                               class="!w-full !max-w-none !rounded-lg !border !border-amber-200 !bg-white !px-3.5 !py-2.5 !text-xs !font-mono">
                                        <button type="button" class="wappress-copy-btn px-4 py-2 rounded-lg border border-amber-200 bg-white hover:bg-amber-100 text-amber-900 font-semibold text-xs transition-colors inline-flex items-center justify-center gap-1.5 shrink-0" data-copy-target="#wappress-mcp-new-token-input">
                                            <span class="material-symbols-outlined text-sm">content_copy</span>
                                            Copy Token
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Client Config JSON Snippet -->
                            <div class="rounded-lg border border-slate-100 bg-slate-50 p-5 space-y-3">
                                <div class="flex items-center justify-between gap-3">
                                    <div class="text-xs font-bold text-slate-700">MCP Client Configuration (JSON)</div>
                                    <button type="button" class="wappress-copy-btn px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 font-semibold text-xs transition-colors inline-flex items-center gap-1.5" data-copy-target="#wappress-mcp-config-snippet">
                                        <span class="material-symbols-outlined text-sm">content_copy</span>
                                        Copy JSON
                                    </button>
                                </div>
                                <pre id="wappress-mcp-config-snippet" class="m-0 overflow-x-auto rounded-lg bg-slate-900 text-slate-100 p-4 text-xs font-mono leading-relaxed"><?php echo esc_html($wappress_mcp_config_json); ?></pre>
                                <p class="text-xs text-slate-500">Save Settings after enabling MCP Server. If your host strips the <code class="bg-slate-200 px-1 rounded">Authorization</code> header, you can send <code class="bg-slate-200 px-1 rounded">X-WapPress-Token</code> instead.</p>
                            </div>

                            <!-- Exposed Tools Summary -->
                            <div class="rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                                <div class="text-xs font-bold text-slate-700 mb-2">Available MCP Tools (<?php echo count($wappress_mcp_tools_list); ?>) + Resources (3) + Prompts (2):</div>
                                <div class="flex flex-wrap gap-2 text-xs font-mono">
                                    <?php foreach ($wappress_mcp_tools_list as $wappress_tool_name) : ?>
                                    <span class="bg-white px-2 py-1 rounded border border-slate-200 text-slate-700"><?php echo esc_html($wappress_tool_name); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </section>

                    <?php
                    $wappress_forms_enabled      = get_option('wappress_forms_enabled', 0) ? 1 : 0;
                    $wappress_forms_provider     = (string) get_option('wappress_forms_provider', 'resend');
                    $wappress_forms_has_key      = trim((string) get_option('wappress_forms_api_key', '')) !== '';
                    $wappress_forms_has_ts_sec   = trim((string) get_option('wappress_forms_turnstile_secret', '')) !== '';
                    $wappress_forms_mg_region    = (string) get_option('wappress_forms_mailgun_region', 'us');
                    ?>
                    <!-- STATIC FORMS (CLOUDFLARE WORKER) -->
                    <section id="section-static-forms" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Static Forms (Cloudflare Worker)</h3>
                        <p class="text-sm text-slate-500 mb-6">Process WordPress forms (Contact Form 7, WPForms, Elementor, Fluent Forms, Gravity Forms, or standard HTML forms) directly on your Cloudflare Worker via <code class="bg-slate-100 px-1 rounded">POST /_wappress/form</code> and deliver emails securely using an HTTP Email API.</p>

                        <div class="space-y-5">
                            <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                                <input type="checkbox" name="wappress_forms_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked($wappress_forms_enabled, 1); ?>>
                                <span class="flex-1">
                                    <span class="block font-semibold text-slate-800">Enable Static Form Handler</span>
                                    <span class="block text-xs text-slate-500 mt-1">Automatically intercepts eligible forms on exported pages, injects honeypot anti-spam protection, and routes submissions through your Cloudflare Worker.</span>
                                </span>
                            </label>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label for="wappress_forms_provider" class="block text-xs font-bold text-slate-700 mb-2">Email Provider</label>
                                    <select name="wappress_forms_provider" id="wappress_forms_provider" class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight">
                                        <option value="resend" <?php selected($wappress_forms_provider, 'resend'); ?>>Resend (Recommended)</option>
                                        <option value="brevo" <?php selected($wappress_forms_provider, 'brevo'); ?>>Brevo (Sendinblue)</option>
                                        <option value="mailgun" <?php selected($wappress_forms_provider, 'mailgun'); ?>>Mailgun</option>
                                        <option value="webhook" <?php selected($wappress_forms_provider, 'webhook'); ?>>Custom Webhook (JSON POST)</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="wappress_forms_api_key" class="block text-xs font-bold text-slate-700 mb-2">
                                        API Key <?php if ($wappress_forms_has_key) : ?><span class="text-emerald-600 font-semibold">(Configured)</span><?php endif; ?>
                                    </label>
                                    <input type="password" name="wappress_forms_api_key" id="wappress_forms_api_key" value="" autocomplete="new-password"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight"
                                           placeholder="<?php echo esc_attr($wappress_forms_has_key ? 'Leave blank to keep existing key' : 'Enter provider API key (stored as CF Worker secret)'); ?>">
                                </div>
                            </div>

                            <!-- Mailgun-specific fields -->
                            <div id="wappress-forms-mailgun-fields" class="grid grid-cols-1 md:grid-cols-2 gap-4 <?php echo $wappress_forms_provider === 'mailgun' ? '' : 'hidden'; ?>">
                                <div>
                                    <label for="wappress_forms_mailgun_domain" class="block text-xs font-bold text-slate-700 mb-2">Mailgun Domain</label>
                                    <input type="text" name="wappress_forms_mailgun_domain" id="wappress_forms_mailgun_domain"
                                           value="<?php echo esc_attr((string) get_option('wappress_forms_mailgun_domain', '')); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight"
                                           placeholder="mg.example.com">
                                </div>
                                <div>
                                    <label for="wappress_forms_mailgun_region" class="block text-xs font-bold text-slate-700 mb-2">Mailgun Region</label>
                                    <select name="wappress_forms_mailgun_region" id="wappress_forms_mailgun_region" class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight">
                                        <option value="us" <?php selected($wappress_forms_mg_region, 'us'); ?>>US (api.mailgun.net)</option>
                                        <option value="eu" <?php selected($wappress_forms_mg_region, 'eu'); ?>>EU (api.eu.mailgun.net)</option>
                                    </select>
                                </div>
                            </div>

                            <!-- Webhook-specific field -->
                            <div id="wappress-forms-webhook-fields" class="<?php echo $wappress_forms_provider === 'webhook' ? '' : 'hidden'; ?>">
                                <label for="wappress_forms_webhook_url" class="block text-xs font-bold text-slate-700 mb-2">Webhook Endpoint URL</label>
                                <input type="url" name="wappress_forms_webhook_url" id="wappress_forms_webhook_url"
                                       value="<?php echo esc_attr((string) get_option('wappress_forms_webhook_url', '')); ?>"
                                       class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight"
                                       placeholder="https://hooks.example.com/form">
                                <p class="text-xs text-slate-500 mt-1">Optional: If API Key is set, it will be sent as <code class="bg-slate-100 px-1 rounded">Authorization: Bearer &lt;key&gt;</code>.</p>
                            </div>

                            <!-- Email delivery fields -->
                            <div id="wappress-forms-email-fields" class="grid grid-cols-1 md:grid-cols-2 gap-4 <?php echo $wappress_forms_provider === 'webhook' ? 'hidden' : ''; ?>">
                                <div>
                                    <label for="wappress_forms_to_email" class="block text-xs font-bold text-slate-700 mb-2">Recipient Email (To)</label>
                                    <input type="text" name="wappress_forms_to_email" id="wappress_forms_to_email"
                                           value="<?php echo esc_attr((string) get_option('wappress_forms_to_email', get_option('admin_email', ''))); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight"
                                           placeholder="admin@example.com">
                                    <p class="text-xs text-slate-500 mt-1">Separate multiple recipients with commas.</p>
                                </div>
                                <div>
                                    <label for="wappress_forms_from_email" class="block text-xs font-bold text-slate-700 mb-2">Sender Email (From)</label>
                                    <input type="email" name="wappress_forms_from_email" id="wappress_forms_from_email"
                                           value="<?php echo esc_attr((string) get_option('wappress_forms_from_email', '')); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight"
                                           placeholder="noreply@yourdomain.com">
                                    <p class="text-xs text-slate-500 mt-1">Must use a domain verified in your email provider.</p>
                                </div>
                                <div>
                                    <label for="wappress_forms_from_name" class="block text-xs font-bold text-slate-700 mb-2">Sender Name</label>
                                    <input type="text" name="wappress_forms_from_name" id="wappress_forms_from_name"
                                           value="<?php echo esc_attr((string) get_option('wappress_forms_from_name', get_bloginfo('name'))); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight"
                                           placeholder="My Website">
                                </div>
                                <div>
                                    <label for="wappress_forms_subject" class="block text-xs font-bold text-slate-700 mb-2">Email Subject</label>
                                    <input type="text" name="wappress_forms_subject" id="wappress_forms_subject"
                                           value="<?php echo esc_attr((string) get_option('wappress_forms_subject', 'New Form Submission')); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight"
                                           placeholder="New Form Submission">
                                </div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label for="wappress_forms_success_message" class="block text-xs font-bold text-slate-700 mb-2">Success Message</label>
                                    <input type="text" name="wappress_forms_success_message" id="wappress_forms_success_message"
                                           value="<?php echo esc_attr((string) get_option('wappress_forms_success_message', 'Thank you! Your message has been sent.')); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight">
                                </div>
                                <div>
                                    <label for="wappress_forms_error_message" class="block text-xs font-bold text-slate-700 mb-2">Error Message</label>
                                    <input type="text" name="wappress_forms_error_message" id="wappress_forms_error_message"
                                           value="<?php echo esc_attr((string) get_option('wappress_forms_error_message', 'Sorry, something went wrong. Please try again.')); ?>"
                                           class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight">
                                </div>
                            </div>

                            <!-- Optional Cloudflare Turnstile -->
                            <div class="rounded-lg border border-slate-100 bg-slate-50 p-5 space-y-4">
                                <div>
                                    <div class="text-xs font-bold text-slate-700">Anti-Spam Protection (Honeypot + Optional Cloudflare Turnstile)</div>
                                    <p class="text-xs text-slate-500 mt-1">A hidden honeypot field is always injected automatically. Optionally add Cloudflare Turnstile keys below for stronger bot protection.</p>
                                </div>
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label for="wappress_forms_turnstile_site_key" class="block text-xs font-bold text-slate-700 mb-1">Turnstile Site Key (Optional)</label>
                                        <input type="text" name="wappress_forms_turnstile_site_key" id="wappress_forms_turnstile_site_key"
                                               value="<?php echo esc_attr((string) get_option('wappress_forms_turnstile_site_key', '')); ?>"
                                               class="!w-full !rounded-lg !border !border-slate-200 !bg-white !px-3.5 !py-2.5 !text-sm"
                                               placeholder="0x4AAAAAAA...">
                                    </div>
                                    <div>
                                        <label for="wappress_forms_turnstile_secret" class="block text-xs font-bold text-slate-700 mb-1">
                                            Turnstile Secret Key <?php if ($wappress_forms_has_ts_sec) : ?><span class="text-emerald-600 font-semibold">(Configured)</span><?php endif; ?>
                                        </label>
                                        <input type="password" name="wappress_forms_turnstile_secret" id="wappress_forms_turnstile_secret" value="" autocomplete="new-password"
                                               class="!w-full !rounded-lg !border !border-slate-200 !bg-white !px-3.5 !py-2.5 !text-sm"
                                               placeholder="<?php echo esc_attr($wappress_forms_has_ts_sec ? 'Leave blank to keep existing secret' : '0x4AAAAAAA...'); ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Test Email Action -->
                            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-2">
                                <p class="text-xs text-slate-500">Save your settings first, then test your provider credentials before pushing to Cloudflare.</p>
                                <button type="button" id="wappress-test-form-email-btn" class="px-4 py-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs transition-colors inline-flex items-center gap-1.5 shrink-0">
                                    <span class="material-symbols-outlined text-sm">send</span>
                                    Send Test Email
                                </button>
                            </div>
                        </div>
                    </section>

                    <!-- NOT FOUND REDIRECT -->
                    <section id="section-not-found" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Not Found Redirect</h3>
                        <p class="text-sm text-slate-500 mb-6">Configure what to show when a visitor opens a URL that does not exist on your static site.</p>
                        <div class="space-y-5">
                            <div>
                                <label for="wappress_not_found_target_type" class="block text-xs font-bold text-slate-700 mb-2">Redirect Target</label>
                                <select name="wappress_not_found_target_type" id="wappress_not_found_target_type" class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight">
                                    <option value="404" <?php selected($wappress_not_found_type, '404'); ?>>404.html (theme 404 page)</option>
                                    <option value="home" <?php selected($wappress_not_found_type, 'home'); ?>>Home page</option>
                                    <option value="page" <?php selected($wappress_not_found_type, 'page'); ?>>Specific page</option>
                                </select>
                                <p class="text-xs text-slate-500 mt-2">Applied during deploy via 404.html and Cloudflare Worker routing (plus _redirects for compatibility).</p>
                            </div>
                            <div>
                                <label for="wappress_not_found_target_page_id" class="block text-xs font-bold text-slate-700 mb-2">Page</label>
                                <?php wp_dropdown_pages([
                                    'name'              => 'wappress_not_found_target_page_id',
                                    'id'                => 'wappress_not_found_target_page_id',
                                    'selected'          => absint($wappress_not_found_page_id),
                                    'show_option_none'  => '— Select a page —',
                                    'option_none_value' => '0',
                                    'post_status'       => 'publish',
                                    'class'             => '!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight',
                                ]); ?>
                                <p class="text-xs text-slate-500 mt-2">Used only when Redirect Target is set to Specific page.</p>
                            </div>
                        </div>
                    </section>

                    <!-- WORKERS.DEV SEO PROTECTION -->
                    <section id="section-workers-seo" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">SEO Protection (<code class="bg-slate-100 px-1 rounded text-base">*.workers.dev</code>)</h3>
                        <p class="text-sm text-slate-500 mb-6">Prevent search engines from indexing your default <code class="bg-slate-100 px-1 rounded">*.workers.dev</code> subdomain so it never competes with or duplicates your custom domain in search results.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_noindex_workers_dev" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_noindex_workers_dev', 1), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Add <code class="bg-slate-200 px-1 rounded">X-Robots-Tag: noindex, nofollow</code> on <code class="bg-slate-200 px-1 rounded">*.workers.dev</code></span>
                                <span class="block text-xs text-slate-500 mt-1">Applied at Cloudflare Edge via Static Assets <code class="bg-slate-200 px-1 rounded">_headers</code> config and Worker script fallback for all <code class="bg-slate-200 px-1 rounded">*.workers.dev</code> requests. Your custom domain remains 100% indexable.</span>
                            </span>
                        </label>
                        <div class="mt-4 bg-sky-50 border border-sky-200 rounded-lg p-4">
                            <p class="text-sm text-sky-800"><span class="font-bold">Why HTTP Header instead of robots.txt?</span> Google recommends using <code class="bg-sky-100 px-1 rounded">X-Robots-Tag: noindex</code> without blocking via <code class="bg-sky-100 px-1 rounded">robots.txt</code> so crawlers can read the directive and cleanly drop any previously indexed <code class="bg-sky-100 px-1 rounded">*.workers.dev</code> URLs.</p>
                        </div>
                    </section>

                    <!-- MINIFY HTML -->
                    <section id="section-minify" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Minify HTML</h3>
                        <p class="text-sm text-slate-500 mb-6">Reduce HTML file size by removing whitespace, comments, and unnecessary characters from exported pages.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_minify_html_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_minify_html_enabled', 1), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable HTML Minification</span>
                                <span class="block text-xs text-slate-500 mt-1">Removes comments, whitespace between tags, and compresses HTML output. Content inside &lt;pre&gt;, &lt;script&gt;, &lt;style&gt;, and &lt;textarea&gt; is preserved.</span>
                            </span>
                        </label>
                    </section>

                    <!-- ASYNC CSS -->
                    <section id="section-async-css" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Async CSS Loading</h3>
                        <p class="text-sm text-slate-500 mb-6">Reduce render-blocking CSS by loading stylesheets asynchronously. This can improve PageSpeed Insights score.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_async_css_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_async_css_enabled', 0), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable Async CSS Loading</span>
                                <span class="block text-xs text-slate-500 mt-1">Converts stylesheets to load asynchronously using <code class="bg-slate-200 px-1 rounded">media="print"</code> technique. Critical above-the-fold CSS is preserved.</span>
                            </span>
                        </label>
                        <div class="mt-4 bg-amber-50 border border-amber-200 rounded-lg p-4">
                            <p class="text-sm text-amber-800"><span class="font-bold">Warning:</span> This may cause a brief flash of unstyled content (FOUC) on slow connections. Test thoroughly before enabling in production.</p>
                        </div>
                    </section>

                    <!-- GOOGLE FONTS -->
                    <section id="section-google-fonts" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Optimize Google Fonts</h3>
                        <p class="text-sm text-slate-500 mb-6">Improve performance by optimizing Google Fonts loading. Adds preconnect hints and display=swap parameter.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_google_fonts_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_google_fonts_enabled', 1), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable Google Fonts Optimization</span>
                                <span class="block text-xs text-slate-500 mt-1">Adds <code class="bg-slate-200 px-1 rounded">preconnect</code> hints and <code class="bg-slate-200 px-1 rounded">display=swap</code> to prevent Flash of Invisible Text (FOIT).</span>
                            </span>
                        </label>
                        <div class="mt-4 bg-sky-50 border border-sky-200 rounded-lg p-4">
                            <p class="text-sm text-sky-800"><span class="font-bold">Tip:</span> For maximum performance, keep External Asset Cache enabled to self-host fonts on Cloudflare Edge.</p>
                        </div>
                    </section>

                    <!-- DEFER JAVASCRIPT -->
                    <section id="section-defer-js" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Defer JavaScript Loading</h3>
                        <p class="text-sm text-slate-500 mb-6">Add the <code class="bg-slate-100 px-1 rounded">defer</code> attribute to all external <code class="bg-slate-100 px-1 rounded">&lt;script&gt;</code> tags so they do not block page rendering.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_defer_js_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_defer_js_enabled', 0), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable Defer JavaScript</span>
                                <span class="block text-xs text-slate-500 mt-1">Adds <code class="bg-slate-200 px-1 rounded">defer</code> to all external scripts. Scripts already marked with <code class="bg-slate-200 px-1 rounded">async</code>, <code class="bg-slate-200 px-1 rounded">defer</code>, or <code class="bg-slate-200 px-1 rounded">data-no-defer</code> are skipped.</span>
                            </span>
                        </label>
                        <div class="mt-4 bg-sky-50 border border-sky-200 rounded-lg p-4">
                            <p class="text-sm text-sky-800"><span class="font-bold">Tip:</span> Add the <code class="bg-sky-100 px-1 rounded">data-no-defer</code> attribute to scripts that must execute before the page renders.</p>
                        </div>
                    </section>

                    <!-- COOKIE CONSENT -->
                    <section id="section-cookie-consent" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Cookie Consent (Third-party Cookies)</h3>
                        <p class="text-sm text-slate-500 mb-6">Show a cookie consent banner and defer loading of third-party scripts until the user gives consent.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_cookie_consent_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_cookie_consent_enabled', 0), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable Cookie Consent Banner</span>
                                <span class="block text-xs text-slate-500 mt-1">Injects a consent banner at the bottom of the page. Tracking scripts are only loaded after the visitor clicks "Terima". Consent is stored in <code class="bg-slate-200 px-1 rounded">localStorage</code>.</span>
                            </span>
                        </label>
                        <div class="mt-4 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <div class="text-xs font-bold text-slate-700 mb-2">Third-party Scripts Automatically Deferred:</div>
                            <div class="flex flex-wrap gap-2 text-xs">
                                <?php foreach (['googletagmanager.com','google-analytics.com','connect.facebook.net','hotjar.com','intercom.io','doubleclick.net','platform.twitter.com','disqus.com','bat.bing.com'] as $wappress_d) : ?>
                                <span class="bg-white px-2 py-1 rounded border border-slate-200"><?php echo esc_html($wappress_d); ?></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="mt-4 bg-amber-50 border border-amber-200 rounded-lg p-4">
                            <p class="text-sm text-amber-800"><span class="font-bold">Note:</span> After enabling this feature, analytics and tracking will not run until the user accepts cookies.</p>
                        </div>
                    </section>

                    <!-- YOUTUBE LAZY LOADING -->
                    <section id="section-youtube" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">YouTube Lazy Loading</h3>
                        <p class="text-sm text-slate-500 mb-6">Replace YouTube iframes with click-to-play thumbnails. Heavy YouTube scripts are only loaded when the visitor clicks the video.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_youtube_lazy_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_youtube_lazy_enabled', 0), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable YouTube Lazy Loading</span>
                                <span class="block text-xs text-slate-500 mt-1">YouTube iframes are replaced with click-to-play thumbnails. YouTube JavaScript is only loaded when the visitor clicks the thumbnail.</span>
                            </span>
                        </label>
                        <div class="mt-4 bg-sky-50 border border-sky-200 rounded-lg p-4">
                            <p class="text-sm text-sky-800"><span class="font-bold">Tip:</span> This feature can save <strong>~500 KiB</strong> of YouTube JavaScript per page.</p>
                        </div>
                    </section>

                    <!-- OPTIMIZE CLS -->
                    <section id="section-cls" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Optimize CLS (Cumulative Layout Shift)</h3>
                        <p class="text-sm text-slate-500 mb-6">Reduce layout shifts on your pages. Resolves the <strong>"Cumulative Layout Shift"</strong> warning in PageSpeed Insights.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_cls_optimize_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_cls_optimize_enabled', 1), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable CLS Optimization</span>
                                <span class="block text-xs text-slate-500 mt-1">Automatically fixes elements that cause layout shifts when the page loads.</span>
                            </span>
                        </label>
                        <div class="mt-4 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <ul class="list-disc pl-5 space-y-1 text-xs text-slate-600">
                                <li><strong>Images with width/height</strong> — inject <code class="bg-white px-1 rounded">aspect-ratio</code> into inline style</li>
                                <li><strong>Images without dimensions</strong> — add <code class="bg-white px-1 rounded">height:auto</code></li>
                                <li><strong>Iframe &amp; video</strong> — wrap with responsive padding-bottom container (16:9)</li>
                                <li><strong>@font-face</strong> — add <code class="bg-white px-1 rounded">font-display:swap</code></li>
                                <li><strong>Global CSS</strong> — inject <code class="bg-white px-1 rounded">img{height:auto}</code> in &lt;head&gt;</li>
                            </ul>
                        </div>
                    </section>

                    <!-- CACHE HEADERS -->
                    <section id="section-cache-headers" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Static Asset Cache Headers</h3>
                        <p class="text-sm text-slate-500 mb-6">Add long-lived <code class="bg-slate-100 px-1 rounded">Cache-Control</code> HTTP headers for static assets.</p>
                        <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <input type="checkbox" name="wappress_cache_headers_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_cache_headers_enabled', 1), 1); ?>>
                            <span class="flex-1">
                                <span class="block font-semibold text-slate-800">Enable Cache Headers</span>
                                <span class="block text-xs text-slate-500 mt-1">Generates a <code class="bg-slate-200 px-1 rounded">_headers</code> file at the deployment root with optimal caching rules for each file type.</span>
                            </span>
                        </label>
                        <div class="mt-4 overflow-x-auto rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                            <table class="w-full text-xs text-slate-600">
                                <thead><tr class="border-b border-slate-200"><th class="text-left py-2 font-bold text-slate-700 w-1/3">File Type</th><th class="text-left py-2 font-bold text-slate-700">Cache-Control</th></tr></thead>
                                <tbody class="divide-y divide-slate-100">
                                    <tr><td class="py-2">HTML</td><td class="py-2"><code class="bg-white px-1 rounded">max-age=60, stale-while-revalidate=86400</code></td></tr>
                                    <tr><td class="py-2">JS &amp; CSS</td><td class="py-2"><code class="bg-white px-1 rounded">max-age=31536000, immutable</code> (1 year)</td></tr>
                                    <tr><td class="py-2">Images</td><td class="py-2"><code class="bg-white px-1 rounded">max-age=31536000, immutable</code> (1 year)</td></tr>
                                    <tr><td class="py-2">Font</td><td class="py-2"><code class="bg-white px-1 rounded">max-age=31536000, immutable</code> + CORS</td></tr>
                                    <tr><td class="py-2">External assets</td><td class="py-2"><code class="bg-white px-1 rounded">max-age=31536000, immutable</code> + CORS</td></tr>
                                    <tr><td class="py-2">JSON &amp; XML</td><td class="py-2"><code class="bg-white px-1 rounded">max-age=3600</code> (1 hour)</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- CUSTOM ASSET PATHS -->
                    <section id="section-custom-assets" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">Custom Asset Paths</h3>
                        <p class="text-sm text-slate-500 mb-6">Add additional asset paths to copy during export. These paths are relative to the WordPress installation directory.</p>
                        <div class="space-y-4">
                            <div>
                                <label for="wappress_custom_asset_paths" class="block text-xs font-bold text-slate-700 mb-2">Asset Paths (one per line)</label>
                                <textarea name="wappress_custom_asset_paths" id="wappress_custom_asset_paths" rows="6"
                                    class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight !font-mono"
                                    placeholder="wp-content/plugins/wordpress-seo/css/main-sitemap.xsl&#10;wp-content/themes/your-theme/fonts/custom-font.woff2"
                                ><?php echo esc_textarea(get_option('wappress_custom_asset_paths', '')); ?></textarea>
                                <p class="text-xs text-slate-500 mt-2">Enter one path per line. Only safe static asset files inside WordPress directories are copied.</p>
                            </div>
                        </div>
                    </section>

                    <!-- EXTERNAL ASSET CACHE -->
                    <section id="section-ext-cache" class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200 scroll-mt-8">
                        <h3 class="text-lg font-bold">External Asset Cache</h3>
                        <p class="text-sm text-slate-500 mb-6">Cache and bundle external assets (CDN resources like fonts, scripts, stylesheets) for faster loading and offline availability.</p>
                        <div class="space-y-5">
                            <label class="flex items-start gap-3 rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                                <input type="checkbox" name="wappress_external_cache_enabled" value="1" class="!mt-1 !rounded !border-slate-300 !text-[#07A3FF] checked:!ring-[#07A3FF]" <?php checked(get_option('wappress_external_cache_enabled', 1), 1); ?>>
                                <span class="flex-1">
                                    <span class="block font-semibold text-slate-800">Enable External Asset Caching</span>
                                    <span class="block text-xs text-slate-500 mt-1">Download and cache external assets locally during export. Assets are cached for 24 hours.</span>
                                </span>
                            </label>
                            <div class="rounded-lg border border-slate-100 bg-slate-50 px-5 py-4">
                                <div class="text-xs font-bold text-slate-700 mb-2">Default Supported CDN Domains:</div>
                                <div class="flex flex-wrap gap-2 text-xs">
                                    <?php foreach (['fonts.googleapis.com','fonts.gstatic.com','cdnjs.cloudflare.com','cdn.jsdelivr.net','unpkg.com','ajax.googleapis.com','code.jquery.com','use.fontawesome.com','cdn.tailwindcss.com','img.youtube.com','static.cloudflareinsights.com'] as $wappress_d) : ?>
                                    <span class="bg-white px-2 py-1 rounded border border-slate-200"><?php echo esc_html($wappress_d); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div>
                                <label for="wappress_external_cache_domains" class="block text-xs font-bold text-slate-700 mb-2">Additional CDN Domains (one per line)</label>
                                <textarea name="wappress_external_cache_domains" id="wappress_external_cache_domains" rows="4"
                                    class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight !font-mono"
                                    placeholder="example.cdn.com&#10;my-custom-cdn.net"
                                ><?php echo esc_textarea(get_option('wappress_external_cache_domains', '')); ?></textarea>
                                <p class="text-xs text-slate-500 mt-2">Add custom domains to cache. Assets from these domains will be downloaded and included in your static export.</p>
                            </div>
                            <div class="bg-sky-50 border border-sky-200 rounded-lg p-4">
                                <p class="text-sm text-sky-800"><span class="font-bold">How it works:</span> External assets are stored in <code class="bg-sky-100 px-1 rounded">wp-content/uploads/wappress-cache/</code> and exported to <code class="bg-sky-100 px-1 rounded">external-assets/{domain}/</code> in your static site.</p>
                            </div>
                        </div>
                    </section>

                    <!-- IMPORTANT NOTES -->
                    <section class="rounded-2xl border border-amber-200 bg-amber-50 px-6 py-5 text-amber-900">
                        <div class="font-bold mb-2">Important Notes</div>
                        <ul class="list-disc pl-5 space-y-1 text-sm">
                            <li><span class="font-semibold">Cloudflare Workers:</span> The Worker remains in your Cloudflare account after reset. Delete it manually if you no longer need it.</li>
                            <li><span class="font-semibold">Token Security:</span> Never share your Cloudflare API token with anyone.</li>
                            <li><span class="font-semibold">Deployment:</span> Static files are deployed directly to Cloudflare Workers Static Assets using the Direct Upload API.</li>
                        </ul>
                    </section>

                    <!-- SAVE BUTTON -->
                    <div class="flex justify-end pb-8">
                        <button type="submit" class="px-8 py-4 rounded-xl bg-[#07A3FF] text-white font-bold text-sm hover:bg-[#068FE0] focus:ring-4 focus:ring-[#07A3FF]/30 transition-all shadow-lg shadow-[#07A3FF]/20 flex items-center gap-2">
                            <span class="material-symbols-outlined">save</span>
                            Save All Settings
                        </button>
                    </div>

                    </div>
                </form>

            </div>
        </div>

        <footer class="max-w-7xl mx-auto px-6 py-12 text-center text-slate-400 text-sm">
            <div class="flex justify-center gap-6 mb-4">
                <a class="hover:text-[#07A3FF] transition-colors" href="https://wappress.com/docs" target="_blank" rel="noreferrer noopener">Documentation</a>
            </div>
            <p>© <?php echo esc_html(gmdate('Y')); ?> WapPress</p>
        </footer>
    </div>
</div>

<div id="wappress-token-modal" class="hidden fixed inset-0 bg-black/70 z-[99999] items-center justify-center p-6">
    <div class="w-full max-w-xl bg-white rounded-2xl overflow-hidden shadow-2xl border border-slate-200">
        <div class="flex items-center justify-between px-6 py-4 bg-slate-50 border-b border-slate-200">
            <h3 id="wappress-token-modal-title" class="m-0 text-base font-bold text-slate-900">Update Token</h3>
            <button class="wappress-modal-close text-slate-500 hover:text-slate-900 text-2xl leading-none" type="button" aria-label="Close">×</button>
        </div>
        <div class="px-6 py-5">
            <input type="hidden" id="wappress-token-modal-type" value="">
            <label for="wappress-token-modal-input" class="block text-xs font-bold text-slate-700 mb-2">New Token</label>
            <input type="password" id="wappress-token-modal-input" class="!w-full !max-w-none !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm !leading-tight focus:!border-[#07A3FF] focus:!ring-4 focus:!ring-blue-100" placeholder="">
            <p class="text-xs text-slate-500 mt-3">The current token cannot be shown. Enter a new token to replace it.</p>
            <p id="wappress-token-modal-status" class="text-sm mt-4"></p>
        </div>
        <div class="flex justify-end gap-3 px-6 py-4 bg-slate-50 border-t border-slate-200">
            <button type="button" class="px-4 py-2 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 transition-colors font-semibold" id="wappress-token-modal-cancel">Cancel</button>
            <button type="button" class="px-4 py-2 rounded-lg bg-[#07A3FF] text-white font-bold hover:bg-[#068FE0] focus:ring-4 focus:ring-[#07A3FF]/30 transition-all" id="wappress-token-modal-save">Update Token</button>
        </div>
    </div>
</div>

<script>
(function() {
    var nav = document.getElementById('wappress-settings-nav');
    if (!nav) return;
    var links = nav.querySelectorAll('a[data-section]');
    var items = [];
    links.forEach(function(link) {
        var el = document.getElementById(link.dataset.section);
        if (el) items.push({ link: link, el: el });
    });
    function setActive() {
        var scrollY = window.scrollY + 130;
        var active = items[0];
        items.forEach(function(item) {
            if (item.el.offsetTop <= scrollY) active = item;
        });
        links.forEach(function(l) { l.classList.remove('wappress-nav-active'); });
        if (active) active.link.classList.add('wappress-nav-active');
    }
    window.addEventListener('scroll', setActive, { passive: true });
    setActive();
    links.forEach(function(link) {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            var target = document.getElementById(link.dataset.section);
            if (target) window.scrollTo({ top: target.offsetTop - 96, behavior: 'smooth' });
        });
    });
})();
</script>
