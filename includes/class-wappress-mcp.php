<?php
/**
 * WapPress MCP (Model Context Protocol) Server
 *
 * Exposes a Streamable HTTP JSON-RPC 2.0 MCP endpoint at `/wp-json/wappress/v1/mcp`
 * so AI agents (Claude, Cursor, Antigravity, VS Code, Windsurf, etc.) can inspect,
 * configure, export, and deploy WapPress sites to Cloudflare Workers Static Assets.
 *
 * Authentication supports both:
 *  - Dedicated WapPress MCP Bearer Token (`Authorization: Bearer wpmcp_...` or `X-WapPress-Token`)
 *  - WordPress Application Passwords (HTTP Basic Auth for users with `manage_options`)
 */

defined('ABSPATH') || exit;

class WapPress_MCP {

    const REST_NAMESPACE    = 'wappress/v1';
    const REST_ROUTE        = '/mcp';
    const PROTOCOL_VERSION  = '2025-03-26';
    const TOKEN_PREFIX      = 'wpmcp_';

    /** @var string[] Supported MCP protocol versions (newest first) */
    const SUPPORTED_VERSIONS = [
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ];

    /** @var WapPress */
    private $plugin;

    /**
     * @param WapPress $plugin Main plugin instance.
     */
    public function __construct(WapPress $plugin) {
        $this->plugin = $plugin;

        add_action('rest_api_init', [$this, 'register_routes']);
    }

    // =========================================================================
    // CONFIGURATION & TOKEN MANAGEMENT
    // =========================================================================

    /**
     * Whether the MCP server is enabled.
     *
     * @return bool
     */
    public static function is_enabled() {
        return (bool) get_option('wappress_mcp_enabled', 0);
    }

    /**
     * Get the public MCP endpoint URL.
     *
     * @return string
     */
    public static function get_endpoint_url() {
        return rest_url(self::REST_NAMESPACE . self::REST_ROUTE);
    }

    /**
     * Whether a WapPress MCP Bearer token has been generated.
     *
     * @return bool
     */
    public static function has_token() {
        return trim((string) get_option('wappress_mcp_token_hash', '')) !== '';
    }

    /**
     * Return a masked representation of the active token (e.g. `wpmcp_a1b2c3••••••••`).
     *
     * @return string
     */
    public static function get_masked_token() {
        if (!self::has_token()) {
            return '';
        }

        $prefix = (string) get_option('wappress_mcp_token_prefix', self::TOKEN_PREFIX);
        return $prefix . '••••••••••••••••';
    }

    /**
     * Generate and persist a new MCP Bearer token (stored as SHA-256 hash).
     *
     * @return array{token: string, prefix: string, masked: string}
     */
    public static function generate_token() {
        $raw_token = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $prefix    = substr($raw_token, 0, 12);
        $hash      = hash('sha256', $raw_token);

        update_option('wappress_mcp_token_hash', $hash, false);
        update_option('wappress_mcp_token_prefix', $prefix, false);

        return [
            'token'  => $raw_token,
            'prefix' => $prefix,
            'masked' => $prefix . '••••••••••••••••',
        ];
    }

    /**
     * Revoke the active MCP Bearer token.
     */
    public static function revoke_token() {
        delete_option('wappress_mcp_token_hash');
        delete_option('wappress_mcp_token_prefix');
    }

    // =========================================================================
    // REST API REGISTRATION & AUTHENTICATION
    // =========================================================================

