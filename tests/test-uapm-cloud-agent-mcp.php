<?php
define('ABSPATH', __DIR__ . '/');
define('UAPM_VERSION', '1.2.84');
function add_action($hook, $callback, $priority = 10) {}
function register_rest_route($namespace, $route, $args) {}
function __return_true() { return true; }
function absint($value) { return abs((int) $value); }
$GLOBALS['uapm_mcp_test_options'] = array();
$GLOBALS['uapm_mcp_test_transients'] = array();
function get_option($key, $default = false) { return array_key_exists($key, $GLOBALS['uapm_mcp_test_options']) ? $GLOBALS['uapm_mcp_test_options'][$key] : $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['uapm_mcp_test_options'][$key] = $value; return true; }
function delete_option($key) { unset($GLOBALS['uapm_mcp_test_options'][$key]); return true; }
function set_transient($key, $value, $expiration = 0) { $GLOBALS['uapm_mcp_test_transients'][$key] = $value; return true; }
function get_transient($key) { return $GLOBALS['uapm_mcp_test_transients'][$key] ?? false; }
function delete_transient($key) { unset($GLOBALS['uapm_mcp_test_transients'][$key]); return true; }
function home_url($path = '/') { return 'https://example.test' . $path; }
function rest_url($path = '') { return 'https://example.test/wp-json/' . ltrim($path, '/'); }
function untrailingslashit($value) { return rtrim($value, '/'); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
class WP_REST_Response {
    private $data; private $status; private $headers;
    public function __construct($data = null, $status = 200, $headers = array()) { $this->data=$data; $this->status=$status; $this->headers=$headers; }
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
    public function get_headers() { return $this->headers; }
}
class WP_REST_Request {
    private $data; private $headers;
    public function __construct($data = array(), $headers = array()) { $this->data=$data; $this->headers=$headers; }
    public function get_json_params() { return $this->data; }
    public function get_header($name) { return $this->headers[strtolower($name)] ?? ''; }
}
require dirname(__DIR__) . '/includes/class-uapm-cloud-agent-mcp.php';
function assert_true($condition, $message) { if (!$condition) { fwrite(STDERR, "FAIL: " . $message . PHP_EOL); exit(1); } }

$reflection = new ReflectionClass('UAPM_Cloud_Agent_MCP');
$metadata_method = $reflection->getMethod('is_chatgpt_client_metadata_url');
$metadata_method->setAccessible(true);
$redirect_method = $reflection->getMethod('redirect_uri_matches');
$redirect_method->setAccessible(true);
$canonical_resource_method = $reflection->getMethod('canonical_resource');
$canonical_resource_method->setAccessible(true);
$resources_match_method = $reflection->getMethod('resources_match');
$resources_match_method->setAccessible(true);
$protected_metadata_method = $reflection->getMethod('protected_resource_metadata');
$protected_metadata_method->setAccessible(true);
$store_token_method = $reflection->getMethod('store_token');
$store_token_method->setAccessible(true);
$get_token_method = $reflection->getMethod('get_token_record');
$get_token_method->setAccessible(true);

assert_true($metadata_method->invoke(null, 'https://chatgpt.com/oauth/codex/client.json'), 'Codex stable CIMD URL is accepted');
assert_true($metadata_method->invoke(null, 'https://chatgpt.com/oauth/codex/abc123/client.json'), 'Codex callback-specific CIMD URL is accepted');
assert_true($metadata_method->invoke(null, 'https://chatgpt.com/oauth/client.json'), 'ChatGPT CIMD URL remains accepted');
assert_true(!$metadata_method->invoke(null, 'https://evil.example/oauth/codex/client.json'), 'untrusted CIMD host is rejected');
assert_true(!$metadata_method->invoke(null, 'https://chatgpt.com/other/client.json'), 'unregistered metadata path is rejected');
assert_true($canonical_resource_method->invoke(null, 'https://example.test/') === 'https://example.test', 'site-root OAuth resource remains accepted');
assert_true($canonical_resource_method->invoke(null, 'https://example.test/wp-json/uapm-cloud-agent/v1/mcp') === 'https://example.test/wp-json/uapm-cloud-agent/v1/mcp', 'MCP endpoint OAuth resource is accepted');
assert_true($canonical_resource_method->invoke(null, 'https://evil.example/wp-json/uapm-cloud-agent/v1/mcp') === '', 'foreign OAuth resource is rejected');
assert_true($resources_match_method->invoke(null, 'https://example.test/', 'https://example.test/wp-json/uapm-cloud-agent/v1/mcp') === true, 'legacy site-root OAuth tokens remain refresh-compatible with MCP endpoint resource discovery');
assert_true($resources_match_method->invoke(null, 'https://evil.example/', 'https://example.test/wp-json/uapm-cloud-agent/v1/mcp') === false, 'resource alias compatibility never accepts a foreign origin');
$root_metadata = $protected_metadata_method->invoke(null, '.well-known/oauth-protected-resource');
assert_true(($root_metadata['resource'] ?? '') === 'https://example.test', 'root metadata identifies site origin');
$path_metadata = $protected_metadata_method->invoke(null, '.well-known/oauth-protected-resource/wp-json/uapm-cloud-agent/v1/mcp');
assert_true(($path_metadata['resource'] ?? '') === 'https://example.test/wp-json/uapm-cloud-agent/v1/mcp', 'path-specific metadata identifies MCP endpoint');
$store_token_method->invoke(null, 'refresh:test-token', array('user_id'=>1,'client_id'=>'https://chatgpt.com/oauth/client.json','resource'=>'https://example.test','scopes'=>array('uapm:read')), 3600);
$stored_key = 'uapm_mcp_' . hash('sha256', 'refresh:test-token');
assert_true(is_array(get_option($stored_key, false)), 'OAuth refresh record is durable in wp_options');
assert_true($get_token_method->invoke(null, $stored_key)['user_id'] === 1, 'OAuth refresh record is read from durable storage');
$get_response = UAPM_Cloud_Agent_MCP::handle_mcp_get();
assert_true($get_response->get_status() === 405, 'GET /mcp returns HTTP 405');
assert_true(($get_response->get_headers()['Allow'] ?? '') === 'POST', 'GET /mcp advertises POST as the allowed method');

assert_true($redirect_method->invoke(null, 'http://127.0.0.1/callback', 'http://127.0.0.1:43127/callback'), 'Codex stable loopback callback accepts an ephemeral port');
assert_true($redirect_method->invoke(null, 'http://127.0.0.1/callback/abc123', 'http://127.0.0.1:43127/callback/abc123'), 'Codex callback-specific loopback accepts an ephemeral port');
assert_true($redirect_method->invoke(null, 'http://localhost/callback', 'http://localhost:43127/callback'), 'localhost loopback callback accepts an ephemeral port');
assert_true(!$redirect_method->invoke(null, 'http://127.0.0.1/callback', 'http://192.168.1.10:43127/callback'), 'non-loopback redirect host is rejected');
assert_true(!$redirect_method->invoke(null, 'http://127.0.0.1/callback', 'http://127.0.0.1:43127/other'), 'unregistered callback path is rejected');
assert_true(!$redirect_method->invoke(null, 'http://127.0.0.1/callback', 'http://127.0.0.1:65536/callback'), 'invalid ephemeral port is rejected');

$init = UAPM_Cloud_Agent_MCP::handle_mcp(new WP_REST_Request(array('jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>array('protocolVersion'=>'2025-06-18'))));
$init_data = $init->get_data();
assert_true($init->get_status() === 200, 'initialize returns HTTP 200');
assert_true(($init_data['result']['protocolVersion'] ?? '') === '2025-06-18', 'MCP protocol version is advertised');
assert_true(!empty($init_data['result']['capabilities']['tools']), 'tools capability is advertised');

$list = UAPM_Cloud_Agent_MCP::handle_mcp(new WP_REST_Request(array('jsonrpc'=>'2.0','id'=>2,'method'=>'tools/list')));
$list_data = $list->get_data();
$tools = $list_data['result']['tools'] ?? array();
$names = array();
foreach ($tools as $tool) {
    $names[] = $tool['name'] ?? '';
    assert_true(($tool['inputSchema']['type'] ?? '') === 'object', 'every tool has an object input schema');
    assert_true(isset($tool['annotations']['readOnlyHint']), 'every tool declares read-only behavior');
    assert_true(!empty($tool['_meta']['securitySchemes'][0]['type']), 'every tool declares OAuth security');
}
foreach (array('uapm_sites_list','wordpress_list_content','wordpress_create_content','wordpress_update_content','wordpress_delete_content','uapm_snapshot','uapm_sync','github_read','github_write','uapm_task_status') as $required) {
    assert_true(in_array($required, $names, true), 'required MCP tool exists: ' . $required);
}
$sites_tool = null;
foreach ($tools as $tool) {
    if (($tool['name'] ?? '') === 'uapm_sites_list') { $sites_tool = $tool; break; }
}
assert_true(is_array($sites_tool), 'uapm_sites_list definition exists');
assert_true(is_object($sites_tool['inputSchema']['properties'] ?? null), 'empty uapm_sites_list properties are a JSON object, not an empty array');
$roundtrip_schema = json_decode(json_encode($sites_tool['inputSchema']));
assert_true(is_object($roundtrip_schema) && is_object($roundtrip_schema->properties ?? null), 'uapm_sites_list schema remains an object after JSON serialization');
$unauth = UAPM_Cloud_Agent_MCP::handle_mcp(new WP_REST_Request(array('jsonrpc'=>'2.0','id'=>3,'method'=>'tools/call','params'=>array('name'=>'uapm_sites_list','arguments'=>array())),array('authorization'=>'')));
$unauth_data = $unauth->get_data();
assert_true($unauth->get_status() === 401, 'unauthenticated MCP tool call returns HTTP 401');
assert_true(strpos($unauth->get_headers()['WWW-Authenticate'] ?? '', 'resource_metadata=') !== false, 'unauthenticated MCP tool call returns the standard OAuth resource metadata challenge');
assert_true(($unauth_data['error']['code'] ?? 0) === -32001, 'unauthenticated MCP tool call returns a JSON-RPC authorization error');
echo 'UA Cloud Agent MCP/Codex OAuth tests passed (' . count($tools) . ' tools).' . PHP_EOL;
