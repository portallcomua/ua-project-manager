<?php
/**
 * UA Cloud Agent security regression tests.
 * Run with: php tests/test-cloud-agent-security.php
 */
$root = sys_get_temp_dir() . '/uapm-cloud-agent-security-' . uniqid('', true);
@mkdir($root . '/public', 0777, true);
@mkdir($root . '/wp-content/themes', 0777, true);
@mkdir($root . '/wp-content/plugins/ua-project-manager', 0777, true);
@mkdir($root . '/wp-content/uploads', 0777, true);
@mkdir($root . '/outside', 0777, true);
define('ABSPATH', $root . '/public/');
define('WP_CONTENT_DIR', $root . '/wp-content');
define('WP_PLUGIN_DIR', $root . '/wp-content/plugins');
$_SERVER['DOCUMENT_ROOT'] = $root . '/public';

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code = '', $message = '', $data = null) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data($key = '') { return $key === '' ? $this->data : ($this->data[$key] ?? null); }
}
$GLOBALS['uapm_test_options'] = array();
function add_action($hook, $callback, $priority = 10) {}
function add_filter($hook, $callback, $priority = 10) {}
function get_option($key, $default = false) { return array_key_exists($key, $GLOBALS['uapm_test_options']) ? $GLOBALS['uapm_test_options'][$key] : $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['uapm_test_options'][$key] = $value; return true; }
function get_users($args = array()) { return array(1); }
function absint($value) { return abs((int) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $value)); }
function wp_next_scheduled($hook) { return 1; }
function wp_parse_url($url) { return parse_url($url); }
function esc_url_raw($url) { return filter_var($url, FILTER_SANITIZE_URL); }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0777, true); }
function wp_upload_dir() { return array('basedir'=>WP_CONTENT_DIR . '/uploads','error'=>false); }
function trailingslashit($path) { return rtrim((string) $path, '/\\\\') . '/'; }
function wp_generate_password($length = 12, $special = true, $extra = false) { return substr(bin2hex(random_bytes((int) ceil($length / 2))), 0, $length); }
function wp_salt($scheme = 'auth') { return 'uapm-test-fixed-salt-' . $scheme; }
require dirname(__DIR__) . '/includes/class-uapm-cloud-agent.php';
require dirname(__DIR__) . '/includes/class-uapm-cloud-agent-ai.php';
require dirname(__DIR__) . '/includes/class-uapm-backups.php';

function check($ok, $message) {
    if (!$ok) { fwrite(STDERR, "FAIL: " . $message . PHP_EOL); exit(1); }
}
function invoke_private($class, $method, $args = array()) {
    $ref = new ReflectionMethod($class, $method);
    $ref->setAccessible(true);
    return $ref->invokeArgs(null, $args);
}

$approval = new ReflectionMethod('UAPM_Cloud_Agent', 'should_require_approval');
$approval->setAccessible(true);
check($approval->invoke(null, 'file_write', array('path'=>'theme/functions.php'), 'autonomous_safe') === true, 'PHP write requires approval in autonomous_safe');
check($approval->invoke(null, 'file_write', array('path'=>'theme/functions.php'), 'full_autonomous') === true, 'PHP write requires approval in full_autonomous');
check($approval->invoke(null, 'file_write', array('path'=>'theme/custom.css'), 'autonomous_safe') === false, 'CSS write remains autonomous in autonomous_safe');
check($approval->invoke(null, 'wp_rest_write', array('path'=>'/wp/v2/plugin/editor.php'), 'full_autonomous') === true, 'REST PHP route requires approval');
check($approval->invoke(null, 'delete_post', array(), 'full_autonomous') === true, 'critical delete action requires approval in full_autonomous');
check($approval->invoke(null, 'github_write', array('method'=>'POST'), 'full_autonomous') === true, 'GitHub writes require approval in full_autonomous');
check($approval->invoke(null, 'wp_rest_write', array('path'=>'/wp/v2/posts/5','method'=>'DELETE'), 'full_autonomous') === true, 'REST deletes require approval in full_autonomous');

