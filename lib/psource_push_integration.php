<?php

if (!defined('ABSPATH')) {
    exit;
}

class CPC_PSource_Push {
    const OPTION = 'cpc_psource_push_channels';

    private static $registered = array();
    private static $pending = array();
    private static $initial_blog;

    public static function boot() {
        self::$initial_blog = get_current_blog_id();
        add_action('psource_push_management_discover_channels', array(__CLASS__, 'discover'));
        add_action('psource_push_management_resolve_channel', array(__CLASS__, 'register'));
        add_action('cpc_activity_post_add_hook', array(__CLASS__, 'wall_post'), 99, 3);
        add_action('cpc_group_activity_post_add_hook', array(__CLASS__, 'wall_post'), 99, 3);
        add_action('cpc_alert_add_hook', array(__CLASS__, 'alert'), 20, 2);
        add_action('cpc_projects_task_event', array(__CLASS__, 'project_event'), 20, 8);
        add_action('transition_post_status', array(__CLASS__, 'post_transition'), 20, 3);
        add_action('wp_insert_comment', array(__CLASS__, 'insert_comment'), 20, 2);
        add_action('transition_comment_status', array(__CLASS__, 'comment_transition'), 20, 3);
        add_action('shutdown', array(__CLASS__, 'flush_pending'), 20);
        add_action('cpc_integrations_settings', array(__CLASS__, 'settings_page'));
        add_action('admin_post_cpc_psource_push_save', array(__CLASS__, 'save_settings'));
    }

    public static function labels() {
        return array(
            'wall' => __('Community: öffentliche Wall-Beiträge', 'cp-community'),
            'alerts' => __('Community: persönliche Benachrichtigungen', 'cp-community'),
            'events' => __('Community: Gruppenveranstaltungen', 'cp-community'),
            'projects' => __('Community: Projektaufgaben und Kommentare', 'cp-community'),
            'forum' => __('Community: Forenthemen und Antworten', 'cp-community'),
        );
    }

    private static function site_active() {
        if (!is_multisite() || get_current_blog_id() === self::$initial_blog) {
            return true;
        }
        $plugin = plugin_basename(dirname(__DIR__).'/ps_community.php');
        $active = get_option('active_plugins', array());
        $network = get_site_option('active_sitewide_plugins', array());
        return (is_array($active) && in_array($plugin, $active, true))
            || (is_array($network) && isset($network[$plugin]));
    }

    private static function module_enabled($module) {
        $modules = get_option('cpc_default_core', '');
        if (function_exists('cpc_multisite_get_effective_core_plugins')) {
            $modules = cpc_multisite_get_effective_core_plugins($modules);
        }
        return is_string($modules) && in_array($module, explode(',', $modules), true);
    }

    private static function enabled($key) {
        $options = get_option(self::OPTION, array());
        if (!self::site_active() || !is_array($options) || empty($options[$key])) {
            return false;
        }
        switch ($key) {
            case 'wall':
                return self::module_enabled('core-activity') && function_exists('cpc_activity_plus_is_wall_eligible_activity');
            case 'alerts':
                return self::module_enabled('core-alerts') && function_exists('cpc_com_insert_alert');
            case 'events':
                return self::module_enabled('core-groups') && function_exists('cpc_events_external_plugin_active')
                    && cpc_events_external_plugin_active() && function_exists('cpc_is_group_member');
            case 'projects':
                return self::module_enabled('core-projects') && function_exists('cpc_projects_get_task');
            case 'forum':
                return self::module_enabled('core-forums') && function_exists('cpc_get_term_meta');
        }
        return false;
    }

    public static function discover() {
        foreach (array_keys(self::labels()) as $key) {
            self::register('ps-community-'.$key);
        }
    }

