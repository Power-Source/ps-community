<?php
/** Run with: php tests/psource-push-integration.php */
$manager = dirname(__DIR__, 2).'/ps-update-manager/includes/class-push.php';
if (!is_file($manager)) {
    echo "PS Community push integration skipped: PSOURCE Manager is not installed alongside PS Community.\n";
    exit(0);
}
define('ABSPATH', __DIR__.'/');
define('CPC_PREFIX', 'cpc');
define('CPC_CORE_PLUGINS', 'core-activity,core-alerts,core-groups,core-projects,core-forums,core-friendships');
define('PS_UPDATE_MANAGER_BASENAME', 'ps-update-manager/ps-update-manager.php');

class WP_Error {
    private $code;
    public function __construct($code, $message = '') { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
class Push_Response extends Exception {
    public $data;
    public function __construct($data) { $this->data = $data; }
}
class PS_Manager_Push_Transport {
    public static function valid_endpoint($url) { return $url === 'https://fcm.googleapis.com/test'; }
    public static function send($endpoint, $keys, $subject) {
        $GLOBALS['signals'][] = $endpoint;
        return array('success' => true, 'expired' => false);
    }
}
class Community_Push_DB {
    public $base_prefix = 'wp_';
    public $prefix = 'wp_';
    public $last_error = '';
    public $insert_id = 0;
    public $events = array();
    public function prepare($sql, ...$args) { return array($sql, $args); }
    public function get_col($query) {
        list($sql, $args) = $query;
        if (strpos($sql, 'SELECT DISTINCT s.user_id') === 0) {
            return $GLOBALS['subscriptions'][$args[0]][$args[1]] ?? array();
        }
        if (strpos($sql, 'SELECT d.id') === 0) {
            return in_array($args[1], $GLOBALS['subscriptions'][$args[0]][$args[2]] ?? array(), true)
                ? array($args[1] + 100) : array();
        }
        throw new RuntimeException('Unexpected get_col: '.$sql);
    }
    public function insert($table, $row, $formats) {
        $this->insert_id++;
        $this->events[$this->insert_id] = (object)array_merge(array('id' => $this->insert_id), $row);
        return 1;
    }
    public function get_row($query) {
        list($sql, $args) = $query;
        if (strpos($sql, 'SELECT * FROM wp_cpc_project_tasks') === 0) {
            $this->last_error = !empty($GLOBALS['task_db_error']) ? 'task query failed' : '';
            return $GLOBALS['tasks'][$args[0]] ?? null;
        }
        throw new RuntimeException('Unexpected get_row: '.$sql);
    }
    public function get_results($query) {
        list($sql, $args) = $query;
        $rows = array();
        foreach ($this->events as $event) {
            if (strpos($sql, 'WHERE e.device_id=') !== false) {
                $match = $event->device_id === $args[0] && $event->blog_id === $args[1];
            } elseif (strpos($sql, 'WHERE d.endpoint_hash=') !== false) {
                $match = $event->blog_id === $args[1] && $event->user_id === $args[2];
            } else {
                throw new RuntimeException('Unexpected get_results: '.$sql);
            }
            if ($match && in_array($event->user_id, $GLOBALS['subscriptions'][$event->blog_id][$event->channel] ?? array(), true)) {
                $row = clone $event;
                $row->endpoint = 'https://fcm.googleapis.com/test';
                $rows[] = $row;
            }
        }
        return $rows;
    }
    public function delete($table, $where, $formats) {
        if (!isset($where['id']) || !isset($this->events[$where['id']])) return 0;
        unset($this->events[$where['id']]);
        return 1;
    }
}

$GLOBALS['actions'] = array();
function add_action($name, $callback, $priority = 10, $args = 1) { $GLOBALS['actions'][$name][$priority][] = array($callback, $args); }
function add_filter($name, $callback, $priority = 10, $args = 1) { add_action($name, $callback, $priority, $args); }
function has_filter($name) { return empty($GLOBALS['actions'][$name]) ? false : min(array_keys($GLOBALS['actions'][$name])); }
function do_action($name, ...$args) {
    $callbacks = $GLOBALS['actions'][$name] ?? array();
    ksort($callbacks);
    foreach ($callbacks as $group) foreach ($group as $item) call_user_func_array($item[0], array_slice($args, 0, $item[1]));
}
function apply_filters($name, $value, ...$args) {
    $callbacks = $GLOBALS['actions'][$name] ?? array();
    ksort($callbacks);
    foreach ($callbacks as $group) foreach ($group as $item) {
        $value = call_user_func_array($item[0], array_slice(array_merge(array($value), $args), 0, $item[1]));
    }
    return $value;
}
function add_shortcode($name, $callback) {}
function __($text, $domain = '') { return $text; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function is_admin() { return false; }
function is_multisite() { return $GLOBALS['multisite']; }
function get_current_blog_id() { return $GLOBALS['blog']; }
function switch_to_blog($id) { $GLOBALS['blog_stack'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $id; }
function restore_current_blog() { $GLOBALS['blog'] = array_pop($GLOBALS['blog_stack']); }
function get_current_user_id() { return $GLOBALS['user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function get_userdata($id) { return $GLOBALS['users'][$id] ?? false; }
function get_user_by($field, $id) { return $field === 'id' ? get_userdata($id) : false; }
function user_can($id, $cap, ...$args) {
    if (!get_userdata($id)) return false;
    if ($cap === 'manage_options') return $id === 1;
    if ($cap === 'read_post') return empty($GLOBALS['denied_posts'][$id][$args[0]]);
    return $cap === 'read';
}
function current_user_can($cap) { return user_can(get_current_user_id(), $cap); }
function get_option($key, $default = false) { return $GLOBALS['options'][get_current_blog_id()][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['options'][get_current_blog_id()][$key] = $value; }
function get_site_option($key, $default = false) { return $GLOBALS['network_options'][$key] ?? $default; }
function plugin_basename($file) { return 'ps-community/ps_community.php'; }
function get_post($id) { return $GLOBALS['posts'][get_current_blog_id()][$id] ?? null; }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][get_current_blog_id()][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][get_current_blog_id()][$id][$key] = $value; }
function get_comment($id) { return $GLOBALS['comments'][get_current_blog_id()][$id] ?? null; }
function get_comment_meta($id, $key, $single = false) { return $GLOBALS['comment_meta'][get_current_blog_id()][$id][$key] ?? ''; }
function add_comment_meta($id, $key, $value, $unique = false) { $GLOBALS['comment_meta'][get_current_blog_id()][$id][$key] = $value; }
function get_the_terms($id, $taxonomy) { return $GLOBALS['terms'][get_current_blog_id()][$id] ?? false; }
function cpc_get_term_meta($id, $key, $single = false) { return $GLOBALS['term_meta'][get_current_blog_id()][$id][$key] ?? ''; }
function cpc_is_group_member($user, $group, $blog = null) { return !empty($GLOBALS['members'][get_current_blog_id()][$group][$user]); }
function cpc_get_group_member_role($user, $group, $blog = null) { return cpc_is_group_member($user, $group) ? 'member' : false; }
function cpc_is_group_moderator($user, $group) { return false; }
function cpc_can_view_group($user, $group) {
    return get_post_meta($group, 'cpc_group_type', true) !== 'hidden' || cpc_is_group_member($user, $group);
}
function cpc_events_external_plugin_active() { return true; }
function cpc_friendships_activity_privacy_enabled() { return true; }
function cpc_friendships_get_activity_visibility_for_post($id) { return $GLOBALS['wall_visibility'][$id] ?? 'public'; }
function cpc_friendships_can_view_activity($id, $user) { return empty($GLOBALS['hidden_wall'][$id][$user]); }
function cpc_is_blocked_either_direction($a, $b) { return false; }
function cpc_get_group_link($id) { return home_url('/group/'.$id.'/'); }
function wp_json_encode($value) { return json_encode($value); }
function wp_parse_url($url) { return parse_url($url); }
function home_url($path) { return 'https://example.test'.(get_current_blog_id() === 2 ? '/sub' : '').$path; }
function get_permalink($id) { return home_url('/?p='.(int)$id); }
function add_query_arg($args, $value = null, $url = null) {
    if (is_array($args)) { $url = $value; } else { $args = array($args => $value); }
    return $url.(strpos($url, '?') === false ? '?' : '&').http_build_query($args);
}
function wp_strip_all_tags($value) { return strip_tags($value); }
function wp_trim_words($value, $count) { return $value; }
function wp_kses_post($value) { return $value; }
function esc_html($value) { return $value; }
function esc_url($value) { return $value; }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_-]/', '', $value)); }
function get_bloginfo($key) { return 'Community'; }
function get_the_title($id) { $post = get_post($id); return $post ? $post->post_title : ''; }
function wp_unslash($value) { return $value; }
function is_ssl() { return true; }
function wp_next_scheduled($hook, $args = array()) { return false; }
function wp_schedule_single_event($time, $hook, $args) { $GLOBALS['jobs'][] = array($hook, $args); return true; }
function wp_send_json_success($data = null) { throw new Push_Response(array('success' => true, 'data' => $data)); }
function wp_send_json_error($data = null, $status = null) { throw new Push_Response(array('success' => false, 'data' => $data)); }
function current_time($type, $gmt = false) { return '2026-01-01 00:00:00'; }
function wp_insert_post($data) {
    $id = ++$GLOBALS['next_post'];
    $GLOBALS['posts'][get_current_blog_id()][$id] = (object)array_merge(array('ID' => $id, 'post_password' => '', 'post_name' => 'entry'), $data);
    return $id;
}
function wp_insert_comment($data) {
    $id = ++$GLOBALS['next_comment'];
    $comment = (object)array_merge(array('comment_ID' => $id, 'comment_parent' => 0), $data);
    $GLOBALS['comments'][get_current_blog_id()][$id] = $comment;
    do_action('wp_insert_comment', $id, $comment);
    return $id;
}
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function pending_notifications() {
    $_POST['endpoint'] = 'https://fcm.googleapis.com/test';
    try { PS_Manager_Push::pending(); } catch (Push_Response $response) { return $response->data['data']['notifications']; }
    throw new RuntimeException('Pending endpoint did not return.');
}
function clear_queue() { $GLOBALS['wpdb']->events = array(); $GLOBALS['signals'] = array(); }
function post_fixture($id, $type, $author = 1, $status = 'publish') {
    $GLOBALS['posts'][get_current_blog_id()][$id] = (object)array(
        'ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_author' => $author,
        'post_title' => 'Sensitive text', 'post_password' => '', 'post_name' => 'topic-'.$id,
    );
    return get_post($id);
}

$GLOBALS['wpdb'] = new Community_Push_DB();
$GLOBALS['blog'] = 1;
$GLOBALS['user'] = 1;
$GLOBALS['multisite'] = false;
$GLOBALS['users'] = array(
    1 => (object)array('ID' => 1, 'user_login' => 'admin', 'display_name' => 'Admin', 'user_email' => 'admin@example.test'),
    7 => (object)array('ID' => 7, 'user_login' => 'member', 'display_name' => 'Member', 'user_email' => 'member@example.test'),
    8 => (object)array('ID' => 8, 'user_login' => 'other', 'display_name' => 'Other', 'user_email' => 'other@example.test'),
);
$GLOBALS['options'][1] = array(
    'cpc_default_core' => CPC_CORE_PLUGINS, 'ps_manager_push_site' => 'enabled',
    'ps_manager_push_preview' => 'enabled', 'cpc_activity_plus_global_wall_enabled' => 1,
    'cpc_activity_plus_global_wall_page' => 10, 'cpc_projects_alerts_enabled' => 0,
    'cpc_projects_activity_enabled' => 0,
    'cpc_psource_push_channels' => array_fill_keys(array('wall', 'alerts', 'events', 'projects', 'forum'), 1),
);
$GLOBALS['subscriptions'][1] = array();
foreach (array('wall', 'alerts', 'events', 'projects', 'forum') as $key) {
    $GLOBALS['subscriptions'][1]['ps-community-'.$key] = array(7, 8);
}
$GLOBALS['next_post'] = 100;
$GLOBALS['next_comment'] = 200;
$GLOBALS['signals'] = array();
$GLOBALS['jobs'] = array();
require dirname(__DIR__).'/cpc_core.php';
require dirname(__DIR__).'/activity/cpc_activity_plus.php';
require dirname(__DIR__).'/alerts/cpc_alerts_admin.php';
require dirname(__DIR__).'/projects/lib_projects.php';
require dirname(__DIR__).'/events/cpc_events.php';
require dirname(__DIR__).'/forums/cpc_forum_profile.php';
require dirname(__DIR__).'/lib/psource_push_integration.php';

post_fixture(10, 'page');
post_fixture(11, 'cpc_activity');
update_post_meta(11, 'cpc_target', 1);
do_action('cpc_activity_post_add_hook', array('cpc_activity_post_target' => 1), array(), 11);
check(!function_exists('psource_push_management_send'), 'Community must continue to work without the manager.');

require $manager;
clear_queue();
$GLOBALS['legacy_wall_hooks'] = 0;
add_action('cpc_activity_wall_push_hook', function() { $GLOBALS['legacy_wall_hooks']++; });
$GLOBALS['options'][1]['cpc_activity_plus_global_wall_push_enabled'] = 1;
do_action('cpc_activity_post_add_hook', array('cpc_activity_post_target' => 1), array(), 11);
check(count($GLOBALS['wpdb']->events) === 2, 'Public wall posts must reach both subscribed members.');
check($GLOBALS['legacy_wall_hooks'] === 1, 'The existing wall hook must remain independent and fire once.');
$GLOBALS['options'][1]['cpc_activity_plus_global_wall_push_enabled'] = 0;
$GLOBALS['hidden_wall'][11][7] = true;
PS_Manager_Push::deliver_device(107);
check(!$GLOBALS['signals'], 'Wall privacy changes must suppress delivery.');
unset($GLOBALS['hidden_wall'][11][7]);
$GLOBALS['wall_visibility'][11] = 'friends';
check(!CPC_PSource_Push::authorize('wall', 7, array('id' => 11), 'send'), 'Friends-only activity must not be sent as a public wall post.');
unset($GLOBALS['wall_visibility'][11]);
add_filter('cpc_activity_visibility_levels_filter', function($levels) { return $levels; });
check(!CPC_PSource_Push::authorize('wall', 7, array('id' => 11), 'send'), 'Request-dependent visibility filters must block background wall sends.');
unset($GLOBALS['actions']['cpc_activity_visibility_levels_filter']);
check(!CPC_PSource_Push::authorize('wall', 7, array('id' => array(11)), 'send'), 'Malformed event identifiers must be rejected.');
$GLOBALS['denied_posts'][7][10] = true;
check(!CPC_PSource_Push::authorize('wall', 7, array('id' => 11), 'send'), 'A protected wall page must not be bypassed.');
unset($GLOBALS['denied_posts'][7][10]);
clear_queue();
do_action('cpc_activity_post_add_hook', array('cpc_activity_post_target' => 1), array(), 11);
$GLOBALS['user'] = 7;
$notifications = pending_notifications();
check(count($notifications) === 1 && strpos($notifications[0]['url'], 'view=11') !== false, 'Wall must render a same-site link.');
check(strpos($notifications[0]['body'], 'Sensitive') === false, 'Push previews must not expose the original post text.');
$GLOBALS['user'] = 1;

clear_queue();
$alert_id = cpc_com_insert_alert('profile', 'Private', 'Private', 1, 7, '', '/private', 'Private', 'pending', '');
check(count($GLOBALS['wpdb']->events) === 1, 'A personal alert must be sent only to its recipient.');
$GLOBALS['user'] = 7;
check(count(pending_notifications()) === 1, 'The alert recipient must see a neutral notification.');
$GLOBALS['user'] = 1;
clear_queue();
do_action('cpc_alert_add_hook', 8, $alert_id, '', '');
check(!$GLOBALS['wpdb']->events, 'An incorrect alert-hook recipient must not receive the alert.');
do_action('cpc_alert_add_hook', 7, $alert_id, '', '');
update_post_meta($alert_id, 'cpc_alert_read', 1);
PS_Manager_Push::deliver_device(107);
check(!$GLOBALS['signals'], 'Alerts marked as read before delivery must be suppressed.');

post_fixture(20, 'cpc_group');
update_post_meta(20, 'cpc_group_type', 'private');
$GLOBALS['members'][1][20][7] = true;
$event = post_fixture(21, 'psource_event');
do_action('transition_post_status', 'publish', 'draft', $event);
update_post_meta(21, 'eab_event-bp-group_event', 20);
do_action('shutdown');
check(count($GLOBALS['wpdb']->events) === 1, 'Group events must use group metadata saved after publication and exclude nonmembers.');
check(!cpc_events_user_can_view_group_event(20, 8), 'The actor’s admin capability must not grant the recipient group access.');
unset($GLOBALS['members'][1][20][7]);
PS_Manager_Push::deliver_device(107);
check(!$GLOBALS['signals'] && !$GLOBALS['wpdb']->events, 'Leaving a group before delivery must suppress its event.');
$GLOBALS['members'][1][20][7] = true;
do_action('transition_post_status', 'publish', 'draft', $event);
do_action('shutdown');
PS_Manager_Push::deliver_device(107);
check(count($GLOBALS['signals']) === 1, 'An authorized group event must send a signal.');
unset($GLOBALS['members'][1][20][7]);
$GLOBALS['user'] = 7;
check(pending_notifications() === array(), 'Leaving after a signal must suppress event details at display.');
$GLOBALS['user'] = 1;
$GLOBALS['members'][1][20][7] = true;

clear_queue();
post_fixture(30, 'cpc_project');
update_post_meta(30, 'cpc_project_component', 'groups');
update_post_meta(30, 'cpc_project_component_id', 20);
update_post_meta(30, 'cpc_project_status', 'members');
$task = (object)array('id' => 40, 'project_id' => 30, 'user_id' => 1, 'title' => 'Secret task');
$GLOBALS['tasks'][40] = $task;
check(!cpc_projects_user_can_view_project(30, 8), 'An admin actor must not grant another user access to a group project.');
$GLOBALS['legacy_project_hook'] = null;
add_action('cpc_projects_task_event', function($type, $project, $task_id, $actor, $recipients, $message) {
    $GLOBALS['legacy_project_hook'] = array($type, $project, $task_id, $actor, $recipients, $message);
}, 10, 6);
cpc_projects_notify_task_event(30, $task, 'created', 1);
check(count($GLOBALS['wpdb']->events) === 1, 'Project pushes must work without enabling internal alerts.');
check($GLOBALS['legacy_project_hook'][0] === 'created' && $GLOBALS['legacy_project_hook'][1] === 30
    && $GLOBALS['legacy_project_hook'][2] === 40 && $GLOBALS['legacy_project_hook'][4] === array(), 'Existing project-hook arguments must remain unchanged.');
$queued = reset($GLOBALS['wpdb']->events);
check(array_keys(json_decode($queued->context, true)) === array('id', 'comment_id'), 'Project context must contain IDs only.');
$project_context = json_decode($queued->context, true);
check(CPC_PSource_Push::authorize('projects', 7, $project_context, 'send'), 'A group member must be able to access the project event.');
post_fixture(22, 'page', 1, 'private');
$GLOBALS['options'][1]['cpccom_group_single_page'] = 22;
check(!CPC_PSource_Push::authorize('projects', 7, $project_context, 'send'), 'A non-public group page must not be exposed by project links.');
unset($GLOBALS['options'][1]['cpccom_group_single_page']);
unset($GLOBALS['members'][1][20][7]);
PS_Manager_Push::deliver_device(107);
check(!$GLOBALS['signals'], 'Revoked project access must prevent delivery.');
$GLOBALS['members'][1][20][7] = true;
clear_queue();
$comment_id = wp_insert_comment(array('comment_post_ID' => 30, 'comment_type' => 'cpc_project_task', 'comment_approved' => 1, 'user_id' => 1));
add_comment_meta($comment_id, 'cpc_project_task_id', 40, true);
cpc_projects_notify_task_event(30, $task, 'commented', 1, 'Secret comment', $comment_id);
check(count($GLOBALS['wpdb']->events) === 1, 'Task comments must create a project event.');
unset($GLOBALS['comments'][1][$comment_id]);
PS_Manager_Push::deliver_device(107);
check(!$GLOBALS['signals'], 'Deleted task comments must not be delivered.');
clear_queue();
unset($GLOBALS['tasks'][40]);
cpc_projects_notify_task_event(30, $task, 'deleted', 1);
check(count($GLOBALS['wpdb']->events) === 1, 'Deleted tasks may notify through their persisted event.');
$GLOBALS['task_db_error'] = true;
PS_Manager_Push::deliver_device(107);
check(!$GLOBALS['signals'], 'A task database error must not be mistaken for a deleted task.');
$GLOBALS['task_db_error'] = false;
$GLOBALS['wpdb']->last_error = '';

clear_queue();
update_post_meta(20, 'cpc_group_has_forum', 1);
update_post_meta(20, 'cpc_group_forum_visibility', 'group_only');
$topic = post_fixture(50, 'cpc_forum_post', 7);
$term = (object)array('term_id' => 60, 'slug' => 'group');
$GLOBALS['terms'][1][50] = array($term);
$GLOBALS['term_meta'][1][60] = array('cpc_forum_group_id' => 20);
do_action('transition_post_status', 'publish', 'pending', $topic);
do_action('shutdown');
check(!$GLOBALS['wpdb']->events, 'Only the topic author is a member, so no other subscriber may receive the topic.');
$GLOBALS['members'][1][20][8] = true;
do_action('transition_post_status', 'publish', 'pending', $topic);
do_action('shutdown');
check(count($GLOBALS['wpdb']->events) === 1, 'An approved group topic must reach another member.');
unset($GLOBALS['members'][1][20][8]);
PS_Manager_Push::deliver_device(108);
check(!$GLOBALS['signals'], 'Leaving a forum group must suppress queued topics.');
clear_queue();
$GLOBALS['members'][1][20][8] = true;
$reply_id = wp_insert_comment(array('comment_post_ID' => 50, 'comment_type' => 'cpc_forum_comment', 'comment_approved' => 1, 'user_id' => 1));
add_comment_meta($reply_id, 'cpc_private_post', 1, true);
do_action('shutdown');
check(count($GLOBALS['wpdb']->events) === 1 && reset($GLOBALS['wpdb']->events)->user_id === 7, 'A private reply must reach the topic author but not other group members.');
clear_queue();
$pending_id = wp_insert_comment(array('comment_post_ID' => 50, 'comment_type' => 'cpc_forum_comment', 'comment_approved' => 0, 'user_id' => 1));
do_action('shutdown');
check(!$GLOBALS['wpdb']->events, 'Pending forum replies must not trigger push.');
$GLOBALS['comments'][1][$pending_id]->comment_approved = 1;
do_action('transition_comment_status', 'approved', 'unapproved', get_comment($pending_id));
do_action('shutdown');
check(count($GLOBALS['wpdb']->events) === 2, 'Approved replies must notify eligible subscribers.');
clear_queue();
add_filter('user_can_see_forum_filter', function($allowed) { return false; }, 0);
do_action('transition_post_status', 'publish', 'pending', $topic);
do_action('shutdown');
check(!$GLOBALS['wpdb']->events, 'Request-dependent forum filters must block background sends, including priority zero.');
unset($GLOBALS['actions']['user_can_see_forum_filter']);

clear_queue();
$regular_topic = post_fixture(51, 'cpc_forum_post', 7);
$GLOBALS['terms'][1][51] = array((object)array('term_id' => 61, 'slug' => 'general'));
$GLOBALS['term_meta'][1][61] = array('cpc_forum_cat_page' => 10, 'cpc_forum_author' => 1);
check(user_can_see_post(7, 51), 'The topic author must retain access.');
check(!user_can_see_post(8, 51), 'The admin actor must not grant a nonauthor access to an author-only topic.');
do_action('transition_post_status', 'publish', 'pending', $regular_topic);
do_action('shutdown');
check(!$GLOBALS['wpdb']->events, 'An author-only forum topic must not reach another subscriber.');

$GLOBALS['options'][1]['cpc_psource_push_channels']['wall'] = 0;
check(!CPC_PSource_Push::authorize('wall', 7, array(), 'subscribe'), 'An admin-disabled channel must not be subscribable.');
$GLOBALS['options'][1]['cpc_psource_push_channels']['wall'] = 1;
do_action('cpc_activity_post_add_hook', array('cpc_activity_post_target' => 1), array(), 11);
$GLOBALS['options'][1]['cpc_psource_push_channels']['wall'] = 0;
PS_Manager_Push::deliver_device(107);
check(!$GLOBALS['signals'], 'Disabling a channel must suppress already queued notifications.');
clear_queue();

$GLOBALS['multisite'] = true;
$GLOBALS['network_options'] = array(
    'active_sitewide_plugins' => array(PS_UPDATE_MANAGER_BASENAME => 1, 'ps-community/ps_community.php' => 1),
    'ps_manager_push_network' => array('enabled' => true, 'network_channels' => 'main_site'),
);
$GLOBALS['options'][2] = $GLOBALS['options'][1];
$GLOBALS['options'][2]['cpc_psource_push_channels']['wall'] = 1;
$GLOBALS['subscriptions'][2]['ps-community-wall'] = array(7);
switch_to_blog(2);
post_fixture(10, 'page');
post_fixture(11, 'cpc_activity');
update_post_meta(11, 'cpc_target', 1);
do_action('cpc_activity_post_add_hook', array('cpc_activity_post_target' => 1), array(), 11);
check(count($GLOBALS['wpdb']->events) === 1 && reset($GLOBALS['wpdb']->events)->blog_id === 2, 'Community channels must remain site-scoped in central network mode.');
restore_current_blog();
check(!CPC_PSource_Push::authorize('wall', 7, array(), 'subscribe'), 'Subsite switches must not change the main-site channel setting.');
switch_to_blog(2);
$GLOBALS['options'][2]['cpc_default_core'] = 'core-alerts';
check(!CPC_PSource_Push::authorize('wall', 7, array(), 'subscribe'), 'A disabled local module must suppress its channel.');
restore_current_blog();
unset($GLOBALS['network_options']['active_sitewide_plugins']['ps-community/ps_community.php']);
switch_to_blog(2);
check(!CPC_PSource_Push::authorize('alerts', 7, array(), 'subscribe'), 'A site without the plugin active must not offer its channels after switching.');
restore_current_blog();

echo "PS Community and manager integration checks passed.\n";
