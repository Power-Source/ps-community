<?php

function cpc_projects_add_profile_tab($tabs, $user_id, $viewer_id) {
    if (!cpc_projects_is_enabled()) {
        return $tabs;
    }

    $count = 0;
    $user_id = (int)$user_id;
    if ($user_id > 0) {
        $projects = cpc_projects_get_profile_projects($user_id, array(
            'posts_per_page' => 120,
            'viewer_id' => (int)$viewer_id,
        ));
        $count = count($projects);
    }

    $label = cpc_projects_get_user_tab_name();
    if ($count > 0) {
        $label .= ' ('.(int)$count.')';
    }

    $tabs['projects'] = array(
        'label' => $label,
        'icon' => 'portfolio',
        'priority' => 26,
    );

    return $tabs;
}
add_filter('cpc_profile_tabs', 'cpc_projects_add_profile_tab', 20, 3);

function cpc_projects_add_group_tab($tabs, $group_id, $user_id) {
    if (!cpc_projects_is_enabled()) {
        return $tabs;
    }

        if (!get_post_meta($group_id, 'cpc_group_has_projects', true)) {
            return $tabs;
        }

        if (function_exists('cpc_can_view_group') && cpc_can_view_group($user_id, $group_id)) {
        $tabs['projects'] = array(
            'label' => cpc_projects_get_group_tab_name(),
            'icon' => 'portfolio',
            'priority' => 24,
        );
    }

    return $tabs;
}
add_filter('cpc_group_tabs', 'cpc_projects_add_group_tab', 20, 3);

/**
 * Gibt die korrekte URL fuer ein Projekt zurueck.
 * Gruppontext → Gruppen-Tab-URL mit cpc_project_id-Parameter.
 * Sonst → Standard-CPT-Permalink.
 */
function cpc_projects_get_project_url($project_id) {
    $project_id = (int)$project_id;
    if (!$project_id) {
        return '';
    }
    $component    = cpc_projects_get_component($project_id);
    $component_id = cpc_projects_get_component_id($project_id);

    if ($component === 'groups' && $component_id > 0 && function_exists('cpc_get_group_link')) {
        $group_link = cpc_get_group_link($component_id);
        if ($group_link) {
            return add_query_arg(
                array('tab' => 'projects', 'cpc_project_id' => $project_id),
                remove_query_arg(array('tab', 'cpc_project_id'), $group_link)
            );
        }
    }

    return get_permalink($project_id);
}

function cpc_projects_get_task_section_url($project_id, $task_id = 0) {
    $project_url = cpc_projects_get_project_url($project_id);
    if ($project_url === '') {
        return '';
    }

    $url = add_query_arg('cpc_project_section', 'tasks', $project_url);
    $task_id = (int)$task_id;
    if ($task_id > 0) {
        $url .= '#cpc-project-task-'.$task_id;
    }

    return $url;
}

function cpc_projects_render_events_html($project_id, $limit = 60) {
    $project_id = (int)$project_id;
    $limit = max(1, min(300, (int)$limit));

    if ($project_id <= 0) {
        return '<p>' . esc_html__('Noch keine Events vorhanden.', 'cp-community') . '</p>';
    }

    $activities = cpc_projects_get_project_activities($project_id, $limit);
    if (empty($activities)) {
        return '<p>' . esc_html__('Noch keine Events vorhanden.', 'cp-community') . '</p>';
    }

    $html = '<ul class="cpc_projects_single_events">';
    foreach ($activities as $activity) {
        $author_name = __('Mitglied', 'cp-community');
        $author = get_user_by('id', (int)$activity->post_author);
        if ($author) {
            $author_name = $author->display_name;
        }

        $ts = strtotime((string)$activity->post_date_gmt . ' GMT');
        if (!$ts) {
            $ts = current_time('timestamp', 1);
        }
        $when = sprintf(__('vor %s', 'cp-community'), human_time_diff($ts, current_time('timestamp', 1)));

        $text_html = trim((string)$activity->post_content);
        if ($text_html === '') {
            $text_html = trim((string)$activity->post_title);
        }

        $task_id = (int)get_post_meta((int)$activity->ID, 'cpc_project_task_id', true);
        $target_url = $task_id > 0 ? cpc_projects_get_task_url($project_id, $task_id) : cpc_projects_get_project_url($project_id);

        $html .= '<li>';
        $html .= '<strong>' . esc_html($author_name) . '</strong> <span>' . esc_html($when) . '</span>';
        $html .= '<div>' . wp_kses_post($text_html) . '</div>';
        if (!empty($target_url)) {
            $html .= '<div><a href="' . esc_url($target_url) . '">' . esc_html__('Zum Eintrag', 'cp-community') . '</a></div>';
        }
        $html .= '</li>';
    }
    $html .= '</ul>';

    return $html;
}

/**
 * Rendert die komplette Detail-Ansicht eines einzelnen Projekts (Tabs: Uebersicht, Tasks, Aktivitaet, Einstellungen).
 * Wird sowohl vom CPT-Einzel-Template als auch vom Gruppen-Tab genutzt.
 */
