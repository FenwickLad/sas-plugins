<?php
/**
 * SAS team account: one-time rename of the "admin" login to TheSASTeam,
 * and 30-day sign-ins for that account.
 */
if (!defined('ABSPATH')) {
    exit;
}

const SAS_TEAM_LOGIN = 'TheSASTeam';

/* One-time rename. Runs once, only if "admin" is an administrator and TheSASTeam is free. */
add_action('admin_init', function () {
    if (get_option('sas_team_rename_20261230') || !current_user_can('manage_options')) {
        return;
    }
    global $wpdb;
    $old = get_user_by('login', 'admin');
    $result = 'skipped: no admin user';
    if ($old && user_can($old, 'manage_options')) {
        if (username_exists(SAS_TEAM_LOGIN)) {
            $result = 'skipped: ' . SAS_TEAM_LOGIN . ' already exists';
        } else {
            $ok = $wpdb->update(
                $wpdb->users,
                array('user_login' => SAS_TEAM_LOGIN, 'user_nicename' => 'thesasteam', 'display_name' => SAS_TEAM_LOGIN),
                array('ID' => $old->ID),
                array('%s', '%s', '%s'),
                array('%d')
            );
            update_user_meta($old->ID, 'nickname', SAS_TEAM_LOGIN);
            clean_user_cache($old->ID);
            $result = $ok ? 'renamed user ' . $old->ID . ' to ' . SAS_TEAM_LOGIN : 'failed: ' . $wpdb->last_error;
        }
    }
    update_option('sas_team_rename_20261230', array('result' => $result, 'time' => current_time('mysql')), false);
    $log = get_option('sas_upd_log', array());
    if (is_array($log)) {
        $log[] = array('time' => time(), 'msg' => 'Team account: ' . $result);
        update_option('sas_upd_log', array_slice($log, -50), false);
    }
}, 1);

/* 30-day sign-ins for TheSASTeam. */
function sas_team_is_user($user_id): bool {
    $u = get_userdata((int) $user_id);
    return $u && strcasecmp($u->user_login, SAS_TEAM_LOGIN) === 0;
}

add_filter('auth_cookie_expiration', function ($length, $user_id, $remember) {
    return sas_team_is_user($user_id) ? 30 * DAY_IN_SECONDS : $length;
}, 20, 3);

// Always keep the cookie after the browser closes ("Remember Me") for this account.
add_action('login_init', function () {
    if (empty($_POST['log'])) {
        return;
    }
    $log = sanitize_user(wp_unslash($_POST['log']));
    $u = is_email($log) ? get_user_by('email', $log) : get_user_by('login', $log);
    if ($u && sas_team_is_user($u->ID)) {
        $_POST['rememberme'] = 'forever';
    }
});

/* Profile picture for TheSASTeam: the round SAS site icon instead of Gravatar. */
add_filter('pre_get_avatar_data', function ($args, $id_or_email) {
    $uid = 0;
    if (is_numeric($id_or_email)) {
        $uid = (int) $id_or_email;
    } elseif ($id_or_email instanceof WP_User) {
        $uid = $id_or_email->ID;
    } elseif ($id_or_email instanceof WP_Post) {
        $uid = (int) $id_or_email->post_author;
    } elseif ($id_or_email instanceof WP_Comment) {
        $uid = (int) $id_or_email->user_id;
    } elseif (is_string($id_or_email) && is_email($id_or_email)) {
        $u = get_user_by('email', $id_or_email);
        $uid = $u ? $u->ID : 0;
    }
    if ($uid && sas_team_is_user($uid)) {
        $size = max(32, (int) ($args['size'] ?? 96) * 2);
        $url = get_site_icon_url(min(512, $size));
        if ($url) {
            $args['url'] = $url;
            $args['found_avatar'] = true;
        }
    }
    return $args;
}, 10, 2);