    /**
     * Register the Streamable HTTP MCP route on WordPress REST API.
     */
    public function register_routes() {
        register_rest_route(
            self::REST_NAMESPACE,
            self::REST_ROUTE,
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'handle_post_request'],
                    'permission_callback' => [$this, 'check_permission'],
                ],
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'handle_get_request'],
                    'permission_callback' => [$this, 'check_permission'],
                ],
                [
                    'methods'             => 'DELETE',
                    'callback'            => [$this, 'handle_delete_request'],
                    'permission_callback' => [$this, 'check_permission'],
                ],
                [
                    'methods'             => 'OPTIONS',
                    'callback'            => [$this, 'handle_options_request'],
                    'permission_callback' => '__return_true',
                ],
            ]
        );
    }

    /**
     * Authenticate an incoming MCP request via Bearer token or WordPress Application Passwords.
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return bool|WP_Error
     */
    public function check_permission(WP_REST_Request $request) {
        if (!self::is_enabled()) {
            return new WP_Error(
                'wappress_mcp_disabled',
                'WapPress MCP server is disabled. Enable it in WordPress Admin -> WapPress -> Settings -> MCP Server.',
                ['status' => 403]
            );
        }

        // 1. Check dedicated WapPress MCP Bearer token.
        $bearer_token = $this->extract_bearer_token($request);
        if ($bearer_token !== '') {
            if ($this->verify_bearer_token($bearer_token)) {
                return true;
            }

            return new WP_Error(
                'wappress_mcp_invalid_token',
                'Invalid WapPress MCP Bearer token.',
                ['status' => 401]
            );
        }

        // 2. Fallback: WordPress Application Passwords / authenticated administrator.
        if (current_user_can('manage_options')) {
            return true;
        }

        return new WP_Error(
            'wappress_mcp_unauthorized',
            'Authentication required. Provide an Authorization: Bearer <wappress-mcp-token> header or WordPress Administrator Application Password.',
            ['status' => 401]
        );
    }

    /**
     * Extract Bearer token from Authorization or X-WapPress-Token header.
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return string
     */
    private function extract_bearer_token(WP_REST_Request $request) {
        $auth_header = (string) $request->get_header('authorization');
        if ($auth_header === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $auth_header = (string) wp_unslash($_SERVER['HTTP_AUTHORIZATION']);
        }
        if ($auth_header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $auth_header = (string) wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }

        if ($auth_header !== '' && preg_match('/^\s*Bearer\s+(.+)\s*$/i', $auth_header, $matches)) {
            return trim($matches[1]);
        }

        $custom_header = trim((string) $request->get_header('x_wappress_token'));
        if ($custom_header !== '') {
            return $custom_header;
        }

        return '';
    }

    /**
     * Verify a candidate Bearer token against the stored SHA-256 hash.
     *
     * @param string $candidate Raw Bearer token.
     * @return bool
     */
    private function verify_bearer_token($candidate) {
        $stored_hash = (string) get_option('wappress_mcp_token_hash', '');
        if ($stored_hash === '' || strlen($candidate) < 20) {
            return false;
        }

        return hash_equals($stored_hash, hash('sha256', $candidate));
    }

    /**
     * Attach standard MCP & CORS headers to a REST response.
     *
     * @param WP_REST_Response $response REST response.
     * @return WP_REST_Response
     */
    private function with_mcp_headers(WP_REST_Response $response) {
        $response->header('MCP-Protocol-Version', self::PROTOCOL_VERSION);
        $response->header('Cache-Control', 'no-store');
        $response->header('Access-Control-Allow-Methods', 'POST, DELETE, OPTIONS');
        $response->header('Access-Control-Allow-Headers', 'Content-Type, Accept, Authorization, X-WapPress-Token, Mcp-Session-Id, MCP-Protocol-Version');
        $response->header('Access-Control-Expose-Headers', 'Mcp-Session-Id, MCP-Protocol-Version');

        return $response;
    }

    /**
     * Handle CORS preflight OPTIONS request.
     *
     * @return WP_REST_Response
     */
    public function handle_options_request() {
        $response = new WP_REST_Response(null, 204);
        return $this->with_mcp_headers($response);
    }

    /**
     * Handle GET request (stateless server does not provide server-initiated SSE stream).
     *
     * @return WP_REST_Response
     */
    public function handle_get_request() {
        $response = new WP_REST_Response(
            [
                'error'   => 'Method Not Allowed',
                'message' => 'This WapPress MCP server operates in stateless Streamable HTTP mode. Send JSON-RPC 2.0 requests via POST.',
            ],
            405
        );
        $response->header('Allow', 'POST, DELETE, OPTIONS');

        return $this->with_mcp_headers($response);
    }

    /**
     * Handle DELETE request (session termination acknowledgement).
     *
     * @return WP_REST_Response
     */
    public function handle_delete_request() {
        $response = new WP_REST_Response(['ok' => true], 200);
        return $this->with_mcp_headers($response);
    }

    /**
     * Handle POST JSON-RPC 2.0 MCP request (single message or batch array).
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return WP_REST_Response
     */
    public function handle_post_request(WP_REST_Request $request) {
        $raw_body = (string) $request->get_body();
        if (trim($raw_body) === '') {
            return $this->with_mcp_headers(
                new WP_REST_Response($this->jsonrpc_error(null, -32700, 'Parse error: empty request body.'), 400)
            );
        }

        $decoded = json_decode($raw_body, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return $this->with_mcp_headers(
                new WP_REST_Response($this->jsonrpc_error(null, -32700, 'Parse error: invalid JSON payload.'), 400)
            );
        }

        // Handle JSON-RPC batch request (sequential array of messages).
        if ($this->is_list_array($decoded)) {
            if (empty($decoded)) {
                return $this->with_mcp_headers(
                    new WP_REST_Response($this->jsonrpc_error(null, -32600, 'Invalid Request: empty batch.'), 400)
                );
            }

            $responses = [];
            foreach ($decoded as $message) {
                $res = $this->dispatch_message($message);
                if ($res !== null) {
                    $responses[] = $res;
                }
            }

            if (empty($responses)) {
                return $this->with_mcp_headers(new WP_REST_Response(null, 202));
            }

            return $this->with_mcp_headers(new WP_REST_Response($responses, 200));
        }

        // Single JSON-RPC message.
        $res = $this->dispatch_message($decoded);
        if ($res === null) {
            return $this->with_mcp_headers(new WP_REST_Response(null, 202));
        }

        return $this->with_mcp_headers(new WP_REST_Response($res, 200));
    }

    // =========================================================================
    // JSON-RPC 2.0 DISPATCHER
    // =========================================================================

    /**
     * Dispatch a single JSON-RPC 2.0 message and return its response payload, or null for notifications.
     *
     * @param mixed $message Decoded JSON-RPC message.
     * @return array|null
     */
    public function dispatch_message($message) {
        if (!is_array($message)) {
            return $this->jsonrpc_error(null, -32600, 'Invalid Request: message must be a JSON object.');
        }

        $has_id = array_key_exists('id', $message);
        $id     = $has_id ? $message['id'] : null;

        if (($message['jsonrpc'] ?? '') !== '2.0' || !isset($message['method']) || !is_string($message['method'])) {
            return $this->jsonrpc_error($id, -32600, 'Invalid Request: missing jsonrpc "2.0" or string method.');
        }

        $method = $message['method'];
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

        // Notifications have no `id` and expect no JSON-RPC response body (HTTP 202).
        if (!$has_id || strpos($method, 'notifications/') === 0) {
            return null;
        }

        try {
            switch ($method) {
                case 'initialize':
                    return $this->jsonrpc_result($id, $this->method_initialize($params));

                case 'ping':
                    return $this->jsonrpc_result($id, new stdClass());

                case 'tools/list':
                    return $this->jsonrpc_result($id, ['tools' => $this->get_tools_schema()]);

                case 'tools/call':
                    return $this->jsonrpc_result($id, $this->method_tools_call($params));

                case 'resources/list':
                    return $this->jsonrpc_result($id, ['resources' => $this->get_resources_schema()]);

                case 'resources/read':
                    return $this->jsonrpc_result($id, $this->method_resources_read($params));

                case 'prompts/list':
                    return $this->jsonrpc_result($id, ['prompts' => $this->get_prompts_schema()]);

                case 'prompts/get':
                    return $this->jsonrpc_result($id, $this->method_prompts_get($params));

                default:
                    return $this->jsonrpc_error($id, -32601, 'Method not found: ' . $method);
            }
        } catch (InvalidArgumentException $e) {
            return $this->jsonrpc_error($id, -32602, $e->getMessage());
        } catch (Exception $e) {
            return $this->jsonrpc_error($id, -32603, $e->getMessage());
        }
    }

    /**
     * Build a JSON-RPC 2.0 success payload.
     *
     * @param mixed $id     Request ID.
     * @param mixed $result Result payload.
     * @return array
     */
    private function jsonrpc_result($id, $result) {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => $result,
        ];
    }

    /**
     * Build a JSON-RPC 2.0 error payload.
     *
     * @param mixed  $id      Request ID.
     * @param int    $code    JSON-RPC error code.
     * @param string $message Error message.
     * @return array
     */
    private function jsonrpc_error($id, $code, $message) {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => [
                'code'    => (int) $code,
                'message' => (string) $message,
            ],
        ];
    }

    /**
     * PHP 7.4 compatible array_is_list helper.
     *
     * @param array $array Input array.
     * @return bool
     */
    private function is_list_array(array $array) {
        if ($array === []) {
            return true;
        }

        return array_keys($array) === range(0, count($array) - 1);
    }

    // =========================================================================
    // MCP PROTOCOL METHODS
    // =========================================================================

    /**
     * Handle MCP `initialize` handshake.
     *
     * @param array $params Client parameters.
     * @return array
     */
    private function method_initialize(array $params) {
        $requested_version = isset($params['protocolVersion']) && is_string($params['protocolVersion'])
            ? trim($params['protocolVersion'])
            : '';

        $negotiated = in_array($requested_version, self::SUPPORTED_VERSIONS, true)
            ? $requested_version
            : self::PROTOCOL_VERSION;

        return [
            'protocolVersion' => $negotiated,
            'capabilities'    => [
                'tools'     => ['listChanged' => false],
                'resources' => ['subscribe' => false, 'listChanged' => false],
                'prompts'   => ['listChanged' => false],
            ],
            'serverInfo'      => [
                'name'    => 'wappress',
                'title'   => 'WapPress WordPress Static Exporter & Cloudflare Workers Deployer',
                'version' => defined('WAPPRESS_VERSION') ? WAPPRESS_VERSION : '0.4.0',
            ],
            'instructions'    => 'Use WapPress MCP tools to inspect WordPress static export status, read or update optimization/SEO/routing settings, export static HTML, deploy to Cloudflare Workers Static Assets, inspect deployment logs, manage custom domains, and test Static Forms delivery. API secrets (Cloudflare API token, email provider API keys, Turnstile secret) are redacted and managed only inside WordPress Admin.',
        ];
    }

    /**
     * Handle MCP `tools/call`.
     *
     * @param array $params Tool call params (`name`, `arguments`).
     * @return array
     */
    private function method_tools_call(array $params) {
        $name = isset($params['name']) && is_string($params['name']) ? trim($params['name']) : '';
        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        if ($name === '') {
            throw new InvalidArgumentException('Missing required parameter: name');
        }

        try {
            switch ($name) {
                case 'wappress_get_status':
                    $data = $this->tool_get_status();
                    break;
                case 'wappress_get_settings':
                    $data = $this->tool_get_settings();
                    break;
                case 'wappress_update_settings':
                    $data = $this->tool_update_settings($args);
                    break;
                case 'wappress_list_exportable_content':
                    $data = $this->tool_list_exportable_content($args);
                    break;
                case 'wappress_export_static':
                    $data = $this->tool_export_static();
                    break;
                case 'wappress_deploy':
                    $data = $this->tool_deploy($args);
                    break;
                case 'wappress_deploy_post':
                    $data = $this->tool_deploy_post($args);
                    break;
                case 'wappress_get_deploy_logs':
                    $data = $this->tool_get_deploy_logs($args);
                    break;
                case 'wappress_list_cloudflare_projects':
                    $data = $this->tool_list_cloudflare_projects();
                    break;
                case 'wappress_attach_custom_domain':
                    $data = $this->tool_attach_custom_domain($args);
                    break;
                case 'wappress_test_form_email':
                    $data = $this->tool_test_form_email();
                    break;
                case 'wappress_get_headers_preview':
                    $data = $this->tool_get_headers_preview();
                    break;
                default:
                    throw new InvalidArgumentException('Unknown tool: ' . $name);
            }

            return $this->tool_success($data);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Exception $e) {
            return $this->tool_error($e->getMessage());
        }
    }

    /**
     * Format a successful MCP tool result.
     *
     * @param array $data Structured tool output.
     * @return array
     */
    private function tool_success(array $data) {
        return [
            'content'           => [
                [
                    'type' => 'text',
                    'text' => wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ],
            ],
            'structuredContent' => $data,
            'isError'           => false,
        ];
    }

    /**
     * Format an MCP tool execution error (isError: true so the model can recover).
     *
     * @param string $message Error message.
     * @return array
     */
    private function tool_error($message) {
        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Error: ' . (string) $message,
                ],
            ],
            'isError' => true,
        ];
    }

    // =========================================================================
    // TOOL SCHEMAS
    // =========================================================================

    /**
     * Return all MCP tool definitions with JSON Schema and annotations.
     *
     * @return array
     */
    public function get_tools_schema() {
        $empty_object = new stdClass();

        return [
            [
                'name'        => 'wappress_get_status',
                'description' => 'Get current WapPress configuration status, WordPress site info, Cloudflare Workers connection, live/preview URLs, multilingual status, exported file count, and latest deployment state.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => $empty_object,
                    'additionalProperties' => false,
                ],
                'annotations' => [
                    'title'           => 'Get WapPress Status',
                    'readOnlyHint'    => true,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => false,
                ],
            ],
            [
                'name'        => 'wappress_get_settings',
                'description' => 'Read all WapPress plugin settings grouped by general, routing, SEO, optimization, and static forms. Sensitive API tokens and secrets are redacted and reported as boolean *_configured flags.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => $empty_object,
                    'additionalProperties' => false,
                ],
                'annotations' => [
                    'title'           => 'Get WapPress Settings',
                    'readOnlyHint'    => true,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => false,
                ],
            ],
            [
                'name'        => 'wappress_update_settings',
                'description' => 'Update one or more WapPress settings (auto-deploy, 404 redirect, workers.dev SEO noindex, HTML/CSS/JS/CLS/cache optimizations, custom asset paths, external cache domains, and non-secret Static Forms settings). Only provided fields are updated. Secret keys must still be updated in WordPress Admin.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => [
                        'auto_deploy_enabled'      => ['type' => 'boolean', 'description' => 'Auto export & deploy when publishing/updating posts.'],
                        'not_found_target_type'    => ['type' => 'string', 'enum' => ['404', 'home', 'page'], 'description' => 'Behavior for 404 URLs on Cloudflare Workers.'],
                        'not_found_target_page_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Published WordPress page ID when not_found_target_type is "page".'],
                        'noindex_workers_dev'      => ['type' => 'boolean', 'description' => 'Send X-Robots-Tag: noindex, nofollow exclusively on *.workers.dev URLs.'],
                        'minify_html_enabled'      => ['type' => 'boolean', 'description' => 'Enable HTML minification during static export.'],
                        'async_css_enabled'        => ['type' => 'boolean', 'description' => 'Load non-critical CSS asynchronously.'],
                        'google_fonts_enabled'     => ['type' => 'boolean', 'description' => 'Optimize Google Fonts with preconnect and display=swap.'],
                        'defer_js_enabled'         => ['type' => 'boolean', 'description' => 'Add defer attribute to external scripts.'],
                        'cookie_consent_enabled'   => ['type' => 'boolean', 'description' => 'Inject cookie consent banner and defer third-party trackers.'],
                        'youtube_lazy_enabled'     => ['type' => 'boolean', 'description' => 'Replace YouTube iframes with click-to-play thumbnails.'],
                        'cls_optimize_enabled'     => ['type' => 'boolean', 'description' => 'Enable Cumulative Layout Shift optimizations.'],
                        'cache_headers_enabled'    => ['type' => 'boolean', 'description' => 'Generate Cache-Control rules in Cloudflare _headers.'],
                        'custom_asset_paths'       => ['type' => 'string', 'description' => 'Newline-separated relative WordPress static asset paths to copy on export.'],
                        'external_cache_enabled'   => ['type' => 'boolean', 'description' => 'Download and bundle external CDN assets locally.'],
                        'external_cache_domains'   => ['type' => 'string', 'description' => 'Newline-separated additional external CDN hostnames to cache.'],
                        'forms_enabled'            => ['type' => 'boolean', 'description' => 'Enable Cloudflare Worker Static Form Handler (POST /_wappress/form).'],
                        'forms_provider'           => ['type' => 'string', 'enum' => ['resend', 'brevo', 'mailgun', 'webhook'], 'description' => 'Email/webhook delivery provider for Static Forms.'],
                        'forms_webhook_url'        => ['type' => 'string', 'description' => 'Webhook endpoint URL when forms_provider is "webhook".'],
                        'forms_mailgun_domain'     => ['type' => 'string', 'description' => 'Mailgun sending domain when forms_provider is "mailgun".'],
                        'forms_mailgun_region'     => ['type' => 'string', 'enum' => ['us', 'eu'], 'description' => 'Mailgun API region (us or eu).'],
                        'forms_to_email'           => ['type' => 'string', 'description' => 'Recipient email(s), comma-separated.'],
                        'forms_from_email'         => ['type' => 'string', 'description' => 'Verified sender email address.'],
                        'forms_from_name'          => ['type' => 'string', 'description' => 'Sender display name.'],
                        'forms_subject'            => ['type' => 'string', 'description' => 'Default email subject line.'],
                        'forms_success_message'    => ['type' => 'string', 'description' => 'Message shown after successful form submission.'],
                        'forms_error_message'      => ['type' => 'string', 'description' => 'Message shown if form submission fails.'],
                        'forms_turnstile_site_key' => ['type' => 'string', 'description' => 'Optional Cloudflare Turnstile public site key.'],
                        'r2_enabled'               => ['type' => 'boolean', 'description' => 'Separate and offload all exported image assets to Cloudflare R2 while keeping original URLs unchanged.'],
                        'r2_bucket'                => ['type' => 'string', 'description' => 'Cloudflare R2 bucket name (lowercase letters, numbers, and hyphens).'],
                        'r2_auth_mode'             => ['type' => 'string', 'enum' => ['api_token', 's3_keys'], 'description' => 'Authentication mode for uploading images to R2 (api_token or s3_keys).'],
                        'r2_key_prefix'            => ['type' => 'string', 'description' => 'Optional key prefix inside the R2 bucket (useful when sharing one bucket across multiple sites).'],
                        'r2_include_all_uploads'   => ['type' => 'boolean', 'description' => 'Also upload all image files from wp-content/uploads/ to R2 so unlinked or dynamically loaded images are preserved.'],
                    ],
                ],
                'annotations' => [
                    'title'           => 'Update WapPress Settings',
                    'readOnlyHint'    => false,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => false,
                ],
            ],
            [
                'name'        => 'wappress_list_exportable_content',
                'description' => 'List published WordPress posts, pages, or custom post types that WapPress exports. Useful for finding a post_id before calling wappress_deploy_post or configuring not_found_target_page_id.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => [
                        'post_type' => ['type' => 'string', 'description' => 'Filter by post type (e.g. "page", "post", or "any"). Defaults to all public viewable post types.'],
                        'search'    => ['type' => 'string', 'description' => 'Optional search keyword to filter titles/content.'],
                        'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Maximum number of items to return (default 25, max 100).'],
                    ],
                ],
                'annotations' => [
                    'title'           => 'List Exportable Content',
                    'readOnlyHint'    => true,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => false,
                ],
            ],
            [
                'name'        => 'wappress_export_static',
                'description' => 'Run a full static HTML, asset, sitemap, robots.txt, 404.html, and _headers export into the local WapPress export directory without pushing to Cloudflare.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => $empty_object,
                    'additionalProperties' => false,
                ],
                'annotations' => [
                    'title'           => 'Export Static Site Locally',
                    'readOnlyHint'    => false,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => false,
                ],
            ],
            [
                'name'        => 'wappress_deploy',
                'description' => 'Export the full WordPress site and deploy it live to Cloudflare Workers Static Assets (equivalent to clicking "Push to Live"). Optionally set skip_export=true to deploy the existing export directory without re-crawling WordPress.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => [
                        'skip_export'   => ['type' => 'boolean', 'description' => 'If true, skip static HTML export and deploy files currently in the export directory directly to Cloudflare. Automatically ignored if R2 requires initial full migration. Defaults to false.'],
                        'force_r2_sync' => ['type' => 'boolean', 'description' => 'If true and Cloudflare R2 is enabled, bypass local SHA-256 deduplication cache and re-upload all images to R2. Defaults to false.'],
                    ],
                ],
                'annotations' => [
                    'title'           => 'Export & Deploy to Cloudflare Workers',
                    'readOnlyHint'    => false,
                    'destructiveHint' => false,
                    'idempotentHint'  => false,
                    'openWorldHint'   => true,
                ],
            ],
            [
                'name'        => 'wappress_deploy_post',
                'description' => 'Incrementally re-export a single published WordPress post or page (plus homepage, sitemap, _headers, and translations when multilingual) and deploy to Cloudflare Workers. Falls back to a full export if no prior export exists.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => ['post_id'],
                    'properties'           => [
                        'post_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Published WordPress post or page ID to export and deploy.'],
                    ],
                ],
                'annotations' => [
                    'title'           => 'Deploy Single Post/Page',
                    'readOnlyHint'    => false,
                    'destructiveHint' => false,
                    'idempotentHint'  => false,
                    'openWorldHint'   => true,
                ],
            ],
            [
                'name'        => 'wappress_get_deploy_logs',
                'description' => 'Retrieve the current deployment state and latest deployment log entries from WapPress.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Maximum number of recent log lines to return (default 100).'],
                        'level' => ['type' => 'string', 'enum' => ['all', 'info', 'success', 'warning', 'error'], 'description' => 'Filter logs by severity level (default "all").'],
                    ],
                ],
                'annotations' => [
                    'title'           => 'Get Deployment Logs',
                    'readOnlyHint'    => true,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => false,
                ],
            ],
            [
                'name'        => 'wappress_list_cloudflare_projects',
                'description' => 'List existing Cloudflare Workers scripts/projects in the connected Cloudflare account.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => $empty_object,
                    'additionalProperties' => false,
                ],
                'annotations' => [
                    'title'           => 'List Cloudflare Workers Projects',
                    'readOnlyHint'    => true,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => true,
                ],
            ],
            [
                'name'        => 'wappress_attach_custom_domain',
                'description' => 'Attach a custom domain (e.g. example.com or www.example.com) to the active Cloudflare Worker and update WapPress target domain settings. The domain zone must already exist in the connected Cloudflare account.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => ['domain'],
                    'properties'           => [
                        'domain' => ['type' => 'string', 'description' => 'Custom domain hostname to attach (without protocol/path, e.g. "example.com").'],
                    ],
                ],
                'annotations' => [
                    'title'           => 'Attach Custom Domain',
                    'readOnlyHint'    => false,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => true,
                ],
            ],
            [
                'name'        => 'wappress_test_form_email',
                'description' => 'Send a test email or webhook payload using the currently configured WapPress Static Forms provider credentials.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => $empty_object,
                    'additionalProperties' => false,
                ],
                'annotations' => [
                    'title'           => 'Send Static Forms Test Email',
                    'readOnlyHint'    => false,
                    'destructiveHint' => false,
                    'idempotentHint'  => false,
                    'openWorldHint'   => true,
                ],
            ],
            [
                'name'        => 'wappress_get_headers_preview',
                'description' => 'Preview the exact Cloudflare Workers Static Assets _headers rules (including *.workers.dev X-Robots-Tag: noindex, nofollow and Cache-Control directives) generated from current WapPress settings.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => $empty_object,
                    'additionalProperties' => false,
                ],
                'annotations' => [
                    'title'           => 'Preview Cloudflare _headers Config',
                    'readOnlyHint'    => true,
                    'destructiveHint' => false,
                    'idempotentHint'  => true,
                    'openWorldHint'   => false,
                ],
            ],
        ];
    }

    // =========================================================================
    // TOOL IMPLEMENTATIONS
    // =========================================================================

    /**
     * Tool: wappress_get_status
     *
     * @return array
     */
    private function tool_get_status() {
        $cf            = $this->plugin->cloudflare();
        $ml            = $this->plugin->multilingual();
        $ml_summary    = $ml->get_status_summary();
        $r2            = $this->plugin->r2();
        $export_dir    = $this->plugin->get_export_dir();
        $account_id    = (string) get_option('wappress_cloudflare_account_id', '');
        $project_name  = (string) get_option('wappress_cloudflare_project', '');
        $custom_domain = (string) get_option('wappress_custom_domain', '');
        $deploy_state  = get_option('wappress_deploy_state', ['status' => 'idle', 'message' => '', 'updated_at' => 0]);

        $file_count = 0;
        if (is_dir($export_dir)) {
            try {
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($export_dir, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($it as $fi) {
                    if ($fi->isFile()) {
                        $file_count++;
                    }
                }
            } catch (Exception $e) {
                $file_count = 0;
            }
        }

        return [
            'plugin_version'       => defined('WAPPRESS_VERSION') ? WAPPRESS_VERSION : '0.4.0',
            'wordpress_site_url'   => home_url('/'),
            'wordpress_version'    => get_bloginfo('version'),
            'php_version'          => PHP_VERSION,
            'setup_completed'      => (bool) get_option('wappress_setup_completed', 0),
            'cloudflare'           => [
                'token_configured' => trim((string) get_option('wappress_cloudflare_token', '')) !== '',
                'account_id_mask'  => $account_id !== '' ? (substr($account_id, 0, 8) . '...') : '',
                'worker_name'      => $project_name,
                'workers_subdomain'=> (string) get_option('wappress_workers_subdomain', ''),
                'preview_url'      => $cf->get_preview_url(),
                'custom_domain'    => $custom_domain,
                'live_url'         => $cf->get_live_url(),
            ],
            'export'               => [
                'directory'        => $export_dir,
                'exists'           => is_dir($export_dir),
                'has_index_html'   => file_exists($export_dir . '/index.html'),
                'file_count'       => $file_count,
            ],
            'features'             => [
                'auto_deploy_enabled' => (bool) get_option('wappress_auto_deploy_enabled', 0),
                'noindex_workers_dev' => (bool) get_option('wappress_noindex_workers_dev', 1),
                'cache_headers'       => (bool) get_option('wappress_cache_headers_enabled', 1),
                'static_forms'        => (bool) get_option('wappress_forms_enabled', 0),
                'r2_image_offload'    => $r2->is_enabled(),
                'multilingual_active' => $ml->is_active(),
                'multilingual_plugin' => $ml->is_active() ? $ml_summary['label'] : null,
                'multilingual_langs'  => $ml->is_active() ? $ml_summary['languages'] : [],
            ],
            'r2'                   => $r2->get_status_summary(),
            'deploy_state'         => is_array($deploy_state) ? $deploy_state : ['status' => 'idle', 'message' => '', 'updated_at' => 0],
        ];
    }

    /**
     * Tool: wappress_get_settings
     *
     * @return array
     */
    private function tool_get_settings() {
        return [
            'general'      => [
                'auto_deploy_enabled' => (bool) get_option('wappress_auto_deploy_enabled', 0),
                'mcp_enabled'         => self::is_enabled(),
                'mcp_token_configured'=> self::has_token(),
            ],
            'routing'      => [
                'not_found_target_type'    => (string) get_option('wappress_not_found_target_type', '404'),
                'not_found_target_page_id' => (int) get_option('wappress_not_found_target_page_id', 0),
            ],
            'seo'          => [
                'noindex_workers_dev' => (bool) get_option('wappress_noindex_workers_dev', 1),
            ],
            'optimization' => [
                'minify_html_enabled'    => (bool) get_option('wappress_minify_html_enabled', 1),
                'async_css_enabled'      => (bool) get_option('wappress_async_css_enabled', 0),
                'google_fonts_enabled'   => (bool) get_option('wappress_google_fonts_enabled', 1),
                'defer_js_enabled'       => (bool) get_option('wappress_defer_js_enabled', 0),
                'cookie_consent_enabled' => (bool) get_option('wappress_cookie_consent_enabled', 0),
                'youtube_lazy_enabled'   => (bool) get_option('wappress_youtube_lazy_enabled', 0),
                'cls_optimize_enabled'   => (bool) get_option('wappress_cls_optimize_enabled', 1),
                'cache_headers_enabled'  => (bool) get_option('wappress_cache_headers_enabled', 1),
                'custom_asset_paths'     => (string) get_option('wappress_custom_asset_paths', ''),
                'external_cache_enabled' => (bool) get_option('wappress_external_cache_enabled', 1),
                'external_cache_domains' => (string) get_option('wappress_external_cache_domains', ''),
            ],
            'forms'        => [
                'forms_enabled'                  => (bool) get_option('wappress_forms_enabled', 0),
                'forms_provider'                 => (string) get_option('wappress_forms_provider', 'resend'),
                'forms_api_key_configured'       => trim((string) get_option('wappress_forms_api_key', '')) !== '',
                'forms_webhook_url'              => (string) get_option('wappress_forms_webhook_url', ''),
                'forms_mailgun_domain'           => (string) get_option('wappress_forms_mailgun_domain', ''),
                'forms_mailgun_region'           => (string) get_option('wappress_forms_mailgun_region', 'us'),
                'forms_to_email'                 => (string) get_option('wappress_forms_to_email', ''),
                'forms_from_email'               => (string) get_option('wappress_forms_from_email', ''),
                'forms_from_name'                => (string) get_option('wappress_forms_from_name', ''),
                'forms_subject'                  => (string) get_option('wappress_forms_subject', 'New Form Submission'),
                'forms_success_message'          => (string) get_option('wappress_forms_success_message', 'Thank you! Your message has been sent.'),
                'forms_error_message'            => (string) get_option('wappress_forms_error_message', 'Sorry, something went wrong. Please try again.'),
                'forms_turnstile_site_key'          => (string) get_option('wappress_forms_turnstile_site_key', ''),
                'forms_turnstile_secret_configured' => trim((string) get_option('wappress_forms_turnstile_secret', '')) !== '',
            ],
            'r2'           => $this->plugin->r2()->get_status_summary(),
        ];
    }

    /**
     * Tool: wappress_update_settings
     *
     * @param array $args Settings fields to update.
     * @return array
     */
    private function tool_update_settings(array $args) {
        if (empty($args)) {
            throw new InvalidArgumentException('Provide at least one setting key to update.');
        }

        $bool_map = [
            'auto_deploy_enabled'    => 'wappress_auto_deploy_enabled',
            'noindex_workers_dev'    => 'wappress_noindex_workers_dev',
            'minify_html_enabled'    => 'wappress_minify_html_enabled',
            'async_css_enabled'      => 'wappress_async_css_enabled',
            'google_fonts_enabled'   => 'wappress_google_fonts_enabled',
            'defer_js_enabled'       => 'wappress_defer_js_enabled',
            'cookie_consent_enabled' => 'wappress_cookie_consent_enabled',
            'youtube_lazy_enabled'   => 'wappress_youtube_lazy_enabled',
            'cls_optimize_enabled'   => 'wappress_cls_optimize_enabled',
            'cache_headers_enabled'  => 'wappress_cache_headers_enabled',
            'external_cache_enabled' => 'wappress_external_cache_enabled',
            'forms_enabled'          => 'wappress_forms_enabled',
            'r2_enabled'             => 'wappress_r2_enabled',
            'r2_include_all_uploads' => 'wappress_r2_include_all_uploads',
        ];

        $updated = [];

        foreach ($bool_map as $arg_key => $option_name) {
            if (array_key_exists($arg_key, $args)) {
                $val = $args[$arg_key] ? 1 : 0;
                update_option($option_name, $val);
                $updated[$arg_key] = (bool) $val;
            }
        }

        if (array_key_exists('not_found_target_type', $args)) {
            $type = sanitize_text_field((string) $args['not_found_target_type']);
            if (!in_array($type, ['404', 'home', 'page'], true)) {
                throw new InvalidArgumentException('not_found_target_type must be one of: 404, home, page.');
            }
            update_option('wappress_not_found_target_type', $type);
            $updated['not_found_target_type'] = $type;

            if ($type !== 'page' && !array_key_exists('not_found_target_page_id', $args)) {
                update_option('wappress_not_found_target_page_id', 0);
                $updated['not_found_target_page_id'] = 0;
            }
        }

        if (array_key_exists('not_found_target_page_id', $args)) {
            $page_id = intval($args['not_found_target_page_id']);
            if ($page_id > 0) {
                $post = get_post($page_id);
                if (!($post instanceof WP_Post) || $post->post_type !== 'page' || $post->post_status !== 'publish') {
                    throw new InvalidArgumentException('not_found_target_page_id must reference a published WordPress page.');
                }
            } else {
                $page_id = 0;
            }
            update_option('wappress_not_found_target_page_id', $page_id);
            $updated['not_found_target_page_id'] = $page_id;
        }

        $textarea_map = [
            'custom_asset_paths'     => 'wappress_custom_asset_paths',
            'external_cache_domains' => 'wappress_external_cache_domains',
        ];
        foreach ($textarea_map as $arg_key => $option_name) {
            if (array_key_exists($arg_key, $args)) {
                $val = sanitize_textarea_field((string) $args[$arg_key]);
                update_option($option_name, $val);
                $updated[$arg_key] = $val;
            }
        }

        if (array_key_exists('forms_provider', $args)) {
            $provider = sanitize_text_field((string) $args['forms_provider']);
            if (!in_array($provider, ['resend', 'brevo', 'mailgun', 'webhook'], true)) {
                throw new InvalidArgumentException('forms_provider must be one of: resend, brevo, mailgun, webhook.');
            }
            update_option('wappress_forms_provider', $provider);
            $updated['forms_provider'] = $provider;
        }

        if (array_key_exists('forms_webhook_url', $args)) {
            $val = esc_url_raw((string) $args['forms_webhook_url']);
            update_option('wappress_forms_webhook_url', $val);
            $updated['forms_webhook_url'] = $val;
        }

        if (array_key_exists('forms_mailgun_region', $args)) {
            $region = sanitize_text_field((string) $args['forms_mailgun_region']);
            if (!in_array($region, ['us', 'eu'], true)) {
                throw new InvalidArgumentException('forms_mailgun_region must be "us" or "eu".');
            }
            update_option('wappress_forms_mailgun_region', $region);
            $updated['forms_mailgun_region'] = $region;
        }

        if (array_key_exists('forms_from_email', $args)) {
            $val = sanitize_email((string) $args['forms_from_email']);
            update_option('wappress_forms_from_email', $val);
            $updated['forms_from_email'] = $val;
        }

        $text_map = [
            'forms_mailgun_domain'     => 'wappress_forms_mailgun_domain',
            'forms_to_email'           => 'wappress_forms_to_email',
            'forms_from_name'          => 'wappress_forms_from_name',
            'forms_subject'            => 'wappress_forms_subject',
            'forms_success_message'    => 'wappress_forms_success_message',
            'forms_error_message'      => 'wappress_forms_error_message',
            'forms_turnstile_site_key' => 'wappress_forms_turnstile_site_key',
        ];
        foreach ($text_map as $arg_key => $option_name) {
            if (array_key_exists($arg_key, $args)) {
                $val = sanitize_text_field((string) $args[$arg_key]);
                update_option($option_name, $val);
                $updated[$arg_key] = $val;
            }
        }

        if (array_key_exists('r2_bucket', $args)) {
            $r2     = $this->plugin->r2();
            $bucket = $r2->normalize_bucket_name((string) $args['r2_bucket']);
            if ($bucket !== '' && !$r2->is_valid_bucket_name($bucket)) {
                throw new InvalidArgumentException('r2_bucket must be 3-63 lowercase letters, numbers, or hyphens.');
            }
            update_option('wappress_r2_bucket', $bucket);
            $updated['r2_bucket'] = $bucket;
        }

        if (array_key_exists('r2_auth_mode', $args)) {
            $mode = sanitize_text_field((string) $args['r2_auth_mode']);
            if (!in_array($mode, ['api_token', 's3_keys'], true)) {
                throw new InvalidArgumentException('r2_auth_mode must be "api_token" or "s3_keys".');
            }
            update_option('wappress_r2_auth_mode', $mode);
            $updated['r2_auth_mode'] = $mode;
        }

        if (array_key_exists('r2_key_prefix', $args)) {
            $prefix = $this->plugin->r2()->normalize_key_prefix((string) $args['r2_key_prefix']);
            update_option('wappress_r2_key_prefix', $prefix);
            $updated['r2_key_prefix'] = $prefix;
        }

        if (empty($updated)) {
            throw new InvalidArgumentException('No recognized setting keys were provided.');
        }

        return [
            'updated'  => $updated,
            'message'  => 'Settings updated. Run wappress_deploy to apply changes to Cloudflare Workers.',
            'settings' => $this->tool_get_settings(),
        ];
    }

    /**
     * Tool: wappress_list_exportable_content
     *
     * @param array $args Filter arguments.
     * @return array
     */
    private function tool_list_exportable_content(array $args) {
        $limit = isset($args['limit']) ? intval($args['limit']) : 25;
        $limit = max(1, min(100, $limit));

        $public_types = get_post_types(['public' => true], 'names');
        if (!is_array($public_types)) {
            $public_types = ['page', 'post'];
        }
        foreach (['attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request'] as $excluded) {
            unset($public_types[$excluded]);
        }

        $requested_type = isset($args['post_type']) ? sanitize_key((string) $args['post_type']) : '';
        if ($requested_type !== '' && $requested_type !== 'any') {
            $query_types = [$requested_type];
        } else {
            $query_types = array_values($public_types);
        }

        $query_args = [
            'post_type'      => $query_types,
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => false,
        ];

        if (!empty($args['search']) && is_string($args['search'])) {
            $query_args['s'] = sanitize_text_field($args['search']);
        }

        $query = new WP_Query($query_args);
        $items = [];

        foreach ($query->posts as $post) {
            if (!($post instanceof WP_Post)) {
                continue;
            }
            $items[] = [
                'id'       => (int) $post->ID,
                'title'    => get_the_title($post),
                'type'     => (string) $post->post_type,
                'slug'     => (string) $post->post_name,
                'url'      => get_permalink($post),
                'modified' => (string) $post->post_modified_gmt,
            ];
        }

        return [
            'available_post_types' => array_values($public_types),
            'total_matching'       => (int) $query->found_posts,
            'returned'             => count($items),
            'items'                => $items,
        ];
    }

    /**
     * Tool: wappress_export_static
     *
     * @return array
     * @throws Exception On export failure.
     */
    private function tool_export_static() {
        $this->prepare_long_running_execution();
        $this->plugin->clear_deploy_logs();
        $this->set_deploy_state('running', 'Exporting static files via MCP...', 'static_only');
        $this->plugin->add_deploy_log('info', 'Starting static export via MCP...');

        try {
            $export_dir = $this->plugin->get_export_dir();
            if (!is_dir($export_dir)) {
                wp_mkdir_p($export_dir);
            }

            $this->plugin->exporter()->export_to_static($export_dir);
            $this->plugin->add_deploy_log('success', 'Static export completed via MCP!');
            $this->set_deploy_state('completed', 'Static export completed via MCP', 'static_only');

            $logs = get_option('wappress_deploy_logs', []);

            return [
                'status'     => 'completed',
                'mode'       => 'static_only',
                'export_dir' => $export_dir,
                'log_count'  => is_array($logs) ? count($logs) : 0,
                'logs'       => is_array($logs) ? array_slice($logs, -30) : [],
            ];
        } catch (Exception $e) {
            $this->plugin->add_deploy_log('error', 'MCP export error: ' . $e->getMessage());
            $this->set_deploy_state('failed', $e->getMessage(), 'static_only');
            throw $e;
        }
    }

    /**
     * Tool: wappress_deploy
     *
     * @param array $args Deploy arguments (`skip_export`).
     * @return array
     * @throws Exception On export/deploy failure.
     */
    private function tool_deploy(array $args) {
        $skip_export   = !empty($args['skip_export']);
        $force_r2_sync = !empty($args['force_r2_sync']);
        $r2            = $this->plugin->r2();

        // Safety guard: never skip static export if R2 needs its initial full image migration.
        if ($skip_export && $r2->needs_initial_migration()) {
            $skip_export = false;
        }

        $this->prepare_long_running_execution();
        $this->plugin->clear_deploy_logs();
        $this->set_deploy_state('running', 'Deploying to Cloudflare Workers via MCP...', 'full');
        $this->plugin->add_deploy_log(
            'info',
            $skip_export ? 'Starting Cloudflare Workers deploy (skip_export=true) via MCP...' : 'Starting full export & deploy via MCP...'
        );

        try {
            $export_dir = $this->plugin->get_export_dir();
            if (!is_dir($export_dir)) {
                wp_mkdir_p($export_dir);
            }

            if (!$skip_export) {
                $this->plugin->exporter()->export_to_static($export_dir);
                $this->plugin->add_deploy_log('success', 'Static files exported successfully');
            } else {
                // Ensure _headers reflects current settings even when skipping full HTML crawl.
                $this->plugin->optimizer()->set_export_dir($export_dir);
                $this->plugin->optimizer()->export_headers_file();
            }

            $this->plugin->cloudflare()->deploy($export_dir, ['force_r2_sync' => $force_r2_sync]);
            $this->plugin->add_deploy_log('success', 'Deployment completed successfully via MCP!');

            $cf          = $this->plugin->cloudflare();
            $live_url    = $cf->get_live_url();
            $preview_url = $cf->get_preview_url();

            if ($live_url !== '') {
                $this->plugin->add_deploy_log('info', 'URL: ' . $live_url);
            }

            $this->set_deploy_state('completed', 'Deployment completed via MCP', 'full');

            $logs = get_option('wappress_deploy_logs', []);

            return [
                'status'              => 'completed',
                'skip_export'         => $skip_export,
                'force_r2_sync'       => $force_r2_sync,
                'live_url'            => $live_url,
                'preview_url'         => $preview_url,
                'noindex_workers_dev' => (bool) get_option('wappress_noindex_workers_dev', 1),
                'r2'                  => $r2->get_status_summary(),
                'log_count'           => is_array($logs) ? count($logs) : 0,
                'logs'                => is_array($logs) ? array_slice($logs, -30) : [],
            ];
        } catch (Exception $e) {
            $this->plugin->add_deploy_log('error', 'MCP deploy error: ' . $e->getMessage());
            $this->set_deploy_state('failed', $e->getMessage(), 'full');
            throw $e;
        }
    }

    /**
     * Tool: wappress_deploy_post
     *
     * @param array $args Arguments (`post_id`).
     * @return array
     * @throws Exception On validation or deploy failure.
     */
    private function tool_deploy_post(array $args) {
        $post_id = isset($args['post_id']) ? intval($args['post_id']) : 0;
        if ($post_id <= 0) {
            throw new InvalidArgumentException('post_id must be a positive integer.');
        }

        $post = get_post($post_id);
        if (!($post instanceof WP_Post) || $post->post_status !== 'publish') {
            throw new Exception('Post ID ' . $post_id . ' does not exist or is not published.');
        }

        if (function_exists('is_post_type_viewable') && !is_post_type_viewable($post->post_type)) {
            throw new Exception('Post type "' . $post->post_type . '" is not publicly viewable.');
        }

        $this->prepare_long_running_execution();
        $this->plugin->clear_deploy_logs();
        $this->set_deploy_state('running', 'Deploying post #' . $post_id . ' via MCP...', 'single_post');

        $export_dir = $this->plugin->get_export_dir();
        $this->plugin->exporter()->export_single_post($post_id, $export_dir);

        $logs       = get_option('wappress_deploy_logs', []);
        $has_error  = false;
        $last_error = '';
        if (is_array($logs)) {
            foreach ($logs as $entry) {
                if (($entry['type'] ?? '') === 'error') {
                    $has_error  = true;
                    $last_error = (string) ($entry['message'] ?? 'Unknown error');
                }
            }
        }

        if ($has_error) {
            $this->set_deploy_state('failed', $last_error, 'single_post');
            throw new Exception($last_error);
        }

        $this->set_deploy_state('completed', 'Post #' . $post_id . ' deployed via MCP', 'single_post');

        return [
            'status'      => 'completed',
            'post_id'     => $post_id,
            'post_title'  => get_the_title($post),
            'post_url'    => get_permalink($post),
            'live_url'    => $this->plugin->cloudflare()->get_live_url(),
            'preview_url' => $this->plugin->cloudflare()->get_preview_url(),
            'logs'        => is_array($logs) ? array_slice($logs, -30) : [],
        ];
    }

    /**
     * Tool: wappress_get_deploy_logs
     *
     * @param array $args Filter arguments (`limit`, `level`).
     * @return array
     */
    private function tool_get_deploy_logs(array $args) {
        $limit = isset($args['limit']) ? intval($args['limit']) : 100;
        $limit = max(1, min(500, $limit));

        $level = isset($args['level']) ? sanitize_key((string) $args['level']) : 'all';
        if (!in_array($level, ['all', 'info', 'success', 'warning', 'error'], true)) {
            $level = 'all';
        }

        $state = get_option('wappress_deploy_state', ['status' => 'idle', 'message' => '', 'updated_at' => 0]);
        $logs  = get_option('wappress_deploy_logs', []);
        if (!is_array($logs)) {
            $logs = [];
        }

        if ($level !== 'all') {
            $logs = array_values(array_filter($logs, function ($entry) use ($level) {
                return ($entry['type'] ?? '') === $level;
            }));
        }

        $total = count($logs);
        if ($total > $limit) {
            $logs = array_slice($logs, -$limit);
        }

        return [
            'state'      => is_array($state) ? $state : ['status' => 'idle', 'message' => '', 'updated_at' => 0],
            'total_logs' => $total,
            'returned'   => count($logs),
            'logs'       => $logs,
        ];
    }

    /**
     * Tool: wappress_list_cloudflare_projects
     *
     * @return array
     * @throws Exception On Cloudflare API error.
     */
    private function tool_list_cloudflare_projects() {
        $projects = $this->plugin->cloudflare()->get_projects();

        return [
            'active_project' => (string) get_option('wappress_cloudflare_project', ''),
            'count'          => count($projects),
            'projects'       => $projects,
        ];
    }

    /**
     * Tool: wappress_attach_custom_domain
     *
     * @param array $args Arguments (`domain`).
     * @return array
     * @throws Exception On validation or Cloudflare API error.
     */
    private function tool_attach_custom_domain(array $args) {
        $domain_raw = isset($args['domain']) ? sanitize_text_field((string) $args['domain']) : '';
        $cf         = $this->plugin->cloudflare();
        $domain     = $cf->normalize_custom_domain($domain_raw);

        if ($domain === '') {
            throw new InvalidArgumentException('A valid domain hostname is required (e.g. "example.com").');
        }

        $project_name = (string) get_option('wappress_cloudflare_project', '');
        if ($project_name === '') {
            throw new Exception('Cloudflare Worker project is not configured yet.');
        }

        $cf->attach_custom_domain($domain, $project_name);
        update_option('wappress_custom_domain', $domain);

        return [
            'status'        => 'attached',
            'custom_domain' => $domain,
            'live_url'      => 'https://' . $domain,
            'worker_name'   => $project_name,
            'message'       => 'Custom domain attached to Cloudflare Worker. Run wappress_deploy to rewrite exported URLs to https://' . $domain . '.',
        ];
    }

    /**
     * Tool: wappress_test_form_email
     *
     * @return array
     * @throws Exception On provider error.
     */
    private function tool_test_form_email() {
        return $this->plugin->forms()->send_test_email();
    }

    /**
     * Tool: wappress_get_headers_preview
     *
     * @return array
     */
    private function tool_get_headers_preview() {
        $content = WapPress_Optimizer::build_headers_content();

        return [
            'cache_headers_enabled' => (bool) get_option('wappress_cache_headers_enabled', 1),
            'noindex_workers_dev'   => (bool) get_option('wappress_noindex_workers_dev', 1),
            'has_rules'             => trim($content) !== '',
            '_headers'              => $content,
        ];
    }

    // =========================================================================
    // MCP RESOURCES
    // =========================================================================

    /**
     * List available read-only MCP resources.
     *
     * @return array
     */
    public function get_resources_schema() {
        return [
            [
                'uri'         => 'wappress://status',
                'name'        => 'WapPress Status',
                'description' => 'Live WapPress configuration, Cloudflare Workers URLs, export directory status, and deployment state.',
                'mimeType'    => 'application/json',
            ],
            [
                'uri'         => 'wappress://settings',
                'name'        => 'WapPress Settings',
                'description' => 'All WapPress plugin settings (with API secrets redacted).',
                'mimeType'    => 'application/json',
            ],
            [
                'uri'         => 'wappress://deploy-logs',
                'name'        => 'WapPress Deployment Logs',
                'description' => 'Latest WapPress static export and Cloudflare Workers deployment logs.',
                'mimeType'    => 'application/json',
            ],
        ];
    }

    /**
     * Read a specific MCP resource by URI.
     *
     * @param array $params Resource params (`uri`).
     * @return array
     */
    private function method_resources_read(array $params) {
        $uri = isset($params['uri']) && is_string($params['uri']) ? trim($params['uri']) : '';
        if ($uri === '') {
            throw new InvalidArgumentException('Missing required parameter: uri');
        }

        switch ($uri) {
            case 'wappress://status':
                $payload = $this->tool_get_status();
                break;
            case 'wappress://settings':
                $payload = $this->tool_get_settings();
                break;
            case 'wappress://deploy-logs':
                $payload = $this->tool_get_deploy_logs(['limit' => 200]);
                break;
            default:
                throw new InvalidArgumentException('Unknown resource URI: ' . $uri);
        }

        return [
            'contents' => [
                [
                    'uri'      => $uri,
                    'mimeType' => 'application/json',
                    'text'     => wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ],
            ],
        ];
    }

    // =========================================================================
    // MCP PROMPTS
    // =========================================================================

    /**
     * List built-in MCP prompt templates.
     *
     * @return array
     */
    public function get_prompts_schema() {
        return [
            [
                'name'        => 'deploy-and-verify',
                'description' => 'Check WapPress status, run a full static export and Cloudflare Workers deployment, inspect logs for warnings/errors, and summarize the live URL and SEO protection status.',
                'arguments'   => [],
            ],
            [
                'name'        => 'audit-seo-and-performance',
                'description' => 'Audit WapPress SEO (workers.dev noindex, custom domain, 404 routing) and performance settings (HTML minify, CLS, Google Fonts, Cache-Control _headers, External Asset Cache) and recommend safe improvements.',
                'arguments'   => [],
            ],
        ];
    }

    /**
     * Resolve a prompt by name.
     *
     * @param array $params Prompt params (`name`).
     * @return array
     */
    private function method_prompts_get(array $params) {
        $name = isset($params['name']) && is_string($params['name']) ? trim($params['name']) : '';
        if ($name === '') {
            throw new InvalidArgumentException('Missing required parameter: name');
        }

        switch ($name) {
            case 'deploy-and-verify':
                return [
                    'description' => 'Run and verify a WapPress Cloudflare Workers deployment.',
                    'messages'    => [
                        [
                            'role'    => 'user',
                            'content' => [
                                'type' => 'text',
                                'text' => 'Check WapPress status using wappress_get_status, then trigger a full export and deploy using wappress_deploy. Review the returned deployment logs for any warnings or errors, verify wappress_get_headers_preview confirms *.workers.dev noindex protection, and report the live URL and summary.',
                            ],
                        ],
                    ],
                ];

            case 'audit-seo-and-performance':
                return [
                    'description' => 'Audit WapPress SEO and performance configuration.',
                    'messages'    => [
                        [
                            'role'    => 'user',
                            'content' => [
                                'type' => 'text',
                                'text' => 'Call wappress_get_status, wappress_get_settings, and wappress_get_headers_preview. Audit the site for SEO safety (custom domain attached, *.workers.dev X-Robots-Tag: noindex, nofollow enabled, 404 handling) and PageSpeed performance (minify HTML, CLS optimization, Google Fonts, Cache-Control headers, External Asset Cache). Present concrete recommendations before changing any settings.',
                            ],
                        ],
                    ],
                ];

            default:
                throw new InvalidArgumentException('Unknown prompt: ' . $name);
        }
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    private function prepare_long_running_execution() {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
    }

    /**
     * Update deployment state option (shared with Dashboard polling).
     *
     * @param string $status  State status: idle|running|completed|failed.
     * @param string $message Status message.
     * @param string $mode    Deploy mode.
     */
    private function set_deploy_state($status, $message = '', $mode = 'full') {
        update_option('wappress_deploy_state', [
            'status'     => (string) $status,
            'mode'       => (string) $mode,
            'message'    => (string) $message,
            'updated_at' => time(),
        ], false);
    }
}