function cpc_projects_render_single_project_html($project_id, $args = array()) {
    $args = wp_parse_args($args, array(
        'back_url' => '',
    ));

    $project_id = (int)$project_id;
    if (!$project_id || !cpc_projects_user_can_view_project($project_id)) {
        return '<p>' . esc_html__('Keine Berechtigung.', 'cp-community') . '</p>';
    }

    $project    = get_post($project_id);
    if (!$project) {
        return '';
    }

    $can_manage = cpc_projects_user_can_manage_project($project_id);
    $progress   = cpc_projects_get_task_progress($project_id);
    $active_section = isset($_GET['cpc_project_section']) && is_string($_GET['cpc_project_section'])
        ? sanitize_key(wp_unslash($_GET['cpc_project_section']))
        : 'overview';
    $valid_sections = array('overview', 'tasks', 'activity');
    if ($can_manage) {
        $valid_sections[] = 'settings';
    }
    if (!in_array($active_section, $valid_sections, true)) {
        $active_section = 'overview';
    }

    $events_html = cpc_projects_render_events_html($project_id, 60);

    $html = '';
    if (!empty($args['back_url'])) {
        $html .= '<p class="cpc_projects_back_link"><a href="' . esc_url($args['back_url']) . '">&larr; ' . esc_html__('Zurück zu allen Projekten', 'cp-community') . '</a></p>';
    }
    $html .= '<div class="cpc_projects_single" data-project-id="' . (int)$project_id . '">';
    $html .= '<h2 class="cpc_projects_single_title">' . esc_html(get_the_title($project_id)) . '</h2>';
    $html .= '<div class="cpc_projects_single_nav">';
    $html .= '<button type="button" class="cpc_projects_single_nav_link'.($active_section === 'overview' ? ' is-active' : '').'" data-target="overview">' . esc_html__('Projektübersicht', 'cp-community') . '</button>';
    $html .= '<button type="button" class="cpc_projects_single_nav_link'.($active_section === 'tasks' ? ' is-active' : '').'" data-target="tasks">' . esc_html__('Aufgaben', 'cp-community') . '</button>';
    $html .= '<button type="button" class="cpc_projects_single_nav_link'.($active_section === 'activity' ? ' is-active' : '').'" data-target="activity">' . esc_html__('Projektänderungen', 'cp-community') . '</button>';
    if ($can_manage) {
        $html .= '<button type="button" class="cpc_projects_single_nav_link'.($active_section === 'settings' ? ' is-active' : '').'" data-target="settings">' . esc_html__('Einstellungen', 'cp-community') . '</button>';
    }
    $html .= '</div>';

    $html .= '<section class="cpc_projects_single_section'.($active_section === 'overview' ? ' is-active' : '').'" data-section="overview">';
    if ((int)$progress['total'] > 0) {
        $html .= '<div class="cpc_projects_ataglance">';
        $html .= '<div class="cpc_projects_ataglance_item"><span class="cpc_projects_ataglance_num">' . (int)$progress['total'] . '</span><span class="cpc_projects_ataglance_label">' . esc_html__('Gesamt', 'cp-community') . '</span></div>';
        $html .= '<div class="cpc_projects_ataglance_item"><span class="cpc_projects_ataglance_num cpc_projects_ataglance_done">' . (int)$progress['completed'] . '</span><span class="cpc_projects_ataglance_label">' . esc_html__('Erledigt', 'cp-community') . '</span></div>';
        $html .= '<div class="cpc_projects_ataglance_item"><span class="cpc_projects_ataglance_num cpc_projects_ataglance_open">' . (int)$progress['remaining'] . '</span><span class="cpc_projects_ataglance_label">' . esc_html__('Offen', 'cp-community') . '</span></div>';
        $html .= '<div class="cpc_projects_ataglance_bar">' . cpc_projects_render_project_progress($project_id) . '</div>';
        $html .= '</div>';
    }
    $html .= '<div class="cpc_projects_single_content">' . wp_kses_post($project->post_content) . '</div>';
    $html .= '</section>';

    $html .= '<section class="cpc_projects_single_section'.($active_section === 'tasks' ? ' is-active' : '').'" data-section="tasks">';
    $html .= cpc_projects_render_task_panel($project_id);
    $html .= '</section>';

    $html .= '<section class="cpc_projects_single_section'.($active_section === 'activity' ? ' is-active' : '').'" data-section="activity">';
    $html .= $events_html;
    $html .= '</section>';

    if ($can_manage) {
        $current_status = cpc_projects_get_status($project_id);
        $html .= '<section class="cpc_projects_single_section'.($active_section === 'settings' ? ' is-active' : '').'" data-section="settings">';
        $html .= '<div class="cpc_projects_settings_panel">';
        $html .= '<div class="cpc_projects_settings_notice" style="display:none"></div>';
        $html .= '<form class="cpc_projects_settings_form" data-project-id="' . (int)$project_id . '">';
        $html .= '<div class="cpc_projects_form_grid">';
        $html .= '<label>' . esc_html__('Titel', 'cp-community') . '</label>';
        $html .= '<input type="text" name="title" value="' . esc_attr(get_the_title($project_id)) . '" required />';
        $html .= '<label>' . esc_html__('Beschreibung', 'cp-community') . '</label>';
        $html .= '<textarea name="description" rows="6">' . esc_textarea($project->post_content) . '</textarea>';
        $html .= '<label>' . esc_html__('Sichtbarkeit', 'cp-community') . '</label>';
        $html .= '<select name="status">';
        $html .= '<option value="public"' . selected($current_status, 'public', false) . '>' . esc_html__('Oeffentlich', 'cp-community') . '</option>';
        $html .= '<option value="members"' . selected($current_status, 'members', false) . '>' . esc_html__('Nur Mitglieder', 'cp-community') . '</option>';
        $html .= '<option value="private"' . selected($current_status, 'private', false) . '>' . esc_html__('Privat', 'cp-community') . '</option>';
        $html .= '</select>';
        $html .= '<label>' . esc_html__('Erledigte Tasks automatisch loeschen', 'cp-community') . '</label>';
        $html .= '<select name="completed_task_cleanup_days">';
        $html .= '<option value="0"' . selected(cpc_projects_completed_task_cleanup_days($project_id), 0, false) . '>' . esc_html__('Nie', 'cp-community') . '</option>';
        foreach (array(1, 7, 14, 30, 60, 90, 180, 365) as $days) {
            $html .= '<option value="' . (int)$days . '"' . selected(cpc_projects_completed_task_cleanup_days($project_id), $days, false) . '>' . esc_html(sprintf(__('%d Tage nach Erledigung', 'cp-community'), $days)) . '</option>';
        }
        $html .= '</select>';
        $html .= '</div>';
        $html .= '<p><button type="submit" class="cpc_button">' . esc_html__('Projekt aktualisieren', 'cp-community') . '</button></p>';
        $html .= '</form>';
        $html .= '<hr class="cpc_projects_settings_divider" />';
        $html .= '<div class="cpc_projects_settings_danger">';
        $html .= '<p class="cpc_projects_settings_danger_hint">' . esc_html__('Projekt und alle Tasks dauerhaft loeschen. Diese Aktion kann nicht rueckgaengig gemacht werden.', 'cp-community') . '</p>';
        $html .= '<button type="button" class="cpc_button cpc_button_danger cpc_projects_delete_project_btn" data-project-id="' . (int)$project_id . '">' . esc_html__('Projekt loeschen', 'cp-community') . '</button>';
        $html .= '</div>';
        $html .= '</div>';
        $html .= '</section>';
    }

    $html .= '</div>';

    return $html;
}

function cpc_projects_render_notice_html() {
    if (empty($_GET['cpc_projects_notice'])) {
        return '';
    }

    $notice = sanitize_key(wp_unslash($_GET['cpc_projects_notice']));
    $message = cpc_projects_notice_message($notice);
    if (!$message) {
        return '';
    }

    $class = 'cpc_projects_notice';
    $class .= in_array($notice, array('failed', 'invalid', 'denied'), true) ? ' cpc_projects_notice_error' : ' cpc_projects_notice_success';

    return '<div class="'.esc_attr($class).'">'.esc_html($message).'</div>';
}

function cpc_projects_render_create_form($component, $component_id) {
    if (!cpc_projects_user_can_create_for_context($component, $component_id)) {
        return '';
    }

    $html = '';
    $html .= '<details class="cpc_projects_create_toggle">';
    $html .= '<summary class="cpc_button cpc_projects_create_summary">'.esc_html__('Projekt hinzufuegen', 'cp-community').'</summary>';
    $html .= '<form method="post" class="cpc_projects_create_form">';
    $html .= '<input type="hidden" name="cpc_projects_action" value="create_project" />';
    $html .= '<input type="hidden" name="cpc_projects_component" value="'.esc_attr($component).'" />';
    $html .= '<input type="hidden" name="cpc_projects_component_id" value="'.(int)$component_id.'" />';
    $html .= '<input type="hidden" name="cpc_projects_nonce" value="'.esc_attr(wp_create_nonce('cpc_projects_frontend_action')).'" />';
    $html .= '<input type="hidden" name="cpc_projects_redirect" value="'.esc_url(cpc_curPageURL()).'" />';
    $html .= '<div class="cpc_projects_form_grid">';
    $html .= '<label>'.esc_html__('Titel', 'cp-community').'</label>';
    $html .= '<input type="text" name="cpc_projects_title" required />';
    $html .= '<label>'.esc_html__('Beschreibung', 'cp-community').'</label>';
    $html .= '<textarea name="cpc_projects_description" rows="4"></textarea>';
    $html .= '<label>'.esc_html__('Sichtbarkeit', 'cp-community').'</label>';
    $html .= '<select name="cpc_projects_status">';
    $html .= '<option value="public">'.esc_html__('Oeffentlich', 'cp-community').'</option>';
    $html .= '<option value="members">'.esc_html__('Nur Mitglieder', 'cp-community').'</option>';
    $html .= '<option value="private">'.esc_html__('Privat', 'cp-community').'</option>';
    $html .= '</select>';
    $html .= '</div>';
    $html .= '<p><button type="submit" class="cpc_button">'.esc_html__('Projekt erstellen', 'cp-community').'</button></p>';
    $html .= '</form>';
    $html .= '</details>';

    return $html;
}

function cpc_projects_render_task_priority_label($priority) {
    $priority = (int)$priority;
    if ($priority >= 3) {
        return __('Kritisch', 'cp-community');
    }
    if ($priority === 2) {
        return __('Hoch', 'cp-community');
    }
    return __('Normal', 'cp-community');
}