$valid = invoke_private('UAPM_Cloud_Agent', 'safe_content_path', array('themes', 'custom.css', false));
check(!is_wp_error($valid), 'normal theme path is accepted');
$traversal = invoke_private('UAPM_Cloud_Agent', 'safe_content_path', array('themes', '../outside/secret.php', false));
check(is_wp_error($traversal), 'path traversal is rejected');
file_put_contents($root . '/outside/secret.css', 'secret');
if (@symlink($root . '/outside/secret.css', WP_CONTENT_DIR . '/themes/outside-link.css')) {
    $symlink = invoke_private('UAPM_Cloud_Agent', 'safe_content_path', array('themes', 'outside-link.css', false));
    check(is_wp_error($symlink) && $symlink->code === 'uapm_file_symlink', 'final symlink target is rejected');
}
$absolute = invoke_private('UAPM_Cloud_Agent', 'safe_content_path', array('themes', '/etc/passwd', false));
check(is_wp_error($absolute), 'absolute Unix paths are rejected');
$windows_absolute = invoke_private('UAPM_Cloud_Agent', 'safe_content_path', array('themes', 'C:/Windows/win.ini', false));
check(is_wp_error($windows_absolute), 'absolute Windows paths are rejected');
if (@symlink($root . '/outside', WP_CONTENT_DIR . '/themes/nested-link')) {
    $nested_symlink = invoke_private('UAPM_Cloud_Agent', 'safe_content_path', array('themes', 'nested-link/secret.css', false));
    check(is_wp_error($nested_symlink), 'nested symlink directories are rejected');
}
$core = invoke_private('UAPM_Cloud_Agent', 'is_uapm_core_path', array(WP_PLUGIN_DIR . '/ua-project-manager/ua-project-manager.php'));
check($core === true, 'canonical active plugin root is recognized for self-edit protection');

$same_origin = invoke_private('UAPM_Cloud_Agent', 'validate_browser_target_url', array('https://example.test/about', 'https://example.test'));
check(!is_wp_error($same_origin), 'same-origin browser URL is accepted');
$foreign = invoke_private('UAPM_Cloud_Agent', 'validate_browser_target_url', array('https://evil.example/', 'https://example.test'));
check(is_wp_error($foreign), 'foreign browser domain is rejected');
$private_ip = invoke_private('UAPM_Cloud_Agent', 'validate_browser_target_url', array('https://127.0.0.1/', 'https://127.0.0.1'));
check(is_wp_error($private_ip), 'literal IP browser target is rejected');

$unsupported_model = new WP_Error('uapm_ai_api', 'The model does not exist or you do not have access to it.', array('status'=>404));
check(invoke_private('UAPM_Cloud_Agent_AI', 'is_unsupported_model_error', array($unsupported_model)) === true, 'unsupported saved model is detected for same-provider recovery');
$auth_error = new WP_Error('uapm_ai_api', 'Incorrect API key provided.', array('status'=>401));
check(invoke_private('UAPM_Cloud_Agent_AI', 'is_unsupported_model_error', array($auth_error)) === false, 'authentication errors do not trigger model fallback');

$fake_provider_key = invoke_private('UAPM_Cloud_Agent_AI', 'encrypt_key', array('configured-but-not-selected-key'));
$candidates = invoke_private('UAPM_Cloud_Agent_AI', 'provider_candidates', array(array(
    'provider'=>'openai',
    'fallback_provider'=>'groq',
    'keys'=>array('gemini'=>$fake_provider_key,'openrouter'=>$fake_provider_key),
)));
check($candidates === array('openai','groq'), 'provider failover ignores configured providers that were not explicitly selected');

$file_requirement = invoke_private('UAPM_Cloud_Agent_AI', 'verification_requirement', array('wordpress_file_write', array('path'=>'themes/example/style.css')));
check(invoke_private('UAPM_Cloud_Agent_AI', 'verification_matches', array($file_requirement, 'wordpress_file_read', array('path'=>'themes/example/style.css'))) === true, 'file mutation requires a read of the same path');
check(invoke_private('UAPM_Cloud_Agent_AI', 'verification_matches', array($file_requirement, 'wordpress_file_read', array('path'=>'themes/other/style.css'))) === false, 'reading a different file does not verify a file mutation');
check(invoke_private('UAPM_Cloud_Agent_AI', 'verification_matches', array($file_requirement, 'wordpress_site_audit', array())) === false, 'a generic site audit does not replace an exact file read');
$css_requirement = invoke_private('UAPM_Cloud_Agent_AI', 'verification_requirement', array('wordpress_custom_css_set', array()));
check(invoke_private('UAPM_Cloud_Agent_AI', 'verification_matches', array($css_requirement, 'wordpress_custom_css_get', array())) === true, 'custom CSS mutation requires custom CSS readback');

