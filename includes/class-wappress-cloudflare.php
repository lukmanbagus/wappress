<?php
/**
 * WapPress Cloudflare Workers Static Assets Client
 *
 * Handles Cloudflare API authentication, Worker creation/selection,
 * custom domain attachment, and 4-step Static Assets Direct Upload deployment.
 */

defined('ABSPATH') || exit;

class WapPress_Cloudflare {

    /** @var string Plugin directory path */
    private $plugin_dir;

    /** @var callable Deploy log callback */
    private $log_callback;

    /** @var WapPress_Forms|null */
    private $forms;

    /**
     * @param string              $plugin_dir   Plugin directory path.
     * @param callable            $log_callback Callback for logging: function($type, $message).
     * @param WapPress_Forms|null $forms        Static forms handler instance.
     */
    public function __construct($plugin_dir, $log_callback, $forms = null) {
        $this->plugin_dir   = $plugin_dir;
        $this->log_callback = $log_callback;
        $this->forms        = $forms;
    }

    private function log($type, $message) {
        if (is_callable($this->log_callback)) {
            call_user_func($this->log_callback, $type, $message);
        }
    }

    /**
     * Verify Cloudflare API token and save account info.
     *
     * @param string $token Cloudflare API token.
     * @return array
     * @throws Exception If verification fails.
     */
    public function connect($token) {
        $logs  = [];
        $token = is_string($token) ? trim($token) : '';

        if ($token === '') {
            throw new Exception('Cloudflare token is required');
        }

        $logs[] = ['type' => 'info', 'message' => 'Verifying Cloudflare API token...'];

        $response = wp_remote_get('https://api.cloudflare.com/client/v4/user/tokens/verify', [
            'timeout' => 30,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'Content-Type'  => 'application/json',
            ],
        ]);