function cpc_projects_get_assignable_user_labels($users) {
    $users = is_array($users) ? $users : array();
    if (empty($users)) {
        return array();
    }

    $name_counts = array();
    foreach ($users as $user) {
        $name = isset($user->display_name) ? trim((string)$user->display_name) : '';
        if ($name === '') {
            $name = __('Mitglied', 'cp-community');
        }
        if (!isset($name_counts[$name])) {
            $name_counts[$name] = 0;
        }
        $name_counts[$name]++;
    }

    $labels = array();
    foreach ($users as $user) {
        $id = !empty($user->ID) ? (int)$user->ID : 0;
        if ($id <= 0) {
            continue;
        }
        $name = isset($user->display_name) ? trim((string)$user->display_name) : '';
        if ($name === '') {
            $name = __('Mitglied', 'cp-community');
        }
        $label = $name;
        if (!empty($name_counts[$name]) && $name_counts[$name] > 1 && !empty($user->user_login)) {
            $label .= ' (@'.sanitize_text_field((string)$user->user_login).')';
        }
        $labels[$id] = $label;
    }

    return $labels;
}

function cpc_projects_render_task_panel($project_id) {
    $project_id = (int)$project_id;
    if (!$project_id || !cpc_projects_user_can_view_project($project_id)) {
        return '';
    }

    $can_manage = cpc_projects_user_can_manage_project($project_id);
    $tasks = cpc_projects_get_tasks($project_id, array('limit' => 300));
    $assignable_users = cpc_projects_get_assignable_users($project_id);
    $assignable_labels = cpc_projects_get_assignable_user_labels($assignable_users);

    $html = '';
    $task_heading_id = 'cpc-project-tasks-heading-'.(int)$project_id;
    $html .= '<section class="cpc_projects_task_panel" data-project-id="'.(int)$project_id.'" aria-labelledby="'.esc_attr($task_heading_id).'">';
    $html .= '<h3 class="cpc_projects_task_heading" id="'.esc_attr($task_heading_id).'">'.esc_html__('Aufgaben', 'cp-community').'</h3>';

    // Compact filter bar
    $html .= '<div class="cpc_projects_task_filters_bar">';
    $html .= '<input type="text" class="cpc_projects_task_filter_text" placeholder="'.esc_attr__('Aufgaben suchen', 'cp-community').'" />';
    $html .= '<select class="cpc_projects_task_filter_status">';
    $html .= '<option value="all">'.esc_html__('Status', 'cp-community').'</option>';
    $html .= '<option value="open" selected="selected">'.esc_html__('Offen', 'cp-community').'</option>';
    $html .= '<option value="done">'.esc_html__('Erledigt', 'cp-community').'</option>';
    $html .= '</select>';
    $html .= '<select class="cpc_projects_task_filter_priority">';
    $html .= '<option value="all">'.esc_html__('Dringlichkeit', 'cp-community').'</option>';
    $html .= '<option value="1">'.esc_html__('Normal', 'cp-community').'</option>';
    $html .= '<option value="2">'.esc_html__('Hoch', 'cp-community').'</option>';
    $html .= '<option value="3">'.esc_html__('Kritisch', 'cp-community').'</option>';
    $html .= '</select>';
    $html .= '<select class="cpc_projects_task_filter_overdue">';
    $html .= '<option value="0">'.esc_html__('Fälligkeit', 'cp-community').'</option>';
    $html .= '<option value="1">'.esc_html__('Frist überschritten', 'cp-community').'</option>';
    $html .= '</select>';
    $html .= '<select class="cpc_projects_task_filter_assignee">';
    $html .= '<option value="all">'.esc_html__('Verantwortliche Person', 'cp-community').'</option>';
    foreach ($assignable_labels as $uid => $label) {
        $html .= '<option value="'.(int)$uid.'">'.esc_html($label).'</option>';
    }
    $html .= '</select>';
    $html .= '</div>';

    if ($can_manage) {
        $html .= '<button type="button" class="cpc_projects_delete_completed_tasks cpc_projects_inline_link">'.esc_html__('Erledigte Aufgaben löschen', 'cp-community').'</button>';
        $html .= '<details class="cpc_projects_task_form_toggle" style="margin-bottom:12px;">';
        $html .= '<summary class="cpc_button cpc_projects_task_form_summary">'.esc_html__('+ Aufgabe hinzufügen', 'cp-community').'</summary>';
        $html .= '<form class="cpc_projects_task_form" data-project-id="'.(int)$project_id.'" style="margin-top:12px;">';
        $html .= '<div class="cpc_projects_task_form_row">';
        $html .= '<div class="cpc_projects_task_field">';
        $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Titel', 'cp-community').'</label>';
        $html .= '<input type="text" name="title" placeholder="'.esc_attr__('Aufgabentitel', 'cp-community').'" required />';
        $html .= '</div>';
        $html .= '<div class="cpc_projects_task_field">';
        $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Dringlichkeit', 'cp-community').'</label>';
        $html .= '<select name="priority">';
        $html .= '<option value="1">'.esc_html__('Normal', 'cp-community').'</option>';
        $html .= '<option value="2">'.esc_html__('Hoch', 'cp-community').'</option>';
        $html .= '<option value="3">'.esc_html__('Kritisch', 'cp-community').'</option>';
        $html .= '</select>';
        $html .= '</div>';
        $html .= '<button type="submit" class="cpc_button cpc_projects_add_task_btn">'.esc_html__('Aufgabe hinzufügen', 'cp-community').'</button>';
        $html .= '</div>';
        $html .= '<div class="cpc_projects_task_form_row cpc_projects_task_form_row_secondary">';
        $html .= '<div class="cpc_projects_task_field">';
        $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Fälligkeitsdatum', 'cp-community').'</label>';
        $html .= '<input type="datetime-local" name="deadline" aria-label="'.esc_attr__('Fälligkeitsdatum', 'cp-community').'" value="'.esc_attr(cpc_projects_get_default_deadline_datetime()).'" />';
        $html .= '</div>';
        $html .= '<div class="cpc_projects_task_field">';
        $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Verantwortliche Personen', 'cp-community').'</label>';
        $html .= '<select name="assigned_user_ids[]" multiple class="cpc_projects_task_assignees">';
        foreach ($assignable_labels as $uid => $label) {
            $html .= '<option value="'.(int)$uid.'">'.esc_html($label).'</option>';
        }
        $html .= '</select>';
        $html .= '</div>';
        $html .= '</div>';
        $html .= '<div class="cpc_projects_task_hint">'.esc_html__('Mehrere Personen können verantwortlich sein.', 'cp-community').'</div>';
        $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Beschreibung', 'cp-community').'</label>';
        $html .= '<textarea name="description" rows="2" placeholder="'.esc_attr__('Kurzbeschreibung (optional)', 'cp-community').'"></textarea>';
        if (cpc_projects_task_comment_attachments_enabled()) {
            $html .= '<div class="cpc_projects_task_file_upload">';
            $html .= '<label class="cpc_projects_task_file_label">'.esc_html__('Datei anhaengen (optional)', 'cp-community').'</label>';
            $html .= '<input type="file" name="task_attachments[]" class="cpc_projects_task_files" multiple />';
            $html .= '</div>';
        }
        $html .= '</form>';
        $html .= '</details>';
    }

    $html .= '<div class="cpc_projects_tasks_list" data-project-id="'.(int)$project_id.'">';
    if (empty($tasks)) {
        $html .= '<p class="cpc_projects_no_tasks">'.esc_html__('Noch keine Aufgaben vorhanden.', 'cp-community').'</p>';
    } else {
        $html .= '<div class="cpc_projects_tasks_items">';
        foreach ($tasks as $task) {
            $is_done = ((string)$task->status === 'done');
            $item_class = 'cpc_projects_task_item'.($is_done ? ' is-done' : '');
            $task_title_attr = strtolower(wp_strip_all_tags((string)$task->title));
            $task_assigned_csv = implode(',', array_map('intval', cpc_projects_get_task_assigned_user_ids($task)));
            $deadline_ts = !empty($task->deadline) ? (int)strtotime((string)$task->deadline) : 0;
            $is_overdue = ($deadline_ts > 0 && !$is_done && $deadline_ts < current_time('timestamp', 1)) ? '1' : '0';
            $html .= '<article id="cpc-project-task-'.(int)$task->id.'" class="'.esc_attr($item_class).'" data-task-id="'.(int)$task->id.'" data-task-status="'.esc_attr($is_done ? 'done' : 'open').'" data-task-title="'.esc_attr($task_title_attr).'" data-task-priority="'.(int)$task->priority.'" data-task-assigned="'.esc_attr($task_assigned_csv).'" data-task-overdue="'.esc_attr($is_overdue).'">';
            $html .= '<header class="cpc_projects_task_item_header"><div class="cpc_projects_task_item_primary">';
            if ($can_manage) {
                $html .= '<button type="button" class="cpc_projects_task_toggle cpc_projects_inline_link" data-task-id="'.(int)$task->id.'" data-next-status="'.esc_attr($is_done ? 'open' : 'done').'">'.esc_html($is_done ? __('Als offen markieren', 'cp-community') : __('Als erledigt markieren', 'cp-community')).'</button>';
            } else {
                $html .= '<span class="cpc_projects_task_completion_state">'.esc_html($is_done ? __('Erledigt', 'cp-community') : __('Offen', 'cp-community')).'</span>';
            }
            $html .= '<h4 class="cpc_projects_task_title">'.esc_html($task->title).'</h4></div>';
            $html .= '<div class="cpc_projects_task_item_badges">';
            $html .= '<span class="cpc_projects_task_priority priority-'.(int)$task->priority.'">'.esc_html(cpc_projects_render_task_priority_label($task->priority)).'</span>';
            if ($can_manage) {
                $html .= '<span class="cpc_projects_task_status status-'.esc_attr($is_done ? 'done' : 'open').'">'.esc_html($is_done ? __('Erledigt', 'cp-community') : __('Offen', 'cp-community')).'</span>';
            }
            $html .= '</div></header>';

            $task_meta_bits = array();
            if (!empty($task->deadline)) {
                $deadline_ts_meta = (int)strtotime((string)$task->deadline);
                $now_ts_meta = current_time('timestamp', 1);
                $deadline_date_str = wp_date(get_option('date_format').' '.get_option('time_format'), $deadline_ts_meta);
                if ($deadline_ts_meta > $now_ts_meta && !$is_done) {
                    $countdown_str = sprintf(__('(%s verbleibend)', 'cp-community'), human_time_diff($now_ts_meta, $deadline_ts_meta));
                } elseif ($deadline_ts_meta <= $now_ts_meta && !$is_done) {
                    $countdown_str = __('(überfällig)', 'cp-community');
                } else {
                    $countdown_str = '';
                }
                $task_meta_bits[] = sprintf(__('Fällig am %s', 'cp-community'), $deadline_date_str.(($countdown_str !== '') ? ' '.$countdown_str : ''));
            }
            $task_assigned_ids = cpc_projects_get_task_assigned_user_ids($task);
            if (!empty($task_assigned_ids)) {
                $assigned_names = array();
                foreach ($task_assigned_ids as $assigned_id) {
                    $u = get_user_by('id', (int)$assigned_id);
                    if ($u) {
                        $assigned_names[] = $u->display_name;
                    }
                }
                if (!empty($assigned_names)) {
                    $task_meta_bits[] = sprintf(__('Zuständig: %s', 'cp-community'), implode(', ', $assigned_names));
                }
            }
            if (!empty($task_meta_bits)) {
                $html .= '<ul class="cpc_projects_task_meta">';
                foreach ($task_meta_bits as $task_meta_bit) {
                    $html .= '<li>'.esc_html($task_meta_bit).'</li>';
                }
                $html .= '</ul>';
            }

            if (!empty($task->description)) {
                $html .= '<div class="cpc_projects_task_description">'.nl2br(esc_html((string)$task->description)).'</div>';
            }
            if ($can_manage) {
                $deadline_value = '';
                if (!empty($task->deadline)) {
                    $deadline_value = wp_date('Y-m-d\\TH:i', strtotime((string)$task->deadline));
                }

                $html .= '<div class="cpc_projects_task_actions">';
                $html .= '<button type="button" class="cpc_projects_task_delete cpc_projects_inline_link" data-task-id="'.(int)$task->id.'">'.esc_html__('Loeschen', 'cp-community').'</button>';
                $html .= '<button type="button" class="cpc_projects_task_edit_toggle cpc_projects_inline_link" data-task-id="'.(int)$task->id.'">'.esc_html__('Bearbeiten', 'cp-community').'</button>';
                $html .= '<button type="button" class="cpc_projects_task_details_toggle cpc_projects_inline_link" data-task-id="'.(int)$task->id.'">'.esc_html__('Details', 'cp-community').'</button>';
                $html .= '</div>';

                $html .= '<form class="cpc_projects_task_edit_form" data-project-id="'.(int)$project_id.'" data-task-id="'.(int)$task->id.'" style="display:none">';
                $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Titel', 'cp-community').'</label>';
                $html .= '<input type="text" name="title" value="'.esc_attr((string)$task->title).'" required />';
                $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Dringlichkeit', 'cp-community').'</label>';
                $html .= '<select name="priority">';
                $html .= '<option value="1" '.selected((int)$task->priority, 1, false).'>'.esc_html__('Normal', 'cp-community').'</option>';
                $html .= '<option value="2" '.selected((int)$task->priority, 2, false).'>'.esc_html__('Hoch', 'cp-community').'</option>';
                $html .= '<option value="3" '.selected((int)$task->priority, 3, false).'>'.esc_html__('Kritisch', 'cp-community').'</option>';
                $html .= '</select>';
                $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Fälligkeitsdatum', 'cp-community').'</label>';
                $html .= '<input type="datetime-local" name="deadline" value="'.esc_attr($deadline_value).'" />';
                $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Verantwortliche Personen', 'cp-community').'</label>';
                $html .= '<select name="assigned_user_ids[]" multiple class="cpc_projects_task_assignees">';
                foreach ($assignable_labels as $uid => $label) {
                    $is_selected = in_array((int)$uid, $task_assigned_ids, true);
                    $html .= '<option value="'.(int)$uid.'" '.selected($is_selected, true, false).'>'.esc_html($label).'</option>';
                }
                $html .= '</select>';
                $html .= '<div class="cpc_projects_task_hint">'.esc_html__('Mehrere Personen können verantwortlich sein.', 'cp-community').'</div>';
                $html .= '<label class="cpc_projects_task_field_label">'.esc_html__('Beschreibung', 'cp-community').'</label>';
                $html .= '<textarea name="description" rows="2">'.esc_textarea((string)$task->description).'</textarea>';
                if (cpc_projects_task_comment_attachments_enabled()) {
                    $html .= '<div class="cpc_projects_task_file_upload">';
                    $html .= '<label class="cpc_projects_task_file_label">'.esc_html__('Weitere Datei anhaengen (optional)', 'cp-community').'</label>';
                    $html .= '<input type="file" name="task_attachments[]" class="cpc_projects_task_files" multiple />';
                    $html .= '</div>';
                }
                $html .= '<button type="submit" class="cpc_projects_inline_link">'.esc_html__('Speichern', 'cp-community').'</button>';
                $html .= '</form>';
            }

            $comments = cpc_projects_get_task_comments($project_id, (int)$task->id, array('limit' => 30));

            $task_creator = get_user_by('id', (int)$task->user_id);
            $task_completer = !empty($task->completed_by) ? get_user_by('id', (int)$task->completed_by) : false;
            $task_events = cpc_projects_get_task_events($project_id, (int)$task->id, 20);

            if (!$can_manage) {
                $html .= '<div class="cpc_projects_task_actions">';
                $html .= '<button type="button" class="cpc_projects_task_details_toggle cpc_projects_inline_link" data-task-id="'.(int)$task->id.'">'.esc_html__('Details', 'cp-community').'</button>';
                $html .= '</div>';
            }
            $html .= '<div class="cpc_projects_task_details" data-task-id="'.(int)$task->id.'" style="display:none">';
            $html .= '<div class="cpc_projects_task_details_meta">';
            $html .= '<div><strong>'.esc_html__('Erstellt', 'cp-community').':</strong> '.esc_html(wp_date(get_option('date_format').' '.get_option('time_format'), strtotime((string)$task->date_added))).'</div>';
            $html .= '<div><strong>'.esc_html__('Zuletzt geaendert', 'cp-community').':</strong> '.esc_html(wp_date(get_option('date_format').' '.get_option('time_format'), strtotime((string)$task->date_updated))).'</div>';
            if ($task_creator) {
                $html .= '<div><strong>'.esc_html__('Ersteller', 'cp-community').':</strong> '.esc_html($task_creator->display_name).'</div>';
            }
            if ($task_completer) {
                $html .= '<div><strong>'.esc_html__('Abgeschlossen von', 'cp-community').':</strong> '.esc_html($task_completer->display_name).'</div>';
            }
            if (!empty($task_assigned_ids)) {
                $html .= '<div class="cpc_projects_task_assignee_avatars"><strong>'.esc_html__('Zugewiesen an', 'cp-community').':</strong>';
                foreach ($task_assigned_ids as $aid) {
                    $ua = get_user_by('id', (int)$aid);
                    if ($ua) {
                        $html .= '<span class="cpc_projects_task_assignee_chip">'.get_avatar($aid, 24).'<span>'.esc_html($ua->display_name).'</span></span>';
                    }
                }
                $html .= '</div>';
            }
            $html .= '<div><strong>'.esc_html__('Kommentare', 'cp-community').':</strong> '.(int)count($comments).'</div>';
            $html .= '</div>';

            $task_direct_attachments = cpc_projects_get_task_attachment_ids((int)$task->id);
            if (!empty($task_direct_attachments)) {
                $html .= '<div class="cpc_projects_task_direct_attachments">';
                $html .= '<h6>'.esc_html__('Dateianhaenge', 'cp-community').'</h6>';
                foreach ($task_direct_attachments as $att_id) {
                    $att_url  = wp_get_attachment_url($att_id);
                    if (!$att_url) { continue; }
                    $att_name = get_the_title($att_id);
                    if ($att_name === '') { $att_name = basename($att_url); }
                    $html .= '<div class="cpc_projects_task_direct_attachment_item">';
                    $html .= '<a class="cpc_projects_task_comment_attachment" href="'.esc_url($att_url).'" target="_blank" rel="noopener">'.esc_html($att_name).'</a>';
                    if ($can_manage) {
                        $html .= ' <button type="button" class="cpc_projects_task_direct_attachment_delete cpc_projects_inline_link" data-attachment-id="'.(int)$att_id.'">'.esc_html__('Loeschen', 'cp-community').'</button>';
                    }
                    $html .= '</div>';
                }
                $html .= '</div>';
            }

            if (!empty($task_events)) {
                $html .= '<div class="cpc_projects_task_event_history">';
                $html .= '<h6>'.esc_html__('Verlauf', 'cp-community').'</h6>';
                $html .= '<ul>';
                foreach ($task_events as $event) {
                    $event_author = $event->comment_author ? $event->comment_author : __('Mitglied', 'cp-community');
                    $event_time = sprintf(__('vor %s', 'cp-community'), human_time_diff(strtotime($event->comment_date_gmt), current_time('timestamp', 1)));
                    $html .= '<li><span class="cpc_projects_task_event_meta"><strong>'.esc_html($event_author).'</strong> - '.esc_html($event_time).'</span> '.esc_html(wp_strip_all_tags((string)$event->comment_content)).'</li>';
                }
                $html .= '</ul>';
                $html .= '</div>';
            }
            $html .= '</div>';

            $can_comment = is_user_logged_in() && cpc_projects_user_can_view_project($project_id);
            if (!empty($comments) || $can_comment) {
                $html .= '<div class="cpc_projects_task_comments" data-task-id="'.(int)$task->id.'">';
                $html .= '<h5 class="cpc_projects_discussion_heading">'.esc_html__('Kommentare zur Aufgabe', 'cp-community').'</h5>';
                if (!empty($comments)) {
                    $html .= '<ul class="cpc_projects_task_comment_list">';
                    foreach ($comments as $comment) {
                        $author_name = $comment->comment_author ? $comment->comment_author : __('Mitglied', 'cp-community');
                        $time = sprintf(__('vor %s', 'cp-community'), human_time_diff(strtotime($comment->comment_date_gmt), current_time('timestamp', 1)));
                        $html .= '<li class="cpc_projects_task_comment_item">';
                        $html .= '<div class="cpc_projects_task_comment_layout">';
                        $html .= '<div class="cpc_projects_task_comment_avatar">'.get_avatar((int)$comment->user_id, 34).'</div>';
                        $html .= '<div class="cpc_projects_task_comment_content">';
                        $current_uid_comment = get_current_user_id();
                        $can_delete_comment  = $can_manage || ((int)$comment->user_id === $current_uid_comment && $current_uid_comment > 0);
                        $html .= '<div class="cpc_projects_task_comment_meta">';
                        $html .= '<span><strong>'.esc_html($author_name).'</strong> <span>'.esc_html($time).'</span></span>';
                        if ($can_delete_comment) {
                            $html .= '<button type="button" class="cpc_projects_comment_delete cpc_projects_inline_link" data-comment-id="'.(int)$comment->comment_ID.'">'.esc_html__('Loeschen', 'cp-community').'</button>';
                        }
                        $html .= '</div>';
                        $html .= '<div class="cpc_projects_task_comment_text">'.esc_html(wp_strip_all_tags((string)$comment->comment_content)).'</div>';

                        $attachment_ids = cpc_projects_get_comment_attachment_ids((int)$comment->comment_ID);
                        if (!empty($attachment_ids)) {
                            $html .= '<div class="cpc_projects_task_comment_attachments">';
                            foreach ($attachment_ids as $attachment_id) {
                                $file_url = wp_get_attachment_url($attachment_id);
                                if (!$file_url) {
                                    continue;
                                }
                                $file_name = get_the_title($attachment_id);
                                if ($file_name === '') {
                                    $file_name = basename((string)$file_url);
                                }
                                $html .= '<a class="cpc_projects_task_comment_attachment" href="'.esc_url($file_url).'" target="_blank" rel="noopener">'.esc_html($file_name).'</a>';
                                if (cpc_projects_user_can_delete_comment_attachment($attachment_id, get_current_user_id())) {
                                    $html .= '<button type="button" class="cpc_projects_comment_attachment_delete cpc_projects_inline_link" data-attachment-id="'.(int)$attachment_id.'">'.esc_html__('Datei loeschen', 'cp-community').'</button>';
                                }
                            }
                            $html .= '</div>';
                        }

                        $html .= '</div>';
                        $html .= '</div>';
                        $html .= '</li>';
                    }
                    $html .= '</ul>';
                }

                if ($can_comment) {
                    $html .= '<form method="post" action="" class="cpc_projects_task_comment_form" data-project-id="'.(int)$project_id.'" data-task-id="'.(int)$task->id.'">';
                    $html .= '<textarea name="comment" rows="2" maxlength="1500" placeholder="'.esc_attr__('Kommentar schreiben...', 'cp-community').'" required></textarea>';
                    if (cpc_projects_task_comment_attachments_enabled()) {
                        $html .= '<input type="file" name="attachments[]" class="cpc_projects_task_comment_files" multiple />';
                    }
                    $html .= '<button type="submit" class="cpc_projects_inline_link">'.esc_html__('Kommentieren', 'cp-community').'</button>';
                    $html .= '</form>';
                }
                $html .= '</div>';
            }

            $html .= '</article>';
        }
        $html .= '</div>';
        $html .= '<p class="cpc_projects_no_tasks cpc_projects_no_tasks_filtered" style="display:none">'.esc_html__('Keine passenden Tasks gefunden.', 'cp-community').'</p>';
    }
    $html .= '</div>';
    $html .= '</section>';

    return $html;
}