$queue_source = file_get_contents(dirname(__DIR__) . '/includes/class-uapm-queue.php');
check(strpos($queue_source, "'interval' => 60") !== false, 'generic queue runs on a one-minute schedule');
check(strpos($queue_source, 'if (!has_filter($executor_hook))') !== false, 'generic queue rejects task types without a registered executor');
$legacy_agent_source = file_get_contents(dirname(__DIR__) . '/includes/class-uapm-cloud-agent.php');
check(strpos($legacy_agent_source, "'action'=>'site_capabilities'") !== false, 'admin connection test checks authentication and WordPress permissions, not only site reachability');
check(strpos($legacy_agent_source, 'Перевірка з\'єднання та прав доступу') !== false, 'admin labels the connection test as including permissions');
check(strpos($legacy_agent_source, 'catch (Throwable $exception)') !== false, 'legacy Cloud Agent catches executor exceptions');
check(strpos($legacy_agent_source, "delete_transient('uapm_cloud_agent_worker_lock')") !== false, 'legacy Cloud Agent releases its worker lock in finally');

$failure_state = array('failed_tool_calls'=>0);
invoke_private('UAPM_Cloud_Agent_AI', 'record_tool_failure', array(&$failure_state, 'wordpress_update_content', array('id'=>7)));
$failure_state['failed_tool_calls']++;
check(invoke_private('UAPM_Cloud_Agent_AI', 'unresolved_tool_failure_count', array($failure_state)) === 1, 'a tool failure remains unresolved despite unrelated successful calls');
invoke_private('UAPM_Cloud_Agent_AI', 'resolve_tool_failure', array(&$failure_state, 'wordpress_update_content', array('id'=>7)));
check(invoke_private('UAPM_Cloud_Agent_AI', 'unresolved_tool_failure_count', array($failure_state)) === 0, 'a matching successful retry resolves the earlier failure');
check(invoke_private('UAPM_Cloud_Agent_AI', 'unresolved_tool_failure_count', array(array('failed_tool_calls'=>2))) === 2, 'legacy failure counts are not masked by successful tool totals');
$github_requirement = invoke_private('UAPM_Cloud_Agent_AI', 'verification_requirement', array('github_write', array('path'=>'repos/portallcomua/demo/contents/readme.md')));
check(($github_requirement['tool'] ?? '') === 'github_read', 'GitHub writes are verified through the supported GitHub read tool');
check(invoke_private('UAPM_Cloud_Agent_AI', 'verification_matches', array($github_requirement, 'github_read', array('path'=>'repos/portallcomua/demo/contents/readme.md'))) === true, 'GitHub verification must read the same path');
$plugin_requirement = invoke_private('UAPM_Cloud_Agent_AI', 'verification_requirement', array('wordpress_set_plugin_status', array('plugin'=>'example/plugin.php')));
check(($plugin_requirement['tool'] ?? '') === 'wordpress_list_plugins', 'plugin status changes require plugin inventory readback');
$delete_requirement = invoke_private('UAPM_Cloud_Agent_AI', 'verification_requirement', array('wordpress_delete_content', array('type'=>'page','id'=>42)));
check(($delete_requirement['tool'] ?? '') === 'wordpress_list_content' && ($delete_requirement['value'] ?? '') === 'pages', 'content deletion requires listing the matching content type');
$cron_token = invoke_private('UAPM_Cloud_Agent_AI', 'get_cron_token', array(true));
check(is_string($cron_token) && strlen($cron_token) >= 40, 'persistent Cron token is generated');
$stored_token = invoke_private('UAPM_Cloud_Agent_AI', 'get_cron_token', array(false));
check(hash_equals($cron_token, $stored_token), 'persistent Cron token decrypts consistently');

