jQuery(document).ready(function($) {
    'use strict';

    // ─── Toast Notification System ───────────────────────────────────
    var toastContainer = null;

    function getToastContainer() {
        if (toastContainer && document.body.contains(toastContainer)) {
            return toastContainer;
        }
        toastContainer = document.createElement('div');
        toastContainer.id = 'wappress-toast-container';
        toastContainer.style.cssText = 'position:fixed;top:20px;right:20px;z-index:999999;display:flex;flex-direction:column;gap:10px;pointer-events:none;';
        document.body.appendChild(toastContainer);
        return toastContainer;
    }

    function wappressToast(message, type) {
        type = type || 'info';
        var container = getToastContainer();

        var icons = {
            success: 'check_circle',
            error: 'error',
            warning: 'warning',
            info: 'info'
        };
        var colors = {
            success: { bg: '#ecfdf5', border: '#a7f3d0', text: '#065f46', icon: '#059669' },
            error:   { bg: '#fef2f2', border: '#fecaca', text: '#991b1b', icon: '#dc2626' },
            warning: { bg: '#fffbeb', border: '#fde68a', text: '#92400e', icon: '#d97706' },
            info:    { bg: '#eff6ff', border: '#bfdbfe', text: '#1e40af', icon: '#07A3FF' }
        };
        var c = colors[type] || colors.info;
        var iconName = icons[type] || 'info';

        var toast = document.createElement('div');
        toast.style.cssText = 'pointer-events:auto;display:flex;align-items:center;gap:12px;padding:14px 20px;border-radius:12px;'
            + 'background:' + c.bg + ';border:1px solid ' + c.border + ';'
            + 'box-shadow:0 8px 24px rgba(0,0,0,0.12);min-width:300px;max-width:420px;'
            + 'font-family:Inter,system-ui,sans-serif;font-size:13px;line-height:1.5;color:' + c.text + ';'
            + 'transform:translateX(120%);transition:transform 0.35s cubic-bezier(0.21,1.02,0.73,1),opacity 0.3s;opacity:0;';

        toast.innerHTML = '<span class="material-symbols-outlined" style="font-size:22px;color:' + c.icon + ';flex-shrink:0;">' + iconName + '</span>'
            + '<span style="flex:1;font-weight:500;">' + escapeHtml(message) + '</span>'
            + '<button style="background:none;border:none;cursor:pointer;color:' + c.text + ';opacity:0.5;padding:0;line-height:1;font-size:18px;" onclick="this.parentElement.remove()">✕</button>';

        container.appendChild(toast);

        // Trigger slide-in animation
        requestAnimationFrame(function() {
            requestAnimationFrame(function() {
                toast.style.transform = 'translateX(0)';
                toast.style.opacity = '1';
            });
        });

        // Auto-dismiss after 5 seconds
        setTimeout(function() {
            toast.style.transform = 'translateX(120%)';
            toast.style.opacity = '0';
            setTimeout(function() {
                if (toast.parentElement) {
                    toast.remove();
                }
            }, 400);
        }, 5000);
    }

    // Hide default WordPress admin notices and convert to toasts
    function interceptWpNotices() {
        var notices = document.querySelectorAll('#wappress-dashboard-root .notice, #wappress-wizard-root .notice, #wappress-settings-root .notice');
        if (!notices.length) {
            notices = document.querySelectorAll('.wrap > .notice, .wrap > .updated, .wrap > .error');
        }
        notices.forEach(function(notice) {
            var text = (notice.textContent || '').trim();
            if (!text) { return; }
            var type = 'info';
            if (notice.classList.contains('notice-success') || notice.classList.contains('updated')) { type = 'success'; }
            else if (notice.classList.contains('notice-error') || notice.classList.contains('error')) { type = 'error'; }
            else if (notice.classList.contains('notice-warning')) { type = 'warning'; }
            notice.style.display = 'none';
            wappressToast(text, type);
        });
    }

    // Run after short delay to catch notices rendered by PHP
    setTimeout(interceptWpNotices, 200);


    function toBoolInt(value) {
        return Number(value) ? 1 : 0;
    }

    var currentStep = 1;
    var totalSteps = 2;
    var wappressCloudflareToken = toBoolInt(wappressAjax.cloudflareToken);
    var wappressCloudflareProject = toBoolInt(wappressAjax.cloudflareProject);
    var wappressCloudflareConnected = toBoolInt(wappressAjax.cloudflareConnected);
    var wappressCloudflareProjectReady = toBoolInt(wappressAjax.cloudflareProjectReady);
    var deployLogsPollTimer = null;
    var deployLastLogIndex = 0;
    var deployLogsPollInFlight = false;
    var activeDeployContext = null;

    function updateProgress(step) {
        var progress = ((step - 1) / totalSteps) * 100;
        $('.wappress-progress-fill').css('width', progress + '%');
    }

    function showStep(step) {
        $('.wappress-step').removeClass('active').hide();
        $('#wappress-step-' + step).addClass('active').fadeIn();
        $('.wappress-step-navigation').show();
        updateProgress(step);
        updateStepNavigation(step);
    }

    function updateStepNavigation(step) {
        var maxStep = getMaxCompletedStep();
        $('.wappress-step-item').each(function() {
            var stepNum = $(this).data('step');
            var $item = $(this);
            var $num = $item.find('.wappress-step-nav-number');
            var $label = $item.find('.wappress-step-nav-label');

            // Reset all classes first
            $item.removeClass('is-current is-completed is-disabled opacity-50 opacity-100');
            
            // Reset number classes - remove all possible state classes
            $num.attr('class', 'wappress-step-nav-number w-10 h-10 rounded-full flex items-center justify-center font-bold');
            
            // Reset label classes
            $label.attr('class', 'wappress-step-nav-label text-xs font-semibold');

            if (stepNum === step) {
                // Current step - blue active state
                $item.addClass('is-current opacity-100');
                $num.addClass('bg-[#07A3FF] text-white ring-4 ring-[#07A3FF]/30');
                $label.addClass('text-[#07A3FF] font-bold');
                return;
            }

            if (stepNum <= maxStep) {
                // Completed step - green
                $item.addClass('is-completed opacity-100');
                $num.addClass('bg-green-600 text-white ring-4 ring-green-100');
                $label.addClass('text-green-600');
                return;
            }

            // Disabled/upcoming step - gray
            $item.addClass('is-disabled opacity-50');
            $num.addClass('bg-slate-200 text-slate-500');
            $label.addClass('text-slate-400');
        });
    }

    function getMaxCompletedStep() {
        var completed = 0;
        // Step 1: Cloudflare token
        if (wappressCloudflareConnected) completed = 1;
        // Step 2: Cloudflare project
        if (wappressCloudflareProjectReady) completed = 2;
        return completed;
    }

    function showError(message) {
        $('#wappress-error').fadeIn();
        $('#wappress-error-message').text(message);
    }

    function hideError() {
        $('#wappress-error').hide();
    }

    function runStep(step, data) {
        data = data || {};
        data.step = step;
        data.nonce = wappressAjax.nonce;
        data.action = 'wappress_run_setup';

        var $btn = $('#wappress-step-' + step + '-btn');
        $btn.prop('disabled', true).text('Processing...');

        clearTerminal();
        logToTerminal('info', 'Starting Step ' + step + '...');

        switch(step) {
            case 1: // Cloudflare Token Step
                logToTerminal('command', 'Connecting to Cloudflare...');
                logToTerminal('info', 'Verifying Cloudflare API token...');
                break;
            case 2: // Cloudflare Worker Step
                if (data.use_existing_project === '1') {
                    logToTerminal('command', 'Using existing Cloudflare Worker...');
                    logToTerminal('info', 'Fetching Worker details...');
                    logToTerminal('info', 'Configuring Worker settings...');
                } else {
                    logToTerminal('command', 'Creating Cloudflare Worker...');
                    logToTerminal('info', 'Setting up static assets Worker...');
                }
                if (data.custom_domain) {
                    logToTerminal('info', 'Attaching custom domain: ' + data.custom_domain + ' ...');
                }
                break;
        }

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: data,
            success: function(response) {
                if (response.success) {
                    logToTerminal('success', '✓ Step ' + step + ' completed successfully');

                    if (response.data.logs && response.data.logs.length > 0) {
                        response.data.logs.forEach(function(log) {
                            logToTerminal(log.type, log.message);
                        });
                    }

                    if (step === 2) { // Final step for project setup
                        wappressCloudflareProject = 1;
                        wappressCloudflareProjectReady = 1;
                        showSuccess(response.data);
                    } else {
                        $('#wappress-step-' + step).hide();
                        
                        if (step === 1) { // Cloudflare Token step completed
                            wappressCloudflareToken = 1;
                            wappressCloudflareConnected = 1;
                        }
                        
                        currentStep++;
                        showStep(currentStep);
                    }
                } else {
                    logToTerminal('error', '✗ Error: ' + (response.data.message || 'An error occurred'));
                    showError(response.data.message || 'An error occurred');
                    $btn.prop('disabled', false).text('Retry');
                }
            },
            error: function() {
                logToTerminal('error', '✗ Network error. Please try again.');
                showError('Network error. Please try again.');
                $btn.prop('disabled', false).text('Retry');
            }
        });
    }

    function logToTerminal(type, message) {
        if (!$('#wappress-terminal-output').length) return;

        var $output = $('#wappress-terminal-output');
        var timestamp = new Date().toLocaleTimeString([], { hour12: false });
        var safeType = type || 'info';
        var safeMessage = escapeHtml(message);

        if ($output.hasClass('space-y-2')) {
            var c = terminalColorClass(safeType);
            $output.append(
                '<div class="flex gap-3">' +
                    '<span class="text-slate-500 shrink-0">' + escapeHtml(timestamp) + '</span>' +
                    '<span class="' + c + '">➜</span>' +
                    '<span class="text-slate-300">' + safeMessage + '</span>' +
                '</div>'
            );
        } else {
            $output.append(
                '<div><span class="timestamp">[' + escapeHtml(timestamp) + ']</span> <span class="' + escapeHtml(safeType) + '">' + safeMessage + '</span></div>'
            );
        }

        var $scrollable = $output.parent();
        $scrollable.scrollTop($scrollable[0].scrollHeight);
    }

    function clearTerminal() {
        $('#wappress-terminal-output').empty();
    }

    function showSuccess(data) {
        $('.wappress-step').removeClass('active').hide();
        $('#wappress-success').fadeIn();
        $('.wappress-progress-fill').css('width', '100%');
        $('.wappress-step-navigation').hide();

        if (data.project_url) {
            $('#wappress-cloudflare-preview-link').attr('href', data.project_url).show();
        } else {
            $('#wappress-cloudflare-preview-link').hide();
        }

        if (data.custom_domain && data.cloudflare_url) {
            $('#wappress-cloudflare-link').attr('href', data.cloudflare_url).show();
        } else if (data.project_url) {
            $('#wappress-cloudflare-link').attr('href', data.project_url).show();
        } else {
            $('#wappress-cloudflare-link').hide();
        }
    }

    function buildSuccessDataFromOptions() {
        return {
            project_url: wappressAjax.cloudflarePreviewUrl || '',
            cloudflare_url: wappressAjax.cloudflareUrl || '',
            custom_domain: wappressAjax.customDomain || ''
        };
    }

    function determineStartingStep() {
        // Step 1: Cloudflare token
        if (!wappressCloudflareConnected) return 1;
        // Step 2: Cloudflare project
        if (!wappressCloudflareProjectReady) return 2;
        return 1;
    }

    function initializeWizard() {
        if ($('#wappress-wizard-root').length === 0) return;

        currentStep = determineStartingStep();
        showStep(currentStep);

        // Step 1: Cloudflare Token Handlers
        $('#wappress-step-1-btn').on('click', function() {
            var cloudflareToken = $('#wappress-cloudflare-token').val().trim();
            if (!cloudflareToken) {
                wappressToast('Please enter Cloudflare token', 'warning');
                return;
            }
            runStep(1, { cloudflare_token: cloudflareToken });
        });

        // Step 2: Cloudflare Project Handlers
        $('#wappress-step-2-btn').on('click', function() {
            var projectMode = $('input[name="wappress-project-mode"]:checked').val() || 'create';
            
            if (projectMode === 'existing') {
                var existingProject = $('#wappress-existing-project').val();
                if (!existingProject) {
                    wappressToast('Please select a project', 'warning');
                    return;
                }
                var customDomain = $('#wappress-existing-custom-domain').val() ? $('#wappress-existing-custom-domain').val().trim() : '';
                var data = { use_existing_project: '1', existing_project: existingProject };
                if (customDomain) {
                    data.custom_domain = customDomain;
                }
                runStep(2, data);
            } else {
                var projectName = $('#wappress-project-name').val().trim();
                var customDomain = $('#wappress-custom-domain').val() ? $('#wappress-custom-domain').val().trim() : '';

                if (!projectName) {
                    wappressToast('Please enter project name', 'warning');
                    return;
                }
                var data = { project_name: projectName };
                if (customDomain) {
                    data.custom_domain = customDomain;
                }
                runStep(2, data);
            }
        });
    }

    $('#wappress-retry-btn').on('click', function() {
        hideError();
        $('#wappress-step-' + currentStep + '-btn').prop('disabled', false).text('Retry');
    });

    $('.wappress-step-item').on('click', function() {
        var step = $(this).data('step');
        var maxStep = getMaxCompletedStep();

        if (step <= maxStep || step < currentStep) {
            hideError();
            currentStep = step;
            showStep(currentStep);
        }
    });

    $(document).on('click', '#wappress-dashboard-root form button[name="wappress_export"], #wappress-dashboard-root form input[name="wappress_export"]', function(e) {
        e.preventDefault();
        var $form = $(this).closest('form');
        var $btn = $(this);

        if ($btn.hasClass('disabled')) {
            return;
        }

        deployLastLogIndex = 0;

        if (!$btn.data('original-label')) {
            var $label = $btn.find('#wappress-deploy-label');
            $btn.data('original-label', $btn.is('input') ? $btn.val() : ($label.length ? $label.text() : 'Push to Live'));
        }

        // Get export mode to determine button text
        var exportMode = $('#wappress-export-mode').val() || 'full';
        var buttonText = exportMode === 'static_only'
            ? 'Generating...'
            : (exportMode === 'r2_force_sync' ? 'Syncing R2...' : 'Deploying...');
        var terminalMessage = exportMode === 'static_only'
            ? 'Starting static generation...'
            : (exportMode === 'r2_force_sync' ? 'Starting full export & forced R2 image sync...' : 'Starting deployment process...');

        if ($btn.is('input')) {
            $btn.val(buttonText);
        } else {
            var $deployLabel = $btn.find('#wappress-deploy-label');
            if ($deployLabel.length) {
                $deployLabel.text(buttonText);
            } else {
                $btn.text(buttonText);
            }
        }

        $btn.addClass('disabled').prop('disabled', true);

        $('#wappress-deploy-status').fadeIn();
        function resetDeployButton($targetBtn) {
            if (!$targetBtn || !$targetBtn.length) return;
            $targetBtn.prop('disabled', false).removeClass('disabled');
            if ($targetBtn.is('input')) {
                $targetBtn.val($targetBtn.data('original-label') || 'Push to Live');
            } else {
                var $lbl = $targetBtn.find('#wappress-deploy-label');
                if ($lbl.length) {
                    $lbl.text($targetBtn.data('original-label') || 'Push to Live');
                } else {
                    $targetBtn.text($targetBtn.data('original-label') || 'Push to Live');
                }
            }
        }

        function finishDeployUi(isSuccess, detailMessage) {
            var successMsg = exportMode === 'static_only' ? 'Generate completed successfully!' : 'Deployment completed successfully!';
            var successStatus = exportMode === 'static_only' ? 'Generate completed successfully!' : 'Deploy completed successfully!';
            var failMsg = exportMode === 'static_only' ? 'Generate failed: ' : 'Deployment failed: ';
            var failStatus = exportMode === 'static_only' ? 'Generate failed. Please check logs.' : 'Deploy failed. Please check logs.';

            if (isSuccess) {
                appendTerminalOutput('success', '✓ ' + successMsg);
                $('#wappress-status-icon').text('✅');
                $('#wappress-status-text').text(successStatus);
            } else {
                appendTerminalOutput('error', '✗ ' + failMsg + (detailMessage || 'Unknown error'));
                $('#wappress-status-icon').text('❌');
                $('#wappress-status-text').text(failStatus);
            }

            resetDeployButton($btn);
            activeDeployContext = null;
            maybeShowTerminalCloseButton();
        }

        activeDeployContext = {
            exportMode: exportMode,
            bgMonitoring: false,
            finish: finishDeployUi
        };

        $('#wappress-status-icon').text('⏳');
        $('#wappress-status-text').text('Exporting static files...');

        openTerminal();
        appendTerminalOutput('info', terminalMessage);
        appendTerminalOutput('info', 'Connecting to server...');
        startDeployLogsPolling();

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: $form.serialize() + '&action=wappress_stream_deploy&nonce=' + encodeURIComponent(wappressAjax.nonce),
            success: function(response) {
                stopDeployLogsPolling(true);
                if (response && response.success) {
                    finishDeployUi(true);
                } else {
                    finishDeployUi(false, (response && response.data && response.data.message) ? response.data.message : 'Unknown error');
                }
            },
            error: function(xhr, status, error) {
                // Reverse proxies (Nginx/Cloudflare) often return 504/502/524 while PHP continues deploying in the background.
                var isGatewayTimeout = xhr && (xhr.status === 504 || xhr.status === 502 || xhr.status === 524 || xhr.status === 0 || status === 'timeout');
                if (isGatewayTimeout && activeDeployContext) {
                    activeDeployContext.bgMonitoring = true;
                    appendTerminalOutput('warning', 'HTTP ' + (xhr.status || 'timeout') + ' (' + (error || status) + ') — deployment is still running in the background. Monitoring logs...');
                    $('#wappress-status-text').text('Running in background (monitoring logs)...');
                    return;
                }

                stopDeployLogsPolling(true);
                finishDeployUi(false, 'Network error: ' + (error || status || 'Unknown error'));
            }
        });
    });



    $('#wappress-add-custom-domain-btn').on('click', function() {
        var domain = $('#wappress-admin-custom-domain').val() ? $('#wappress-admin-custom-domain').val().trim() : '';

        if (!domain) {
            wappressToast('Please enter a domain', 'warning');
            return;
        }

        openTerminal();
        appendTerminalOutput('info', 'Adding custom domain: ' + domain + ' ...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_add_custom_domain',
                nonce: wappressAjax.nonce,
                domain: domain
            },
            success: function(response) {
                if (response && response.success) {
                    appendTerminalOutput('success', '✓ Custom domain request submitted');
                    if (response.data && response.data.logs && Array.isArray(response.data.logs)) {
                        response.data.logs.forEach(function(log) {
                            appendTerminalOutput(log.type, log.message);
                        });
                    }
                    maybeShowTerminalCloseButton();
                    setTimeout(function() {
                        location.reload();
                    }, 1500);
                    return;
                }

                appendTerminalOutput('error', '✗ Error: ' + ((response && response.data && response.data.message) ? response.data.message : 'An error occurred'));
                maybeShowTerminalCloseButton();
            },
            error: function(xhr, status, error) {
                appendTerminalOutput('error', '✗ Network error: ' + (error || 'Unknown error'));
                maybeShowTerminalCloseButton();
            }
        });
    });

    function fetchDeployLogs() {
        if (deployLogsPollInFlight) {
            return;
        }
        deployLogsPollInFlight = true;

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_get_deploy_logs',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                if (!response || !response.success || !response.data || !response.data.logs) {
                    return;
                }

                var logs = response.data.logs;
                if (!Array.isArray(logs)) {
                    return;
                }

                if (deployLastLogIndex > logs.length) {
                    deployLastLogIndex = 0;
                }

                var newLogs = logs.slice(deployLastLogIndex);
                if (newLogs.length > 0) {
                    newLogs.forEach(function(log) {
                        appendTerminalLog(log);
                    });
                    deployLastLogIndex = logs.length;
                }

                // If HTTP request hit 504 Gateway Timeout, detect completion/failure via server deploy state.
                var state = response.data.state || null;
                if (activeDeployContext && activeDeployContext.bgMonitoring && state && state.status) {
                    if (state.status === 'completed') {
                        stopDeployLogsPolling(false);
                        activeDeployContext.finish(true);
                    } else if (state.status === 'failed') {
                        stopDeployLogsPolling(false);
                        activeDeployContext.finish(false, state.message || 'Deployment failed');
                    }
                }
            },
            complete: function() {
                deployLogsPollInFlight = false;
            }
        });
    }

    function startDeployLogsPolling() {
        stopDeployLogsPolling(false);
        fetchDeployLogs();
        deployLogsPollTimer = setInterval(fetchDeployLogs, 1000);
    }

    function stopDeployLogsPolling(finalFetch) {
        if (deployLogsPollTimer) {
            clearInterval(deployLogsPollTimer);
            deployLogsPollTimer = null;
        }
        if (finalFetch) {
            fetchDeployLogs();
        }
    }

    function isInlineTerminal() {
        var $terminal = $('#wappress-terminal-modal');
        return $terminal.length && $terminal.hasClass('wappress-terminal-inline');
    }

    function maybeShowTerminalCloseButton() {
        if (isInlineTerminal()) {
            return;
        }
        $('#wappress-close-terminal-btn').show();
    }

    function openTerminal() {
        if ($('#wappress-terminal-output').length) {
            $('#wappress-terminal-output').empty();
        }

        if (isInlineTerminal()) {
            $('#wappress-close-terminal-btn').hide();
            return;
        }

        if ($('#wappress-terminal-modal').length) {
            $('#wappress-terminal-modal').fadeIn();
            $('#wappress-close-terminal-btn').hide();
            document.body.style.overflow = 'hidden';
        }
    }

    function closeTerminal() {
        if (isInlineTerminal()) {
            return;
        }
        if ($('#wappress-terminal-modal').length) {
            $('#wappress-terminal-modal').fadeOut();
            document.body.style.overflow = 'auto';
        }
    }

    function escapeHtml(text) {
        return String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function terminalColorClass(type) {
        switch (type) {
            case 'success':
                return 'text-green-400';
            case 'error':
                return 'text-rose-400';
            case 'warning':
                return 'text-amber-300';
            case 'command':
                return 'text-sky-300';
            default:
                return 'text-sky-400';
        }
    }

    function appendTerminalOutput(type, message) {
        var $output = $('#wappress-terminal-output');
        if (!$output.length) {
            return;
        }

        var timestamp = new Date().toLocaleTimeString([], { hour12: false });
        var safeMessage = escapeHtml(message);
        var safeType = type || 'info';

        if ($output.hasClass('space-y-2')) {
            var c = terminalColorClass(safeType);
            $output.append(
                '<div class="flex gap-3">' +
                    '<span class="text-slate-500 shrink-0">' + escapeHtml(timestamp) + '</span>' +
                    '<span class="' + c + '">➜</span>' +
                    '<span class="' + c + ' font-bold">' + safeMessage + '</span>' +
                '</div>'
            );
        } else {
            $output.append(
                '<div><span class="timestamp">[' + escapeHtml(timestamp) + ']</span> <span class="' + escapeHtml(safeType) + '">' + safeMessage + '</span></div>'
            );
        }

        var $scrollable = $output.parent();
        $scrollable.scrollTop($scrollable[0].scrollHeight);
    }

    function appendTerminalLog(log) {
        if (!log || typeof log.message !== 'string') {
            return;
        }

        var $output = $('#wappress-terminal-output');
        if (!$output.length) {
            return;
        }

        var ts = log.timestamp
            ? new Date(log.timestamp * 1000).toLocaleTimeString([], { hour12: false })
            : new Date().toLocaleTimeString([], { hour12: false });
        var type = log.type || 'info';

        var safeMessage = escapeHtml(log.message);
        var safeType = type || 'info';

        if ($output.hasClass('space-y-2')) {
            var c = terminalColorClass(safeType);
            $output.append(
                '<div class="flex gap-3">' +
                    '<span class="text-slate-500 shrink-0">' + escapeHtml(ts) + '</span>' +
                    '<span class="' + c + '">➜</span>' +
                    '<span class="text-slate-300">' + safeMessage + '</span>' +
                '</div>'
            );
        } else {
            $output.append(
                '<div><span class="timestamp">[' + escapeHtml(ts) + ']</span> <span class="' + escapeHtml(safeType) + '">' + safeMessage + '</span></div>'
            );
        }

        var $scrollable = $output.parent();
        $scrollable.scrollTop($scrollable[0].scrollHeight);
    }

    function openTokenModal(tokenType) {
        if (!$('#wappress-token-modal').length) {
            return;
        }

        var title = 'Update Cloudflare Token';
        var placeholder = 'Your Cloudflare API Token';

        $('#wappress-token-modal-title').text(title);
        $('#wappress-token-modal-type').val('cloudflare');
        $('#wappress-token-modal-input').val('').attr('placeholder', placeholder);
        $('#wappress-token-modal-status').text('').css('color', '');

        $('#wappress-token-modal').css('display', 'flex').hide().fadeIn();
        document.body.style.overflow = 'hidden';
    }

    function closeTokenModal() {
        if (!$('#wappress-token-modal').length) {
            return;
        }
        $('#wappress-token-modal').fadeOut();
        document.body.style.overflow = 'auto';
    }

    $(document).on('click', '.wappress-change-token-btn', function() {
        var tokenType = $(this).data('token-type');
        openTokenModal(tokenType);
    });

    $(document).on('click', '#wappress-token-modal-cancel', function() {
        closeTokenModal();
    });

    $(document).on('click', '#wappress-token-modal .wappress-modal-close', function() {
        closeTokenModal();
    });

    $(document).on('click', '#wappress-token-modal', function(e) {
        if (e.target === this) {
            closeTokenModal();
        }
    });

    $(document).on('click', '#wappress-token-modal-save', function() {
        var tokenType = $('#wappress-token-modal-type').val();
        var token = $('#wappress-token-modal-input').val() ? $('#wappress-token-modal-input').val().trim() : '';

        if (!tokenType) {
            $('#wappress-token-modal-status').text('Token type is missing.').css('color', '#dc3232');
            return;
        }
        if (!token) {
            $('#wappress-token-modal-status').text('Please enter a token.').css('color', '#dc3232');
            return;
        }

        var $btn = $(this);
        $btn.prop('disabled', true).text('Updating...');
        $('#wappress-token-modal-status').text('Validating token...').css('color', '#07A3FF');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_update_token',
                nonce: wappressAjax.nonce,
                token_type: tokenType,
                token: token
            },
            success: function(response) {
                if (response && response.success) {
                    $('#wappress-token-modal-status').text('Token updated successfully.').css('color', '#46b450');
                    setTimeout(function() {
                        location.reload();
                    }, 800);
                    return;
                }

                var message = (response && response.data && response.data.message) ? response.data.message : 'An error occurred';
                $('#wappress-token-modal-status').text(message).css('color', '#dc3232');
            },
            error: function(xhr, status, error) {
                $('#wappress-token-modal-status').text('Network error: ' + (error || 'Unknown error')).css('color', '#dc3232');
            },
            complete: function() {
                $btn.prop('disabled', false).text('Update Token');
            }
        });
    });

    // Cloudflare Project Mode Toggle Handler
    var cloudflareProjectsCache = null;
    var cloudflareProjectsFetching = false;

    $('input[name="wappress-project-mode"]').on('change', function() {
        var mode = $(this).val();
        
        // Update toggle button styles
        $('.wappress-project-mode-option .wappress-project-mode-label').each(function() {
            var $label = $(this);
            var $input = $label.closest('.wappress-project-mode-option').find('input');
            
            if ($input.val() === mode) {
                $label.removeClass('bg-slate-50 text-slate-600 hover:bg-slate-100').addClass('bg-[#07A3FF] text-white');
            } else {
                $label.removeClass('bg-[#07A3FF] text-white').addClass('bg-slate-50 text-slate-600 hover:bg-slate-100');
            }
        });

        // Toggle form visibility
        if (mode === 'existing') {
            $('#wappress-create-project-form').hide();
            $('#wappress-existing-project-form').show();
            $('#wappress-step-2-btn').text('Use Worker');
            
            // Fetch projects if not already cached
            if (!cloudflareProjectsCache && !cloudflareProjectsFetching) {
                fetchCloudflareProjects();
            }
        } else {
            $('#wappress-create-project-form').show();
            $('#wappress-existing-project-form').hide();
            $('#wappress-step-2-btn').text('Create Project');
        }
    });

    function fetchCloudflareProjects() {
        cloudflareProjectsFetching = true;
        $('#wappress-projects-loading').show();
        $('#wappress-projects-container').hide();
        $('#wappress-projects-error').hide();

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_get_cloudflare_projects',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                cloudflareProjectsFetching = false;
                $('#wappress-projects-loading').hide();

                if (response.success && response.data.projects) {
                    cloudflareProjectsCache = response.data.projects;
                    renderProjectsList(cloudflareProjectsCache);
                    $('#wappress-projects-container').show();
                } else {
                    $('#wappress-projects-error-message').text(response.data.message || 'Failed to load projects');
                    $('#wappress-projects-error').show();
                }
            },
            error: function(xhr, status, error) {
                cloudflareProjectsFetching = false;
                $('#wappress-projects-loading').hide();
                $('#wappress-projects-error-message').text('Network error: ' + (error || 'Unknown error'));
                $('#wappress-projects-error').show();
            }
        });
    }

    function renderProjectsList(projects, filter) {
        var $list = $('#wappress-projects-list');
        $list.empty();

        var filteredProjects = projects;
        if (filter && filter.trim()) {
            var lowerFilter = filter.toLowerCase();
            filteredProjects = projects.filter(function(project) {
                return project.name.toLowerCase().indexOf(lowerFilter) !== -1 ||
                       project.subdomain.toLowerCase().indexOf(lowerFilter) !== -1;
            });
        }

        if (filteredProjects.length === 0) {
            $list.html('<div class="px-4 py-3 text-sm text-slate-500 text-center">No projects found</div>');
            return;
        }

        filteredProjects.forEach(function(project) {
            var selected = $('#wappress-existing-project').val() === project.name;
            var sourceLabel = project.source || 'Direct Upload';
            var $item = $(
                '<div class="wappress-project-item px-4 py-3 cursor-pointer hover:bg-slate-50 transition-colors' + (selected ? ' bg-sky-50' : '') + '" data-project="' + escapeHtml(project.name) + '">' +
                    '<div class="flex items-center justify-between">' +
                        '<div class="flex-1 min-w-0">' +
                            '<div class="font-semibold text-sm text-slate-800 truncate">' + escapeHtml(project.name) + '</div>' +
                            '<div class="text-xs text-slate-500 truncate">' + escapeHtml(project.subdomain) + '</div>' +
                        '</div>' +
                        '<div class="flex items-center gap-2 ml-2">' +
                            '<span class="text-xs px-2 py-0.5 rounded bg-sky-100 text-sky-700">' + escapeHtml(sourceLabel) + '</span>' +
                            (selected ? '<span class="material-symbols-outlined text-[#07A3FF]">check_circle</span>' : '') +
                        '</div>' +
                    '</div>' +
                '</div>'
            );
            $list.append($item);
        });
    }

    $(document).on('click', '.wappress-project-item', function() {
        var projectName = $(this).data('project');
        $('#wappress-existing-project').val(projectName);
        
        // Update visual selection
        $('.wappress-project-item').removeClass('bg-sky-50').find('.material-symbols-outlined').remove();
        $(this).addClass('bg-sky-50');
        $(this).find('.flex.items-center.gap-2').append('<span class="material-symbols-outlined text-[#07A3FF]">check_circle</span>');
    });

    $('#wappress-project-search').on('input', function() {
        var filter = $(this).val();
        if (cloudflareProjectsCache) {
            renderProjectsList(cloudflareProjectsCache, filter);
        }
    });

    $('#wappress-projects-retry').on('click', function() {
        cloudflareProjectsCache = null;
        fetchCloudflareProjects();
    });

    if ($('#wappress-step-1').length) {
        if (wappressCloudflareProjectReady) {
            showSuccess(buildSuccessDataFromOptions());
        } else {
            currentStep = determineStartingStep();
            showStep(currentStep);
            updateStepNavigation(currentStep);
        }
    }

    // Deploy dropdown toggle
    $(document).on('click', '#wappress-dropdown-toggle', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $('#wappress-dropdown-menu').toggleClass('hidden');
    });

    // Close dropdown when clicking outside
    $(document).on('click', function(e) {
        if (!$(e.target).closest('#wappress-deploy-dropdown').length) {
            $('#wappress-dropdown-menu').addClass('hidden');
        }
    });

    // Deploy option selection
    $(document).on('click', '.wappress-deploy-option', function(e) {
        e.preventDefault();
        var mode = $(this).data('mode');
        var icon = $(this).data('icon');
        var label = $(this).data('label');

        // Update hidden input
        $('#wappress-export-mode').val(mode);

        // Update button appearance
        $('#wappress-deploy-icon').text(icon);
        $('#wappress-deploy-label').text(label);

        // Close dropdown
        $('#wappress-dropdown-menu').addClass('hidden');
    });

    // Static Forms provider field visibility toggle
    function syncStaticFormProviderFields() {
        var $provider = $('#wappress_forms_provider');
        if (!$provider.length) return;
        var val = $provider.val();
        $('#wappress-forms-mailgun-fields').toggleClass('hidden', val !== 'mailgun');
        $('#wappress-forms-webhook-fields').toggleClass('hidden', val !== 'webhook');
        $('#wappress-forms-email-fields').toggleClass('hidden', val === 'webhook');
    }

    $(document).on('change', '#wappress_forms_provider', syncStaticFormProviderFields);
    syncStaticFormProviderFields();

    // ─── Cloudflare R2 Image Storage Controls ────────────────────────
    function syncR2AuthFields() {
        var $mode = $('#wappress_r2_auth_mode');
        if (!$mode.length) return;
        var isS3 = $mode.val() === 's3_keys';
        $('#wappress-r2-s3-fields').toggleClass('hidden', !isS3);
    }

    $(document).on('change', '#wappress_r2_auth_mode', syncR2AuthFields);
    syncR2AuthFields();

    $(document).on('click', '#wappress-r2-load-buckets-btn', function() {
        var $btn = $(this);
        var origHtml = $btn.html();
        var $list = $('#wappress-r2-buckets-list');

        $btn.prop('disabled', true).text('Loading...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_r2_list_buckets',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                if (response && response.success && response.data && Array.isArray(response.data.buckets)) {
                    var buckets = response.data.buckets;
                    $list.empty().removeClass('hidden');
                    if (buckets.length === 0) {
                        $list.html('<div class="px-4 py-3 text-xs text-slate-500 text-center">No R2 buckets found in this Cloudflare account. Enter a name above and click "Create Bucket".</div>');
                        return;
                    }
                    var currentVal = ($('#wappress_r2_bucket').val() || '').trim();
                    buckets.forEach(function(b) {
                        var isSelected = currentVal === b.name;
                        var meta = b.location ? ('Location: ' + b.location) : 'Cloudflare R2';
                        $list.append(
                            '<div class="wappress-r2-bucket-item px-4 py-3 cursor-pointer hover:bg-slate-50 transition-colors flex items-center justify-between' + (isSelected ? ' bg-sky-50' : '') + '" data-bucket="' + escapeHtml(b.name) + '">' +
                                '<div>' +
                                    '<div class="font-semibold text-xs font-mono text-slate-800">' + escapeHtml(b.name) + '</div>' +
                                    '<div class="text-xs text-slate-500">' + escapeHtml(meta) + '</div>' +
                                '</div>' +
                                (isSelected ? '<span class="material-symbols-outlined text-[#07A3FF] text-base">check_circle</span>' : '<span class="text-xs text-[#07A3FF] font-semibold">Select</span>') +
                            '</div>'
                        );
                    });
                } else {
                    var msg = (response && response.data && response.data.message) ? response.data.message : 'Failed to list R2 buckets.';
                    wappressToast(msg, 'error');
                }
            },
            error: function() {
                wappressToast('Network error while loading R2 buckets.', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).html(origHtml);
            }
        });
    });

    $(document).on('click', '.wappress-r2-bucket-item', function() {
        var name = $(this).data('bucket');
        if (!name) return;
        $('#wappress_r2_bucket').val(name);
        $('#wappress-r2-buckets-list').addClass('hidden');
        wappressToast('Selected R2 bucket: ' + name + ' (remember to Save All Settings)', 'info');
    });

    $(document).on('click', '#wappress-r2-create-bucket-btn', function() {
        var $btn = $(this);
        var origHtml = $btn.html();
        var bucketName = ($('#wappress_r2_bucket').val() || '').trim();

        if (!bucketName) {
            bucketName = ($('#wappress_r2_bucket').attr('placeholder') || '').trim();
        }
        if (!bucketName) {
            wappressToast('Please enter a bucket name first (e.g. mysite-images).', 'warning');
            return;
        }

        $btn.prop('disabled', true).text('Creating...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_r2_create_bucket',
                nonce: wappressAjax.nonce,
                bucket_name: bucketName
            },
            success: function(response) {
                if (response && response.success && response.data) {
                    if (response.data.name) {
                        $('#wappress_r2_bucket').val(response.data.name);
                    }
                    wappressToast(response.data.message || 'R2 bucket created!', 'success');
                } else {
                    var msg = (response && response.data && response.data.message) ? response.data.message : 'Failed to create R2 bucket.';
                    wappressToast(msg, 'error');
                }
            },
            error: function() {
                wappressToast('Network error while creating R2 bucket.', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).html(origHtml);
            }
        });
    });

    $(document).on('click', '#wappress-r2-test-btn', function() {
        var $btn = $(this);
        var origHtml = $btn.html();
        var bucketName = ($('#wappress_r2_bucket').val() || '').trim();

        $btn.prop('disabled', true).text('Testing...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_r2_test_connection',
                nonce: wappressAjax.nonce,
                bucket_name: bucketName
            },
            success: function(response) {
                if (response && response.success) {
                    wappressToast((response.data && response.data.message) ? response.data.message : 'R2 connection successful!', 'success');
                } else {
                    var msg = (response && response.data && response.data.message) ? response.data.message : 'R2 connection test failed.';
                    wappressToast(msg, 'error');
                }
            },
            error: function() {
                wappressToast('Network error while testing R2 connection.', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).html(origHtml);
            }
        });
    });

    $(document).on('click', '#wappress-r2-reset-cache-btn', function() {
        var $btn = $(this);
        if (!window.confirm('Clear the local R2 SHA-256 sync cache? Your next deploy will re-upload all images to Cloudflare R2.')) {
            return;
        }
        var origHtml = $btn.html();
        $btn.prop('disabled', true).text('Clearing...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_r2_reset_cache',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                if (response && response.success) {
                    wappressToast((response.data && response.data.message) ? response.data.message : 'R2 sync cache cleared.', 'success');
                } else {
                    var msg = (response && response.data && response.data.message) ? response.data.message : 'Failed to clear R2 sync cache.';
                    wappressToast(msg, 'error');
                }
            },
            error: function() {
                wappressToast('Network error while clearing R2 sync cache.', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).html(origHtml);
            }
        });
    });

    // Send test email for Static Forms configuration
    $(document).on('click', '#wappress-test-form-email-btn', function() {
        var $btn = $(this);
        var origHtml = $btn.html();
        $btn.prop('disabled', true).text('Sending...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_test_form_email',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                if (response && response.success) {
                    wappressToast((response.data && response.data.message) ? response.data.message : 'Test email sent!', 'success');
                } else {
                    var msg = (response && response.data && response.data.message) ? response.data.message : 'Failed to send test email.';
                    wappressToast(msg, 'error');
                }
            },
            error: function() {
                wappressToast('Network error while sending test email.', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).html(origHtml);
            }
        });
    });

    // ─── MCP Server Token & Copy Helpers ─────────────────────────────
    function buildMcpConfigSnippet(endpoint, token) {
        return JSON.stringify({
            mcpServers: {
                wappress: {
                    url: endpoint || (wappressAjax.mcpEndpointUrl || ''),
                    headers: {
                        Authorization: 'Bearer ' + (token || 'YOUR_WAPPRESS_MCP_TOKEN')
                    }
                }
            }
        }, null, 2);
    }

    function copyTextToClipboard(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function(resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.focus();
            ta.select();
            try {
                var ok = document.execCommand('copy');
                document.body.removeChild(ta);
                if (ok) { resolve(); } else { reject(new Error('Copy failed')); }
            } catch (err) {
                document.body.removeChild(ta);
                reject(err);
            }
        });
    }

    $(document).on('click', '.wappress-copy-btn', function() {
        var $btn = $(this);
        var selector = $btn.data('copy-target');
        var $target = $(selector);
        if (!$target.length) {
            return;
        }
        var text = $target.is('input, textarea') ? String($target.val() || '') : String($target.text() || '');
        if (!text) {
            return;
        }

        copyTextToClipboard(text).then(function() {
            wappressToast('Copied to clipboard!', 'success');
        }).catch(function() {
            wappressToast('Could not copy automatically. Please copy manually.', 'warning');
        });
    });

    $('#wappress-mcp-generate-token-btn').on('click', function() {
        var $btn = $(this);
        var origHtml = $btn.html();
        $btn.prop('disabled', true).text('Generating...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_generate_mcp_token',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                if (response && response.success && response.data) {
                    var token = response.data.token || '';
                    var masked = response.data.masked || '';
                    var endpoint = response.data.endpoint || $('#wappress_mcp_endpoint').val() || '';

                    $('#wappress-mcp-token-status').text(masked);
                    $('#wappress-mcp-new-token-input').val(token);
                    $('#wappress-mcp-new-token-box').removeClass('hidden');
                    $('#wappress-mcp-revoke-token-btn').removeClass('hidden');
                    $('#wappress-mcp-config-snippet').text(buildMcpConfigSnippet(endpoint, token));
                    wappressToast(response.data.message || 'MCP Bearer token generated!', 'success');
                } else {
                    var msg = (response && response.data && response.data.message) ? response.data.message : 'Failed to generate MCP token.';
                    wappressToast(msg, 'error');
                }
            },
            error: function() {
                wappressToast('Network error while generating MCP token.', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).html(origHtml);
                $('#wappress-mcp-generate-label').text('Regenerate Token');
            }
        });
    });

    $('#wappress-mcp-revoke-token-btn').on('click', function() {
        var $btn = $(this);
        if (!window.confirm('Revoke the active WapPress MCP Bearer token? Connected AI agents using this token will lose access immediately.')) {
            return;
        }
        $btn.prop('disabled', true).text('Revoking...');

        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_revoke_mcp_token',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                if (response && response.success) {
                    var endpoint = (response.data && response.data.endpoint) || $('#wappress_mcp_endpoint').val() || '';
                    $('#wappress-mcp-token-status').text('Not generated');
                    $('#wappress-mcp-new-token-input').val('');
                    $('#wappress-mcp-new-token-box').addClass('hidden');
                    $('#wappress-mcp-revoke-token-btn').addClass('hidden');
                    $('#wappress-mcp-generate-label').text('Generate Token');
                    $('#wappress-mcp-config-snippet').text(buildMcpConfigSnippet(endpoint, ''));
                    wappressToast((response.data && response.data.message) || 'MCP Bearer token revoked.', 'success');
                } else {
                    var msg = (response && response.data && response.data.message) ? response.data.message : 'Failed to revoke MCP token.';
                    wappressToast(msg, 'error');
                }
            },
            error: function() {
                wappressToast('Network error while revoking MCP token.', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).text('Revoke');
            }
        });
    });

    window.closeTerminal = closeTerminal;
    window.openTerminal = openTerminal;

    // Load last deployment logs on Dashboard open (if any exist).
    if ($('#wappress-dashboard-root').length && $('#wappress-terminal-output').length) {
        $.ajax({
            url: wappressAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'wappress_get_deploy_logs',
                nonce: wappressAjax.nonce
            },
            success: function(response) {
                if (response && response.success && response.data && Array.isArray(response.data.logs) && response.data.logs.length > 0) {
                    $('#wappress-terminal-output').empty();
                    response.data.logs.forEach(function(log) {
                        appendTerminalLog(log);
                    });
                    deployLastLogIndex = response.data.logs.length;
                }
            }
        });
    }

    initializeWizard();
});