function cpc_projects_render_project_progress($project_id, $stats = null) {
    if (!is_array($stats)) {
        $stats = cpc_projects_get_task_progress($project_id);
    }
    if ((int)$stats['total'] <= 0) {
        return '';
    }

    $html = '';
    $html .= '<div class="cpc_projects_progress">';
    $html .= '<div class="cpc_projects_progress_bar">';
    $html .= '<span class="cpc_projects_progress_fill" style="width:'.(int)$stats['progress'].'%"></span>';
    $html .= '</div>';
    $html .= '<div class="cpc_projects_progress_meta">';
    $html .= sprintf(
        esc_html__('%1$s Aufgaben, %2$s%% erledigt (%3$s offen)', 'cp-community'),
        (int)$stats['total'],
        (int)$stats['progress'],
        (int)$stats['remaining']
    );
    $html .= '</div>';
    $html .= '</div>';

    return $html;
}

function cpc_projects_render_project_next_tasks($project_id, $stats, $tasks) {
    $html = '<section class="cpc_projects_next_tasks">';
    $html .= '<h5>'.esc_html__('Nächste Schritte', 'cp-community').'</h5>';

    if ((int)$stats['total'] === 0) {
        $html .= '<p>'.esc_html__('Für dieses Projekt sind noch keine Aufgaben geplant.', 'cp-community').'</p>';
    } elseif ((int)$stats['remaining'] === 0) {
        $html .= '<p>'.esc_html__('Alle Aufgaben sind erledigt.', 'cp-community').'</p>';
    } elseif (empty($tasks)) {
        $html .= '<p>'.esc_html__('Die offenen Aufgaben konnten nicht geladen werden.', 'cp-community').'</p>';
    } else {
        $html .= '<ul class="cpc_projects_next_tasks_list">';
        foreach ($tasks as $task) {
            $task_url = cpc_projects_get_task_section_url($project_id, (int)$task->id);
            $html .= '<li class="cpc_projects_next_task">';
            if ($task_url !== '') {
                $html .= '<a class="cpc_projects_next_task_title" href="'.esc_url($task_url).'">'.esc_html($task->title).'</a>';
            } else {
                $html .= '<span class="cpc_projects_next_task_title">'.esc_html($task->title).'</span>';
            }

            $details = array();
            if (!empty($task->deadline)) {
                $deadline_ts = strtotime((string)$task->deadline);
                if ($deadline_ts) {
                    $deadline_label = wp_date(get_option('date_format'), $deadline_ts);
                    $is_overdue = $deadline_ts < current_time('timestamp', true);
                    $details[] = $is_overdue
                        ? sprintf(__('Überfällig seit %s', 'cp-community'), $deadline_label)
                        : sprintf(__('Fällig am %s', 'cp-community'), $deadline_label);
                }
            }

            $assigned_names = array();
            foreach (cpc_projects_get_task_assigned_user_ids($task) as $assigned_id) {
                $assigned_user = get_user_by('id', (int)$assigned_id);
                if ($assigned_user) {
                    $assigned_names[] = $assigned_user->display_name;
                }
            }
            $details[] = !empty($assigned_names)
                ? sprintf(__('Zuständig: %s', 'cp-community'), implode(', ', $assigned_names))
                : __('Noch niemand zuständig', 'cp-community');

            $html .= '<span class="cpc_projects_next_task_meta">'.esc_html(implode(' · ', $details)).'</span>';
            $html .= '<span class="cpc_projects_next_task_priority priority-'.(int)$task->priority.'">'.esc_html(cpc_projects_render_task_priority_label($task->priority)).'</span>';
            $html .= '</li>';
        }
        $html .= '</ul>';

        $more_tasks = (int)$stats['remaining'] - count($tasks);
        if ($more_tasks > 0) {
            $html .= '<p class="cpc_projects_next_tasks_more">'.sprintf(
                esc_html__('Und %d weitere offene Aufgaben.', 'cp-community'),
                $more_tasks
            ).'</p>';
        }
    }

    $html .= '</section>';
    return $html;
}