    public static function register($channel) {
        $prefix = 'ps-community-';
        if (!function_exists('psource_push_management_register_channel') || strpos($channel, $prefix) !== 0) {
            return;
        }
        $key = substr($channel, strlen($prefix));
        $labels = self::labels();
        $blog = get_current_blog_id();
        if (!isset($labels[$key]) || isset(self::$registered[$blog][$key])) {
            return;
        }
        $result = psource_push_management_register_channel($channel, array(
            'label' => $labels[$key],
            'scope' => 'site',
            'authorize' => function($user_id, $context, $phase) use ($key) {
                return CPC_PSource_Push::authorize($key, $user_id, $context, $phase);
            },
            'render' => function($user_id, $context) use ($key) {
                return CPC_PSource_Push::render($key, $user_id, $context);
            },
        ));
        if (is_wp_error($result)) {
            error_log('PS Community: Push-Kanal konnte nicht registriert werden: '.$result->get_error_code());
            return;
        }
        self::$registered[$blog][$key] = true;
    }

    private static function group_member($group_id, $user_id) {
        $group = get_post($group_id);
        return self::module_enabled('core-groups') && $group && $group->post_type === 'cpc_group' && $group->post_status === 'publish'
            && empty($group->post_password) && function_exists('cpc_is_group_member')
            && cpc_is_group_member($user_id, $group_id);
    }

    private static function group_page_allowed($user_id) {
        $page_id = (int)get_option('cpccom_group_single_page', 0);
        if (!$page_id) {
            return true;
        }
        return self::published(get_post($page_id), 'page') && user_can($user_id, 'read_post', $page_id);
    }

    private static function published($post, $type) {
        return $post && $post->post_type === $type && $post->post_status === 'publish' && empty($post->post_password);
    }

    private static function event_group($event) {
        $key = $event->post_type === 'psource_event' ? 'eab_event-bp-group_event' : 'cpc_event_group_id';
        return (int)get_post_meta($event->ID, $key, true);
    }

    private static function forum_allowed($topic, $comment_id, $user_id, $phase) {
        if (!self::published($topic, 'cpc_forum_post')) {
            return false;
        }
        $terms = get_the_terms($topic->ID, 'cpc_forum');
        if (!is_array($terms) || !$terms || is_wp_error($terms)) {
            return false;
        }
        // Third-party forum filters may depend on the current request rather than the recipient.
        if ($phase === 'send' && has_filter('user_can_see_forum_filter') !== false) {
            return false;
        }
        foreach ($terms as $term) {
            $group_id = (int)cpc_get_term_meta($term->term_id, 'cpc_forum_group_id', true);
            if ($group_id) {
                $group = get_post($group_id);
                if (!self::module_enabled('core-groups') || !self::published($group, 'cpc_group')
                    || !self::group_page_allowed($user_id) || !get_post_meta($group_id, 'cpc_group_has_forum', true)) {
                    return false;
                }
                $visibility = get_post_meta($group_id, 'cpc_group_forum_visibility', true);
                $group_type = get_post_meta($group_id, 'cpc_group_type', true);
                if (($visibility !== 'public' || ($group_type && $group_type !== 'public')) && !self::group_member($group_id, $user_id)) {
                    return false;
                }
            } else {
                $page_id = (int)cpc_get_term_meta($term->term_id, 'cpc_forum_cat_page', true);
                $page = $page_id ? get_post($page_id) : false;
                if (!self::published($page, 'page') || !user_can($user_id, 'read_post', $page_id)) {
                    return false;
                }
            }
            if (!user_can_see_forum($user_id, $term->term_id)) {
                return false;
            }
            if (cpc_get_term_meta($term->term_id, 'cpc_forum_author', true)
                && (int)$topic->post_author !== (int)$user_id && !user_can($user_id, 'manage_options')) {
                return false;
            }
        }
        $seen = array();
        while ($comment_id) {
            if (isset($seen[$comment_id]) || count($seen) >= 50) {
                return false;
            }
            $seen[$comment_id] = true;
            $comment = get_comment($comment_id);
            if (!$comment || $comment->comment_type !== 'cpc_forum_comment'
                || (int)$comment->comment_post_ID !== (int)$topic->ID || (string)$comment->comment_approved !== '1') {
                return false;
            }
            if (get_comment_meta($comment_id, 'cpc_private_post', true)
                && (int)$topic->post_author !== (int)$user_id
                && (int)$comment->user_id !== (int)$user_id && !user_can($user_id, 'manage_options')) {
                return false;
            }
            $comment_id = (int)$comment->comment_parent;
        }
        return true;
    }

