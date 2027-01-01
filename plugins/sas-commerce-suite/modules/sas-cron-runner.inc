<?php
/**
 * SAS job runner (Jan 2027).
 * WordPress's own scheduler was not firing on this server (jobs sat queued until wp-cron.php was opened by hand).
 * This runs due SAS jobs (hooks starting "sas") after the response of any normal request has been sent, so intake,
 * research, Prepare for eBay, postage and template jobs keep moving while the intake app or admin is in use.
 * Open admin pages also ping the site once a minute. A server cron hitting wp-cron.php every minute is still the
 * best setup; this is the safety net.
 */
if (!defined('ABSPATH')) exit;

function sas_due_jobs_exist(): bool {
    $crons = function_exists('_get_cron_array') ? _get_cron_array() : array();
    if (!is_array($crons)) return false;
    $now = time();
    foreach ($crons as $ts => $hooks) {
        if ($ts > $now) break;
        foreach ((array) $hooks as $hook => $x) if (strpos((string) $hook, 'sas') === 0) return true;
    }
    return false;
}

function sas_run_due_jobs(int $budget = 45): int {
    if (get_transient('sas_job_runner_lock')) return 0;
    set_transient('sas_job_runner_lock', 1, $budget + 30);
    $start = time();
    $done = 0;
    try {
        while (time() - $start < $budget) {
            $crons = _get_cron_array();
            $next = null;
            foreach ((array) $crons as $ts => $hooks) {
                if ($ts > time()) break;
                foreach ((array) $hooks as $hook => $events) {
                    if (strpos((string) $hook, 'sas') !== 0) continue;
                    foreach ((array) $events as $ev) { $next = array($ts, $hook, $ev); break 3; }
                }
            }
            if (!$next) break;
            list($ts, $hook, $ev) = $next;
            $args = (array) ($ev['args'] ?? array());
            if (!empty($ev['schedule'])) wp_reschedule_event($ts, $ev['schedule'], $hook, $args);
            wp_unschedule_event($ts, $hook, $args);
            do_action_ref_array($hook, $args);
            $done++;
        }
    } finally {
        delete_transient('sas_job_runner_lock');
    }
    update_option('sas_job_runner_last', array('time' => current_time('mysql'), 'ran' => $done), false);
    return $done;
}

add_action('shutdown', function () {
    if ((defined('DOING_CRON') && DOING_CRON) || (defined('WP_CLI') && WP_CLI)) return;
    if (get_transient('sas_job_runner_recent') || !sas_due_jobs_exist()) return;
    set_transient('sas_job_runner_recent', 1, 20);
    ignore_user_abort(true);
    @set_time_limit(120);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    sas_run_due_jobs(45);
}, 1000);

add_action('wp_ajax_sas_job_ping', function () { wp_send_json(array('ok' => 1, 'due' => sas_due_jobs_exist())); });

add_action('admin_footer', function () {
    if (!current_user_can('edit_products') && !current_user_can('manage_woocommerce')) return;
    echo '<script>(function(){function p(){fetch(ajaxurl+"?action=sas_job_ping",{credentials:"same-origin"}).catch(function(){});}setInterval(p,60000);})();</script>';
});
