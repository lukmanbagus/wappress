<?php
/**
 * WapPress Cloudflare R2 Image Offload
 *
 * Separates exported image assets into a Cloudflare R2 bucket while keeping
 * original public URLs unchanged via Worker R2 binding (env.WAPPRESS_R2).
 *
 * Supports both:
 *  - Cloudflare REST API using the existing Cloudflare API Token (default)
 *  - Cloudflare R2 S3-compatible API using AWS SigV4 (Access Key ID + Secret Access Key)
 */

defined('ABSPATH') || exit;

class WapPress_R2 {

    /** @var callable|null */
    private $log_callback;

    /**
     * Default image file extensions offloaded to Cloudflare R2.
     *
     * @var string[]
     */
    private static $default_image_extensions = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp',
    ];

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

    // =========================================================================
    // CONFIGURATION & STATUS HELPERS
    // =========================================================================

    /**
     * Whether R2 image offload is enabled in settings.
     *
     * @return bool
     */
    public function is_enabled() {
        return (bool) get_option('wappress_r2_enabled', 0);
    }

    /**
     * Get normalized R2 bucket name.
     *
     * @return string
     */
    public function get_bucket() {
        return $this->normalize_bucket_name((string) get_option('wappress_r2_bucket', ''));
    }

    /**
     * Get configured R2 upload auth mode: api_token | s3_keys.
     *
     * @return string
     */
    public function get_auth_mode() {
        $mode = (string) get_option('wappress_r2_auth_mode', 'api_token');
        return in_array($mode, ['api_token', 's3_keys'], true) ? $mode : 'api_token';
    }

    /**
     * Get normalized optional key prefix inside R2 bucket (no leading/trailing slashes).
     *
     * @return string
     */
    public function get_key_prefix() {
        return $this->normalize_key_prefix((string) get_option('wappress_r2_key_prefix', ''));
    }

    /**
     * Whether to also upload all image files from wp-content/uploads/ (even if unlinked on crawled pages).
     *
     * @return bool
     */
    public function include_all_uploads() {
        return (bool) get_option('wappress_r2_include_all_uploads', 0);
    }

    /**
     * Whether R2 is enabled and has a valid bucket configured.
     *
     * @return bool
     */
    public function is_ready() {
        return $this->is_enabled() && $this->get_bucket() !== '';
    }

    /**
     * Return true when R2 is active for a bucket/prefix that has not yet completed
     * an initial full image sync (critical for safe upgrade from pre-R2 versions).
     *
     * @return bool
     */
    public function needs_initial_migration() {
        if (!$this->is_ready()) {
            return false;
        }

        $current_target = $this->get_sync_target_id();
        $synced_target  = (string) get_option('wappress_r2_synced_bucket', '');

        return $synced_target === '' || $synced_target !== $current_target;
    }

    /**
     * Build stable identifier for current R2 target (account + bucket + prefix).
     *
     * @return string
     */
    public function get_sync_target_id() {
        $account_id = trim((string) get_option('wappress_cloudflare_account_id', ''));
        $bucket     = $this->get_bucket();
        $prefix     = $this->get_key_prefix();

        return $account_id . ':' . $bucket . ':' . $prefix;
    }

    /**
     * Return a human-readable & structured summary of R2 configuration and migration state.
     *
     * @return array
     */
    public function get_status_summary() {
        $enabled        = $this->is_enabled();
        $bucket         = $this->get_bucket();
        $prefix         = $this->get_key_prefix();
        $auth_mode      = $this->get_auth_mode();
        $last_sync_at   = (int) get_option('wappress_r2_last_sync_at', 0);
        $synced_count   = (int) get_option('wappress_r2_synced_count', 0);
        $needs_migrate  = $this->needs_initial_migration();

        return [
            'enabled'             => $enabled,
            'ready'               => $this->is_ready(),
            'bucket'              => $bucket,
            'auth_mode'           => $auth_mode,
            'key_prefix'          => $prefix,
            'include_all_uploads' => $this->include_all_uploads(),
            's3_configured'       => (
                trim((string) get_option('wappress_r2_access_key_id', '')) !== '' &&
                trim((string) get_option('wappress_r2_secret_access_key', '')) !== ''
            ),
            'needs_migration'     => $needs_migrate,
            'synced_count'        => $synced_count,
            'last_sync_at'        => $last_sync_at,
        ];
    }

    /**
     * Normalize & sanitize an R2 bucket name.
     *
     * @param string $name Raw bucket name.
     * @return string
     */
    public function normalize_bucket_name($name) {
        $name = strtolower(trim((string) $name));
        $name = preg_replace('/[^a-z0-9-]+/', '-', $name);
        $name = trim((string) $name, '-');

        return (string) $name;
    }

    /**
     * Validate R2 bucket naming rules (3-63 chars, lowercase alphanumeric and hyphens).
     *
     * @param string $name Bucket name.
     * @return bool
     */
    public function is_valid_bucket_name($name) {
        return (bool) preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', (string) $name);
    }

    /**
     * Normalize optional object key prefix (e.g. "site-a/media").
     *
     * @param string $prefix Raw prefix.
     * @return string
     */
    public function normalize_key_prefix($prefix) {
        $prefix = str_replace('\\', '/', trim((string) $prefix));
        $prefix = preg_replace('#/+#', '/', $prefix);
        $prefix = trim((string) $prefix, '/');

        if ($prefix === '' || strpos($prefix, '..') !== false || strpos($prefix, "\0") !== false) {
            return '';
        }

        return $prefix;
    }

    /**
     * Return image extensions offloaded to Cloudflare R2.
     *
     * @return string[]
     */
    public function get_image_extensions() {
        $exts = apply_filters('wappress_r2_image_extensions', self::$default_image_extensions);
        if (!is_array($exts) || empty($exts)) {
            return self::$default_image_extensions;
        }

        return array_values(array_unique(array_filter(array_map(function ($ext) {
            return strtolower(ltrim(trim((string) $ext), '.'));
        }, $exts))));
    }

    /**
     * Check whether a file path or manifest path is an image asset eligible for R2 offload.
     *
     * @param string $path File path or URL path.
     * @return bool
     */
    public function is_image_file($path) {
        $ext = strtolower((string) pathinfo((string) $path, PATHINFO_EXTENSION));
        if ($ext === '') {
            return false;
        }

        return in_array($ext, $this->get_image_extensions(), true);
    }

    /**
     * Return Worker bindings needed for R2 serving when R2 is active.
     *
     * @return array
     */
    public function get_worker_bindings() {
        if (!$this->is_ready()) {
            return [
                ['type' => 'plain_text', 'name' => 'WAPPRESS_R2_ENABLED', 'text' => '0'],
                ['type' => 'plain_text', 'name' => 'WAPPRESS_R2_PREFIX', 'text' => ''],
            ];
        }

        return [
            [
                'type'        => 'r2_bucket',
                'name'        => 'WAPPRESS_R2',
                'bucket_name' => $this->get_bucket(),
            ],
            [
                'type' => 'plain_text',
                'name' => 'WAPPRESS_R2_ENABLED',
                'text' => '1',
            ],
            [
                'type' => 'plain_text',
                'name' => 'WAPPRESS_R2_PREFIX',
                'text' => $this->get_key_prefix(),
            ],
        ];
    }

    // =========================================================================
    // MANIFEST DEDUPLICATION & MIGRATION STATE
    // =========================================================================

    /**
     * Path to local R2 SHA-256 sync manifest file inside wappress-cache.
     *
     * @return string
     */
    public function get_manifest_path() {
        $upload_dir = wp_upload_dir();
        $cache_dir  = rtrim(wp_normalize_path($upload_dir['basedir']), '/') . '/wappress-cache';
        if (!is_dir($cache_dir)) {
            wp_mkdir_p($cache_dir);
        }

        return $cache_dir . '/r2-manifest.json';
    }

    /**
     * Load stored object-key => sha256 map for the current target bucket & prefix.
     *
     * @return array<string, string>
     */
    private function load_target_manifest() {
        $all    = $this->load_all_manifests();
        $target = $this->get_sync_target_id();

        return (isset($all[$target]) && is_array($all[$target])) ? $all[$target] : [];
    }

    /**
     * Persist object-key => sha256 map for the current target bucket & prefix.
     *
     * @param array<string, string> $entries Manifest map.
     */
    private function save_target_manifest(array $entries) {
        $all    = $this->load_all_manifests();
        $target = $this->get_sync_target_id();

        $all[$target] = $entries;
        @file_put_contents($this->get_manifest_path(), wp_json_encode($all, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Read full R2 manifest file.
     *
     * @return array
     */
    private function load_all_manifests() {
        $path = $this->get_manifest_path();
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Clear local R2 sync manifest cache and mark migration pending so the next deploy
     * re-uploads all images cleanly.
     */
    public function clear_sync_cache() {
        $path = $this->get_manifest_path();
        if (is_file($path)) {
            @unlink($path);
        }

        delete_option('wappress_r2_synced_bucket');
        delete_option('wappress_r2_last_sync_at');
        delete_option('wappress_r2_synced_count');
    }

    /**
     * Record successful R2 deployment for the active bucket & prefix.
     *
     * @param int $total_images Total images active in R2.
     */
    public function mark_sync_completed($total_images) {
        update_option('wappress_r2_synced_bucket', $this->get_sync_target_id(), false);
        update_option('wappress_r2_last_sync_at', time(), false);
        update_option('wappress_r2_synced_count', max(0, (int) $total_images), false);
    }

    // =========================================================================
    // BUCKET MANAGEMENT & CONNECTION VERIFICATION
    // =========================================================================

    /**
     * List all R2 buckets in the connected Cloudflare account via REST API.
     *
     * @return array<int, array{name: string, location: string, creation_date: string}>
     * @throws Exception On missing credentials or Cloudflare API error.
     */
    public function list_buckets() {
        $token      = trim((string) get_option('wappress_cloudflare_token', ''));
        $account_id = trim((string) get_option('wappress_cloudflare_account_id', ''));

        if ($token === '' || $account_id === '') {
            throw new Exception('Cloudflare API Token and Account ID must be configured first.');
        }

        $url  = "https://api.cloudflare.com/client/v4/accounts/{$account_id}/r2/buckets";
        $resp = $this->http_request_with_retry('GET', $url, [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
        ]);

        $body = json_decode($resp['body'], true);
        if ($resp['http_code'] !== 200 || !is_array($body) || empty($body['success'])) {
            throw new Exception($this->format_r2_api_error($resp['body'], $resp['http_code'], 'list buckets'));
        }

        $raw_buckets = $body['result']['buckets'] ?? ($body['result'] ?? []);
        $buckets     = [];

        if (is_array($raw_buckets)) {
            foreach ($raw_buckets as $item) {
                if (!is_array($item) || empty($item['name'])) {
                    continue;
                }
                $buckets[] = [
                    'name'          => (string) $item['name'],
                    'location'      => (string) ($item['location'] ?? ''),
                    'creation_date' => (string) ($item['creation_date'] ?? ''),
                ];
            }
        }

        return $buckets;
    }

    /**
     * Create a new Cloudflare R2 bucket via Cloudflare REST API.
     *
     * @param string $bucket_name Desired bucket name.
     * @return array{name: string, created: bool, message: string}
     * @throws Exception On invalid name or Cloudflare API error.
     */
    public function create_bucket($bucket_name) {
        $token      = trim((string) get_option('wappress_cloudflare_token', ''));
        $account_id = trim((string) get_option('wappress_cloudflare_account_id', ''));
        $bucket     = $this->normalize_bucket_name($bucket_name);

        if ($token === '' || $account_id === '') {
            throw new Exception('Cloudflare API Token and Account ID must be configured first.');
        }

        if (!$this->is_valid_bucket_name($bucket)) {
            throw new Exception('Invalid R2 bucket name. Use 3-63 lowercase letters, numbers, and hyphens only (must start and end with a letter or number).');
        }

        $url  = "https://api.cloudflare.com/client/v4/accounts/{$account_id}/r2/buckets";
        $resp = $this->http_request_with_retry(
            'POST',
            $url,
            [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            wp_json_encode(['name' => $bucket])
        );

        $body = json_decode($resp['body'], true);
        if (($resp['http_code'] === 200 || $resp['http_code'] === 201) && is_array($body) && !empty($body['success'])) {
            return [
                'name'    => $bucket,
                'created' => true,
                'message' => 'R2 bucket "' . $bucket . '" created successfully.',
            ];
        }

        // Bucket already exists (HTTP 409 / Cloudflare code 10004).
        $error_code = isset($body['errors'][0]['code']) ? (int) $body['errors'][0]['code'] : 0;
        if ($resp['http_code'] === 409 || $error_code === 10004) {
            return [
                'name'    => $bucket,
                'created' => false,
                'message' => 'R2 bucket "' . $bucket . '" already exists and is ready to use.',
            ];
        }

        throw new Exception($this->format_r2_api_error($resp['body'], $resp['http_code'], 'create bucket'));
    }

    /**
     * Test R2 connection and bucket accessibility for the configured (or provided) auth mode.
     *
     * @param string $override_bucket Optional bucket name to test before saving.
     * @return array{message: string, bucket: string, auth_mode: string}
     * @throws Exception On failure.
     */
    public function verify_connection($override_bucket = '') {
        $bucket = $override_bucket !== '' ? $this->normalize_bucket_name($override_bucket) : $this->get_bucket();
        if ($bucket === '' || !$this->is_valid_bucket_name($bucket)) {
            throw new Exception('Please enter a valid Cloudflare R2 bucket name first.');
        }

        $auth_mode = $this->get_auth_mode();

        if ($auth_mode === 's3_keys') {
            $this->verify_s3_bucket($bucket);
            return [
                'message'   => 'Connected to R2 bucket "' . $bucket . '" via R2 S3 API credentials.',
                'bucket'    => $bucket,
                'auth_mode' => 's3_keys',
            ];
        }

        $buckets = $this->list_buckets();
        $found   = false;
        foreach ($buckets as $b) {
            if ($b['name'] === $bucket) {
                $found = true;
                break;
            }
        }

        if (!$found) {
            throw new Exception('R2 bucket "' . $bucket . '" was not found in your Cloudflare account. Click "Create Bucket" or pick an existing bucket.');
        }

        return [
            'message'   => 'Connected to R2 bucket "' . $bucket . '" via Cloudflare API Token.',
            'bucket'    => $bucket,
            'auth_mode' => 'api_token',
        ];
    }

    // =========================================================================
    // IMAGE UPLOAD PIPELINE (WITH SHA-256 DEDUPLICATION)
    // =========================================================================

    /**
     * Upload a map of [ '/relative/path.png' => '/abs/local/path.png' ] to Cloudflare R2.
     * Uses SHA-256 deduplication so unchanged images are not re-uploaded on subsequent deploys.
     *
     * @param array<string, string> $image_files Manifest path => local absolute file path.
     * @param bool                  $force       Bypass local SHA-256 cache and re-upload all images.
     * @return array{total: int, uploaded: int, skipped: int, bucket: string}
     * @throws Exception If any image fails to upload (aborts deploy safely before switching Worker).
     */
    public function upload_images(array $image_files, $force = false) {
        $bucket = $this->get_bucket();
        if ($bucket === '' || !$this->is_valid_bucket_name($bucket)) {
            throw new Exception('Cloudflare R2 is enabled, but no valid R2 bucket name is configured.');
        }

        $auth_mode = $this->get_auth_mode();
        $prefix    = $this->get_key_prefix();
        $total     = count($image_files);

        if ($total === 0) {
            $this->log('info', 'Cloudflare R2: no image files found to upload.');
            return [
                'total'    => 0,
                'uploaded' => 0,
                'skipped'  => 0,
                'bucket'   => $bucket,
            ];
        }

        $manifest = $force ? [] : $this->load_target_manifest();
        $to_upload = [];
        $skipped   = 0;

        foreach ($image_files as $manifest_path => $abs_path) {
            if (!is_file($abs_path) || !is_readable($abs_path)) {
                $this->log('warning', 'Skipping unreadable image for R2: ' . $manifest_path);
                continue;
            }

            $rel_key    = ltrim(wp_normalize_path((string) $manifest_path), '/');
            $object_key = $prefix !== '' ? ($prefix . '/' . $rel_key) : $rel_key;
            $file_hash  = @hash_file('sha256', $abs_path);

            if ($file_hash === false) {
                $this->log('warning', 'Could not hash image for R2: ' . $manifest_path);
                continue;
            }

            if (!$force && isset($manifest[$object_key]) && $manifest[$object_key] === $file_hash) {
                $skipped++;
                continue;
            }

            $to_upload[] = [
                'manifest_path' => $manifest_path,
                'object_key'    => $object_key,
                'abs_path'      => $abs_path,
                'hash'          => $file_hash,
            ];
        }

        $upload_count = count($to_upload);
        $this->log(
            'info',
            "Cloudflare R2 ({$bucket}): {$total} image(s) total, {$skipped} already synced, uploading {$upload_count}..."
        );

        if ($upload_count === 0) {
            $this->log('success', 'All images are already synced to Cloudflare R2 — skipping upload.');
            return [
                'total'    => $total,
                'uploaded' => 0,
                'skipped'  => $skipped,
                'bucket'   => $bucket,
            ];
        }

        $cache_control = get_option('wappress_cache_headers_enabled', 1)
            ? 'public, max-age=31536000, immutable'
            : 'public, max-age=86400';

        $uploaded = 0;

        try {
            foreach ($to_upload as $item) {
                $abs_path   = $item['abs_path'];
                $object_key = $item['object_key'];
                $ext        = strtolower((string) pathinfo($abs_path, PATHINFO_EXTENSION));
                $mime       = $this->get_mime_type_for_extension($ext);

                $file_size = @filesize($abs_path);
                $max_bytes = ($auth_mode === 's3_keys') ? (256 * 1024 * 1024) : (300 * 1024 * 1024);
                if ($file_size !== false && $file_size > $max_bytes) {
                    throw new Exception('Image exceeds R2 single-upload limit: ' . $item['manifest_path']);
                }

                $content = @file_get_contents($abs_path);
                if ($content === false) {
                    throw new Exception('Failed to read image file for R2 upload: ' . $item['manifest_path']);
                }

                if ($auth_mode === 's3_keys') {
                    $this->put_object_s3($bucket, $object_key, $content, $mime, $cache_control);
                } else {
                    $this->put_object_rest($bucket, $object_key, $content, $mime, $cache_control);
                }

                $manifest[$object_key] = $item['hash'];
                $uploaded++;

                // Save progress periodically so large migrations can resume cleanly if interrupted.
                if ($uploaded % 25 === 0) {
                    $this->save_target_manifest($manifest);
                }

                if ($uploaded % 10 === 0 || $uploaded === $upload_count) {
                    $this->log('info', "Uploaded {$uploaded}/{$upload_count} image(s) to R2...");
                }
            }
        } finally {
            if ($uploaded > 0) {
                $this->save_target_manifest($manifest);
            }
        }

        $this->log('success', "Cloudflare R2 sync complete: {$uploaded} uploaded, {$skipped} unchanged.");

        return [
            'total'    => $total,
            'uploaded' => $uploaded,
            'skipped'  => $skipped,
            'bucket'   => $bucket,
        ];
    }

    /**
     * Scan wp-content/uploads/ for all image files (excluding WapPress's own export/cache folders)
     * so unlinked or dynamically loaded Media Library images can also be preserved in R2.
     *
     * @param string $export_dir Active WapPress export directory path.
     * @return array<string, string> Manifest path => absolute file path.
     */
    public function collect_all_upload_images($export_dir = '') {
        $upload_dir  = wp_upload_dir();
        $uploads_dir = rtrim(wp_normalize_path((string) ($upload_dir['basedir'] ?? '')), '/');

        if ($uploads_dir === '' || !is_dir($uploads_dir)) {
            return [];
        }

        $excluded_dirs = array_filter([
            $uploads_dir . '/wappress-export',
            $uploads_dir . '/wappress-cache',
            $export_dir !== '' ? rtrim(wp_normalize_path($export_dir), '/') : '',
        ]);

        $images   = [];
        $base_len = strlen($uploads_dir) + 1;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($uploads_dir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $abs_norm = wp_normalize_path($file->getPathname());

                $skip = false;
                foreach ($excluded_dirs as $ex_dir) {
                    if (strpos($abs_norm, $ex_dir . '/') === 0 || $abs_norm === $ex_dir) {
                        $skip = true;
                        break;
                    }
                }
                if ($skip) {
                    continue;
                }

                if (!$this->is_image_file($abs_norm)) {
                    continue;
                }

                $rel_upload                = substr($abs_norm, $base_len);
                $manifest_path             = '/wp-content/uploads/' . ltrim($rel_upload, '/');
                $images[$manifest_path]    = $file->getPathname();
            }
        } catch (Exception $e) {
            $this->log('warning', 'Failed while scanning wp-content/uploads for R2: ' . $e->getMessage());
        }

        return $images;
    }

    // =========================================================================
    // CLOUDFLARE REST API OBJECT UPLOAD (EXISTING API TOKEN)
    // =========================================================================

    /**
     * Upload a single object using Cloudflare REST API v4.
     *
     * @param string $bucket        R2 bucket name.
     * @param string $object_key    Object key (no leading slash).
     * @param string $content       Raw binary content.
     * @param string $mime          Content-Type MIME value.
     * @param string $cache_control Cache-Control header value.
     * @throws Exception On error.
     */
    private function put_object_rest($bucket, $object_key, $content, $mime, $cache_control) {
        $token      = trim((string) get_option('wappress_cloudflare_token', ''));
        $account_id = trim((string) get_option('wappress_cloudflare_account_id', ''));

        if ($token === '' || $account_id === '') {
            throw new Exception('Cloudflare API Token and Account ID are required for R2 REST API upload.');
        }

        $encoded_key = $this->encode_object_key_path($object_key);
        $url         = "https://api.cloudflare.com/client/v4/accounts/{$account_id}/r2/buckets/{$bucket}/objects/{$encoded_key}";

        $resp = $this->http_request_with_retry(
            'PUT',
            $url,
            [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => $mime,
                'Cache-Control' => $cache_control,
            ],
            $content
        );

        if ($resp['http_code'] < 200 || $resp['http_code'] >= 300) {
            throw new Exception($this->format_r2_api_error($resp['body'], $resp['http_code'], 'upload ' . $object_key));
        }
    }

    // =========================================================================
    // CLOUDFLARE R2 S3-COMPATIBLE API (PURE-PHP AWS SIGV4)
    // =========================================================================

    /**
     * Verify S3 API credentials and bucket access via signed ListObjectsV2 (max-keys=1).
     *
     * @param string $bucket R2 bucket name.
     * @throws Exception On authentication or bucket error.
     */
    private function verify_s3_bucket($bucket) {
        $resp = $this->s3_signed_request('GET', $bucket, '', ['list-type' => '2', 'max-keys' => '1']);

        if ($resp['http_code'] < 200 || $resp['http_code'] >= 300) {
            throw new Exception($this->format_s3_error($resp['body'], $resp['http_code'], 'verify bucket "' . $bucket . '"'));
        }
    }

    /**
     * Upload a single object via R2 S3-compatible endpoint with AWS Signature Version 4.
     *
     * @param string $bucket        R2 bucket name.
     * @param string $object_key    Object key (no leading slash).
     * @param string $content       Raw binary content.
     * @param string $mime          Content-Type header.
     * @param string $cache_control Cache-Control header.
     * @throws Exception On error.
     */
    private function put_object_s3($bucket, $object_key, $content, $mime, $cache_control) {
        $resp = $this->s3_signed_request(
            'PUT',
            $bucket,
            $object_key,
            [],
            $content,
            [
                'content-type'  => $mime,
                'cache-control' => $cache_control,
            ]
        );

        if ($resp['http_code'] < 200 || $resp['http_code'] >= 300) {
            throw new Exception($this->format_s3_error($resp['body'], $resp['http_code'], 'upload ' . $object_key));
        }
    }

    /**
     * Execute an AWS SigV4 signed request against Cloudflare R2 S3 endpoint.
     *
     * @param string                $method        HTTP method (GET, PUT, HEAD).
     * @param string                $bucket        Bucket name.
     * @param string                $object_key    Optional object key.
     * @param array<string, string> $query_params  Optional query string parameters.
     * @param string                $body          Raw request body.
     * @param array<string, string> $extra_headers Lowercase header map.
     * @return array{http_code: int, body: string}
     * @throws Exception On missing credentials or network failure.
     */
    private function s3_signed_request($method, $bucket, $object_key = '', array $query_params = [], $body = '', array $extra_headers = []) {
        $account_id = trim((string) get_option('wappress_cloudflare_account_id', ''));
        $access_key = trim((string) get_option('wappress_r2_access_key_id', ''));
        $secret_key = trim((string) get_option('wappress_r2_secret_access_key', ''));

        if ($account_id === '') {
            throw new Exception('Cloudflare Account ID is not configured.');
        }
        if ($access_key === '' || $secret_key === '') {
            throw new Exception('R2 S3 Access Key ID and Secret Access Key are required when using S3 API Credentials mode.');
        }

        $method  = strtoupper($method);
        $region  = 'auto';
        $service = 's3';
        $host    = $account_id . '.r2.cloudflarestorage.com';

        $canonical_uri = '/' . rawurlencode($bucket);
        if ($object_key !== '') {
            $canonical_uri .= '/' . $this->encode_object_key_path($object_key);
        }

        ksort($query_params);
        $query_parts = [];
        foreach ($query_params as $k => $v) {
            $query_parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }
        $canonical_query = implode('&', $query_parts);

        $amz_date     = gmdate('Ymd\THis\Z');
        $date_stamp   = gmdate('Ymd');
        $payload_hash = hash('sha256', (string) $body);

        $sign_headers = [
            'host'                 => $host,
            'x-amz-content-sha256' => $payload_hash,
            'x-amz-date'           => $amz_date,
        ];

        foreach ($extra_headers as $hk => $hv) {
            $lower = strtolower(trim((string) $hk));
            if ($lower !== '' && $hv !== '') {
                $sign_headers[$lower] = trim((string) $hv);
            }
        }

        ksort($sign_headers);

        $canonical_headers = '';
        foreach ($sign_headers as $hk => $hv) {
            $canonical_headers .= $hk . ':' . preg_replace('/\s+/', ' ', $hv) . "\n";
        }
        $signed_headers = implode(';', array_keys($sign_headers));

        $canonical_request = $method . "\n"
            . $canonical_uri . "\n"
            . $canonical_query . "\n"
            . $canonical_headers . "\n"
            . $signed_headers . "\n"
            . $payload_hash;

        $credential_scope = "{$date_stamp}/{$region}/{$service}/aws4_request";
        $string_to_sign   = "AWS4-HMAC-SHA256\n{$amz_date}\n{$credential_scope}\n" . hash('sha256', $canonical_request);

        $k_date    = hash_hmac('sha256', $date_stamp, 'AWS4' . $secret_key, true);
        $k_region  = hash_hmac('sha256', $region, $k_date, true);
        $k_service = hash_hmac('sha256', $service, $k_region, true);
        $k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
        $signature = hash_hmac('sha256', $string_to_sign, $k_signing);

        $auth_header = "AWS4-HMAC-SHA256 Credential={$access_key}/{$credential_scope}, SignedHeaders={$signed_headers}, Signature={$signature}";

        $request_headers = [
            'Authorization'        => $auth_header,
            'X-Amz-Content-Sha256' => $payload_hash,
            'X-Amz-Date'           => $amz_date,
        ];

        foreach ($extra_headers as $hk => $hv) {
            $lower = strtolower(trim((string) $hk));
            if ($lower === 'content-type') {
                $request_headers['Content-Type'] = $hv;
            } elseif ($lower === 'cache-control') {
                $request_headers['Cache-Control'] = $hv;
            } elseif ($lower !== '') {
                $request_headers[$hk] = $hv;
            }
        }

        $url = 'https://' . $host . $canonical_uri . ($canonical_query !== '' ? ('?' . $canonical_query) : '');

        return $this->http_request_with_retry($method, $url, $request_headers, $body !== '' ? $body : null);
    }

    // =========================================================================
    // INTERNAL HTTP, ENCODING & ERROR HELPERS
    // =========================================================================

    /**
     * Encode each path segment of an R2 object key while preserving "/" separators.
     *
     * @param string $key Object key.
     * @return string
     */
    private function encode_object_key_path($key) {
        $segments = explode('/', ltrim(str_replace('\\', '/', (string) $key), '/'));
        return implode('/', array_map('rawurlencode', $segments));
    }

    /**
     * Perform an HTTP request with exponential backoff retry on transient 429/5xx/network errors.
     *
     * @param string      $method  HTTP verb.
     * @param string      $url     Endpoint URL.
     * @param array       $headers Request headers.
     * @param string|null $body    Optional request body.
     * @return array{http_code: int, body: string}
     * @throws Exception On persistent network error.
     */
    private function http_request_with_retry($method, $url, array $headers, $body = null) {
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
                    $delay = (int) pow(2, $attempt);
                    $this->log('warning', "Cloudflare R2 connection error ({$response->get_error_message()}) — retrying ({$attempt}/{$max_retries}) in {$delay}s...");
                    sleep($delay);
                    continue;
                }
                throw new Exception('Cloudflare R2 HTTP error: ' . $response->get_error_message());
            }

            $http_code = (int) wp_remote_retrieve_response_code($response);
            $resp_body = (string) (wp_remote_retrieve_body($response) ?: '');

            if (in_array($http_code, $retryable_codes, true) && $attempt < $max_retries) {
                $attempt++;
                $delay = (int) pow(2, $attempt);
                $this->log('warning', "Cloudflare R2 returned HTTP {$http_code} — retrying ({$attempt}/{$max_retries}) in {$delay}s...");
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
     * Format Cloudflare REST API R2 error messages with helpful permission hints.
     *
     * @param string $body      Response body.
     * @param int    $http_code HTTP code.
     * @param string $action    Action description.
     * @return string
     */
    private function format_r2_api_error($body, $http_code, $action) {
        $json = json_decode((string) $body, true);
        $msg  = is_array($json) && !empty($json['errors'][0]['message'])
            ? (string) $json['errors'][0]['message']
            : ('HTTP ' . $http_code);

        if ($http_code === 401 || $http_code === 403) {
            return "Cloudflare R2 failed to {$action} ({$msg}). Ensure your Cloudflare API Token has 'Account → Workers R2 Storage → Edit' permission, or switch Auth Mode to R2 S3 API Credentials.";
        }

        if ($http_code === 404) {
            return "Cloudflare R2 failed to {$action} ({$msg}). Verify the R2 bucket exists in your Cloudflare account.";
        }

        return "Cloudflare R2 failed to {$action}: {$msg}";
    }

    /**
     * Format S3 XML error body cleanly.
     *
     * @param string $body      Raw XML/text response.
     * @param int    $http_code HTTP code.
     * @param string $action    Action description.
     * @return string
     */
    private function format_s3_error($body, $http_code, $action) {
        $code = '';
        $msg  = '';

        if (preg_match('/<Code>(.*?)<\/Code>/is', (string) $body, $cm)) {
            $code = trim(wp_strip_all_tags($cm[1]));
        }
        if (preg_match('/<Message>(.*?)<\/Message>/is', (string) $body, $mm)) {
            $msg = trim(wp_strip_all_tags($mm[1]));
        }

        $detail = trim($code . ($msg !== '' ? ': ' . $msg : ''));
        if ($detail === '') {
            $detail = 'HTTP ' . $http_code;
        }

        return "Cloudflare R2 S3 API failed to {$action} ({$detail}). Check your R2 Access Key ID, Secret Access Key, and bucket name.";
    }

    /**
     * Resolve MIME type for image extensions.
     *
     * @param string $ext Lowercase extension without dot.
     * @return string
     */
    private function get_mime_type_for_extension($ext) {
        $map = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'svg'  => 'image/svg+xml',
            'ico'  => 'image/x-icon',
            'bmp'  => 'image/bmp',
        ];

        return $map[$ext] ?? 'application/octet-stream';
    }
}