function cpc_projects_render_project_owner_line($project) {
    $project = get_post($project);
    if (!$project) {
        return '';
    }

    $author_id = (int)$project->post_author;
    $author = $author_id > 0 ? get_user_by('id', $author_id) : false;
    $author_name = $author ? $author->display_name : __('Mitglied', 'cp-community');
    $author_url = $author_id > 0 && function_exists('cpc_members_get_profile_url') ? cpc_members_get_profile_url($author_id) : '';
    if ($author_url === '' && $author_id > 0) {
        $author_url = get_author_posts_url($author_id);
    }

    $line = '';
    $line .= '<div class="cpc_projects_card_owner">';
    $line .= '<span class="cpc_projects_card_owner_label">'.esc_html__('Angelegt von', 'cp-community').'</span>';
    if ($author_url !== '') {
        $line .= '<a class="cpc_projects_card_owner_link" href="'.esc_url($author_url).'">'.get_avatar($author_id, 24).'<span>'.esc_html($author_name).'</span></a>';
    } else {
        $line .= '<span>'.esc_html($author_name).'</span>';
    }

    $component = cpc_projects_get_component($project->ID);
    $component_id = cpc_projects_get_component_id($project->ID);
    if ($component === 'groups' && $component_id > 0) {
        $group = get_post($component_id);
        if ($group && $group->post_type === 'cpc_group') {
            $line .= '<span class="cpc_projects_card_context_label">'.esc_html__('Gruppe:', 'cp-community').'</span>';
            $group_link = function_exists('cpc_get_group_link') ? cpc_get_group_link($group->ID) : '';
            if ($group_link !== '') {
                $line .= '<a class="cpc_projects_card_group_link" href="'.esc_url($group_link).'">'.esc_html($group->post_title).'</a>';
            } else {
                $line .= '<span>'.esc_html($group->post_title).'</span>';
            }
        }
    }

    $line .= '</div>';

    return $line;
}