        if (is_wp_error($response)) {
            throw new Exception('Failed to connect to Cloudflare: ' . $response->get_error_message());
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['success'])) {
            throw new Exception('Invalid Cloudflare token');
        }

        update_option('wappress_cloudflare_token', $token);

        $accounts_response = wp_remote_get('https://api.cloudflare.com/client/v4/accounts', [
            'timeout' => 30,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'Content-Type'  => 'application/json',
            ],
        ]);

        if (is_wp_error($accounts_response)) {
            throw new Exception('Failed to fetch Cloudflare accounts: ' . $accounts_response->get_error_message());
        }

        $accounts_body = json_decode(wp_remote_retrieve_body($accounts_response), true);
        if (!is_array($accounts_body) || empty($accounts_body['success']) || empty($accounts_body['result'][0]['id'])) {
            throw new Exception('No Cloudflare accounts found for this token');
        }

        $account_id   = (string) $accounts_body['result'][0]['id'];
        $account_name = (string) ($accounts_body['result'][0]['name'] ?? $account_id);

        update_option('wappress_cloudflare_account_id', $account_id);

        // Pre-fetch workers.dev subdomain if available.
        $workers_subdomain = $this->fetch_workers_subdomain($account_id, $token);
        if ($workers_subdomain !== '') {
            update_option('wappress_workers_subdomain', $workers_subdomain);
        }

        $logs[] = ['type' => 'success', 'message' => 'Cloudflare token validated'];
        $logs[] = ['type' => 'success', 'message' => 'Account: ' . $account_name];

        return [
            'message'      => 'Cloudflare connected successfully',
            'account_name' => $account_name,
            'logs'         => $logs,
        ];
    }

    /**
     * Update Cloudflare API token from Settings modal.
     *
     * @param string $token New API token.
     * @throws Exception If invalid.
     */
    public function update_token($token) {
        $this->connect($token);
    }

    /**
     * Fetch existing Cloudflare Workers scripts for the account.
     *
     * @return array
     * @throws Exception On API error.
     */
    public function get_projects() {
        $token      = (string) get_option('wappress_cloudflare_token', '');
        $account_id = (string) get_option('wappress_cloudflare_account_id', '');

        if ($token === '') {
            throw new Exception('Cloudflare token not configured');
        }
        if ($account_id === '') {
            throw new Exception('Cloudflare account ID not configured');
        }

        $workers_subdomain = $this->fetch_workers_subdomain($account_id, $token);
        if ($workers_subdomain !== '') {
            update_option('wappress_workers_subdomain', $workers_subdomain);
        }

        $response = wp_remote_get("https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/scripts", [
            'timeout' => 30,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'Content-Type'  => 'application/json',
            ],
        ]);

        if (is_wp_error($response)) {
            throw new Exception('Failed to fetch workers: ' . $response->get_error_message());
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code !== 200 || !is_array($body) || empty($body['success'])) {
            $error_msg = $body['errors'][0]['message'] ?? ('HTTP ' . $status_code);
            throw new Exception('Cloudflare API error: ' . $error_msg);
        }

        $all_projects = [];
        if (isset($body['result']) && is_array($body['result'])) {
            foreach ($body['result'] as $worker) {
                $name        = (string) ($worker['id'] ?? ($worker['script'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $created_on  = (string) ($worker['created_on'] ?? '');
                $workers_url = $this->build_workers_url($name, $workers_subdomain);
                $host_label  = preg_replace('#^https?://#i', '', $workers_url);

                $all_projects[] = [
                    'name'        => $name,
                    'subdomain'   => $host_label,
                    'created_on'  => $created_on,
                    'domains'     => [],
                    'source'      => 'Worker',
                    'preview_url' => $workers_url,
                ];
            }
        }

        return $all_projects;
    }

    /**
     * Create a new Cloudflare Worker with initial placeholder index.html.
     *
     * @param string $project_name      Worker script name.
     * @param string $custom_domain_raw Optional custom domain.
     * @return array
     * @throws Exception On failure.
     */
    public function create_project($project_name = '', $custom_domain_raw = '') {
        $logs              = [];
        $token             = (string) get_option('wappress_cloudflare_token', '');
        $account_id        = (string) get_option('wappress_cloudflare_account_id', '');
        $project_name      = is_string($project_name) && trim($project_name) !== '' ? sanitize_title(trim($project_name)) : 'wappress-site';
        $custom_domain_raw = is_string($custom_domain_raw) ? $custom_domain_raw : '';
        $custom_domain     = $this->normalize_custom_domain($custom_domain_raw);

        if ($token === '' || $account_id === '') {
            throw new Exception('Cloudflare credentials not configured');
        }

        $logs[] = ['type' => 'info', 'message' => 'Creating Cloudflare Worker: ' . $project_name];

        $workers_subdomain = $this->fetch_workers_subdomain($account_id, $token);
        if ($workers_subdomain !== '') {
            update_option('wappress_workers_subdomain', $workers_subdomain);
            $logs[] = ['type' => 'info', 'message' => 'workers.dev subdomain: ' . $workers_subdomain];
        }

        $logs[] = ['type' => 'info', 'message' => 'Deploying initial assets to Worker...'];

        $template_path = $this->plugin_dir . 'templates/worker-index.html';
        $html_content  = file_exists($template_path)
            ? (string) file_get_contents($template_path)
            : '<html><body><h1>Deployed with WapPress</h1></body></html>';

        $html_hash     = substr(hash('sha256', base64_encode($html_content) . 'html'), 0, 32);
        $init_manifest = ['/index.html' => ['hash' => $html_hash, 'size' => strlen($html_content)]];

        $session_raw = $this->api_raw(
            'POST',
            "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/scripts/{$project_name}/assets-upload-session",
            $token,
            wp_json_encode(['manifest' => $init_manifest]),
            ['Content-Type: application/json']
        );

        if ($session_raw['http_code'] !== 200) {
            throw new Exception('Failed to start asset upload session: ' . substr($session_raw['body'], 0, 400));
        }

        $session_resp = json_decode($session_raw['body'], true) ?: [];
        $upload_jwt   = (string) ($session_resp['result']['jwt'] ?? '');
        $buckets      = $session_resp['result']['buckets'] ?? [];

        if ($upload_jwt === '') {
            throw new Exception('No upload JWT received from session endpoint');
        }

        $completion_jwt = $upload_jwt;
        if (!empty($buckets)) {
            $upload_url = "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/assets/upload?base64=true";
            $html_b64   = base64_encode($html_content);
            $total_b    = count($buckets);

            foreach ($buckets as $bi => $bucket_hashes) {
                $payload = [];
                foreach ($bucket_hashes as $h) {
                    $payload[$h] = $html_b64;
                }
                if (empty($payload)) {
                    continue;
                }

                $bnd  = 'CfUpload' . bin2hex(random_bytes(6));
                $crlf = "\r\n";
                $mp   = '';
                foreach ($payload as $h => $b64) {
                    $mp .= "--{$bnd}{$crlf}";
                    $mp .= "Content-Disposition: form-data; name=\"{$h}\"{$crlf}";
                    $mp .= "Content-Type: text/html{$crlf}{$crlf}";
                    $mp .= $b64 . $crlf;
                }
                $mp .= "--{$bnd}--{$crlf}";

                $upload_raw  = $this->api_raw('POST', $upload_url, $upload_jwt, $mp, ["Content-Type: multipart/form-data; boundary={$bnd}"]);
                $upload_body = json_decode($upload_raw['body'], true) ?: [];
                $http_code   = $upload_raw['http_code'];

                if ($http_code === 201 && !empty($upload_body['result']['jwt'])) {
                    $completion_jwt = (string) $upload_body['result']['jwt'];
                    $logs[]         = ['type' => 'success', 'message' => 'Initial asset uploaded'];
                } elseif ($http_code === 200 || $http_code === 202) {
                    $logs[] = ['type' => 'info', 'message' => 'Asset batch ' . ($bi + 1) . "/{$total_b} uploaded"];
                } else {
                    throw new Exception('Asset upload failed (HTTP ' . $http_code . '): ' . substr($upload_raw['body'], 0, 300));
                }
            }
        }

        $this->put_worker_script($account_id, $project_name, $token, $completion_jwt);
        $logs[] = ['type' => 'success', 'message' => 'Worker created with initial assets'];

        $subdomain_enable_resp = $this->api_request(
            'POST',
            "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/scripts/{$project_name}/subdomain",
            $token,
            wp_json_encode(['enabled' => true]),
            ['Content-Type: application/json']
        );

        if (!empty($subdomain_enable_resp['success'])) {
            $logs[] = ['type' => 'success', 'message' => 'workers.dev subdomain enabled'];
        } else {
            $logs[] = ['type' => 'warning', 'message' => 'Could not enable workers.dev subdomain automatically'];
        }

        $project_url    = $this->build_workers_url($project_name, $workers_subdomain);
        $cloudflare_url = $project_url;

        update_option('wappress_cloudflare_project', $project_name);
        update_option('wappress_cloudflare_pages_host', '');
        update_option('wappress_cloudflare_preview_url', $project_url);
        update_option('wappress_setup_completed', 1);

        $logs[] = ['type' => 'success', 'message' => 'Worker URL: ' . $project_url];

        if ($custom_domain !== '') {
            $cloudflare_url = $this->maybe_attach_wizard_custom_domain($custom_domain, $project_name, $cloudflare_url, $logs);
        }

        return [
            'message'        => 'Cloudflare Worker created successfully',
            'project_name'   => $project_name,
            'project_url'    => $project_url,
            'cloudflare_url' => $cloudflare_url,
            'subdomain'      => $workers_subdomain,
            'custom_domain'  => $custom_domain !== '' ? $custom_domain : null,
            'logs'           => $logs,
        ];
    }

    /**
     * Configure an existing Cloudflare Worker as the deployment target.
     *
     * @param string $project_name      Existing worker name.
     * @param string $custom_domain_raw Optional custom domain.
     * @return array
     * @throws Exception On failure.
     */
    public function use_existing_project($project_name = '', $custom_domain_raw = '') {
        $logs          = [];
        $token         = (string) get_option('wappress_cloudflare_token', '');
        $account_id    = (string) get_option('wappress_cloudflare_account_id', '');
        $project_name  = is_string($project_name) ? trim($project_name) : '';
        $custom_domain = $this->normalize_custom_domain($custom_domain_raw);

        if ($project_name === '') {
            throw new Exception('Please select a Worker project');
        }

        $logs[] = ['type' => 'info', 'message' => 'Using existing Cloudflare Worker: ' . $project_name];

        $workers_subdomain = $this->fetch_workers_subdomain($account_id, $token);
        if ($workers_subdomain !== '') {
            update_option('wappress_workers_subdomain', $workers_subdomain);
            $logs[] = ['type' => 'info', 'message' => 'workers.dev subdomain: ' . $workers_subdomain];
        }

        $subdomain_resp = $this->api_request(
            'POST',
            "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/scripts/{$project_name}/subdomain",
            $token,
            wp_json_encode(['enabled' => true]),
            ['Content-Type: application/json']
        );
        if (!empty($subdomain_resp['success'])) {
            $logs[] = ['type' => 'success', 'message' => 'workers.dev subdomain enabled for ' . $project_name];
        }

        $project_url    = $this->build_workers_url($project_name, $workers_subdomain);
        $cloudflare_url = $project_url;

        update_option('wappress_cloudflare_project', $project_name);
        update_option('wappress_cloudflare_pages_host', '');
        update_option('wappress_cloudflare_preview_url', $project_url);
        update_option('wappress_setup_completed', 1);

        $logs[] = ['type' => 'success', 'message' => 'Worker configured: ' . $project_url];

        if ($custom_domain !== '') {
            $cloudflare_url = $this->maybe_attach_wizard_custom_domain($custom_domain, $project_name, $cloudflare_url, $logs);
        }

        return [
            'message'        => 'Cloudflare Worker configured successfully',
            'project_name'   => $project_name,
            'project_url'    => $project_url,
            'cloudflare_url' => $cloudflare_url,
            'subdomain'      => $workers_subdomain,
            'custom_domain'  => $custom_domain !== '' ? $custom_domain : null,
            'logs'           => $logs,
        ];
    }

    /**
     * Attach a custom domain during wizard setup without failing the whole setup if DNS zone isn't ready yet.
     */
    private function maybe_attach_wizard_custom_domain($custom_domain, $project_name, $fallback_url, array &$logs) {
        try {
            $this->attach_custom_domain($custom_domain, $project_name);
            update_option('wappress_custom_domain', $custom_domain);
            $logs[] = ['type' => 'success', 'message' => 'Custom domain attached to Worker: https://' . $custom_domain];
            return 'https://' . $custom_domain;
        } catch (Exception $e) {
            update_option('wappress_custom_domain', $custom_domain);
            $logs[] = ['type' => 'warning', 'message' => 'Custom domain saved, but automatic Cloudflare attachment failed: ' . $e->getMessage()];
            return 'https://' . $custom_domain;
        }
    }

    /**
     * Attach a custom domain to a Cloudflare Worker via Workers Domains API.
     *
     * @param string $domain       Normalized domain name.
     * @param string $project_name Worker script name.
     * @return array
     * @throws Exception On error.
     */
    public function attach_custom_domain($domain, $project_name) {
        $token      = (string) get_option('wappress_cloudflare_token', '');
        $account_id = (string) get_option('wappress_cloudflare_account_id', '');

        if ($token === '' || $account_id === '' || $project_name === '') {
            throw new Exception('Cloudflare settings not configured');
        }

        $zone    = $this->find_zone_for_hostname($domain);
        $zone_id = $zone['id'];

        $url      = "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/domains";
        $response = wp_remote_request($url, [
            'method'  => 'PUT',
            'timeout' => 30,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode([
                'environment' => 'production',
                'hostname'    => $domain,
                'service'     => $project_name,
                'zone_id'     => $zone_id,
            ]),
        ]);

        if (is_wp_error($response)) {
            throw new Exception('Failed to attach custom domain: ' . $response->get_error_message());
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (is_array($body) && !empty($body['success'])) {
            return $body;
        }

        if (isset($body['errors'][0]['message'])) {
            throw new Exception((string) $body['errors'][0]['message']);
        }

        throw new Exception('Failed to attach custom domain to Worker');
    }

    /**
     * Deploy static files from export directory to Cloudflare Workers Static Assets.
     *
     * @param string $export_dir Export directory path.
     * @throws Exception On deployment failure.
     */
    public function deploy($export_dir) {
        $token        = (string) get_option('wappress_cloudflare_token', '');
        $account_id   = (string) get_option('wappress_cloudflare_account_id', '');
        $project_name = (string) get_option('wappress_cloudflare_project', '');

        if ($token === '' || $account_id === '' || $project_name === '') {
            throw new Exception('Cloudflare settings not configured. Please run the setup wizard.');
        }

        if ($export_dir === '' || !is_dir($export_dir)) {
            throw new Exception('Export directory does not exist: ' . ($export_dir ?: '(not set)'));
        }

        $this->log('info', 'Deploying to Cloudflare Workers Static Assets...');
        $this->log('info', 'Worker: ' . $project_name);

        $cf_exclude        = ['_worker.js', '_routes.json', 'functions'];
        $all_files         = [];
        $normalized_export = rtrim(wp_normalize_path($export_dir), '/');
        $base_len          = strlen($normalized_export) + 1;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($normalized_export, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $fi) {
            if (!$fi->isFile()) {
                continue;
            }
            $abs      = $fi->getPathname();
            $abs_norm = wp_normalize_path($abs);
            $rel_raw  = substr($abs_norm, $base_len);
            $bn       = basename($abs_norm);

            if (in_array($bn, $cf_exclude, true)) {
                $this->log('info', 'Skipping CF control file: ' . $rel_raw);
                continue;
            }

            $manifest_path             = '/' . ltrim($rel_raw, '/');
            $all_files[$manifest_path] = $abs;
        }

        $total = count($all_files);
        if ($total === 0) {
            throw new Exception('No files found in export directory: ' . $export_dir);
        }
        $this->log('info', 'Found ' . $total . ' files to deploy');

        $manifest = [];
        $file_map = [];

        $max_file_bytes = 25 * 1024 * 1024; // Cloudflare Workers Static Assets 25 MiB per-file limit.

        foreach ($all_files as $manifest_path => $absolute) {
            $file_size = @filesize($absolute);
            if ($file_size !== false && $file_size > $max_file_bytes) {
                $this->log('warning', 'Skipping file larger than 25 MiB Cloudflare limit: ' . $manifest_path);
                continue;
            }
            $content = @file_get_contents($absolute);
            if ($content === false) {
                $this->log('warning', 'Skipping unreadable file: ' . $manifest_path);
                continue;
            }
            $ext  = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));
            $mime = $this->get_mime_type_for_extension($ext);
            $b64  = base64_encode($content);
            $hash = substr(hash('sha256', $b64 . $ext), 0, 32);

            $manifest[$manifest_path] = ['hash' => $hash, 'size' => strlen($content)];

            if (!isset($file_map[$hash])) {
                $file_map[$hash] = [
                    'content_b64' => $b64,
                    'mime'        => $mime,
                ];
            }
        }

        // STEP 2: Start assets upload session.
        $this->log('info', 'Submitting asset manifest...');
        $session_url = "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/scripts/{$project_name}/assets-upload-session";
        $session_raw = $this->api_raw(
            'POST',
            $session_url,
            $token,
            wp_json_encode(['manifest' => $manifest]),
            ['Content-Type: application/json']
        );

        if ($session_raw['http_code'] !== 200) {
            $summary = $this->format_api_error_body($session_raw['body'], $session_raw['http_code']);
            $this->log('error', 'Session response: ' . $summary);
            throw new Exception('Failed to start asset upload session (HTTP ' . $session_raw['http_code'] . ') — ' . $summary);
        }

        $session_resp = json_decode($session_raw['body'], true) ?: [];
        if (empty($session_resp['success'])) {
            $err = $session_resp['errors'][0]['message'] ?? wp_json_encode($session_resp);
            throw new Exception('Asset upload session failed: ' . $err);
        }

        $upload_jwt = (string) ($session_resp['result']['jwt'] ?? '');
        $buckets    = $session_resp['result']['buckets'] ?? [];

        if ($upload_jwt === '') {
            throw new Exception('No upload JWT received from session endpoint');
        }

        $bucket_count = array_sum(array_map('count', $buckets));
        $cached_count = max(0, $total - $bucket_count);
        $this->log('info', "{$total} files total, {$cached_count} already cached, uploading {$bucket_count}");

        // STEP 3: Upload buckets.
        $completion_jwt = $upload_jwt;

        if (!empty($buckets)) {
            $upload_url    = "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/assets/upload?base64=true";
            $total_buckets = count($buckets);

            foreach ($buckets as $i => $bucket_hashes) {
                $batch_num = $i + 1;
                $this->log('info', "Uploading bucket {$batch_num}/{$total_buckets} (" . count($bucket_hashes) . ' files)...');

                $payload = [];
                foreach ($bucket_hashes as $hash) {
                    if (!isset($file_map[$hash])) {
                        $this->log('warning', "Hash {$hash} not found in file map, skipping");
                        continue;
                    }
                    $payload[$hash] = $file_map[$hash];
                }

                if (empty($payload)) {
                    continue;
                }

                $bnd  = 'CfUpload' . bin2hex(random_bytes(6));
                $crlf = "\r\n";
                $mp   = '';
                foreach ($payload as $hash => $file_data) {
                    $b64  = $file_data['content_b64'];
                    $mime = $file_data['mime'] ?? 'application/octet-stream';

                    $mp .= "--{$bnd}{$crlf}";
                    $mp .= "Content-Disposition: form-data; name=\"{$hash}\"{$crlf}";
                    $mp .= "Content-Type: {$mime}{$crlf}{$crlf}";
                    $mp .= $b64 . $crlf;
                }
                $mp .= "--{$bnd}--{$crlf}";

                $upload_raw  = $this->api_raw('POST', $upload_url, $upload_jwt, $mp, ["Content-Type: multipart/form-data; boundary={$bnd}"]);
                $http_code   = $upload_raw['http_code'];
                $upload_body = json_decode($upload_raw['body'], true) ?: [];

                if ($http_code === 201 && !empty($upload_body['result']['jwt'])) {
                    $completion_jwt = (string) $upload_body['result']['jwt'];
                    $this->log('success', "Bucket {$batch_num} uploaded (all assets ready)");
                } elseif ($http_code === 200 || $http_code === 202) {
                    $this->log('success', "Bucket {$batch_num} uploaded");
                } else {
                    $this->log('error', "Bucket {$batch_num} upload HTTP {$http_code}: " . substr($upload_raw['body'], 0, 400));
                    throw new Exception('Asset upload bucket ' . $batch_num . ' failed (HTTP ' . $http_code . ')');
                }
            }
        } else {
            $this->log('success', 'All assets already cached — skipping upload');
        }

        if ($completion_jwt === '') {
            throw new Exception('No completion JWT available after upload');
        }

        // STEP 4: Deploy Worker script bound to uploaded assets.
        $this->log('info', 'Deploying Worker with uploaded assets...');
        $this->put_worker_script($account_id, $project_name, $token, $completion_jwt);

        $workers_subdomain = (string) get_option('wappress_workers_subdomain', '');
        if ($workers_subdomain === '') {
            $workers_subdomain = $this->fetch_workers_subdomain($account_id, $token);
            if ($workers_subdomain !== '') {
                update_option('wappress_workers_subdomain', $workers_subdomain);
            }
        }

        $workers_url = $this->build_workers_url($project_name, $workers_subdomain);
        update_option('wappress_cloudflare_preview_url', $workers_url);

        $this->log('success', 'Deployment live: ' . $workers_url);
        $this->log('success', 'Cloudflare Workers deployment completed');
    }

    /**
     * Disconnect Cloudflare services and remove all stored configuration options.
     */
    public function disconnect() {
        $options = [
            'wappress_auto_deploy_enabled',
            'wappress_auto_deploy',
            'wappress_cloudflare_token',
            'wappress_cloudflare_account_id',
            'wappress_cloudflare_project',
            'wappress_cloudflare_project_id',
            'wappress_workers_subdomain',
            'wappress_custom_domain',
            'wappress_setup_completed',
            'wappress_not_found_target_type',
            'wappress_not_found_target_page_id',
            'wappress_cloudflare_pages_host',
            'wappress_cloudflare_preview_url',
        ];

        foreach ($options as $option) {
            delete_option($option);
        }
    }

    /**
     * Normalize custom domain input.
     *
     * @param string $domain Raw domain string.
     * @return string
     * @throws Exception On invalid domain format.
     */
    public function normalize_custom_domain($domain) {
        if (!is_string($domain)) {
            return '';
        }

        $domain = trim($domain);
        if ($domain === '') {
            return '';
        }

        $domain = preg_replace('~^https?://~i', '', $domain);
        $domain = preg_replace('~/.*$~', '', $domain);
        $domain = rtrim($domain, '.');
        $domain = strtolower($domain);

        if ($domain === '') {
            return '';
        }

        if (strpos($domain, '*') !== false) {
            throw new Exception('Wildcard domains are not supported');
        }

        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/i', $domain)) {
            throw new Exception('Invalid domain format');
        }

        return $domain;
    }

    /**
     * Normalize Cloudflare host value and strip accidental double .workers.dev suffix.
     *
     * @param string $value Host value.
     * @return string
     */
    public function normalize_pages_host($value) {
        $value = strtolower(trim((string) $value));
        $value = preg_replace('/^https?:\/\//i', '', $value);
        $value = preg_replace('/\/.*$/', '', $value);
        $value = rtrim($value, '.');

        while (substr($value, -24) === '.workers.dev.workers.dev') {
            $value = substr($value, 0, -12);
        }

        return $value;
    }

    /**
     * Return the Workers preview URL (always workers.dev, without custom domain override).
     *
     * @return string
     */
    public function get_preview_url() {
        $stored_preview = (string) get_option('wappress_cloudflare_preview_url', '');
        if ($stored_preview !== '') {
            $host = $this->normalize_pages_host($stored_preview);
            if ($host !== '') {
                return 'https://' . $host;
            }
        }

        $project   = (string) get_option('wappress_cloudflare_project', '');
        $subdomain = (string) get_option('wappress_workers_subdomain', '');

        if ($project !== '') {
            return $this->build_workers_url($project, $subdomain);
        }

        return '';
    }

    /**
     * Return the preview hostname without protocol.
     *
     * @return string
     */
    public function get_preview_host() {
        $preview_url = $this->get_preview_url();
        return $preview_url !== '' ? $this->normalize_pages_host($preview_url) : '';
    }

    /**
     * Return the primary live URL (custom domain if configured, else preview URL).
     *
     * @return string
     */
    public function get_live_url() {
        $custom_domain = trim((string) get_option('wappress_custom_domain', ''));
        if ($custom_domain !== '') {
            return 'https://' . ltrim(preg_replace('~^https?://~i', '', rtrim($custom_domain, '/')), '/');
        }

        return $this->get_preview_url();
    }

    /**
     * Get target domain (without protocol) for URL replacement during static export.
     * Priority: Custom domain > Workers preview host ({project}.{subdomain}.workers.dev) > {project}.workers.dev.
     *
     * @return string
     */
    public function get_target_domain() {
        $custom_domain = (string) get_option('wappress_custom_domain', '');
        if (trim($custom_domain) !== '') {
            try {
                return $this->normalize_custom_domain($custom_domain);
            } catch (Exception $e) {
                // Fall through to preview host if stored custom domain is invalid.
            }
        }

        $pages_host = (string) get_option('wappress_cloudflare_pages_host', '');
        if (trim($pages_host) !== '') {
            return $this->normalize_pages_host($pages_host);
        }

        $preview_host = $this->get_preview_host();
        if ($preview_host !== '') {
            return $preview_host;
        }

        $project_name = trim((string) get_option('wappress_cloudflare_project', ''));
        if ($project_name !== '') {
            $subdomain = trim((string) get_option('wappress_workers_subdomain', ''));
            if ($subdomain !== '') {
                return strtolower($project_name . '.' . $subdomain . '.workers.dev');
            }
            return strtolower($project_name . '.workers.dev');
        }

        return '';
    }

    /**
     * Build full workers.dev URL from worker name and account subdomain.
     *
     * @param string $project_name      Worker name.
     * @param string $workers_subdomain Account workers.dev subdomain.
     * @return string
     */
    private function build_workers_url($project_name, $workers_subdomain = '') {
        $project_name      = trim((string) $project_name);
        $workers_subdomain = trim((string) $workers_subdomain);

        if ($workers_subdomain !== '') {
            return "https://{$project_name}.{$workers_subdomain}.workers.dev";
        }

        return "https://{$project_name}.workers.dev";
    }

    /**
     * Fetch the account's workers.dev subdomain.
     *
     * @param string $account_id Cloudflare Account ID.
     * @param string $token      API Token.
     * @return string
     */
    private function fetch_workers_subdomain($account_id, $token) {
        try {
            $resp = $this->api_request(
                'GET',
                "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/subdomain",
                $token
            );
            return (string) ($resp['result']['subdomain'] ?? '');
        } catch (Exception $e) {
            return '';
        }
    }

    /**
     * Upload the Worker script with static assets binding and optional form bindings.
     *
     * @throws Exception On API error.
     */
    private function put_worker_script($account_id, $project_name, $token, $completion_jwt) {
        $worker_js = ($this->forms instanceof WapPress_Forms)
            ? $this->forms->get_worker_script()
            : "export default {\n  async fetch(request, env) {\n    try {\n      return await env.ASSETS.fetch(request);\n    } catch (e) {\n      try {\n        const u = new URL('/404.html', request.url);\n        const r = await env.ASSETS.fetch(new Request(u));\n        return new Response(r.body, { status: 404, headers: r.headers });\n      } catch (_) {\n        return new Response('Not Found', { status: 404 });\n      }\n    }\n  }\n};\n";

        $metadata_payload = [
            'main_module'        => 'main.js',
            'compatibility_date' => '2024-01-01',
            'assets'             => [
                'jwt'    => $completion_jwt,
                'config' => [
                    'html_handling'      => 'auto-trailing-slash',
                    'not_found_handling' => '404-page',
                ],
            ],
        ];

        if ($this->forms instanceof WapPress_Forms && $this->forms->is_enabled()) {
            $metadata_payload['bindings'] = $this->forms->get_worker_bindings();
        }

        $metadata = wp_json_encode($metadata_payload, JSON_UNESCAPED_SLASHES);

        $boundary = 'CfWorker' . bin2hex(random_bytes(8));
        $crlf     = "\r\n";

        $body  = "--{$boundary}{$crlf}";
        $body .= "Content-Disposition: form-data; name=\"metadata\"{$crlf}";
        $body .= "Content-Type: application/json{$crlf}{$crlf}";
        $body .= $metadata . $crlf;
        $body .= "--{$boundary}{$crlf}";
        $body .= "Content-Disposition: form-data; name=\"main.js\"; filename=\"main.js\"{$crlf}";
        $body .= "Content-Type: application/javascript+module{$crlf}{$crlf}";
        $body .= $worker_js . $crlf;
        $body .= "--{$boundary}--{$crlf}";

        $deploy_raw  = $this->api_raw(
            'PUT',
            "https://api.cloudflare.com/client/v4/accounts/{$account_id}/workers/scripts/{$project_name}",
            $token,
            $body,
            ["Content-Type: multipart/form-data; boundary={$boundary}"]
        );
        $deploy_resp = json_decode($deploy_raw['body'], true) ?: [];

        if (empty($deploy_resp['success'])) {
            $err = $deploy_resp['errors'][0]['message'] ?? wp_json_encode($deploy_resp);
            throw new Exception('Worker deployment failed: ' . $err);
        }
    }

    /**
     * Find matching Cloudflare Zone ID for a given hostname.
     *
     * @param string $hostname Target hostname.
     * @return array{id: string, name: string}
     * @throws Exception If no matching zone is found.
     */
    private function find_zone_for_hostname($hostname) {
        $account_id = (string) get_option('wappress_cloudflare_account_id', '');
        $token      = (string) get_option('wappress_cloudflare_token', '');

        if ($account_id === '' || $token === '') {
            throw new Exception('Cloudflare credentials are not configured');
        }

        $hostname   = strtolower(trim((string) $hostname));
        $page       = 1;
        $per_page   = 50;
        $best_match = null;

        while ($page <= 50) {
            $url = add_query_arg([
                'per_page'   => $per_page,
                'page'       => $page,
                'account.id' => $account_id,
            ], 'https://api.cloudflare.com/client/v4/zones');

            $zones = $this->api_request('GET', $url, $token);
            if (empty($zones['success'])) {
                $err = $zones['errors'][0]['message'] ?? 'Failed to list Cloudflare zones';
                throw new Exception($err);
            }

            $results = isset($zones['result']) && is_array($zones['result']) ? $zones['result'] : [];
            if (empty($results)) {
                break;
            }

            foreach ($results as $zone) {
                if (empty($zone['id']) || empty($zone['name'])) {
                    continue;
                }

                $zone_name = strtolower((string) $zone['name']);
                $is_match  = ($hostname === $zone_name) || (substr($hostname, -1 - strlen($zone_name)) === '.' . $zone_name);
                if (!$is_match) {
                    continue;
                }

                if ($best_match === null || strlen($zone_name) > strlen($best_match['name'])) {
                    $best_match = [
                        'id'   => (string) $zone['id'],
                        'name' => $zone_name,
                    ];
                }
            }

            if (count($results) < $per_page) {
                break;
            }

            $page++;
        }

        if ($best_match !== null) {
            return $best_match;
        }

        throw new Exception('No matching Cloudflare zone found for domain: ' . $hostname);
    }

    /**
     * Make a Cloudflare API request and return decoded JSON array.
     */
    private function api_request($method, $url, $auth_token, $body = null, $extra_headers = []) {
        $resp = $this->api_raw($method, $url, $auth_token, $body, $extra_headers);
        return json_decode($resp['body'], true) ?: [];
    }

    /**
     * Make a raw HTTP request via WordPress HTTP API with automatic retry
     * on transient Cloudflare / network errors (429, 500, 502, 503, 504, 520, 522, 524).
     *
     * @return array{http_code: int, body: string}
     * @throws Exception On persistent WP_Error.
     */
    private function api_raw($method, $url, $auth_token, $body = null, $extra_headers = []) {
        $headers = ['Authorization' => 'Bearer ' . $auth_token];

        foreach ($extra_headers as $header) {
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $headers[trim($parts[0])] = trim($parts[1]);
            }
        }

        $args = [
            'method'  => strtoupper((string) $method),
            'timeout' => 120,
            'headers' => $headers,
        ];

        if ($body !== null) {
            $args['body'] = $body;
        }

        $retryable_codes = [429, 500, 502, 503, 504, 520, 522, 524];
        $max_retries     = 3;
        $attempt         = 0;

        while (true) {
            $response = wp_remote_request($url, $args);

            if (is_wp_error($response)) {
                if ($attempt < $max_retries) {
                    $attempt++;
                    $delay = (int) pow(2, $attempt); // 2s, 4s, 8s.
                    $this->log('warning', "Cloudflare API connection error ({$response->get_error_message()}) — retrying ({$attempt}/{$max_retries}) in {$delay}s...");
                    sleep($delay);
                    continue;
                }
                throw new Exception('HTTP error: ' . $response->get_error_message());
            }

            $http_code = (int) wp_remote_retrieve_response_code($response);
            $resp_body = (string) (wp_remote_retrieve_body($response) ?: '');

            if (in_array($http_code, $retryable_codes, true) && $attempt < $max_retries) {
                $attempt++;
                $delay = (int) pow(2, $attempt); // 2s, 4s, 8s.
                $this->log('warning', "Cloudflare API returned HTTP {$http_code} — retrying ({$attempt}/{$max_retries}) in {$delay}s...");
                sleep($delay);
                continue;
            }

            return [
                'http_code' => $http_code,
                'body'      => $resp_body,
            ];
        }
    }

    /**
     * Format an error response body cleanly (avoids dumping raw Cloudflare HTML pages into logs).
     *
     * @param string $body      Raw response body.
     * @param int    $http_code HTTP status code.
     * @return string
     */
    private function format_api_error_body($body, $http_code) {
        $trimmed = trim((string) $body);
        if ($trimmed === '') {
            return 'Empty response (HTTP ' . $http_code . ')';
        }

        $json = json_decode($trimmed, true);
        if (is_array($json) && !empty($json['errors'][0]['message'])) {
            return (string) $json['errors'][0]['message'];
        }

        if (stripos($trimmed, '<html') !== false || stripos($trimmed, '<!doctype html') !== false) {
            if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $trimmed, $m)) {
                return trim(wp_strip_all_tags($m[1]));
            }
            return 'Cloudflare returned an HTML error page (HTTP ' . $http_code . ')';
        }

        return substr($trimmed, 0, 300);
    }

    /**
     * Return a MIME type for a given file extension.
     *
     * @param string $ext File extension (lowercase, without dot).
     * @return string
     */
    private function get_mime_type_for_extension($ext) {
        $map = [
            'html'        => 'text/html',
            'htm'         => 'text/html',
            'css'         => 'text/css',
            'js'          => 'application/javascript',
            'mjs'         => 'application/javascript',
            'json'        => 'application/json',
            'xml'         => 'application/xml',
            'xsl'         => 'application/xslt+xml',
            'xslt'        => 'application/xslt+xml',
            'svg'         => 'image/svg+xml',
            'png'         => 'image/png',
            'jpg'         => 'image/jpeg',
            'jpeg'        => 'image/jpeg',
            'gif'         => 'image/gif',
            'webp'        => 'image/webp',
            'avif'        => 'image/avif',
            'ico'         => 'image/x-icon',
            'woff'        => 'font/woff',
            'woff2'       => 'font/woff2',
            'ttf'         => 'font/ttf',
            'otf'         => 'font/otf',
            'eot'         => 'application/vnd.ms-fontobject',
            'pdf'         => 'application/pdf',
            'txt'         => 'text/plain',
            'map'         => 'application/json',
            'webmanifest' => 'application/manifest+json',
        ];

        return $map[$ext] ?? 'application/octet-stream';
    }
}
