<?php
defined('ABSPATH') || exit;

$wappress_cf            = WapPress::get_instance()->cloudflare();
$wappress_r2_status     = WapPress::get_instance()->r2()->get_status_summary();
$wappress_custom_domain = (string) get_option('wappress_custom_domain', '');
$wappress_project       = (string) get_option('wappress_cloudflare_project', '');
$wappress_account_id    = (string) get_option('wappress_cloudflare_account_id', '');
$wappress_preview_host  = $wappress_cf->get_preview_host();
$wappress_preview_url   = $wappress_cf->get_preview_url();
$wappress_live_url      = $wappress_cf->get_live_url();

$wappress_deploy_logs = get_option('wappress_deploy_logs', []);
$wappress_last_deploy_ts = 0;
if (is_array($wappress_deploy_logs) && !empty($wappress_deploy_logs)) {
    $wappress_last = end($wappress_deploy_logs);
    if (is_array($wappress_last) && isset($wappress_last['timestamp'])) {
        $wappress_last_deploy_ts = (int) $wappress_last['timestamp'];
    }
    reset($wappress_deploy_logs);
}
$wappress_last_deployed_text = 'Never';
if ($wappress_last_deploy_ts > 0) {
    $wappress_last_deployed_text = human_time_diff($wappress_last_deploy_ts, time()) . ' ago';
}

$wappress_current_user = wp_get_current_user();
$wappress_current_user_label = ($wappress_current_user instanceof WP_User && $wappress_current_user->exists()) ? $wappress_current_user->user_login : '';
?>

