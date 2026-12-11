<?php
define('ABSPATH', __DIR__ . '/');
define('UAPM_VERSION', '1.2.83');
function add_action($hook, $callback, $priority = 10) {}
function register_rest_route($namespace, $route, $args) {}
function __return_true() { return true; }
function home_url($path = '/') { return 'https://example.test' . $path; }
function untrailingslashit($value) { return rtrim($value, '/'); }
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
$unauth = UAPM_Cloud_Agent_MCP::handle_mcp(new WP_REST_Request(array('jsonrpc'=>'2.0','id'=>3,'method'=>'tools/call','params'=>array('name'=>'uapm_sites_list','arguments'=>array())),array('authorization'=>'')));
$unauth_data = $unauth->get_data();
assert_true(!empty($unauth_data['result']['isError']), 'unauthenticated tool call is rejected');
assert_true(!empty($unauth_data['result']['_meta']['mcp/www_authenticate'][0]), 'unauthenticated tool call returns OAuth challenge');
echo 'UA Cloud Agent MCP protocol tests passed (' . count($tools) . ' tools).' . PHP_EOL;
