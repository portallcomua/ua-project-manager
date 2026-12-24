<?php
/**
 * UA Cloud Agent — Model Context Protocol and OAuth 2.1 bridge.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) { exit; }

final class UAPM_Cloud_Agent_MCP {
    const NS = 'uapm-cloud-agent/v1';
    const VERSION = '1.0.0';
    const READ_SCOPE = 'uapm:read';
    const WRITE_SCOPE = 'uapm:write';

    public static function init() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('parse_request', array(__CLASS__, 'well_known'), 0);
        add_action('admin_post_uapm_mcp_revoke_all', array(__CLASS__, 'revoke_all'));
    }

    private static function issuer() {
        return untrailingslashit(home_url('/'));
    }

    private static function resource() {
        return self::issuer();
    }

    private static function canonical_resource($value) {
        $candidate = untrailingslashit(trim((string) $value));
        $allowed = array(untrailingslashit(self::resource()), untrailingslashit(self::mcp_url()));
        foreach ($allowed as $target) {
            if ($target !== '' && hash_equals($target, $candidate)) { return $target; }
        }
        return '';
    }

    private static function is_allowed_resource($value) {
        return self::canonical_resource($value) !== '';
    }
    private static function resources_match($stored, $requested) {
        $stored = self::canonical_resource($stored);
        $requested = self::canonical_resource($requested);
        // Both identifiers are valid aliases for this same MCP server during migration.
        return $stored !== '' && $requested !== '';
    }

    public static function mcp_url() {
        return rest_url(self::NS . '/mcp');
    }

    public static function handle_mcp_get() {
        return new WP_REST_Response(array(
            'jsonrpc'=>'2.0',
            'error'=>array('code'=>-32600,'message'=>'Method Not Allowed. Use POST for MCP JSON-RPC requests.'),
            'id'=>null,
        ), 405, array('Allow'=>'POST'));
    }

    public static function register_routes() {
        register_rest_route(self::NS, '/mcp', array(
            array('methods'=>'POST','callback'=>array(__CLASS__,'handle_mcp'),'permission_callback'=>'__return_true'),
            array('methods'=>'GET','callback'=>array(__CLASS__,'handle_mcp_get'),'permission_callback'=>'__return_true'),
        ));
        register_rest_route(self::NS, '/oauth/authorize', array(
            array('methods' => 'GET', 'callback' => array(__CLASS__, 'authorize'), 'permission_callback' => '__return_true'),
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'authorize_consent'), 'permission_callback' => '__return_true'),
        ));
        register_rest_route(self::NS, '/oauth/token', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'token'),
            'permission_callback' => '__return_true',
        ));
        register_rest_route(self::NS, '/oauth/revoke', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'revoke'),
            'permission_callback' => '__return_true',
        ));
    }

    public static function well_known($wp) {
        $path = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH) : '';
        $base = trailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
        $path = '/' . ltrim($path, '/');
        $base = '/' . trim($base, '/') . '/';
        if ($base === '//') { $base = '/'; }
        if (strpos($path, $base) !== 0) { return; }
        $relative = ltrim(substr($path, strlen($base)), '/');
        if ($relative === '.well-known/oauth-authorization-server') {
            self::send_json(array(
                'issuer' => self::issuer(),
                'authorization_endpoint' => rest_url(self::NS . '/oauth/authorize'),
                'token_endpoint' => rest_url(self::NS . '/oauth/token'),
                'revocation_endpoint' => rest_url(self::NS . '/oauth/revoke'),
                'response_types_supported' => array('code'),
                'grant_types_supported' => array('authorization_code', 'refresh_token'),
                'token_endpoint_auth_methods_supported' => array('none'),
                'code_challenge_methods_supported' => array('S256'),
                'client_id_metadata_document_supported' => true,
                'authorization_response_iss_parameter_supported' => true,
                'scopes_supported' => array(self::READ_SCOPE, self::WRITE_SCOPE),
            ));
        }
        $mcp_path = ltrim((string) wp_parse_url(self::mcp_url(), PHP_URL_PATH), '/');
        $mcp_base_prefix = ltrim($base, '/');
        if ($mcp_base_prefix !== '' && strpos($mcp_path, $mcp_base_prefix) === 0) {
            $mcp_path = ltrim(substr($mcp_path, strlen($mcp_base_prefix)), '/');
        }
        $protected_resource_paths = array('.well-known/oauth-protected-resource');
        if ($mcp_path !== '') { $protected_resource_paths[] = '.well-known/oauth-protected-resource/' . untrailingslashit($mcp_path); }
        if (in_array(untrailingslashit($relative), $protected_resource_paths, true)) {
            self::send_json(self::protected_resource_metadata($relative));
        }
    }

    private static function protected_resource_metadata($relative) {
        $mcp_path = ltrim((string) wp_parse_url(self::mcp_url(), PHP_URL_PATH), '/');
        $base_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base_path !== '' && strpos($mcp_path, $base_path . '/') === 0) { $mcp_path = substr($mcp_path, strlen($base_path) + 1); }
        $expected = '.well-known/oauth-protected-resource/' . untrailingslashit($mcp_path);
        $path_specific = untrailingslashit((string) $relative) === untrailingslashit($expected);
        return array(
            'resource' => $path_specific ? untrailingslashit(self::mcp_url()) : self::resource(),
            'authorization_servers' => array(self::issuer()),
            'scopes_supported' => array(self::READ_SCOPE, self::WRITE_SCOPE),
            'resource_documentation' => 'https://github.com/portallcomua/ua-project-manager/blob/main/docs/ua-cloud-agent-api.md',
        );
    }

    private static function send_json($data, $status = 200) {
        status_header((int) $status);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        echo wp_json_encode($data);
        exit;
    }

    private static function oauth_error($error, $description, $status = 400) {
        return new WP_REST_Response(array('error' => $error, 'error_description' => $description), $status);
    }

    private static function b64url($value) {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function random_token() {
        return self::b64url(random_bytes(32));
    }

    private static function token_key($token) {
        return 'uapm_mcp_' . hash('sha256', (string) $token);
    }

    /**
     * Accept only the official ChatGPT OAuth metadata documents, including
     * the Codex stable and callback-specific CIMD URLs.
     */
    private static function is_chatgpt_client_metadata_url($client_id) {
        $parts = wp_parse_url((string) $client_id);
        return is_array($parts)
            && !empty($parts['scheme'])
            && strtolower($parts['scheme']) === 'https'
            && !empty($parts['host'])
            && strtolower($parts['host']) === 'chatgpt.com'
            && empty($parts['user'])
            && empty($parts['pass'])
            && empty($parts['port'])
            && empty($parts['query'])
            && empty($parts['fragment'])
            && preg_match('#^/oauth/(?:client[.]json|[A-Za-z0-9_-]+/client[.]json|codex/[A-Za-z0-9_-]+/client[.]json)$#', (string) ($parts['path'] ?? ''));
    }

    private static function is_loopback_host($host) {
        $host = strtolower(trim((string) $host, '[]'));
        return in_array($host, array('127.0.0.1', 'localhost', '::1'), true);
    }

    /**
     * Validate a redirect URI registered in ChatGPT's metadata document.
     * Codex registers a port-less loopback URI and selects an ephemeral port
     * for each OAuth login, as required for native applications (RFC 8252).
     */
    private static function is_supported_redirect_registration($uri) {
        $p = wp_parse_url((string) $uri);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host']) || !empty($p['user']) || !empty($p['pass']) || !empty($p['port']) || !empty($p['query']) || !empty($p['fragment'])) {
            return false;
        }
        $scheme = strtolower($p['scheme']);
        $host = strtolower($p['host']);
        $path = (string) ($p['path'] ?? '');
        if ($scheme === 'https' && $host === 'chatgpt.com') {
            return (bool) preg_match('#^/connector_platform_oauth_redirect$|^/connector/oauth/[A-Za-z0-9_-]+$#', $path);
        }
        return $scheme === 'http'
            && self::is_loopback_host($host)
            && (bool) preg_match('#^/callback(?:/[A-Za-z0-9_-]+)?$#', $path);
    }

    /**
     * Match an exact HTTPS ChatGPT callback, or Codex's registered loopback
     * callback while allowing only its dynamically selected TCP port.
     */
    private static function redirect_uri_matches($registered, $requested) {
        if (hash_equals((string) $registered, (string) $requested)) {
            return true;
        }
        if (!self::is_supported_redirect_registration($registered)) {
            return false;
        }
        $r = wp_parse_url((string) $registered);
        $p = wp_parse_url((string) $requested);
        if (!is_array($r) || !is_array($p) || strtolower((string) ($r['scheme'] ?? '')) !== 'http' || strtolower((string) ($p['scheme'] ?? '')) !== 'http') {
            return false;
        }
        if (!self::is_loopback_host($r['host'] ?? '') || !self::is_loopback_host($p['host'] ?? '') || strtolower($r['host']) !== strtolower($p['host'])) {
            return false;
        }
        if (!empty($r['port']) || empty($p['port']) || (int) $p['port'] < 1 || (int) $p['port'] > 65535) {
            return false;
        }
        if (!empty($p['user']) || !empty($p['pass']) || !empty($p['query']) || !empty($p['fragment'])) {
            return false;
        }
        return (string) ($r['path'] ?? '') === (string) ($p['path'] ?? '');
    }

    private static function allowed_client_id($client_id) {
        if (!self::is_chatgpt_client_metadata_url($client_id)) {
            return new WP_Error('uapm_mcp_client', 'Only official ChatGPT OAuth/Codex Client ID Metadata Documents are accepted.');
        }
        $cache_key = 'uapm_mcp_cimd_' . hash('sha256', $client_id);
        $cached = get_transient($cache_key);
        if (is_array($cached) && ($cached['client_id'] ?? '') === $client_id && !empty($cached['redirect_uris']) && is_array($cached['redirect_uris'])) { return $cached; }
        $response = wp_safe_remote_get($client_id, array('timeout' => 10, 'redirection' => 0, 'headers' => array('Accept' => 'application/json')));
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return new WP_Error('uapm_mcp_client_metadata', 'Could not verify the ChatGPT/Codex client metadata document.');
        }
        $metadata = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($metadata) || empty($metadata['redirect_uris']) || !is_array($metadata['redirect_uris'])) {
            return new WP_Error('uapm_mcp_client_metadata', 'The client metadata document has no redirect_uris.');
        }
        $redirects = array();
        foreach ($metadata['redirect_uris'] as $uri) {
            $uri = (string) $uri;
            if (self::is_supported_redirect_registration($uri)) {
                $redirects[] = $uri;
            }
        }
        if (!$redirects) {
            return new WP_Error('uapm_mcp_client_redirect', 'No supported ChatGPT HTTPS or Codex loopback redirect URI was found.');
        }
        $validated = array('client_id' => $client_id, 'redirect_uris' => array_values(array_unique($redirects)));
        set_transient($cache_key, $validated, 300);
        return $validated;
    }

    private static function oauth_params($request) {
        $params = $request instanceof WP_REST_Request ? $request->get_params() : $_REQUEST;
        return is_array($params) ? $params : array();
    }

    public static function authorize($request) {
        $p = self::oauth_params($request);
        $required = array('response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'resource');
        foreach ($required as $key) {
            if (empty($p[$key])) { return self::oauth_error('invalid_request', 'Missing parameter: ' . $key); }
        }
        if ($p['response_type'] !== 'code' || $p['code_challenge_method'] !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', (string) $p['code_challenge'])) {
            return self::oauth_error('invalid_request', 'Authorization Code with PKCE S256 is required.');
        }
        $canonical_resource = self::canonical_resource((string) $p['resource']);
        if ($canonical_resource === '') {
            return self::oauth_error('invalid_target', 'The requested resource does not match this Cloud Agent.');
        }
        $client = self::allowed_client_id($p['client_id']);
        $redirect_allowed = false;
        if (!is_wp_error($client)) {
            foreach ($client['redirect_uris'] as $registered_redirect) {
                if (self::redirect_uri_matches($registered_redirect, (string) $p['redirect_uri'])) {
                    $redirect_allowed = true;
                    break;
                }
            }
        }
        if (is_wp_error($client) || !$redirect_allowed) {
            return self::oauth_error('invalid_request', is_wp_error($client) ? $client->get_error_message() : 'redirect_uri is not registered by the ChatGPT/Codex client.');
        }
        $scopes = preg_split('/\s+/', trim((string) ($p['scope'] ?? self::READ_SCOPE . ' ' . self::WRITE_SCOPE)));
        $scopes = array_values(array_intersect(array_unique($scopes), array(self::READ_SCOPE, self::WRITE_SCOPE)));
        if (!$scopes) { return self::oauth_error('invalid_scope', 'Request at least uapm:read.'); }
        $request_id = self::random_token();
        $record = array(
            'client_id' => $client['client_id'],
            'redirect_uri' => (string) $p['redirect_uri'],
            'state' => (string) $p['state'],
            'code_challenge' => (string) $p['code_challenge'],
            'scopes' => $scopes,
            'resource' => $canonical_resource,
            'created' => time(),
        );
        set_transient('uapm_mcp_auth_' . hash('sha256', $request_id), $record, 900);
        $url = add_query_arg(array('request_id' => $request_id), rest_url(self::NS . '/oauth/authorize'));
        if (!is_user_logged_in()) {
            wp_redirect(wp_login_url($url));
            exit;
        }
        return self::render_consent($request_id, $record);
    }

    private static function render_consent($request_id, $record) {
        if (!current_user_can('manage_options')) {
            return new WP_REST_Response('<h1>UA Cloud Agent</h1><p>Увійдіть у WordPress під обліковим записом адміністратора, щоб надати доступ.</p>', 403, array('Content-Type' => 'text/html; charset=utf-8'));
        }
        $action = esc_url(rest_url(self::NS . '/oauth/authorize'));
        $nonce = wp_create_nonce('uapm_mcp_consent_' . $request_id);
        $scopes = implode(', ', array_map('esc_html', $record['scopes']));
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>UA Cloud Agent — доступ</title></head><body style="font:16px system-ui;max-width:680px;margin:8vh auto;padding:24px;color:#172033"><h1>Підключення ChatGPT до UA Cloud Agent</h1><p>ChatGPT запитує доступ до сайтів, підключених у UA Project Manager.</p><p><strong>Дозволи:</strong> ' . $scopes . '</p><p>Зміни контенту, плагінів, налаштувань, розсилок і GitHub усе одно вимагатимуть окремого підтвердження в адмінці UA Cloud Agent.</p><form method="post" action="' . $action . '"><input type="hidden" name="request_id" value="' . esc_attr($request_id) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr($nonce) . '"><button name="consent" value="approve" style="padding:12px 22px;background:#135e96;color:#fff;border:0;border-radius:5px;font-size:16px">Дозволити підключення</button> <button name="consent" value="deny" style="padding:12px 22px;font-size:16px">Відмовити</button></form></body></html>';
        return new WP_REST_Response($html, 200, array('Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'));
    }

    public static function authorize_consent($request) {
        $p = self::oauth_params($request);
        $request_id = sanitize_text_field($p['request_id'] ?? '');
        if (!current_user_can('manage_options') || !$request_id || !wp_verify_nonce($p['_wpnonce'] ?? '', 'uapm_mcp_consent_' . $request_id)) {
            return new WP_REST_Response('Forbidden', 403);
        }
        $key = 'uapm_mcp_auth_' . hash('sha256', $request_id);
        $record = get_transient($key);
        if (!is_array($record) || time() - (int) $record['created'] > 900) {
            return new WP_REST_Response('Authorization request expired. Start the connection again.', 400);
        }
        delete_transient($key);
        if (($p['consent'] ?? '') !== 'approve') {
            $redirect = add_query_arg(array('error' => 'access_denied', 'state' => $record['state'], 'iss' => self::issuer()), $record['redirect_uri']);
            wp_redirect($redirect);
            exit;
        }
        $code = self::random_token();
        $code_record = $record;
        $code_record['user_id'] = get_current_user_id();
        $code_record['created'] = time();
        set_transient(self::token_key('code:' . $code), $code_record, 180);
        $redirect = add_query_arg(array('code' => $code, 'state' => $record['state'], 'iss' => self::issuer()), $record['redirect_uri']);
        wp_redirect($redirect);
        exit;
    }

    public static function token($request) {
        $p = self::oauth_params($request);
        $grant = sanitize_text_field($p['grant_type'] ?? '');
        $client_id = esc_url_raw($p['client_id'] ?? '');
        $resource = self::canonical_resource((string) ($p['resource'] ?? ''));
        if (!$client_id || $resource === '') {
            return self::oauth_error('invalid_request', 'client_id and matching resource are required.');
        }
        if ($grant === 'authorization_code') {
            $code = sanitize_text_field($p['code'] ?? '');
            $redirect = esc_url_raw($p['redirect_uri'] ?? '');
            $verifier = (string) ($p['code_verifier'] ?? '');
            if (!$code || !$redirect || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
                return self::oauth_error('invalid_request', 'Authorization code, redirect_uri and PKCE verifier are required.');
            }
            $key = self::token_key('code:' . $code);
            $record = get_transient($key);
            delete_transient($key);
            self::forget_token_key($key);
            if (!is_array($record) || $record['client_id'] !== $client_id || $record['redirect_uri'] !== $redirect || !self::resources_match($record['resource'] ?? '', $resource) || !hash_equals($record['code_challenge'], self::b64url(hash('sha256', $verifier, true)))) {
                return self::oauth_error('invalid_grant', 'Authorization code or PKCE verification failed.');
            }
            $user_id = absint($record['user_id']);
            if (!$user_id || !user_can($user_id, 'manage_options')) { return self::oauth_error('invalid_grant', 'The approving administrator is no longer authorized.'); }
            return self::issue_tokens($user_id, $client_id, $resource, $record['scopes']);
        }
        if ($grant === 'refresh_token') {
            $refresh = sanitize_text_field($p['refresh_token'] ?? '');
            $key = self::token_key('refresh:' . $refresh);
            $record = $refresh ? self::get_token_record($key) : false;
            self::delete_token_record($key);
            if (!is_array($record) || $record['client_id'] !== $client_id || !self::resources_match($record['resource'] ?? '', $resource) || !user_can((int) $record['user_id'], 'manage_options')) {
                return self::oauth_error('invalid_grant', 'Refresh token is invalid or expired.');
            }
            return self::issue_tokens((int) $record['user_id'], $client_id, $resource, $record['scopes']);
        }
        return self::oauth_error('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.');
    }

    private static function issue_tokens($user_id, $client_id, $resource, $scopes) {
        $access = self::random_token();
        $refresh = self::random_token();
        $access_record = array('user_id' => (int) $user_id, 'client_id' => $client_id, 'resource' => $resource, 'scopes' => array_values($scopes), 'expires' => time() + 3600);
        $refresh_record = array('user_id' => (int) $user_id, 'client_id' => $client_id, 'resource' => $resource, 'scopes' => array_values($scopes), 'expires' => time() + 30 * DAY_IN_SECONDS);
        self::store_token('access:' . $access, $access_record, 3600);
        self::store_token('refresh:' . $refresh, $refresh_record, 30 * DAY_IN_SECONDS);
        return new WP_REST_Response(array(
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => $refresh,
            'scope' => implode(' ', $scopes),
        ), 200, array('Cache-Control' => 'no-store', 'Pragma' => 'no-cache'));
    }

    public static function revoke($request) {
        $p = self::oauth_params($request);
        $token = sanitize_text_field($p['token'] ?? '');
        if ($token) {
            $access_key = self::token_key('access:' . $token);
            $refresh_key = self::token_key('refresh:' . $token);
            self::delete_token_record($access_key);
            self::delete_token_record($refresh_key);
        }
        return new WP_REST_Response(array(), 200, array('Cache-Control' => 'no-store'));
    }

    private static function store_token($label, $record, $expiration) {
        $key = self::token_key($label);
        $expires = time() + (int) $expiration;
        if (!is_array($record)) { $record = array(); }
        $record['expires'] = $expires;
        update_option($key, $record, false);
        delete_transient($key);
        $index = get_option('uapm_mcp_token_index', array());
        if (!is_array($index)) { $index = array(); }
        $index[$key] = $expires;
        update_option('uapm_mcp_token_index', $index, false);
    }

    private static function get_token_record($key) {
        $record = get_option($key, false);
        if (!is_array($record)) {
            $record = get_transient($key);
            if (is_array($record)) {
                $index = get_option('uapm_mcp_token_index', array());
                if (is_array($index) && !empty($index[$key])) {
                    $record['expires'] = (int) $index[$key];
                    update_option($key, $record, false);
                    delete_transient($key);
                }
            }
        }
        if (!is_array($record)) { return false; }
        $expires = absint($record['expires'] ?? 0);
        if ($expires && $expires <= time()) { self::delete_token_record($key); return false; }
        return $record;
    }

    private static function delete_token_record($key) {
        delete_option($key);
        delete_transient($key);
        self::forget_token_key($key);
    }

    private static function forget_token_key($key) {
        $index = get_option('uapm_mcp_token_index', array());
        if (!is_array($index)) { return; }
        unset($index[$key]);
        if ($index) { update_option('uapm_mcp_token_index', $index, false); }
        else { delete_option('uapm_mcp_token_index'); }
    }

    public static function revoke_all() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_mcp_revoke_all');
        $index = get_option('uapm_mcp_token_index', array());
        foreach ((array) $index as $key => $expires) { delete_option($key); delete_transient($key); }
        delete_option('uapm_mcp_token_index');
        wp_safe_redirect(add_query_arg('mcp_revoked', '1', admin_url('admin.php?page=uapm-cloud-agent')));
        exit;
    }

    private static function bearer_record($request) {
        $header = (string) $request->get_header('authorization');
        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) { return false; }
        $record = self::get_token_record(self::token_key('access:' . trim($m[1])));
        if (!is_array($record) || empty($record['user_id']) || empty($record['expires']) || (int) $record['expires'] < time() || !self::is_allowed_resource($record['resource'] ?? '') || !user_can((int) $record['user_id'], 'manage_options')) {
            return false;
        }
        return $record;
    }

    private static function tool($name, $description, $schema, $write = false, $destructive = false) {
        return array(
            'name' => $name,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => array('readOnlyHint' => !$write, 'destructiveHint' => (bool) $destructive, 'openWorldHint' => false),
            '_meta' => array('securitySchemes' => array(array('type' => 'oauth2', 'scopes' => array($write ? self::WRITE_SCOPE : self::READ_SCOPE)))),
        );
    }

    private static function tools() {
        $site = array('type' => 'string', 'description' => 'ID із uapm_sites_list; використай "main" для основного сайту.');
        $object = array('type' => 'object', 'additionalProperties' => true);
        $str = array('type' => 'string');
        $integer = array('type' => 'integer', 'minimum' => 1);
        $defs = array();
        $defs[] = self::tool('uapm_sites_list', 'Показує основний і всі підключені WordPress-сайти та їхні стабільні site_id.', array('type'=>'object','properties'=>(object) array(),'additionalProperties'=>false));
        $defs[] = self::tool('uapm_site_info', 'Отримує назву, URL, версії WordPress/PHP і часовий пояс вибраного сайту.', array('type'=>'object','properties'=>array('site_id'=>$site),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_site_capabilities', 'Перевіряє фактичного користувача Application Password, його ролі та capabilities; повертає інвентар плагінів і тем лише коли обліковий запис має відповідні права.', array('type'=>'object','properties'=>array('site_id'=>$site),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_list_content', 'Список записів або сторінок сайту. Використовуй для пошуку перед редагуванням.', array('type'=>'object','properties'=>array('site_id'=>$site,'type'=>array('type'=>'string','enum'=>array('posts','pages')),'per_page'=>array('type'=>'integer','minimum'=>1,'maximum'=>50),'status'=>array('type'=>'string','enum'=>array('publish','draft','pending','private','future','any'))),'required'=>array('site_id','type'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_get_content', 'Читає повний вміст конкретного запису або сторінки за ID.', array('type'=>'object','properties'=>array('site_id'=>$site,'type'=>array('type'=>'string','enum'=>array('post','page')),'id'=>$integer),'required'=>array('site_id','type','id'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_create_content', 'Створює запис або сторінку. За замовчуванням чернетка; публікація потребує підтвердження в адмінці.', array('type'=>'object','properties'=>array('site_id'=>$site,'type'=>array('type'=>'string','enum'=>array('post','page')),'title'=>$str,'content'=>$str,'excerpt'=>$str,'slug'=>$str,'status'=>array('type'=>'string','enum'=>array('draft','pending','private','publish','future'))),'required'=>array('site_id','type','title'),'additionalProperties'=>false), true);
        $defs[] = self::tool('wordpress_update_content', 'Оновлює поля існуючого запису або сторінки. Перед зміною спочатку прочитай поточний вміст.', array('type'=>'object','properties'=>array('site_id'=>$site,'type'=>array('type'=>'string','enum'=>array('post','page')),'id'=>$integer,'title'=>$str,'content'=>$str,'excerpt'=>$str,'slug'=>$str,'status'=>array('type'=>'string','enum'=>array('draft','pending','private','publish','future'))),'required'=>array('site_id','type','id'),'additionalProperties'=>false), true);
        $defs[] = self::tool('wordpress_delete_content', 'Видаляє запис або сторінку назавжди. Використовуй лише за прямою вказівкою користувача.', array('type'=>'object','properties'=>array('site_id'=>$site,'type'=>array('type'=>'string','enum'=>array('post','page')),'id'=>$integer),'required'=>array('site_id','type','id'),'additionalProperties'=>false), true, true);
        $defs[] = self::tool('wordpress_list_plugins', 'Перелік встановлених плагінів, версій та активного стану на сайті.', array('type'=>'object','properties'=>array('site_id'=>$site),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_set_plugin_status', 'Активує або деактивує вже встановлений плагін; дія спочатку потрапляє в чергу на підтвердження адміністратора.', array('type'=>'object','properties'=>array('site_id'=>$site,'plugin'=>$str,'status'=>array('type'=>'string','enum'=>array('active','inactive'))),'required'=>array('site_id','plugin','status'),'additionalProperties'=>false), true);
        $defs[] = self::tool('wordpress_rest_discover', 'Отримує список зареєстрованих REST-маршрутів і методів WordPress та встановлених плагінів, приховуючи чутливі маршрути.', array('type'=>'object','properties'=>array('site_id'=>$site),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_rest_read', 'Читає WordPress REST API, включно з read-only маршрутами встановлених плагінів. Захищені маршрути користувачів, паролів і глобальних налаштувань заблоковані.', array('type'=>'object','properties'=>array('site_id'=>$site,'path'=>$str,'query'=>$object),'required'=>array('site_id','path'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_rest_write', 'Змінює дані через дозволені WordPress або SEO REST-маршрути; кожен запит чекає схвалення адміністратора.', array('type'=>'object','properties'=>array('site_id'=>$site,'path'=>$str,'method'=>array('type'=>'string','enum'=>array('POST','PUT','PATCH','DELETE')),'body'=>$object),'required'=>array('site_id','path','method'),'additionalProperties'=>false), true, true);
        $defs[] = self::tool('uapm_snapshot', 'Читає зведені дані UA Project Manager: проєкти, завдання, рекламу, платежі, Pay Box, шаблони й кампанії.', array('type'=>'object','properties'=>array('site_id'=>$site),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('uapm_sync', 'Передає зміни до дозволених даних UA Project Manager: проєкти, завдання, рекламу, платіжні записи, Pay Box, SMS-параметри та шаблони. Потрібне підтвердження адміністратора.', array('type'=>'object','properties'=>array('site_id'=>$site,'payload'=>$object),'required'=>array('site_id','payload'),'additionalProperties'=>false), true);
        $defs[] = self::tool('uapm_mailings_progress', 'Перевіряє прогрес email-кампаній Web Finder.', array('type'=>'object','properties'=>array('site_id'=>$site),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('uapm_mailings_launch', 'Додає вибрані email-кампанії до черги розсилки після окремого схвалення адміністратора.', array('type'=>'object','properties'=>array('site_id'=>$site,'campaigns'=>array('type'=>'array','items'=>$object)),'required'=>array('site_id','campaigns'),'additionalProperties'=>false), true);
        $defs[] = self::tool('github_read', 'Читає GitHub API лише в межах репозиторіїв portallcomua. Використовує вже збережений токен UA Project Manager.', array('type'=>'object','properties'=>array('path'=>$str),'required'=>array('path'),'additionalProperties'=>false));
        $defs[] = self::tool('github_write', 'Створює або змінює файли, issues та releases у portallcomua після схвалення адміністратора. GitHub secrets та адміністративні налаштування заблоковані.', array('type'=>'object','properties'=>array('path'=>$str,'method'=>array('type'=>'string','enum'=>array('POST','PATCH','PUT','DELETE')),'body'=>$object),'required'=>array('path','method'),'additionalProperties'=>false), true, true);
        $defs[] = self::tool('wordpress_file_list', 'Переглядає файли й каталоги всередині wp-content/themes, plugins або uploads.', array('type'=>'object','properties'=>array('site_id'=>$site,'scope'=>array('type'=>'string','enum'=>array('themes','plugins','uploads')),'path'=>$str),'required'=>array('site_id','scope'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_file_read', 'Читає текстовий файл теми, плагіна або uploads у межах wp-content/.', array('type'=>'object','properties'=>array('site_id'=>$site,'scope'=>array('type'=>'string','enum'=>array('themes','plugins','uploads')),'path'=>$str),'required'=>array('site_id','scope','path'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_file_write', 'Записує файл у wp-content/ з приватним бекапом; PHP-файли завжди потребують окремого підтвердження адміністратора.', array('type'=>'object','properties'=>array('site_id'=>$site,'scope'=>array('type'=>'string','enum'=>array('themes','plugins','uploads')),'path'=>$str,'content'=>$str),'required'=>array('site_id','scope','path','content'),'additionalProperties'=>false), true);
        $defs[] = self::tool('wordpress_file_rollback', 'Відновлює файл із попереднього backup_id після редагування.', array('type'=>'object','properties'=>array('site_id'=>$site,'backup_id'=>$str),'required'=>array('site_id','backup_id'),'additionalProperties'=>false), true);
        $defs[] = self::tool('wordpress_custom_css_get', 'Читає додатковий CSS поточної теми (Customizer Additional CSS).', array('type'=>'object','properties'=>array('site_id'=>$site,'stylesheet'=>$str),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_custom_css_set', 'Додає або оновлює додатковий CSS теми з автоматичною резервною копією та HTTP-перевіркою.', array('type'=>'object','properties'=>array('site_id'=>$site,'css'=>$str,'mode'=>array('type'=>'string','enum'=>array('append','replace')),'stylesheet'=>$str),'required'=>array('site_id','css'),'additionalProperties'=>false), true);
        $defs[] = self::tool('wordpress_site_audit', 'Проводить технічний аудит сторінки сайту: HTTP-статус, title, meta description, H1, canonical, robots, sitemap, OpenGraph, schema, viewport, биті посилання, PHP-помилки.', array('type'=>'object','properties'=>array('site_id'=>$site,'url'=>$str,'mobile'=>array('type'=>'boolean'),'check_links'=>array('type'=>'boolean')),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('wordpress_browser_check', 'Перевіряє сторінку вибраного сайту через захищений Playwright Worker у мобільному, десктопному або обох режимах; без Worker використовує резервний HTTP/DOM/SEO-аудит. Worker вимагає Bearer-токен і блокує приватні IP, cross-origin запити та перенаправлення.', array('type'=>'object','properties'=>array('site_id'=>$site,'url'=>$str,'viewport'=>array('type'=>'string','enum'=>array('mobile','desktop','both'))),'required'=>array('site_id'),'additionalProperties'=>false));
        $defs[] = self::tool('uapm_task_status', 'Перевіряє стан завдання Cloud Agent за task_id, включно з результатом або причиною помилки.', array('type'=>'object','properties'=>array('task_id'=>$integer),'required'=>array('task_id'),'additionalProperties'=>false));
        $defs[] = self::tool('uapm_task_list', 'Показує останні завдання Cloud Agent, їхні сайти, статуси й результати.', array('type'=>'object','properties'=>array('limit'=>array('type'=>'integer','minimum'=>1,'maximum'=>50)),'additionalProperties'=>false));
        return $defs;
    }

    /** Restricted tool surface for server-side autonomous AI. */
    public static function ai_tool_definitions() {
        $allowed = array('uapm_sites_list','uapm_site_info','wordpress_site_capabilities','wordpress_list_content','wordpress_get_content','wordpress_create_content','wordpress_update_content','wordpress_delete_content','wordpress_list_plugins','wordpress_set_plugin_status','wordpress_rest_discover','wordpress_rest_read','wordpress_rest_write','wordpress_file_list','wordpress_file_read','wordpress_file_write','wordpress_file_rollback','wordpress_custom_css_get','wordpress_custom_css_set','wordpress_site_audit','wordpress_browser_check','uapm_snapshot','uapm_sync','uapm_mailings_progress','uapm_mailings_launch','github_read','github_write','uapm_task_status','uapm_task_list');
        return array_values(array_filter(self::tools(), function($tool) use ($allowed) { return in_array($tool['name'], $allowed, true); }));
    }
    public static function ai_call_tool($name, $args, $user_id, $options = array()) {
        $allowed = array('uapm_sites_list','uapm_site_info','wordpress_site_capabilities','wordpress_list_content','wordpress_get_content','wordpress_create_content','wordpress_update_content','wordpress_delete_content','wordpress_list_plugins','wordpress_set_plugin_status','wordpress_rest_discover','wordpress_rest_read','wordpress_rest_write','wordpress_file_list','wordpress_file_read','wordpress_file_write','wordpress_file_rollback','wordpress_custom_css_get','wordpress_custom_css_set','wordpress_site_audit','wordpress_browser_check','uapm_snapshot','uapm_sync','uapm_mailings_progress','uapm_mailings_launch','github_read','github_write','uapm_task_status','uapm_task_list');
        if (!in_array($name, $allowed, true)) { return new WP_Error('uapm_ai_tool_denied', 'Інструмент не дозволений для автономного AI.'); }
        if (!user_can(absint($user_id), 'manage_options')) { return new WP_Error('uapm_ai_user_denied', 'Не знайдено адміністратора для виконання завдання.'); }
        return self::call_tool($name, is_array($args) ? $args : array(), absint($user_id), is_array($options) ? $options : array());
    }

    private static function jsonrpc($id, $result) {
        return new WP_REST_Response(array('jsonrpc'=>'2.0','id'=>$id,'result'=>$result), 200, array('Content-Type'=>'application/json; charset=utf-8','MCP-Protocol-Version'=>'2025-06-18','Cache-Control'=>'no-store'));
    }

    private static function auth_challenge() {
        return 'Bearer resource_metadata="' . self::issuer() . '/.well-known/oauth-protected-resource", error="invalid_token", error_description="Connect an administrator account to UA Cloud Agent."';
    }

    public static function handle_mcp($request) {
        $body = $request->get_json_params();
        if (!is_array($body) || empty($body['jsonrpc']) || $body['jsonrpc'] !== '2.0' || empty($body['method'])) {
            return new WP_REST_Response(array('jsonrpc'=>'2.0','id'=>$body['id'] ?? null,'error'=>array('code'=>-32600,'message'=>'Invalid JSON-RPC request.')), 400);
        }
        $id = $body['id'] ?? null;
        $method = (string) $body['method'];
        if ($method === 'notifications/initialized' || $method === 'notifications/cancelled') {
            return new WP_REST_Response(null, 202);
        }
        if ($method === 'initialize') {
            return self::jsonrpc($id, array(
                'protocolVersion' => '2025-06-18',
                'capabilities' => array('tools'=>array('listChanged'=>false)),
                'serverInfo' => array('name'=>'ua-project-manager-cloud-agent','title'=>'UA Cloud Agent','version'=>UAPM_VERSION),
                'instructions' => 'Use uapm_sites_list first. Select a site_id for every WordPress operation. Read current content before editing. All write operations are queued for administrator approval in UA Project Manager → UA Cloud Agent. Never claim a change is complete until task status is completed.',
            ));
        }
        if ($method === 'ping') { return self::jsonrpc($id, new stdClass()); }
        if ($method === 'tools/list') {
            return self::jsonrpc($id, array('tools'=>self::tools()));
        }
        if ($method !== 'tools/call') {
            return new WP_REST_Response(array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32601,'message'=>'Method not found.')), 200);
        }
        $record = self::bearer_record($request);
        if (!$record) {
            return new WP_REST_Response(
                array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32001,'message'=>'Unauthorized. Connect an administrator account to UA Cloud Agent.')),
                401,
                array(
                    'Content-Type'=>'application/json; charset=utf-8',
                    'WWW-Authenticate'=>self::auth_challenge(),
                    'Cache-Control'=>'no-store',
                )
            );
        }
        $params = is_array($body['params'] ?? null) ? $body['params'] : array();
        $name = sanitize_key($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : array();
        $definition = null;
        foreach (self::tools() as $item) { if ($item['name'] === $name) { $definition = $item; break; } }
        if (!$definition) {
            return self::jsonrpc($id, array('content'=>array(array('type'=>'text','text'=>'Невідомий інструмент: ' . $name)),'isError'=>true));
        }
        $write = empty($definition['annotations']['readOnlyHint']);
        $needed = $write ? self::WRITE_SCOPE : self::READ_SCOPE;
        if (!in_array($needed, (array) $record['scopes'], true)) {
            return self::jsonrpc($id, array('content'=>array(array('type'=>'text','text'=>'OAuth-доступ не містить дозволу ' . $needed . '. Перепідключи Cloud Agent із потрібним дозволом.')),'isError'=>true,'_meta'=>array('mcp/www_authenticate'=>array(self::auth_challenge()))));
        }
        $result = self::call_tool($name, $args, absint($record['user_id']));
        if (is_wp_error($result)) {
            return self::jsonrpc($id, array('content'=>array(array('type'=>'text','text'=>$result->get_error_message())),'isError'=>true));
        }
        $text = wp_json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return self::jsonrpc($id, array('content'=>array(array('type'=>'text','text'=>$text)),'structuredContent'=>$result,'isError'=>false));
    }

    private static function call_tool($name, $a, $user_id, $options = array()) {
        $site_id = sanitize_text_field($a['site_id'] ?? 'main');
        $params = array();
        $action = '';
        if ($name === 'uapm_sites_list') { return UAPM_Cloud_Agent::mcp_sites(); }
        if ($name === 'uapm_site_info') { $action='site_info'; }
        elseif ($name === 'wordpress_site_capabilities') { $action='site_capabilities'; }
        elseif ($name === 'wordpress_list_content') {
            $type = ($a['type'] ?? '') === 'pages' ? 'page' : 'post';
            $action = $type === 'page' ? 'list_pages' : 'list_posts';
            $params = array('per_page'=>absint($a['per_page'] ?? 10),'status'=>sanitize_key($a['status'] ?? 'publish'));
        } elseif ($name === 'wordpress_get_content') {
            $type = ($a['type'] ?? '') === 'page' ? 'page' : 'post';
            $action = $type === 'page' ? 'get_page' : 'get_post';
            $params = array('id'=>absint($a['id'] ?? 0));
        } elseif ($name === 'wordpress_create_content') {
            $type = ($a['type'] ?? '') === 'page' ? 'page' : 'post';
            $action = $type === 'page' ? 'create_page' : 'create_post';
            $params = self::content_params($a);
        } elseif ($name === 'wordpress_update_content') {
            $type = ($a['type'] ?? '') === 'page' ? 'page' : 'post';
            $action = $type === 'page' ? 'update_page' : 'update_post';
            $params = self::content_params($a);
            $params['id'] = absint($a['id'] ?? 0);
        } elseif ($name === 'wordpress_delete_content') {
            $type = ($a['type'] ?? '') === 'page' ? 'page' : 'post';
            $action = $type === 'page' ? 'delete_page' : 'delete_post';
            $params = array('id'=>absint($a['id'] ?? 0));
        } elseif ($name === 'wordpress_list_plugins') { $action='list_plugins'; }
        elseif ($name === 'wordpress_set_plugin_status') {
            $action = ($a['status'] ?? '') === 'active' ? 'activate_plugin' : 'deactivate_plugin';
            $params = array('plugin'=>sanitize_text_field($a['plugin'] ?? ''));
        } elseif ($name === 'wordpress_rest_discover') { $action='wp_rest_index';
        } elseif ($name === 'wordpress_rest_read') {
            $action='wp_rest_get'; $params=array('path'=>sanitize_text_field($a['path'] ?? ''),'query'=>(array)($a['query'] ?? array()));
        } elseif ($name === 'wordpress_rest_write') {
            $action='wp_rest_write'; $params=array('path'=>sanitize_text_field($a['path'] ?? ''),'method'=>strtoupper(sanitize_key($a['method'] ?? 'POST')),'body'=>(array)($a['body'] ?? array()));
        } elseif ($name === 'uapm_snapshot') { $action='uapm_snapshot'; }
        elseif ($name === 'uapm_sync') { $action='uapm_sync'; $params=array('payload'=>(array)($a['payload'] ?? array())); }
        elseif ($name === 'uapm_mailings_progress') { $action='mailings_progress'; }
        elseif ($name === 'uapm_mailings_launch') { $action='mailings_launch'; $params=array('campaigns'=>(array)($a['campaigns'] ?? array())); }
        elseif ($name === 'github_read') { $action='github_get'; $params=array('path'=>(string)($a['path'] ?? '')); }
        elseif ($name === 'github_write') { $action='github_write'; $params=array('path'=>(string)($a['path'] ?? ''),'method'=>strtoupper(sanitize_key($a['method'] ?? 'POST')),'body'=>(array)($a['body'] ?? array())); }
        elseif ($name === 'wordpress_file_list') { $action='file_list'; $params=array('scope'=>sanitize_key($a['scope'] ?? 'themes'),'path'=>(string)($a['path'] ?? '')); }
        elseif ($name === 'wordpress_file_read') { $action='file_read'; $params=array('scope'=>sanitize_key($a['scope'] ?? 'themes'),'path'=>(string)($a['path'] ?? '')); }
        elseif ($name === 'wordpress_file_write') { $action='file_write'; $params=array('scope'=>sanitize_key($a['scope'] ?? 'themes'),'path'=>(string)($a['path'] ?? ''),'content'=>(string)($a['content'] ?? '')); }
        elseif ($name === 'wordpress_file_rollback') { $action='file_rollback'; $params=array('backup_id'=>(string)($a['backup_id'] ?? '')); }
        elseif ($name === 'wordpress_custom_css_get') { $action='custom_css_get'; $params=array('stylesheet'=>sanitize_key($a['stylesheet'] ?? '')); }
        elseif ($name === 'wordpress_custom_css_set') { $action='custom_css_set'; $params=array('css'=>(string)($a['css'] ?? ''),'mode'=>sanitize_key($a['mode'] ?? 'append'),'stylesheet'=>sanitize_key($a['stylesheet'] ?? '')); }
        elseif ($name === 'wordpress_site_audit') { $action='site_audit'; $params=array('url'=>(string)($a['url'] ?? ''),'mobile'=>!empty($a['mobile']),'check_links'=>!empty($a['check_links'])); }
        elseif ($name === 'wordpress_browser_check') { $action='browser_check'; $params=array('url'=>(string)($a['url'] ?? ''),'viewport'=>sanitize_key($a['viewport'] ?? 'both')); }
        elseif ($name === 'uapm_task_status') { return UAPM_Cloud_Agent::mcp_get_task(absint($a['task_id'] ?? 0)); }
        elseif ($name === 'uapm_task_list') { return UAPM_Cloud_Agent::mcp_list_tasks(absint($a['limit'] ?? 20)); }
        else { return new WP_Error('uapm_mcp_tool_unknown','Невідомий інструмент.'); }
        return UAPM_Cloud_Agent::mcp_submit_task($action, $params, $site_id, $user_id, $options);
    }

    private static function content_params($a) {
        $out = array();
        foreach (array('title','content','excerpt','slug','status') as $key) {
            if (array_key_exists($key, $a)) { $out[$key] = $a[$key]; }
        }
        return $out;
    }
}
UAPM_Cloud_Agent_MCP::init();