<div class="wrap" id="wappress-dashboard-root">
    <div class="bg-[#f6f7f9] font-sans text-slate-900 min-h-screen -mx-5 -mt-2">
        <?php wappress_render_plugin_header('Dashboard'); ?>

        <main class="max-w-7xl mx-auto px-6 py-8">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
                <div class="lg:col-span-7 space-y-8">
                    <section class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-6">
                            <div>
                                <h2 class="text-xl font-bold mb-1">Deploy Static Site</h2>
                                <p class="text-slate-500 text-sm">Deploy your latest WordPress changes to Cloudflare Workers.</p>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="relative inline-block" id="wappress-deploy-dropdown">
                                    <form method="post" id="wappress-deploy-form">
                                        <?php wp_nonce_field('wappress_export_nonce'); ?>
                                        <input type="hidden" name="wappress_export_mode" id="wappress-export-mode" value="full">
                                        <div class="flex">
                                            <button type="submit" name="wappress_export" id="wappress-main-deploy-btn" class="px-8 py-4 bg-[#07A3FF] text-white font-bold rounded-l-lg hover:bg-[#068FE0] focus:ring-4 focus:ring-[#07A3FF]/30 transition-all shadow-lg shadow-[#07A3FF]/20 flex items-center justify-center gap-2">
                                                <span class="material-symbols-outlined" id="wappress-deploy-icon">rocket_launch</span>
                                                <span id="wappress-deploy-label">Push to Live</span>
                                            </button>
                                            <button type="button" id="wappress-dropdown-toggle" class="px-3 py-4 bg-[#068FE0] text-white font-bold rounded-r-lg hover:bg-[#068FE0] focus:ring-4 focus:ring-[#07A3FF]/30 transition-all shadow-lg shadow-[#07A3FF]/20 border-l border-[#068FE0]">
                                                <span class="material-symbols-outlined text-lg">keyboard_arrow_down</span>
                                            </button>
                                        </div>
                                    </form>
                                    <div id="wappress-dropdown-menu" class="absolute right-0 mt-2 w-56 bg-white rounded-lg shadow-xl border border-slate-200 z-50 hidden">
                                        <div class="py-1">
                                            <button type="button" class="wappress-deploy-option w-full text-left px-4 py-3 text-sm text-slate-700 hover:bg-slate-50 flex items-center gap-3 transition-colors" data-mode="full" data-icon="rocket_launch" data-label="Push to Live">
                                                <span class="material-symbols-outlined text-[#07A3FF]">rocket_launch</span>
                                                <div>
                                                    <div class="font-semibold">Push to Live</div>
                                                    <div class="text-xs text-slate-400">Export & deploy to Cloudflare</div>
                                                </div>
                                            </button>
                                            <button type="button" class="wappress-deploy-option w-full text-left px-4 py-3 text-sm text-slate-700 hover:bg-slate-50 flex items-center gap-3 transition-colors border-t border-slate-100" data-mode="static_only" data-icon="folder_zip" data-label="Generate Static Only">
                                                <span class="material-symbols-outlined text-slate-500">folder_zip</span>
                                                <div>
                                                    <div class="font-semibold">Generate Static Only</div>
                                                    <div class="text-xs text-slate-400">Export without pushing</div>
                                                </div>
                                            </button>
                                            <?php if (!empty($wappress_r2_status['ready'])) : ?>
                                            <button type="button" class="wappress-deploy-option w-full text-left px-4 py-3 text-sm text-slate-700 hover:bg-slate-50 flex items-center gap-3 transition-colors border-t border-slate-100" data-mode="r2_force_sync" data-icon="cloud_sync" data-label="Force Sync R2 &amp; Deploy">
                                                <span class="material-symbols-outlined text-[#07A3FF]">cloud_sync</span>
                                                <div>
                                                    <div class="font-semibold">Force Sync R2 &amp; Deploy</div>
                                                    <div class="text-xs text-slate-400">Re-upload all images to R2</div>
                                                </div>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                <p class="mt-3 text-xs text-slate-400 font-medium">
                                    Last deployed: <?php echo esc_html($wappress_last_deployed_text); ?><?php if ($wappress_current_user_label !== ''): ?> by <?php echo esc_html($wappress_current_user_label); ?><?php endif; ?>
                                </p>

                            </div>
                        </div>
                        <div id="wappress-deploy-status" class="hidden mt-6">
                            <div class="bg-slate-50 px-4 py-3 rounded-lg border border-slate-200 text-sm flex items-center gap-2">
                                <span id="wappress-status-icon" class="text-base">⏳</span>
                                <span id="wappress-status-text">Exporting...</span>
                            </div>
                        </div>
                        <?php if (!empty($wappress_r2_status['ready']) && !empty($wappress_r2_status['needs_migration'])) : ?>
                        <div class="mt-6 bg-amber-50 border border-amber-200 rounded-lg p-4">
                            <p class="text-xs text-amber-800 leading-relaxed">
                                <span class="font-bold">Cloudflare R2 Migration Ready:</span>
                                Bucket <code class="bg-amber-100 px-1 rounded"><?php echo esc_html($wappress_r2_status['bucket']); ?></code> is configured. Click <strong>Push to Live</strong> to upload all existing images to R2 first before switching your Worker — URLs stay unchanged with zero image loss.
                            </p>
                        </div>
                        <?php endif; ?>
                    </section>

                    <section class="bg-white rounded-2xl overflow-hidden shadow-sm border border-slate-200">
                        <div class="px-8 py-5 border-b border-slate-100 flex items-center gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-settings"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M10.325 4.317c.426 -1.756 2.924 -1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543 -.94 3.31 .826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756 .426 1.756 2.924 0 3.35a1.724 1.724 0 0 0 -1.066 2.573c.94 1.543 -.826 3.31 -2.37 2.37a1.724 1.724 0 0 0 -2.572 1.065c-.426 1.756 -2.924 1.756 -3.35 0a1.724 1.724 0 0 0 -2.573 -1.066c-1.543 .94 -3.31 -.826 -2.37 -2.37a1.724 1.724 0 0 0 -1.065 -2.572c-1.756 -.426 -1.756 -2.924 0 -3.35a1.724 1.724 0 0 0 1.066 -2.573c-.94 -1.543 .826 -3.31 2.37 -2.37c1 .608 2.296 .07 2.572 -1.065" /><path d="M9 12a3 3 0 1 0 6 0a3 3 0 0 0 -6 0" /></svg>
                            <h2 class="text-lg font-bold text-slate-800">Active Configuration</h2>
                        </div>
                        <div class="divide-y divide-slate-100">
                            <div class="p-8">
                                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                    <a class="flex items-center gap-3 p-3 rounded-lg bg-slate-50 hover:bg-slate-100 border border-slate-100 transition-colors group" href="<?php echo esc_url($wappress_live_url !== '' ? $wappress_live_url : '#'); ?>" target="_blank" rel="noreferrer noopener">
                                        <div class="w-8 h-8 rounded-lg bg-white flex-none shadow-sm">
                                            <div class="flex w-full h-full items-center justify-center">
                                                <span class="material-symbols-outlined text-xl">cloud</span>
                                            </div>
                                        </div>
                                        <div class="overflow-hidden">
                                            <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Cloudflare Project</div>
                                            <div class="text-sm font-medium truncate text-[#07A3FF] group-hover:underline"><?php echo esc_html($wappress_project !== '' ? $wappress_project : 'Not connected'); ?></div>
                                        </div>
                                    </a>
                                    <a class="flex items-center gap-3 p-3 rounded-lg bg-slate-50 hover:bg-slate-100 border border-slate-100 transition-colors group" href="<?php echo esc_url($wappress_live_url !== '' ? $wappress_live_url : '#'); ?>" target="_blank" rel="noreferrer noopener">
                                        <div class="w-8 h-8 rounded-lg bg-white flex-none shadow-sm">
                                            <div class="flex w-full h-full items-center justify-center">
                                                <span class="material-symbols-outlined text-xl">globe</span>
                                            </div>
                                        </div>
                                        <div class="overflow-hidden">
                                            <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Live Site</div>
                                            <div class="text-sm font-medium truncate text-[#07A3FF] group-hover:underline"><?php echo esc_html($wappress_custom_domain !== '' ? $wappress_custom_domain : ($wappress_preview_host !== '' ? $wappress_preview_host : 'Not connected')); ?></div>
                                        </div>
                                    </a>
                                    <a class="flex items-center gap-3 p-3 rounded-lg bg-slate-50 hover:bg-slate-100 border border-slate-100 transition-colors group" href="<?php echo esc_url($wappress_preview_url !== '' ? $wappress_preview_url : '#'); ?>" target="_blank" rel="noreferrer noopener">
                                        <div class="w-8 h-8 rounded-lg bg-white flex-none shadow-sm">
                                            <div class="flex w-full h-full items-center justify-center">
                                                <span class="material-symbols-outlined text-xl">visibility</span>
                                            </div>
                                        </div>
                                        <div class="overflow-hidden">
                                            <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Preview Site</div>
                                            <div class="text-sm font-medium truncate text-[#07A3FF] group-hover:underline"><?php echo esc_html($wappress_preview_host !== '' ? $wappress_preview_host : 'Not connected'); ?></div>
                                        </div>
                                    </a>
                                </div>
                            </div>
                            <div class="px-8 pb-6">
                                <table class="w-full text-sm">
                                    <tbody>
                                        <tr>
                                            <td class="py-3 font-semibold text-slate-500 w-1/3">Cloudflare Account ID</td>
                                            <td class="py-3 text-slate-700 font-mono text-xs"><?php echo esc_html($wappress_account_id !== '' ? (substr($wappress_account_id, 0, 8) . '...') : '-'); ?></td>
                                        </tr>
                                        <tr class="border-t border-b border-slate-100">
                                            <td class="py-3 font-semibold text-slate-500">Cloudflare Worker Name</td>
                                            <td class="py-3 text-slate-700"><?php echo esc_html($wappress_project !== '' ? $wappress_project : '-'); ?></td>
                                        </tr>
                                        <?php if (!empty($wappress_r2_status['enabled'])) : ?>
                                        <tr class="border-b border-slate-100">
                                            <td class="py-3 font-semibold text-slate-500">Image Storage (R2)</td>
                                            <td class="py-3 text-slate-700">
                                                <?php if ($wappress_r2_status['bucket'] !== '') : ?>
                                                    <span class="font-mono text-xs"><?php echo esc_html($wappress_r2_status['bucket']); ?></span>
                                                    <?php if (!empty($wappress_r2_status['needs_migration'])) : ?>
                                                        <span class="ml-2 text-xs px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-800 font-semibold">Pending Migration</span>
                                                    <?php else : ?>
                                                        <span class="ml-2 text-xs px-2 py-0.5 rounded bg-sky-100 text-sky-700 font-semibold"><?php echo esc_html((string) $wappress_r2_status['synced_count']); ?> image(s) synced</span>
                                                    <?php endif; ?>
                                                <?php else : ?>
                                                    <span class="text-amber-700 text-xs font-semibold">Enabled — bucket not set</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endif; ?>
                                        <?php
                                        $wappress_ml_summary = WapPress::get_instance()->multilingual()->get_status_summary();
                                        if ($wappress_ml_summary['key'] !== 'none') :
                                            $wappress_ml_langs = !empty($wappress_ml_summary['languages'])
                                                ? ' (' . implode(', ', $wappress_ml_summary['languages']) . ')'
                                                : '';
                                        ?>
                                        <tr class="border-b border-slate-100">
                                            <td class="py-3 font-semibold text-slate-500">Multilingual</td>
                                            <td class="py-3 text-slate-700"><?php echo esc_html($wappress_ml_summary['label'] . $wappress_ml_langs); ?></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                    <section class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200">
                        <div class="flex items-center gap-2 mb-6">
                            <span class="material-symbols-outlined">language</span>
                            <h2 class="text-lg font-bold">Custom Domain</h2>
                        </div>
                        <div class="space-y-4">
                            <p class="text-sm text-slate-500 leading-relaxed">
                                Attach a custom domain to your Cloudflare Worker.
                            </p>
                            <div class="flex flex-col sm:flex-row gap-3">
                                <div class="relative flex-grow">
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 material-symbols-outlined text-slate-400 text-lg">link</span>
                                    <input id="wappress-admin-custom-domain" class="w-full !pl-11 !pr-4 !py-2.5 !bg-slate-50 !border !border-slate-200 !rounded-lg !focus:ring-2 !focus:ring-[#07A3FF] !focus:border-transparent !outline-none !transition-all" placeholder="example.com" type="text" value="<?php echo esc_attr($wappress_custom_domain); ?>"/>
                                </div>
                                <button type="button" id="wappress-add-custom-domain-btn" class="px-8 py-1 bg-slate-100 text-slate-700 font-bold rounded-lg hover:bg-slate-200 transition-all border border-slate-200">
                                    Add Domain
                                </button>
                            </div>
                        </div>
                    </section>

                    <section class="p-8 bg-red-50/50 border border-red-100 rounded-2xl">
                        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                            <div>
                                <div class="flex items-center gap-2 text-red-800 mb-2">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-alert-triangle"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 9v4" /><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636 -2.87l-8.106 -13.536a1.914 1.914 0 0 0 -3.274 0" /><path d="M12 16h.01" /></svg>
                                    <h2 class="text-lg font-bold text-red-800">Danger Zone</h2>
                                </div>
                                <p class="text-red-600/80 text-sm">Resetting will remove all configurations and disconnect your Cloudflare Worker.</p>
                            </div>
                            <form method="post">
                                <?php wp_nonce_field('wappress_disconnect_nonce'); ?>
                                <button type="submit" name="wappress_disconnect" class="px-6 py-2 bg-white text-red-600 border border-red-200 text-xs font-bold rounded-lg hover:bg-red-50 transition-all">
                                    Reset &amp; Disconnect
                                </button>
                            </form>
                        </div>
                    </section>
                </div>

                <div class="lg:col-span-5 lg:sticky lg:top-24 space-y-6">
                    <div id="wappress-terminal-modal" class="wappress-terminal-inline bg-[#1e1e1e] rounded-2xl overflow-hidden shadow-2xl border border-slate-800">
                        <div class="bg-[#2d2d2d] px-4 py-3 flex items-center justify-between border-b border-black/20">
                            <div class="flex gap-2">
                                <div class="w-3 h-3 rounded-full bg-[#ff5f56]"></div>
                                <div class="w-3 h-3 rounded-full bg-[#ffbd2e]"></div>
                                <div class="w-3 h-3 rounded-full bg-[#27c93f]"></div>
                            </div>
                            <div class="text-[10px] font-mono text-slate-400 uppercase tracking-widest font-bold">Deployment History</div>
                            <div class="w-12"></div>
                        </div>
                        <div class="p-6 font-mono text-sm leading-relaxed h-[520px] overflow-y-auto [&::-webkit-scrollbar]:hidden [-ms-overflow-style:none] [scrollbar-width:none]">
                            <div id="wappress-terminal-output" class="space-y-2 text-slate-300">
                                <div class="flex gap-3">
                                    <span class="text-slate-500 shrink-0"><?php echo esc_html(gmdate('H:i:s')); ?></span>
                                    <span class="text-emerald-400">➜</span>
                                    <span class="text-slate-300 font-bold">Awaiting new deployment trigger...</span>
                                    <span class="inline-block w-2 h-4 bg-emerald-400 animate-pulse"></span>
                                </div>
                            </div>
                        </div>
                        <div class="hidden">
                            <button id="wappress-close-terminal-btn" type="button">Close</button>
                        </div>
                    </div>

                    <div class="p-5 bg-[#07A3FF]/10 border border-[#07A3FF] rounded-2xl flex gap-4">
                        <span class="material-symbols-outlined text-[#07A3FF] shrink-0 mt-0.5">info</span>
                        <div>
                            <h4 class="text-sm font-bold text-[#07A3FF] mb-1">Automatic Webhooks</h4>
                            <p class="text-xs text-[#07A3FF]/70 leading-normal">
                                Deployment logs are streamed in real-time. You can also view more detailed build logs directly on your Cloudflare dashboard.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <footer class="max-w-7xl mx-auto px-6 py-12 text-center text-slate-400 text-sm">
            <div class="flex justify-center gap-6 mb-4">
                <a class="hover:text-[#07A3FF] transition-colors" href="https://wappress.com/docs" target="_blank" rel="noreferrer noopener">Documentation</a>
            </div>
            <p>© <?php echo esc_html(gmdate('Y')); ?> WapPress</p>
        </footer>
    </div>
</div>