function cpc_projects_render_project_card($project, $args = array()) {
    $project = get_post($project);
    if (!$project || $project->post_type !== 'cpc_project') {
        return '';
    }

    $args = wp_parse_args($args, array(
        'context' => 'profile',
        'show_progress' => true,
        'show_status' => false,
        'show_tasks' => false,
        'show_next_tasks' => false,
    ));

    $project_id = (int)$project->ID;
    $project_url = cpc_projects_get_project_url($project_id);
    $excerpt = wp_trim_words(wp_strip_all_tags((string)$project->post_content), 24);
    $status = cpc_projects_get_status($project_id);
    $progress_stats = $args['show_progress'] || $args['show_next_tasks']
        ? cpc_projects_get_task_progress($project_id)
        : null;
    $open_tasks = !empty($args['show_next_tasks']) && (int)$progress_stats['remaining'] > 0
        ? cpc_projects_get_tasks($project_id, array('status' => 'open', 'limit' => 3))
        : array();
    $status_labels = array(
        'public' => __('Oeffentlich', 'cp-community'),
        'members' => __('Nur Mitglieder', 'cp-community'),
        'private' => __('Privat', 'cp-community'),
    );
    $context_class = sanitize_html_class((string)$args['context']);

    $html = '<article class="cpc_projects_card cpc_projects_card_'.$context_class.'">';
    $html .= '<header class="cpc_projects_card_header">';
    $html .= '<h4 class="cpc_projects_card_title"><a href="'.esc_url($project_url).'">'.esc_html($project->post_title).'</a></h4>';
    if (!empty($args['show_status']) && isset($status_labels[$status])) {
        $html .= '<span class="cpc_projects_card_status cpc_projects_card_status_'.esc_attr($status).'">'.esc_html($status_labels[$status]).'</span>';
    }
    $html .= '</header>';

    if (!empty($args['show_progress'])) {
        $progress = cpc_projects_render_project_progress($project_id, $progress_stats);
        if ($progress !== '') {
            $html .= '<div class="cpc_projects_card_progress">'.$progress.'</div>';
        }
    }
    if (!empty($args['show_next_tasks'])) {
        $html .= cpc_projects_render_project_next_tasks($project_id, $progress_stats, $open_tasks);
    }
    if ($excerpt !== '') {
        $html .= '<p class="cpc_projects_card_excerpt">'.esc_html($excerpt).'</p>';
    }
    $html .= '<div class="cpc_projects_card_footer">';
    $html .= cpc_projects_render_project_owner_line($project);
    if (!empty($args['show_next_tasks'])) {
        $action_url = !empty($open_tasks)
            ? cpc_projects_get_task_section_url($project_id, (int)$open_tasks[0]->id)
            : cpc_projects_get_task_section_url($project_id);
        $action_label = __('Aufgaben ansehen', 'cp-community');
    } else {
        $action_url = $project_url;
        $action_label = __('Projekt ansehen', 'cp-community');
    }
    $html .= '<a class="cpc_projects_card_action" href="'.esc_url($action_url).'">'.esc_html($action_label).'</a>';
    $html .= '</div>';
    if (!empty($args['show_tasks'])) {
        $html .= cpc_projects_render_task_panel($project_id);
    }
    $html .= '</article>';

    return $html;
}