    public static function authorize($key, $user_id, $context, $phase) {
        $user_id = (int)$user_id;
        if (!self::enabled($key) || !$user_id || !get_userdata($user_id) || !user_can($user_id, 'read')) {
            return false;
        }
        if ($phase === 'subscribe') {
            return true;
        }
        if (!in_array($phase, array('send', 'display'), true) || !is_array($context)
            || !isset($context['id']) || !is_int($context['id']) || $context['id'] <= 0
            || (isset($context['comment_id']) && (!is_int($context['comment_id']) || $context['comment_id'] < 0))) {
            return false;
        }
        if ($phase === 'display' && get_current_user_id() !== $user_id) {
            return false;
        }
        $id = (int)$context['id'];
        if ($key === 'wall') {
            $post = get_post($id);
            $page_id = cpc_activity_plus_global_wall_page_id();
            $page = $page_id ? get_post($page_id) : false;
            $group_id = (int)get_post_meta($id, 'cpc_activity_group_id', true);
            if (self::module_enabled('core-friendships')
                && (!function_exists('cpc_friendships_activity_privacy_enabled')
                    || !function_exists('cpc_friendships_get_activity_visibility_for_post')
                    || ($phase === 'send' && (has_filter('cpc_activity_visibility_levels_base_filter') !== false
                        || has_filter('cpc_activity_visibility_levels_filter') !== false))
                    || (cpc_friendships_activity_privacy_enabled() && cpc_friendships_get_activity_visibility_for_post($id) !== 'public'))) {
                return false;
            }
            return cpc_activity_plus_global_wall_enabled() && self::published($page, 'page')
                && user_can($user_id, 'read_post', $page_id) && self::published($post, 'cpc_activity')
                && (!$group_id || self::published(get_post($group_id), 'cpc_group'))
                && cpc_activity_plus_is_wall_eligible_activity($id)
                && (!self::module_enabled('core-friendships')
                    || (function_exists('cpc_friendships_can_view_activity') && cpc_friendships_can_view_activity($id, $user_id)
                        && function_exists('cpc_is_blocked_either_direction') && !cpc_is_blocked_either_direction($user_id, (int)$post->post_author)));
        }
        if ($key === 'alerts') {
            $alert = get_post($id);
            $user = get_userdata($user_id);
            return $alert && $alert->post_type === 'cpc_alerts' && in_array($alert->post_status, array('publish', 'pending'), true)
                && (string)get_post_meta($id, 'cpc_alert_recipient', true) === $user->user_login
                && !get_post_meta($id, 'cpc_alert_read', true);
        }
        if ($key === 'events') {
            $event = get_post($id);
            if (!$event || !in_array($event->post_type, array('psource_event', 'cpc_event'), true)
                || !self::published($event, $event->post_type)) {
                return false;
            }
            $group_id = self::event_group($event);
            return $group_id > 0 && self::group_member($group_id, $user_id)
                && user_can($user_id, 'read_post', $id)
                && function_exists('cpc_events_user_can_view_group_event')
                && cpc_events_user_can_view_group_event($group_id, $user_id);
        }
        if ($key === 'projects') {
            $event = get_comment($id);
            if (!$event || $event->comment_type !== 'cpc_project_task_event' || (string)$event->comment_approved !== '1') {
                return false;
            }
            $project_id = (int)$event->comment_post_ID;
            $project = get_post($project_id);
            $task_id = (int)get_comment_meta($id, 'cpc_project_task_id', true);
            $event_type = (string)get_comment_meta($id, 'cpc_project_task_event_type', true);
            if (!self::published($project, 'cpc_project') || !$task_id
                || !in_array(cpc_projects_get_status($project_id), array('public', 'members', 'private'), true)
                || !in_array(cpc_projects_get_component($project_id), array('members', 'groups'), true)
                || !cpc_projects_user_can_view_project($project_id, $user_id)) {
                return false;
            }
            if (cpc_projects_get_component($project_id) === 'groups'
                && (!self::group_member(cpc_projects_get_component_id($project_id), $user_id) || !self::group_page_allowed($user_id))) {
                return false;
            }
            $task = cpc_projects_get_task($task_id);
            global $wpdb;
            if ($wpdb->last_error) {
                error_log('PS Community: Projektaufgabe für Push konnte nicht geladen werden.');
                return false;
            }
            if ($event_type === 'deleted') {
                return !$task;
            }
            if (!$task || (int)$task->project_id !== $project_id) {
                return false;
            }
            if ($event_type === 'commented') {
                $comment_id = isset($context['comment_id']) ? (int)$context['comment_id'] : 0;
                $comment = $comment_id ? get_comment($comment_id) : false;
                return $comment && $comment->comment_type === 'cpc_project_task' && (string)$comment->comment_approved === '1'
                    && (int)$comment->comment_post_ID === $project_id && (int)get_comment_meta($comment_id, 'cpc_project_task_id', true) === $task_id;
            }
            return in_array($event_type, array('created', 'updated', 'completed', 'reopened'), true);
        }
        if ($key === 'forum') {
            $comment_id = isset($context['comment_id']) ? (int)$context['comment_id'] : 0;
            return self::forum_allowed(get_post($id), $comment_id, $user_id, $phase);
        }
        return false;
    }

