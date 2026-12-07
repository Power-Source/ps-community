<?php
/** Run with: php tests/psource-push-settings.php */
define('ABSPATH', __DIR__.'/');

$GLOBALS['allowed'] = false;
$GLOBALS['options'] = array();
$GLOBALS['nonce_checked'] = false;
$GLOBALS['redirect'] = '';
function add_action($name, $callback, $priority = 10, $args = 1) {}
function get_current_blog_id() { return 1; }
function current_user_can($cap) { return $GLOBALS['allowed']; }
function __($text, $domain = '') { return $text; }
function esc_html__($text, $domain = '') { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_url($text) { return $text; }
function admin_url($path) { return 'https://example.test/wp-admin/'.$path; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['options'][$key] = $value; }
function wp_unslash($value) { return $value; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="nonce">'; }
function checked($actual, $expected, $echo = true) { return $actual === $expected ? 'checked="checked"' : ''; }
function submit_button($label) { echo '<button>'.$label.'</button>'; }
function check_admin_referer($action) {
    if ($action !== 'cpc_psource_push_save' || ($_POST['_wpnonce'] ?? '') !== 'valid') throw new RuntimeException('Invalid nonce');
    $GLOBALS['nonce_checked'] = true;
}
function wp_die($message, $title = '', $args = array()) { throw new RuntimeException($message); }
function wp_safe_redirect($url) { $GLOBALS['redirect'] = $url; }
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }

require dirname(__DIR__).'/lib/psource_push_integration.php';
try {
    CPC_PSource_Push::save_settings();
    throw new RuntimeException('Non-admin save unexpectedly succeeded.');
} catch (RuntimeException $exception) {
    check($exception->getMessage() === 'Keine Berechtigung.', 'A non-admin must not save settings.');
}
$GLOBALS['allowed'] = true;
ob_start();
CPC_PSource_Push::settings_page();
$html = ob_get_clean();
check(substr_count($html, 'name="channels[]"') === 5, 'The settings page must offer five independently selectable channels.');
check(strpos($html, 'checked="checked"') === false, 'All channels must default to off.');
check(strpos($html, 'PSOURCE Manager mit aktiviertem Web-Push-Tool wird benötigt.') !== false, 'The settings page must explain the missing manager.');
$_POST = array('channels' => array('wall', 'projects', 'unknown'), '_wpnonce' => 'invalid');
try {
    CPC_PSource_Push::save_settings();
    throw new RuntimeException('Invalid nonce unexpectedly succeeded.');
} catch (RuntimeException $exception) {
    check($exception->getMessage() === 'Invalid nonce', 'The save handler must verify the nonce.');
}
check(!$GLOBALS['options'], 'An invalid nonce must not change the settings.');

register_shutdown_function(function() {
    $expected = array('wall' => 1, 'alerts' => 0, 'events' => 0, 'projects' => 1, 'forum' => 0);
    check($GLOBALS['nonce_checked'], 'A valid save must verify its nonce.');
    check(($GLOBALS['options'][CPC_PSource_Push::OPTION] ?? null) === $expected, 'Saving must preserve exactly the selected channels.');
    check($GLOBALS['redirect'] === 'https://example.test/wp-admin/admin.php?page=cpc_integrations', 'Saving must return to the integrations page.');
    echo "PS Community push settings checks passed.\n";
});
$_POST['_wpnonce'] = 'valid';
CPC_PSource_Push::save_settings();