function cpc_projects_render_profile_summary($projects, $user_id) {
    $user = get_user_by('id', (int)$user_id);
    $name = $user ? $user->display_name : __('Mitglied', 'cp-community');

    $total = is_array($projects) ? count($projects) : 0;
    $project_count = sprintf(
        _n('%s Projekt', '%s Projekte', $total, 'cp-community'),
        number_format_i18n($total)
    );

    return '<div class="cpc_projects_profile_summary">'
        .'<h3>'.esc_html__('Projektübersicht', 'cp-community').'</h3>'
        .'<p><strong>'.esc_html($project_count).'</strong> '.sprintf(esc_html__('für %s', 'cp-community'), esc_html($name)).'</p>'
        .'<p class="cpc_projects_profile_summary_hint">'.esc_html__('Fortschritt, offene Aufgaben und Zuständigkeiten auf einen Blick.', 'cp-community').'</p>'
        .'</div>';
}

function cpc_projects_render_projects_list($projects, $args = array()) {
    $args = wp_parse_args($args, array(
        'show_tasks'     => true,
        'page'           => 1,
        'per_page'       => 10,
        'pagination_url' => '',
        'page_query_arg' => 'cpc_paged',
        'context'        => 'profile',
    ));

    if (empty($projects)) {
        return '<p id="message" class="info">'.esc_html__('Derzeit wurden keine Projekte gefunden.', 'cp-community').'</p>';
    }

    $page        = max(1, (int)$args['page']);
    $per_page    = max(1, (int)$args['per_page']);
    $total       = count($projects);
    $total_pages = (int)ceil($total / $per_page);
    $offset      = ($page - 1) * $per_page;
    $page_projs  = array_slice($projects, $offset, $per_page);

    $context = sanitize_html_class((string)$args['context']);
    $html = '<div class="cpc_projects_cards cpc_projects_cards_'.$context.'">';

    foreach ($page_projs as $project) {
        $html .= cpc_projects_render_project_card($project, array(
            'context' => $context,
            'show_progress' => true,
            'show_tasks' => !empty($args['show_tasks']),
            'show_next_tasks' => in_array($context, array('profile', 'group'), true),
        ));
    }

    $html .= '</div>';

    if ($total_pages > 1) {
        $base_url = $args['pagination_url'] ? $args['pagination_url'] : cpc_curPageURL();
        $html .= '<nav class="cpc_projects_pagination">';
        for ($i = 1; $i <= $total_pages; $i++) {
            $page_url   = add_query_arg(sanitize_key($args['page_query_arg']), $i, $base_url);
            $active_cls = ($i === $page) ? ' is-active' : '';
            $html .= '<a class="cpc_projects_page_link'.esc_attr($active_cls).'" href="'.esc_url($page_url).'">'.(int)$i.'</a>';
        }
        $html .= '</nav>';
    }

    return $html;
}

function cpc_projects_render_profile_tab_content($html, $active_tab, $user_id, $shortcode_atts) {
    if ($active_tab !== 'projects' || !cpc_projects_is_enabled()) {
        return $html;
    }

    $user_id = (int)$user_id;
    if (!$user_id) {
        return '<p>'.esc_html__('Benutzer nicht gefunden.', 'cp-community').'</p>';
    }

    $sections = cpc_projects_get_profile_project_sections($user_id, array(
        'posts_per_page' => 120,
        'viewer_id' => get_current_user_id(),
    ));
    $projects = array_merge($sections['personal'], $sections['groups'], $sections['participating']);

    $html = '';
    $html .= cpc_projects_render_notice_html();
    $html .= '<div class="cpc_projects_profile_tab">';
    $html .= cpc_projects_render_profile_summary($projects, $user_id);
    if (cpc_projects_show_profile_create_form()) {
        $html .= cpc_projects_render_create_form('members', $user_id);
    }
    $tab_url = add_query_arg('tab', 'projects', remove_query_arg(array(
        'cpc_projects_personal_page',
        'cpc_projects_groups_page',
        'cpc_projects_participating_page',
    ), cpc_curPageURL()));
    $section_config = array(
        'personal' => array(__('Eigene Projekte', 'cp-community'), 'cpc_projects_personal_page'),
        'groups' => array(__('Gruppenprojekte', 'cp-community'), 'cpc_projects_groups_page'),
        'participating' => array(__('Projekte, an denen du mitarbeitest', 'cp-community'), 'cpc_projects_participating_page'),
    );
    foreach ($section_config as $section_key => $config) {
        if (empty($sections[$section_key])) {
            continue;
        }
        $page_arg = $config[1];
        $page = isset($_GET[$page_arg]) ? max(1, (int)$_GET[$page_arg]) : 1;
        $html .= '<section class="cpc_projects_profile_section cpc_projects_profile_section_'.$section_key.'">';
        $html .= '<h3 class="cpc_projects_profile_section_title">'.esc_html($config[0]).'</h3>';
        $html .= cpc_projects_render_projects_list($sections[$section_key], array(
            'show_tasks' => false,
            'page' => $page,
            'per_page' => 10,
            'pagination_url' => $tab_url,
            'page_query_arg' => $page_arg,
            'context' => 'profile',
        ));
        $html .= '</section>';
    }
    if (empty($projects)) {
        $html .= '<p class="cpc_projects_empty">'.esc_html__('Derzeit wurden keine Projekte gefunden.', 'cp-community').'</p>';
    }

    if (get_current_user_id() === $user_id) {
        $notify_task    = get_user_meta($user_id, 'cpc_projects_notify_task',    true);
        $notify_comment = get_user_meta($user_id, 'cpc_projects_notify_comment', true);
        $notify_task    = ($notify_task    === '') ? 1 : (int)$notify_task;
        $notify_comment = ($notify_comment === '') ? 1 : (int)$notify_comment;

        $html .= '<div class="cpc_projects_notification_prefs">';
        $html .= '<h5>'.esc_html__('E-Mail-Benachrichtigungen', 'cp-community').'</h5>';
        $html .= '<form class="cpc_projects_notification_prefs_form">';
        $html .= '<div class="cpc_projects_prefs_notice" style="display:none"></div>';
        $html .= '<label class="cpc_projects_pref_label"><input type="checkbox" name="notify_task" value="1" '.checked($notify_task, 1, false).' /> '.esc_html__('Bei neuer Aufgabe benachrichtigen', 'cp-community').'</label>';
        $html .= '<label class="cpc_projects_pref_label"><input type="checkbox" name="notify_comment" value="1" '.checked($notify_comment, 1, false).' /> '.esc_html__('Bei neuem Kommentar benachrichtigen', 'cp-community').'</label>';
        $html .= '<p><button type="submit" class="cpc_button">'.esc_html__('Einstellungen speichern', 'cp-community').'</button></p>';
        $html .= '</form>';
        $html .= '</div>';
    }

    $html .= '</div>';

    return $html;
}
add_filter('cpc_profile_tab_content', 'cpc_projects_render_profile_tab_content', 20, 4);