    public static function render($key, $user_id, $context) {
        if (!self::authorize($key, $user_id, $context, 'display')) {
            return false;
        }
        $id = (int)$context['id'];
        $labels = self::labels();
        $url = home_url('/');
        if ($key === 'wall') {
            $url = cpc_activity_plus_get_wall_activity_url($id);
        } elseif ($key === 'events') {
            $url = get_permalink($id);
        } elseif ($key === 'projects') {
            $event = get_comment($id);
            $task_id = (int)get_comment_meta($id, 'cpc_project_task_id', true);
            $deleted = get_comment_meta($id, 'cpc_project_task_event_type', true) === 'deleted';
            $url = cpc_projects_get_task_url((int)$event->comment_post_ID, $deleted ? 0 : $task_id);
        } elseif ($key === 'forum') {
            $topic = get_post($id);
            $terms = get_the_terms($id, 'cpc_forum');
            $term = reset($terms);
            $group_id = (int)cpc_get_term_meta($term->term_id, 'cpc_forum_group_id', true);
            if ($group_id && function_exists('cpc_get_group_link')) {
                $group_url = cpc_get_group_link($group_id);
                $url = $group_url ? add_query_arg(array('tab' => 'forum', 'topic' => $topic->post_name), $group_url) : false;
            } else {
                $url = add_query_arg('topic', $topic->post_name, get_permalink((int)cpc_get_term_meta($term->term_id, 'cpc_forum_cat_page', true)));
            }
        }
        if (!$url) {
            return false;
        }
        return array('title' => $labels[$key], 'body' => __('Öffne die Website, um die Neuigkeit anzusehen.', 'cp-community'), 'url' => $url);
    }

    private static function enqueue($key, $context, $actor_id = 0, $recipient_id = 0) {
        if (!self::enabled($key) || !function_exists('psource_push_management_send')
            || !function_exists('psource_push_management_subscribers')) {
            return;
        }
        $channel = 'ps-community-'.$key;
        if ($recipient_id) {
            $recipients = array((int)$recipient_id);
        } else {
            $recipients = psource_push_management_subscribers($channel);
            if (is_wp_error($recipients)) {
                if ($recipients->get_error_code() !== 'push_disabled') {
                    error_log('PS Community: Push-Empfänger konnten nicht geladen werden: '.$recipients->get_error_code());
                }
                return;
            }
        }
        foreach ($recipients as $user_id) {
            $user_id = (int)$user_id;
            if ($user_id === (int)$actor_id || !self::authorize($key, $user_id, $context, 'send')) {
                continue;
            }
            $result = psource_push_management_send($channel, $user_id, $context);
            if (is_wp_error($result) && $result->get_error_code() !== 'push_disabled') {
                error_log('PS Community: Push konnte nicht eingeplant werden: '.$result->get_error_code());
            }
        }
    }

    public static function wall_post($post_data, $files, $id) {
        $post = get_post((int)$id);
        if ($post) {
            self::enqueue('wall', array('id' => (int)$id), (int)$post->post_author);
        }
    }

    public static function alert($user_id, $id) {
        self::enqueue('alerts', array('id' => (int)$id), 0, (int)$user_id);
    }

