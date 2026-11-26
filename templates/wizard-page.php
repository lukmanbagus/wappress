<?php defined('ABSPATH') || exit; ?>
<div class="wrap" id="wappress-wizard-root">
    <div class="bg-[#f6f7f9] font-sans text-slate-900 min-h-screen -mx-5 -mt-2">
        <?php wappress_render_plugin_header('Setup Wizard'); ?>

        <main class="max-w-7xl mx-auto px-6 py-8">
            <div class="wappress-step-navigation flex items-center justify-between max-w-4xl mx-auto mb-8">
                <div class="wappress-step-item wappress-step-1 flex flex-col items-center gap-2 cursor-pointer select-none opacity-50" data-step="1">
                    <div class="wappress-step-nav-number w-10 h-10 rounded-full bg-slate-200 text-slate-600 flex items-center justify-center font-bold">1</div>
                    <div class="wappress-step-nav-label text-xs font-semibold text-slate-500">CF Token</div>
                </div>
                <div class="wappress-step-connector flex-1 h-0.5 bg-slate-200 mx-4 rounded mb-5"></div>
                <div class="wappress-step-item wappress-step-2 flex flex-col items-center gap-2 cursor-pointer select-none opacity-50" data-step="2">
                    <div class="wappress-step-nav-number w-10 h-10 rounded-full bg-slate-200 text-slate-600 flex items-center justify-center font-bold">2</div>
                    <div class="wappress-step-nav-label text-xs font-semibold text-slate-500">CF Project</div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
                <section class="lg:col-span-7">
                    <div id="wappress-error" class="hidden rounded-2xl border border-rose-200 bg-rose-50 px-6 py-5 text-rose-900">
                        <div class="font-bold mb-1">Error</div>
                        <div id="wappress-error-message" class="text-sm text-rose-700 mb-4"></div>
                        <button type="button" class="px-4 py-2 rounded-lg border border-rose-200 bg-white hover:bg-rose-100 transition-colors font-semibold" id="wappress-retry-btn">Retry</button>
                    </div>

                    <div id="wappress-step-1" class="wappress-step active">


                        <div class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200">
                            <div class="flex items-start gap-4 mb-6">
                                <div class="w-14 h-14 rounded-2xl bg-[#07A3FF]/10 text-[#07A3FF] flex items-center justify-center">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M3 20h7" /><path d="M14 20h7" /><path d="M10 20a2 2 0 1 0 4 0a2 2 0 0 0 -4 0" /><path d="M12 16v2" /><path d="M8 16.004h-1.343c-2.572 -.004 -4.657 -2.011 -4.657 -4.487c0 -2.475 2.085 -4.482 4.657 -4.482c.393 -1.762 1.794 -3.2 3.675 -3.773c1.88 -.572 3.956 -.193 5.444 1c1.488 1.19 2.162 3.007 1.77 4.769h.99c1.913 0 3.464 1.56 3.464 3.486c0 1.927 -1.551 3.487 -3.465 3.487h-2.535" /></svg>
                                </div>
                                <div class="flex-1">
                                    <h2 class="text-xl font-bold mb-1">Connect Cloudflare</h2>
                                    <p class="text-slate-500 text-sm">Connect Cloudflare Workers using an API token.</p>
                                </div>
                            </div>

                            <div class="rounded-lg border border-[#07A3FF]/10 bg-[#07A3FF]/10 px-4 py-3 text-[#07A3FF] text-sm mb-6">
                                For token permission, please read documentation <a class="text-[#07A3FF] font-semibold hover:underline" href="https://wappress.com/docs/" target="_blank" rel="noreferrer noopener">here</a>.
                            </div>

                            <label class="block text-xs font-bold text-slate-700 mb-2" for="wappress-cloudflare-token">Cloudflare API Token</label>
                            <input type="password" id="wappress-cloudflare-token" class="!w-full !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm focus:!border-[#07A3FF] focus:!ring-4 focus:!ring-[#07A3FF]/30" placeholder="Your Cloudflare API Token">
                            <div class="mt-6 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <a class="text-sm font-semibold text-[#07A3FF] hover:underline inline-flex items-center gap-1" href="https://dash.cloudflare.com/profile/api-tokens" target="_blank" rel="noreferrer noopener">
                                    Create a new token on Cloudflare
                                    <span aria-hidden="true">↗</span>
                                </a>
                                <button type="button" class="px-6 py-3 rounded-lg bg-[#07A3FF] text-white font-bold hover:bg-[#068FE0] focus:ring-4 focus:ring-[#07A3FF]/30 transition-all" id="wappress-step-1-btn">Connect Cloudflare</button>
                            </div>
                        </div>
                    </div>

                    <div id="wappress-step-2" class="wappress-step hidden">
                        <div class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200">
                            <div class="flex items-start gap-4 mb-6">
                                <div class="w-14 h-14 rounded-2xl bg-[#07A3FF]/10 text-[#07A3FF] flex items-center justify-center">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 3l8 4.5l0 9l-8 4.5l-8 -4.5l0 -9l8 -4.5" /><path d="M12 12l8 -4.5" /><path d="M12 12l0 9" /><path d="M12 12l-8 -4.5" /><path d="M16 5.25l-8 4.5" /></svg>
                                </div>
                                <div class="flex-1">
                                    <h2 class="text-xl font-bold mb-1">Cloudflare Worker Project</h2>
                                    <p class="text-slate-500 text-sm">Create a new Worker or use an existing one for static asset deployment.</p>
                                </div>
                            </div>

                            <!-- Project Mode Toggle -->
                            <div class="mb-6">
                                <div class="flex rounded-lg border border-slate-200 overflow-hidden">
                                    <label class="wappress-project-mode-option flex-1 cursor-pointer">
                                        <input type="radio" name="wappress-project-mode" value="create" class="sr-only" checked>
                                        <div class="px-4 py-3 text-center text-sm font-semibold transition-all wappress-project-mode-label bg-[#07A3FF] text-white">
                                            <span class="material-symbols-outlined text-base align-middle mr-1">add</span>
                                            Create New
                                        </div>
                                    </label>
                                    <label class="wappress-project-mode-option flex-1 cursor-pointer">
                                        <input type="radio" name="wappress-project-mode" value="existing" class="sr-only">
                                        <div class="px-4 py-3 text-center text-sm font-semibold transition-all wappress-project-mode-label bg-slate-50 text-slate-600 hover:bg-slate-100">
                                            <span class="material-symbols-outlined text-base align-middle mr-1">folder_open</span>
                                            Use Existing
                                        </div>
                                    </label>
                                </div>
                            </div>

                            <!-- Create New Project Form -->
                            <div id="wappress-create-project-form">
                                <div class="space-y-5">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-700 mb-2" for="wappress-project-name">Worker Name</label>
                                        <input type="text" id="wappress-project-name" class="!w-full !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm focus:!border-[#07A3FF] focus:!ring-4 focus:!ring-[#07A3FF]/30" value="wappress-site-<?php echo esc_attr( time() ); ?>">
                                        <div class="mt-3 flex items-center gap-2 text-xs text-slate-500">
                                            <span class="material-symbols-outlined text-base text-slate-400">info</span>
                                            <span>A Cloudflare Worker will be created for direct static asset deployment.</span>
                                        </div>
                                    </div>

                                    <div>
                                        <label class="block text-xs font-bold text-slate-700 mb-2" for="wappress-custom-domain">Custom Domain (Optional)</label>
                                        <input type="text" id="wappress-custom-domain" class="!w-full !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm focus:!border-[#07A3FF] focus:!ring-4 focus:!ring-[#07A3FF]/30" placeholder="example.com">
                                        <div class="mt-3 flex items-center gap-2 text-xs text-slate-500">
                                            <span class="material-symbols-outlined text-base text-slate-400">info</span>
                                            <span>If provided, the plugin will attach this domain.</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Use Existing Project Form -->
                            <div id="wappress-existing-project-form" class="hidden">
                                <label class="block text-xs font-bold text-slate-700 mb-2" for="wappress-existing-project">Select Project</label>
                                
                                <!-- Loading State -->
                                <div id="wappress-projects-loading" class="hidden">
                                    <div class="flex items-center gap-3 px-4 py-3 rounded-lg border border-slate-200 bg-slate-50">
                                        <svg class="animate-spin h-5 w-5 text-[#07A3FF]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                        </svg>
                                        <span class="text-sm text-slate-600">Loading your Cloudflare Workers...</span>
                                    </div>
                                </div>

                                <!-- Project Select Dropdown -->
                                <div id="wappress-projects-container" class="hidden">
                                    <div class="relative">
                                        <input type="text" id="wappress-project-search" class="!w-full !rounded-lg !border !border-slate-200 !bg-slate-50 !pl-10 !pr-4 !py-3 !text-sm focus:!border-[#07A3FF] focus:!ring-4 focus:!ring-[#07A3FF]/30" placeholder="Search projects...">
                                        <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-lg">search</span>
                                    </div>
                                    <div id="wappress-projects-list" class="mt-2 max-h-48 overflow-y-auto rounded-lg border border-slate-200 bg-white divide-y divide-slate-100"></div>
                                    <input type="hidden" id="wappress-existing-project" value="">
                                </div>

                                <!-- Error State -->
                                <div id="wappress-projects-error" class="hidden">
                                    <div class="flex items-center gap-3 px-4 py-3 rounded-lg border border-rose-200 bg-rose-50 text-rose-700 text-sm">
                                        <span class="material-symbols-outlined text-lg">error</span>
                                        <span id="wappress-projects-error-message">Failed to load projects.</span>
                                        <button type="button" id="wappress-projects-retry" class="ml-auto px-3 py-1 rounded bg-rose-100 hover:bg-rose-200 text-rose-700 font-semibold text-xs transition-colors">Retry</button>
                                    </div>
                                </div>

                                <div class="mt-3 flex items-center gap-2 text-xs text-slate-500">
                                    <span class="material-symbols-outlined text-base text-slate-400">info</span>
                                    <span>The selected project will be used for your static site deployment.</span>
                                </div>

                                <div class="mt-5">
                                    <label class="block text-xs font-bold text-slate-700 mb-2" for="wappress-existing-custom-domain">Custom Domain (Optional)</label>
                                    <input type="text" id="wappress-existing-custom-domain" class="!w-full !rounded-lg !border !border-slate-200 !bg-slate-50 !px-4 !py-3 !text-sm focus:!border-[#07A3FF] focus:!ring-4 focus:!ring-[#07A3FF]/30" placeholder="example.com">
                                    <div class="mt-3 flex items-center gap-2 text-xs text-slate-500">
                                        <span class="material-symbols-outlined text-base text-slate-400">info</span>
                                        <span>If provided, the plugin will attach this domain.</span>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-6 flex justify-end">
                                <button type="button" class="px-6 py-3 rounded-lg bg-[#07A3FF] text-white font-bold hover:bg-[#068FE0] focus:ring-4 focus:ring-[#07A3FF]/30 transition-all" id="wappress-step-2-btn">Create Project</button>
                            </div>
                        </div>
                    </div>

                    <div id="wappress-success" class="wappress-step hidden">
                        <div class="bg-white rounded-2xl p-8 shadow-sm border border-slate-200">
                            <div class="flex items-start gap-4 mb-6">
                                <div class="w-14 h-14 rounded-2xl bg-[#07A3FF]/10 text-[#07A3FF] flex items-center justify-center">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M8.56 3.69a9 9 0 0 0 -2.92 1.95" /><path d="M3.69 8.56a9 9 0 0 0 -.69 3.44" /><path d="M3.69 15.44a9 9 0 0 0 1.95 2.92" /><path d="M8.56 20.31a9 9 0 0 0 3.44 .69" /><path d="M15.44 20.31a9 9 0 0 0 2.92 -1.95" /><path d="M20.31 15.44a9 9 0 0 0 .69 -3.44" /><path d="M20.31 8.56a9 9 0 0 0 -1.95 -2.92" /><path d="M15.44 3.69a9 9 0 0 0 -3.44 -.69" /><path d="M9 12l2 2l4 -4" /></svg>
                                </div>
                                <div class="flex-1">
                                    <h2 class="text-xl font-bold mb-1">Setup Complete!</h2>
                                    <p class="text-slate-500 text-sm">WapPress has been configured and is ready to deploy.</p>
                                </div>
                            </div>

                            <div class="grid gap-6">
                                <div>
                                    <div class="text-[10px] font-bold uppercase tracking-widest text-slate-400 mb-3">Cloudflare Worker</div>
                                    <div class="flex flex-wrap gap-3">
                                        <a id="wappress-cloudflare-link" href="#" target="_blank" class="inline-flex items-center justify-center gap-2 px-5 py-1 rounded-lg bg-[#07A3FF] text-white font-bold hover:bg-[#068FE0] hover:!text-white focus:ring-4 focus:ring-[#07A3FF]/30 transition-all">
                                            <span class="material-symbols-outlined text-lg">language</span>
                                            View Live Site
                                        </a>
                                        <a id="wappress-cloudflare-preview-link" href="#" target="_blank" class="inline-flex items-center justify-center gap-2 px-5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 transition-colors font-bold">
                                            <span class="material-symbols-outlined text-lg">visibility</span>
                                            View .workers.dev Preview
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-8 flex justify-end">
                                <a href="<?php echo esc_url(admin_url('admin.php?page=wappress')); ?>" class="inline-flex items-center justify-center gap-2 px-6 py-2 rounded-lg bg-[#07A3FF] text-white font-bold hover:bg-[#068FE0] hover:!text-white focus:ring-4 focus:ring-[#07A3FF]/30 transition-all">
                                    <span class="material-symbols-outlined text-lg">dashboard</span>
                                    Go to Dashboard
                                </a>
                            </div>
                        </div>
                    </div>

                    <div class="wappress-progress-bar hidden">
                        <div class="wappress-progress-fill h-1 bg-[#07A3FF] rounded"></div>
                    </div>
                </section>

                <aside class="lg:col-span-5 lg:sticky lg:top-24 space-y-6">
                    <div id="wappress-wizard-terminal" class="bg-[#1e1e1e] rounded-2xl overflow-hidden shadow-2xl border border-slate-800">
                        <div class="bg-[#2d2d2d] px-4 py-3 flex items-center justify-between border-b border-black/20">
                            <div class="flex gap-2">
                                <div class="w-3 h-3 rounded-full bg-[#ff5f56]"></div>
                                <div class="w-3 h-3 rounded-full bg-[#ffbd2e]"></div>
                                <div class="w-3 h-3 rounded-full bg-[#27c93f]"></div>
                            </div>
                            <div class="text-[10px] font-mono text-slate-400 uppercase tracking-widest font-bold">Terminal</div>
                            <div class="w-12"></div>
                        </div>
                        <div class="p-6 font-mono text-sm leading-relaxed h-[520px] overflow-y-auto">
                            <div id="wappress-terminal-output" class="space-y-2 text-slate-300">
                                <div class="flex gap-3">
                                    <span class="text-slate-500 shrink-0"><?php echo esc_html(gmdate('H:i:s')); ?></span>
                                    <span class="text-sky-400">➜</span>
                                    <span class="text-slate-300">Starting WapPress setup wizard...</span>
                                </div>
                                <div class="flex gap-3">
                                    <span class="text-slate-500 shrink-0"><?php echo esc_html(gmdate('H:i:s')); ?></span>
                                    <span class="text-sky-400">➜</span>
                                    <span class="text-slate-300">Detecting environment hooks...</span>
                                </div>
                                <div class="flex gap-3">
                                    <span class="text-slate-500 shrink-0"><?php echo esc_html(gmdate('H:i:s')); ?></span>
                                    <span class="text-emerald-400">➜</span>
                                    <span class="text-slate-300">✓ Local WordPress instance detected</span>
                                </div>
                                <div class="flex gap-3">
                                    <span class="text-slate-500 shrink-0"><?php echo esc_html(gmdate('H:i:s')); ?></span>
                                    <span class="text-emerald-400">➜</span>
                                    <span class="text-slate-300">✓ Remote API connection established</span>
                                </div>
                                <div class="flex gap-3">
                                    <span class="text-slate-500 shrink-0"><?php echo esc_html(gmdate('H:i:s')); ?></span>
                                    <span class="text-sky-400">➜</span>
                                    <span class="text-slate-300">Waiting for Cloudflare authentication...</span>
                                </div>
                                <div class="flex gap-3">
                                    <span class="text-slate-500 shrink-0"><?php echo esc_html(gmdate('H:i:s')); ?></span>
                                    <span class="text-amber-300">➜</span>
                                    <span class="text-slate-300">Awaiting API Token input...</span>
                                    <span class="inline-block w-2 h-4 bg-amber-300 animate-pulse"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </aside>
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