function cpc_projects_render_group_tab_content($html, $group_id, $shortcode_atts) {
    if (!cpc_projects_is_enabled()) {
        return $html;
    }

    $group_id = (int)$group_id;
    if (!$group_id) {
        return '<p>'.esc_html__('Gruppe nicht gefunden.', 'cp-community').'</p>';
    }

    if (function_exists('cpc_can_view_group') && !cpc_can_view_group(get_current_user_id(), $group_id)) {
        return '<p>'.esc_html__('Keine Berechtigung.', 'cp-community').'</p>';
    }

    // — Einzelprojekt-Detailansicht —
    $single_project_id = isset($_GET['cpc_project_id']) ? (int)$_GET['cpc_project_id'] : 0;
    if ($single_project_id > 0) {
        // Sicherheitscheck: Projekt muss wirklich zu dieser Gruppe gehoeren
        $component    = cpc_projects_get_component($single_project_id);
        $component_id = cpc_projects_get_component_id($single_project_id);
        if ($component === 'groups' && $component_id === $group_id) {
            $back_url = add_query_arg(
                'tab', 'projects',
                remove_query_arg(array('cpc_project_id', 'cpc_paged'), function_exists('cpc_get_group_link') ? cpc_get_group_link($group_id) : cpc_curPageURL())
            );
            $html = '';
            $html .= cpc_projects_render_notice_html();
            $html .= '<div class="cpc_projects_group_tab">';
            $html .= cpc_projects_render_single_project_html($single_project_id, array('back_url' => $back_url));
            $html .= '</div>';
            return $html;
        }
    }

    // — Projektliste —
    $projects = cpc_projects_get_projects(array(
        'component' => 'groups',
        'component_id' => $group_id,
        'posts_per_page' => 120,
    ));

    $html = '';
    $html .= cpc_projects_render_notice_html();
    $html .= '<div class="cpc_projects_group_tab">';
    $html .= '<h3>'.esc_html__('Gruppen-Projekte', 'cp-community').'</h3>';
    $html .= cpc_projects_render_create_form('groups', $group_id);
    $paged_g   = isset($_GET['cpc_paged']) ? max(1, (int)$_GET['cpc_paged']) : 1;
    $tab_url_g = add_query_arg('tab', 'projects', remove_query_arg(array('cpc_paged', 'cpc_project_id'), function_exists('cpc_get_group_link') ? cpc_get_group_link($group_id) : cpc_curPageURL()));
    $html .= cpc_projects_render_projects_list($projects, array(
        'show_tasks'     => false,
        'page'           => $paged_g,
        'per_page'       => 10,
        'pagination_url' => $tab_url_g,
        'context'        => 'group',
    ));
    $html .= '</div>';

    return $html;
}

function cpc_projects_directory_shortcode($atts) {
    $values = cpc_get_shortcode_options('cpc_projects_directory');
    $atts = shortcode_atts(array(
        'per_page' => cpc_get_shortcode_value($values, 'cpc_projects_directory-per_page', cpc_projects_get_directory_items_per_page()),
        'styles' => true,
        'before' => '',
        'after' => '',
    ), $atts, 'cpc-projects-directory');

    $page = isset($_GET['cpc_projects_page']) ? max(1, (int)$_GET['cpc_projects_page']) : 1;
    $per_page = max(6, min(60, (int)$atts['per_page']));
    $search = isset($_GET['cpc_projects_q']) ? sanitize_text_field(wp_unslash($_GET['cpc_projects_q'])) : '';

    $html = '<div class="cpc_projects_directory">';
    $html .= '<div class="cpc_projects_directory_header">';
    $html .= '<h3 class="cpc_projects_directory_title">'.esc_html(cpc_projects_get_directory_title()).'</h3>';
    $html .= cpc_projects_render_directory_filters($search);
    $html .= '</div>';

    $results = cpc_projects_directory_get_results($search, $page, $per_page);

    if (empty($results['items'])) {
        $html .= '<p>'.esc_html__('Keine Projekte gefunden.', 'cp-community').'</p>';
    } else {
        $html .= cpc_projects_render_directory_list($results['items']);
        if ($results['has_more'] || $page > 1) {
            $html .= cpc_projects_render_directory_pagination($results, $page, $per_page, $search);
        }
    }

    $html .= '</div>';

    if ($html && function_exists('cpc_wrap_shortcode_styles')) {
        $html = apply_filters('cpc_wrap_shortcode_styles_filter', $html, 'cpc_projects_directory', $atts['before'], $atts['after'], $atts['styles'], $values);
    }

    return $html;
}
add_shortcode('cpc-projects-directory', 'cpc_projects_directory_shortcode');
add_shortcode('cpc-project-directory', 'cpc_projects_directory_shortcode');

function cpc_projects_directory_get_results($search = '', $page = 1, $per_page = 12) {
    $offset = max(0, ($page - 1) * $per_page);

    $args = array(
        'posts_per_page' => -1,
        'orderby' => 'date',
        'order' => 'DESC',
    );

    if ($search !== '') {
        $args['s'] = $search;
    }

    $visible_projects = cpc_projects_get_projects($args);
    if (empty($visible_projects)) {
        return array('items' => array(), 'has_more' => false);
    }

    return array(
        'items' => array_slice($visible_projects, $offset, $per_page),
        'has_more' => count($visible_projects) > $offset + $per_page,
    );
}

function cpc_projects_render_directory_filters($search = '') {
    $base_url = cpc_projects_directory_get_base_url();
    $html = '<form method="get" action="'.esc_url($base_url).'" class="cpc_projects_directory_filters">';
    $html .= '<input type="search" name="cpc_projects_q" value="'.esc_attr($search).'" placeholder="'.esc_attr__('Titel suchen...', 'cp-community').'" />';
    $html .= '<button type="submit" class="cpc_button">'.esc_html__('Suchen', 'cp-community').'</button>';
    $html .= '</form>';
    return $html;
}

function cpc_projects_render_directory_list($projects) {
    if (empty($projects)) {
        return '';
    }

    $html = '<div id="cpc_projects_directory_list" class="cpc_projects_cards cpc_projects_cards_directory">';
    foreach ($projects as $project) {
        $html .= cpc_projects_render_project_card($project, array(
            'context' => 'directory',
            'show_progress' => true,
            'show_status' => true,
        ));
    }
    $html .= '</div>';

    return $html;
}

function cpc_projects_render_directory_pagination($results, $page, $per_page, $search = '') {
    $base_url = cpc_projects_directory_get_base_url();
    if ($search !== '') {
        $base_url = add_query_arg('cpc_projects_q', urlencode($search), $base_url);
    }

    $html = '<div class="cpc_projects_directory_pagination">';
    if ($page > 1) {
        $html .= '<a class="cpc_button" href="'.esc_url(add_query_arg('cpc_projects_page', $page - 1, $base_url)).'">← '.esc_html__('Vorherige', 'cp-community').'</a>';
    }
    $html .= '<span class="cpc_projects_directory_page_label">'.sprintf(esc_html__('Seite %d', 'cp-community'), $page).'</span>';
    if ($results['has_more']) {
        $html .= '<a class="cpc_button" href="'.esc_url(add_query_arg('cpc_projects_page', $page + 1, $base_url)).'">'.esc_html__('Nächste', 'cp-community').' →</a>';
    }
    $html .= '</div>';
    return $html;
}

function cpc_projects_directory_get_base_url() {
    $page_id = cpc_projects_get_directory_page_id();
    if ($page_id > 0) {
        return get_permalink($page_id);
    }
    return cpc_curPageURL();
}

function cpc_projects_render_directory_page_content($content) {
    if (!cpc_projects_is_enabled() || !is_page() || !in_the_loop() || !is_main_query()) {
        return $content;
    }

    $page_id = cpc_projects_get_directory_page_id();
    if (!$page_id || (int)get_queried_object_id() !== $page_id) {
        return $content;
    }

    global $post;
    if ($post && (has_shortcode((string)$post->post_content, 'cpc-projects-directory') || has_shortcode((string)$post->post_content, 'cpc-project-directory'))) {
        return $content;
    }

    $directory = cpc_projects_directory_shortcode(array());
    if (trim((string)$content) === '') {
        return $directory;
    }

    return $content.$directory;
}
add_filter('the_content', 'cpc_projects_render_directory_page_content', 25);

add_filter('cpc_group_tab_content_projects', 'cpc_projects_render_group_tab_content', 20, 3);