    public static function project_event($type, $project_id, $task_id, $actor_id, $recipients, $message, $event_id = 0, $comment_id = 0) {
        if (!$event_id) {
            if (self::enabled('projects')) {
                error_log('PS Community: Projekt-Push ohne gespeichertes Ereignis nicht eingeplant.');
            }
            return;
        }
        self::enqueue('projects', array('id' => (int)$event_id, 'comment_id' => (int)$comment_id), (int)$actor_id);
    }

    public static function post_transition($new, $old, $post) {
        if ($new !== 'publish' || $old === 'publish' || !$post) {
            return;
        }
        if (in_array($post->post_type, array('psource_event', 'cpc_event', 'cpc_forum_post'), true)) {
            self::$pending[get_current_blog_id()][$post->post_type.':'.$post->ID] = array($post->post_type, (int)$post->ID);
        }
    }

    public static function insert_comment($id, $comment) {
        if ($comment && $comment->comment_type === 'cpc_forum_comment' && (string)$comment->comment_approved === '1') {
            self::$pending[get_current_blog_id()]['comment:'.$id] = array('comment', (int)$id);
        }
    }

    public static function comment_transition($new, $old, $comment) {
        if ($new === 'approved' && $old !== 'approved' && $comment && $comment->comment_type === 'cpc_forum_comment') {
            self::$pending[get_current_blog_id()]['comment:'.$comment->comment_ID] = array('comment', (int)$comment->comment_ID);
        }
    }

    public static function flush_pending() {
        $pending = self::$pending;
        self::$pending = array();
        foreach ($pending as $blog_id => $items) {
            $switched = (int)$blog_id !== get_current_blog_id();
            if ($switched) {
                switch_to_blog((int)$blog_id);
            }
            foreach ($items as $item) {
                list($type, $id) = $item;
                if ($type === 'comment') {
                    $comment = get_comment($id);
                    if ($comment) {
                        self::enqueue('forum', array('id' => (int)$comment->comment_post_ID, 'comment_id' => $id), (int)$comment->user_id);
                    }
                } else {
                    $post = get_post($id);
                    if ($post) {
                        self::enqueue($type === 'cpc_forum_post' ? 'forum' : 'events', array('id' => $id), (int)$post->post_author);
                    }
                }
            }
            if ($switched) {
                restore_current_blog();
            }
        }
    }

    public static function settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $options = get_option(self::OPTION, array());
        $options = is_array($options) ? $options : array();
        echo '<div class="cpc-integration-box" style="border:1px solid #ddd;padding:20px;margin-top:20px;background:#f9f9f9">';
        echo '<h2>'.esc_html__('PSOURCE Push Management', 'cp-community').'</h2>';
        echo '<p>'.esc_html__('Aktiviere die Bereiche für diese Website. Mitglieder wählen ihre Kanäle anschließend selbst über den Manager-Shortcode.', 'cp-community').'</p>';
        if (!function_exists('psource_push_management_register_channel')) {
            echo '<p>'.esc_html__('PSOURCE Manager mit aktiviertem Web-Push-Tool wird benötigt.', 'cp-community').'</p>';
        }
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('cpc_psource_push_save');
        echo '<input type="hidden" name="action" value="cpc_psource_push_save">';
        foreach (self::labels() as $key => $label) {
            echo '<p><label><input type="checkbox" name="channels[]" value="'.esc_attr($key).'" '.checked(!empty($options[$key]), true, false).'> '.esc_html($label).'</label></p>';
        }
        echo '<p><code>[psource_push_management_settings]</code></p>';
        submit_button(__('Push-Einstellungen speichern', 'cp-community'));
        echo '</form></div>';
    }

    public static function save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung.', 'cp-community'), '', array('response' => 403));
        }
        check_admin_referer('cpc_psource_push_save');
        $selected = isset($_POST['channels']) && is_array($_POST['channels']) ? wp_unslash($_POST['channels']) : array();
        $options = array();
        foreach (array_keys(self::labels()) as $key) {
            $options[$key] = in_array($key, $selected, true) ? 1 : 0;
        }
        update_option(self::OPTION, $options);
        wp_safe_redirect(admin_url('admin.php?page=cpc_integrations'));
        exit;
    }
}

CPC_PSource_Push::boot();