$legacy_backup_dir = WP_CONTENT_DIR . '/uploads/uapm-backups';
wp_mkdir_p($legacy_backup_dir);
file_put_contents($legacy_backup_dir . '/legacy-test.zip', 'legacy-backup');
$project_backup_dir = UAPM_Backups::get_backup_directory();
check(!is_wp_error($project_backup_dir), 'project ZIP backup directory is created');
$real_project_backup = realpath($project_backup_dir);
check($real_project_backup && strpos(str_replace('\\\\', '/', $real_project_backup), str_replace('\\\\', '/', realpath($_SERVER['DOCUMENT_ROOT'])) . '/') !== 0, 'project ZIP backups are stored outside web document root');
check(file_exists($project_backup_dir . '/legacy-test.zip') && !file_exists($legacy_backup_dir . '/legacy-test.zip'), 'legacy uploads backup is migrated into private storage');
$backup_dir = invoke_private('UAPM_Cloud_Agent', 'private_backup_dir');
check(!is_wp_error($backup_dir), 'private backup directory is created');
$real_backup = realpath($backup_dir);
$real_docroot = realpath($_SERVER['DOCUMENT_ROOT']);
check($real_backup && strpos(str_replace('\\', '/', $real_backup), str_replace('\\', '/', $real_docroot) . '/') !== 0, 'backup directory is outside web document root');

$agent_source = file_get_contents(dirname(__DIR__) . '/includes/class-uapm-cloud-agent.php');
$ai_source = file_get_contents(dirname(__DIR__) . '/includes/class-uapm-cloud-agent-ai.php');
$release_workflow = file_get_contents(dirname(__DIR__) . '/.github/workflows/auto-release.yml');
check(strpos($release_workflow, 'workflow_dispatch:') !== false, 'plugin release remains available through manual workflow dispatch');
check(!preg_match('/^  push:/m', $release_workflow), 'plugin releases are not triggered automatically by source pushes');
check(strpos($release_workflow, '[release]') === false, 'commit message markers cannot trigger an automatic release');
check(strpos($agent_source, "'sslverify' => false") === false, 'PHP homepage probe does not disable TLS verification');
check(strpos($ai_source, "'sslverify'=>false") === false, 'internal worker request does not disable TLS verification');
check(strpos($ai_source, 'Досягнуто ліміт 18 циклів інструментів') === false, '18-cycle limit no longer fails tasks permanently');

$legacy_agent_source = file_get_contents(dirname(__DIR__) . '/includes/class-uapm-cloud-agent.php');
check(strpos($legacy_agent_source, 'uapm_ca_attempts_') !== false, 'legacy queue counts stale task recoveries to stop poison-pill loops');
check(strpos($legacy_agent_source, "'poison_failed'") !== false, 'legacy queue reports tasks failed after repeated interrupted recoveries');
check(strpos($legacy_agent_source, 'update_option($attempts_key') !== false, 'legacy recovery counters persist outside the transient cache');
check(strpos($ai_source, '$deadline = $started + 35') !== false && strpos($ai_source, "'timeout' => 20") !== false, 'AI worker and provider requests fit the shared-hosting HTTP time budget');
check(strpos($ai_source, "status='awaiting_approval' ORDER BY id ASC LIMIT 20") === false, 'approval scan does not starve tasks after a fixed twenty-row window');
$mcp_submit_start = strpos($legacy_agent_source, 'public static function mcp_submit_task(');
$mcp_submit_end = strpos($legacy_agent_source, 'public static function mcp_get_task(', $mcp_submit_start);
$mcp_submit_source = ($mcp_submit_start !== false && $mcp_submit_end !== false) ? substr($legacy_agent_source, $mcp_submit_start, $mcp_submit_end - $mcp_submit_start) : '';
check($mcp_submit_source !== '' && strpos($mcp_submit_source, 'self::process_queue(') === false, 'MCP child task submission never runs the legacy queue synchronously');
check(strpos($mcp_submit_source, "wp_schedule_single_event(time() + 1, 'uapm_cloud_agent_process')") !== false, 'MCP child task submission always schedules the dedicated legacy worker');
check(strpos($mcp_submit_source, "spawn_cron(time())") !== false, 'MCP child task submission triggers non-blocking cron dispatch');
check(strpos($ai_source, "'uapm_cloud_agent_process'") === false, 'AI follow-up work is never scheduled on the legacy queue hook');
check(strpos($ai_source, 'approval_tool_name') !== false && strpos($ai_source, 'approval_tool_args') !== false, 'AI approval resumption preserves mutation verification metadata');
check(strpos($ai_source, '$waiting_rows') !== false, 'AI queue skips unresolved approvals so completed approvals do not starve');
check(strpos($ai_source, "queue === 'legacy'") !== false && strpos($ai_source, "queue === 'ai'") !== false, 'worker endpoint supports separate legacy and AI queue execution');
echo "UA Cloud Agent security regression tests passed." . PHP_EOL;
