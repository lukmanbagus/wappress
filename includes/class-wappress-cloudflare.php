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

    /** @var WapPress_R2|null */
    private $r2;

    /**
     * @param string              $plugin_dir   Plugin directory path.
     * @param callable            $log_callback Callback for logging: function($type, $message).
     * @param WapPress_Forms|null $forms        Static forms handler instance.
     * @param WapPress_R2|null    $r2           Cloudflare R2 image offload handler instance.
     */
    public function __construct($plugin_dir, $log_callback, $forms = null, $r2 = null) {
        $this->plugin_dir   = $plugin_dir;
        $this->log_callback = $log_callback;
        $this->forms        = $forms;
        $this->r2           = $r2;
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
     * Deploy static files from export directory to Cloudflare Workers Static Assets
     * (and offload image assets to Cloudflare R2 first when R2 is enabled).
     *
     * @param string $export_dir Export directory path.
     * @param array  $options    Optional deploy flags (e.g. ['force_r2_sync' => true]).
     * @throws Exception On deployment failure.
     */
    public function deploy($export_dir, array $options = []) {
        $token        = (string) get_option('wappress_cloudflare_token', '');
        $account_id   = (string) get_option('wappress_cloudflare_account_id', '');
        $project_name = (string) get_option('wappress_cloudflare_project', '');

        if ($token === '' || $account_id === '' || $project_name === '') {
            throw new Exception('Cloudflare settings not configured. Please run the setup wizard.');
        }

        if ($export_dir === '' || !is_dir($export_dir)) {
            throw new Exception('Export directory does not exist: ' . ($export_dir ?: '(not set)'));
        }

        $r2_enabled    = ($this->r2 instanceof WapPress_R2 && $this->r2->is_enabled());
        $force_r2_sync = !empty($options['force_r2_sync']);

        if ($r2_enabled && !$this->r2->is_ready()) {
            throw new Exception('Cloudflare R2 image offload is enabled, but no R2 bucket name is configured. Set a bucket name in WapPress → Settings → Cloudflare R2 (Images) before deploying.');
        }

        $this->log('info', 'Deploying to Cloudflare Workers Static Assets...');
        $this->log('info', 'Worker: ' . $project_name);

        $cf_exclude        = ['_worker.js', '_routes.json', 'functions'];
        $asset_files       = [];
        $r2_image_files    = [];
        $normalized_export = rtrim(wp_normalize_path($export_dir), '/');
        $base_len          = strlen($normalized_export) + 1;
        $headers_file      = $normalized_export . '/_headers';
        $headers_content   = (is_file($headers_file) && is_readable($headers_file))
            ? (string) @file_get_contents($headers_file)
            : '';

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

            if ($rel_raw === '_headers') {
                // Sent via metadata.assets.config._headers so Cloudflare applies rules without exposing /_headers publicly.
                continue;
            }

            if (in_array($bn, $cf_exclude, true)) {
                $this->log('info', 'Skipping CF control file: ' . $rel_raw);
                continue;
            }

            $manifest_path = '/' . ltrim($rel_raw, '/');

            if ($r2_enabled && $this->r2->is_image_file($manifest_path)) {
                $r2_image_files[$manifest_path] = $abs;
            } else {
                $asset_files[$manifest_path] = $abs;
            }
        }

        // STEP 1 (Zero-Downtime R2 Offload): Upload ALL images to R2 BEFORE modifying Workers Static Assets.
        // If R2 upload fails, we abort here so existing live images in Workers Static Assets remain untouched.
        if ($r2_enabled) {
            if ($this->r2->include_all_uploads()) {
                $extra_uploads = $this->r2->collect_all_upload_images($normalized_export);
                $added_extra   = 0;
                foreach ($extra_uploads as $mp => $abs_path) {
                    if (!isset($r2_image_files[$mp])) {
                        $r2_image_files[$mp] = $abs_path;
                        $added_extra++;
                    }
                }
                if ($added_extra > 0) {
                    $this->log('info', "Included {$added_extra} additional Media Library image(s) from wp-content/uploads/ for R2.");
                }
            }

            $this->log('info', 'Offloading ' . count($r2_image_files) . ' image asset(s) to Cloudflare R2 bucket "' . $this->r2->get_bucket() . '" (URLs unchanged)...');
            $this->r2->upload_images($r2_image_files, $force_r2_sync);
        }

        $total = count($asset_files);
        if ($total === 0) {
            throw new Exception('No static asset files found in export directory: ' . $export_dir);
        }
        $this->log('info', 'Found ' . $total . ' file(s) to deploy to Workers Static Assets');

        $manifest = [];
        $file_map = [];

        $max_file_bytes = 25 * 1024 * 1024; // Cloudflare Workers Static Assets 25 MiB per-file limit.

        foreach ($asset_files as $manifest_path => $absolute) {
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
        if (trim($headers_content) !== '') {
            $this->log('info', 'Attaching _headers rules to Cloudflare Workers Static Assets config...');
        }
        $this->put_worker_script($account_id, $project_name, $token, $completion_jwt, $headers_content);
        if ($r2_enabled) {
            $this->r2->mark_sync_completed(count($r2_image_files));
            $this->log('success', 'Cloudflare R2 binding active: ' . count($r2_image_files) . ' image(s) served from bucket "' . $this->r2->get_bucket() . '" at original URLs');
        }
        if (get_option('wappress_noindex_workers_dev', 1)) {
            $this->log('success', 'SEO protection active: *.workers.dev serves X-Robots-Tag: noindex, nofollow');
        }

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
            'wappress_r2_enabled',
            'wappress_r2_bucket',
            'wappress_r2_auth_mode',
            'wappress_r2_access_key_id',
            'wappress_r2_secret_access_key',
            'wappress_r2_key_prefix',
            'wappress_r2_include_all_uploads',
            'wappress_r2_synced_bucket',
            'wappress_r2_last_sync_at',
            'wappress_r2_synced_count',
        ];

        foreach ($options as $option) {
            delete_option($option);
        }

        if ($this->r2 instanceof WapPress_R2) {
            $this->r2->clear_sync_cache();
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
     * Resolve Not Found Redirect configuration for Cloudflare Worker bindings & assets config.
     *
     * @return array{type: string, target: string}
     */
    public function get_not_found_worker_config() {
        $type = get_option('wappress_not_found_target_type', '404');
        $type = is_string($type) ? $type : '404';
        if (!in_array($type, ['404', 'home', 'page'], true)) {
            $type = '404';
        }

        if ($type === 'home') {
            return [
                'type'   => 'home',
                'target' => '/index.html',
            ];
        }

        if ($type === 'page') {
            $page_id = intval(get_option('wappress_not_found_target_page_id', 0));
            if ($page_id > 0) {
                $post = get_post($page_id);
                if ($post instanceof WP_Post && $post->post_type === 'page' && $post->post_status === 'publish') {
                    $permalink = get_permalink($page_id);
                    $path      = is_string($permalink) ? (string) wp_parse_url($permalink, PHP_URL_PATH) : '';
                    $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
                    if ($home_path !== '' && $home_path !== '/' && strpos($path, $home_path) === 0) {
                        $path = substr($path, strlen($home_path));
                    }
                    $path = trim($path, '/');
                    if ($path === '') {
                        $target = '/index.html';
                    } elseif (preg_match('/\.[a-z0-9]+$/i', $path)) {
                        $target = '/' . $path;
                    } else {
                        $target = '/' . $path . '/index.html';
                    }

                    return [
                        'type'   => 'page',
                        'target' => $target,
                    ];
                }
            }

            // Fallback to theme 404 page if selected page no longer exists.
            $type = '404';
        }

        return [
            'type'   => '404',
            'target' => '/404.html',
        ];
    }

    /**
     * Upload the Worker script with static assets binding, 404 routing config,
     * _headers config (including *.workers.dev noindex), and optional form bindings.
     *
     * @param string      $account_id      Cloudflare account ID.
     * @param string      $project_name    Worker script name.
     * @param string      $token           Cloudflare API token.
     * @param string      $completion_jwt  Static assets completion JWT.
     * @param string|null $headers_content Optional raw _headers content. Pass null to apply default workers.dev noindex rules when enabled.
     * @throws Exception On API error.
     */
    private function put_worker_script($account_id, $project_name, $token, $completion_jwt, $headers_content = null) {
        $not_found       = $this->get_not_found_worker_config();
        $noindex_workers = (bool) get_option('wappress_noindex_workers_dev', 1);

        $worker_js = ($this->forms instanceof WapPress_Forms)
            ? $this->forms->get_worker_script()
            : $this->get_default_worker_script();

        $bindings = ($this->forms instanceof WapPress_Forms && $this->forms->is_enabled())
            ? $this->forms->get_worker_bindings()
            : [
                ['type' => 'assets', 'name' => 'ASSETS'],
            ];

        // Ensure ASSETS binding is always present even if forms bindings change.
        $has_assets_binding = false;
        foreach ($bindings as $binding) {
            if (isset($binding['type']) && $binding['type'] === 'assets') {
                $has_assets_binding = true;
                break;
            }
        }
        if (!$has_assets_binding) {
            array_unshift($bindings, ['type' => 'assets', 'name' => 'ASSETS']);
        }

        // Always pass Not Found Redirect, workers.dev SEO, cache, and R2 settings to the Worker script.
        $r2_active = ($this->r2 instanceof WapPress_R2 && $this->r2->is_ready());
        $cache_hdr = (bool) get_option('wappress_cache_headers_enabled', 1);

        $bindings[] = ['type' => 'plain_text', 'name' => 'WAPPRESS_NOT_FOUND_TYPE', 'text' => $not_found['type']];
        $bindings[] = ['type' => 'plain_text', 'name' => 'WAPPRESS_NOT_FOUND_TARGET', 'text' => $not_found['target']];
        $bindings[] = ['type' => 'plain_text', 'name' => 'WAPPRESS_NOINDEX_WORKERS_DEV', 'text' => $noindex_workers ? '1' : '0'];
        $bindings[] = ['type' => 'plain_text', 'name' => 'WAPPRESS_CACHE_HEADERS', 'text' => $cache_hdr ? '1' : '0'];

        if ($this->r2 instanceof WapPress_R2) {
            foreach ($this->r2->get_worker_bindings() as $r2_binding) {
                $bindings[] = $r2_binding;
            }
            $bindings[] = [
                'type' => 'plain_text',
                'name' => 'WAPPRESS_R2_EXTENSIONS',
                'text' => implode(',', $this->r2->get_image_extensions()),
            ];
        } else {
            $bindings[] = ['type' => 'plain_text', 'name' => 'WAPPRESS_R2_ENABLED', 'text' => '0'];
            $bindings[] = ['type' => 'plain_text', 'name' => 'WAPPRESS_R2_PREFIX', 'text' => ''];
        }

        // When R2 is active, use 'none' so direct browser navigation to image URLs (Sec-Fetch-Mode: navigate)
        // invokes the Worker to serve from R2 instead of Static Assets intercepting with 404.html.
        // Worker handleNotFound() still serves /404.html (HTTP 404) for true missing pages.
        $cf_not_found_handling = ($r2_active || $not_found['type'] !== '404') ? 'none' : '404-page';

        $assets_config = [
            'html_handling'      => 'auto-trailing-slash',
            'not_found_handling' => $cf_not_found_handling,
        ];

        if ($headers_content === null) {
            $resolved_headers = ($noindex_workers && class_exists('WapPress_Optimizer'))
                ? WapPress_Optimizer::get_workers_dev_noindex_headers()
                : '';
        } else {
            $resolved_headers = (string) $headers_content;
        }

        $resolved_headers = trim($resolved_headers);
        if ($resolved_headers !== '') {
            $assets_config['_headers'] = $resolved_headers . "\n";
        }

        $metadata_payload = [
            'main_module'        => 'main.js',
            'compatibility_date' => '2024-01-01',
            'bindings'           => $bindings,
            'assets'             => [
                'jwt'    => $completion_jwt,
                'config' => $assets_config,
            ],
        ];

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
     * Fallback Worker ES module script when WapPress_Forms is not injected.
     *
     * @return string
     */
    private function get_default_worker_script() {
        return <<<'JS'
const R2_IMAGE_EXT_MIME = {
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  png: 'image/png',
  gif: 'image/gif',
  webp: 'image/webp',
  avif: 'image/avif',
  svg: 'image/svg+xml',
  ico: 'image/x-icon',
  bmp: 'image/bmp',
};

function getPathExtension(pathname) {
  const m = String(pathname || '').toLowerCase().match(/\.([a-z0-9]+)$/);
  return m ? m[1] : '';
}

function isR2ImagePath(pathname, env) {
  const ext = getPathExtension(pathname);
  if (!ext) return false;
  if (env && env.WAPPRESS_R2_EXTENSIONS) {
    const allowed = String(env.WAPPRESS_R2_EXTENSIONS).toLowerCase().split(',').map((s) => s.trim()).filter(Boolean);
    return allowed.includes(ext);
  }
  return Boolean(R2_IMAGE_EXT_MIME[ext]);
}

function getR2ObjectKey(pathname, prefix) {
  let cleanPath = String(pathname || '');
  try {
    cleanPath = decodeURIComponent(cleanPath);
  } catch (_) {}
  cleanPath = cleanPath.replace(/^\/+/, '');
  if (!cleanPath || cleanPath.includes('..')) {
    return '';
  }
  const cleanPrefix = String(prefix || '').replace(/^\/+|\/+$/g, '');
  return cleanPrefix ? `${cleanPrefix}/${cleanPath}` : cleanPath;
}

function weakEtagMatches(ifNoneMatch, etag) {
  if (!ifNoneMatch || !etag) return false;
  if (ifNoneMatch.trim() === '*') return true;
  const normalize = (v) => v.trim().replace(/^W\//i, '');
  const target = normalize(etag);
  return ifNoneMatch.split(',').some((tag) => normalize(tag) === target);
}

async function serveFromR2(request, env, ctx) {
  if (!env.WAPPRESS_R2 || env.WAPPRESS_R2_ENABLED !== '1') {
    return null;
  }
  if (request.method !== 'GET' && request.method !== 'HEAD') {
    return null;
  }

  const url = new URL(request.url);
  if (!isR2ImagePath(url.pathname, env)) {
    return null;
  }

  const key = getR2ObjectKey(url.pathname, env.WAPPRESS_R2_PREFIX);
  if (!key) {
    return null;
  }

  const cache = (typeof caches !== 'undefined' && caches.default) ? caches.default : null;
  const cacheKey = new Request(url.toString(), { method: 'GET' });
  const ifNoneMatch = request.headers.get('If-None-Match');

  if (cache && request.method === 'GET') {
    const cached = await cache.match(cacheKey);
    if (cached) {
      if (ifNoneMatch && weakEtagMatches(ifNoneMatch, cached.headers.get('etag'))) {
        return new Response(null, { status: 304, headers: new Headers(cached.headers) });
      }
      return cached;
    }
  }

  const object = request.method === 'HEAD'
    ? await env.WAPPRESS_R2.head(key)
    : await env.WAPPRESS_R2.get(key);

  if (object === null) {
    return null;
  }

  const headers = new Headers();
  if (typeof object.writeHttpMetadata === 'function') {
    object.writeHttpMetadata(headers);
  }
  if (!headers.has('Content-Type')) {
    const ext = getPathExtension(url.pathname);
    headers.set('Content-Type', R2_IMAGE_EXT_MIME[ext] || 'application/octet-stream');
  }
  if (object.httpEtag) {
    headers.set('ETag', object.httpEtag);
  }
  if (!headers.has('Cache-Control')) {
    headers.set(
      'Cache-Control',
      env.WAPPRESS_CACHE_HEADERS === '0'
        ? 'public, max-age=86400'
        : 'public, max-age=31536000, immutable'
    );
  }
  if (Number.isFinite(object.size)) {
    headers.set('Content-Length', String(object.size));
  }
  headers.set('X-WapPress-Asset-Source', 'r2');

  if (ifNoneMatch && object.httpEtag && weakEtagMatches(ifNoneMatch, object.httpEtag)) {
    return new Response(null, { status: 304, headers });
  }

  if (request.method === 'HEAD') {
    return new Response(null, { status: 200, headers });
  }

  const response = new Response(object.body, { status: 200, headers });
  if (cache && ctx && typeof ctx.waitUntil === 'function') {
    ctx.waitUntil(cache.put(cacheKey, response.clone()));
  }

  return response;
}

function isWorkersDevHost(request) {
  try {
    const host = new URL(request.url).hostname.toLowerCase();
    return host === 'workers.dev' || host.endsWith('.workers.dev');
  } catch (_) {
    return false;
  }
}

function applyWorkersDevNoIndex(request, response, env) {
  if (!response || env.WAPPRESS_NOINDEX_WORKERS_DEV !== '1' || !isWorkersDevHost(request)) {
    return response;
  }
  const headers = new Headers(response.headers);
  headers.set('X-Robots-Tag', 'noindex, nofollow');
  return new Response(response.body, {
    status: response.status,
    statusText: response.statusText,
    headers,
  });
}

async function handleNotFound(request, env) {
  const mode = (env.WAPPRESS_NOT_FOUND_TYPE || '404').toLowerCase();
  const target = env.WAPPRESS_NOT_FOUND_TARGET || '/404.html';
  const url = new URL(request.url);
  const isAssetExt = /\.(?:js|mjs|css|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|json|xml|txt|pdf|mp4|webm|mp3|wav)$/i.test(url.pathname);

  if ((request.method !== 'GET' && request.method !== 'HEAD') || isAssetExt || !env.ASSETS) {
    return new Response('Not Found', { status: 404 });
  }

  if (mode === 'home') {
    const homeUrl = new URL('/index.html', request.url);
    const homeRes = await env.ASSETS.fetch(new Request(homeUrl, { method: request.method, headers: request.headers }));
    if (homeRes.ok) {
      return new Response(homeRes.body, { status: 200, headers: homeRes.headers });
    }
    return Response.redirect(new URL('/', request.url).toString(), 302);
  }

  if (mode === 'page' && target && target !== '/404.html') {
    const pageUrl = new URL(target, request.url);
    const pageRes = await env.ASSETS.fetch(new Request(pageUrl, { method: request.method, headers: request.headers }));
    if (pageRes.ok) {
      return new Response(pageRes.body, { status: 200, headers: pageRes.headers });
    }
  }

  const notFoundUrl = new URL('/404.html', request.url);
  const notFoundRes = await env.ASSETS.fetch(new Request(notFoundUrl, { method: request.method, headers: request.headers }));
  if (notFoundRes.ok) {
    const headers = new Headers(notFoundRes.headers);
    if (!headers.has('Content-Type')) {
      headers.set('Content-Type', 'text/html; charset=utf-8');
    }
    return new Response(notFoundRes.body, { status: 404, headers });
  }

  return new Response('Not Found', { status: 404 });
}

export default {
  async fetch(request, env, ctx) {
    const url = new URL(request.url);

    if (env.WAPPRESS_R2 && env.WAPPRESS_R2_ENABLED === '1' && isR2ImagePath(url.pathname, env)) {
      try {
        const r2Res = await serveFromR2(request, env, ctx);
        if (r2Res !== null) {
          return applyWorkersDevNoIndex(request, r2Res, env);
        }
      } catch (_) {}
    }

    try {
      const assetRes = await env.ASSETS.fetch(request);
      if (assetRes.status !== 404) {
        return applyWorkersDevNoIndex(request, assetRes, env);
      }

      const mode = (env.WAPPRESS_NOT_FOUND_TYPE || '404').toLowerCase();
      const contentType = (assetRes.headers.get('content-type') || '').toLowerCase();
      if (mode === '404' && contentType.includes('text/html')) {
        return applyWorkersDevNoIndex(request, assetRes, env);
      }

      return applyWorkersDevNoIndex(request, await handleNotFound(request, env), env);
    } catch (e) {
      try {
        return applyWorkersDevNoIndex(request, await handleNotFound(request, env), env);
      } catch (_) {
        return applyWorkersDevNoIndex(request, new Response('Not Found', { status: 404 }), env);
      }
    }
  }
};
JS;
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
