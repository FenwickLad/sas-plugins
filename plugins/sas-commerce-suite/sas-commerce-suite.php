<?php
/**
 * Plugin Name: SAS Commerce Suite
 * Description: The SAS eBay auto lister, intake app, fulfilment queue, stock and price safety, AI settings, alerts, Postmark email and site styling, moved from must-use files so they update through GitHub.
 * Version: 1.5.40
 * Author: Specialist Auction Services
 * Requires PHP: 8.0
 */
if (!defined('ABSPATH')) {
    exit;
}

define('SAS_SUITE_VERSION', '1.5.40');

/*
 * Modules, loaded in the same alphabetical order they had as must-use files.
 * While the old must-use copy of a module still exists, that copy runs and this one is skipped,
 * so the two can never load together. Once the suite is active, the hand-over below removes
 * each old copy whose bytes are identical to the copy here; the next page load then uses these.
 */
function sas_suite_modules(): array {
    return array(
    'sas-ai-provider-manager.php',
    'sas-ai-provider-router.php',
    'sas-ai-settings.php',
    'sas-alert-email-notifier.php',
    'sas-background-removal.php',
    'sas-claude-max-bridge.php',
    'sas-claude-pro-engine-bridge.php',
    'sas-commerce-control-centre.php',
    'sas-commerce-ops-suite.php',
    'sas-contact-card-hover.php',
    'sas-contact-page-styles.php',
    'sas-ebay-account-deletion-endpoint.php',
    'sas-ebay-connector.php',
    'sas-ebay-fulfilment-queue.php',
    'sas-ebay-oauth-callback.php',
    'sas-ebay-per-item-shipping.php',
    'sas-ebay-review-queue.php',
    'sas-ebay-stock-price-bridge.php',
    'sas-ebay-taxonomy-tools.php',
    'sas-ebay-token-exchange.php',
    'sas-global-button-hover.php',
    'sas-intake-ai-processor.php',
    'sas-intake-api.php',
    'sas-intake-pwa-ai-status.php',
    'sas-intake-pwa-assets.php',
    'sas-intake-pwa.php',
    'sas-my-account-content-spacing.php',
    'sas-my-account-layout.php',
    'sas-openai-rate-limit-hardening.php',
    'sas-postmark-mailer.php',
    'sas-postmark-settings.php',
    'sas-product-scout-shelved.php',
    'sas-supplier-live-evidence.php',
    'sas-woocommerce-email-logo.php',
    'sas-woocommerce-email-theme.php',
    );
}
function sas_suite_obsolete(): array {
    return array( // retired must-use files, removed only if unchanged
    '000-sas-retire-product-scout.php' => '604b1f7dd5b3620928c952622d11a8d5b3c339b48f07e71c6402a9a1b6dca9a9',
    'sas-authorised-deployer-watchdog.php' => 'd93345552b0410cc33e442231bb814559279b1b40bb68366c5ed190bb189f27d',
    'sas-claude-architecture-review.php' => '0af1717d6a963ec086a31293f630ee72da7d2f4f0aedc1ee799807d7ea6f6848',
    );
}

foreach (sas_suite_modules() as $sas_suite_file) {
    if (defined('WPMU_PLUGIN_DIR') && file_exists(WPMU_PLUGIN_DIR . '/' . $sas_suite_file)) {
        continue;
    }
    require_once __DIR__ . '/modules/' . substr($sas_suite_file, 0, -4) . '.inc'; // .inc so WordPress never mistakes a module for a plugin
}
unset($sas_suite_file);
require_once __DIR__ . '/modules/sas-team-account.inc';
require_once __DIR__ . '/modules/sas-ebay-prepare.inc';
require_once __DIR__ . '/modules/sas-ebay-template.inc';
require_once __DIR__ . '/modules/sas-product-audit.inc';
require_once __DIR__ . '/modules/sas-ebay-category-check.inc';
require_once __DIR__ . '/modules/sas-listing-quality.inc';
require_once __DIR__ . '/modules/sas-cron-runner.inc';
require_once __DIR__ . '/modules/sas-site-upgrade.inc';
require_once __DIR__ . '/modules/sas-growth.inc';

add_action('admin_init', function () {
    if (!current_user_can('manage_options') || !defined('WPMU_PLUGIN_DIR') || get_transient('sas_suite_handover_lock')) {
        return;
    }
    $pending = array();
    foreach (sas_suite_modules() as $f) {
        if (file_exists(WPMU_PLUGIN_DIR . '/' . $f)) $pending[$f] = hash_file('sha256', __DIR__ . '/modules/' . substr($f, 0, -4) . '.inc');
    }
    foreach (sas_suite_obsolete() as $f => $sha) {
        if (file_exists(WPMU_PLUGIN_DIR . '/' . $f)) $pending[$f] = $sha;
    }
    if (!$pending) return;
    set_transient('sas_suite_handover_lock', 1, 60);
    $log = get_option('sas_suite_handover', array('removed' => array(), 'kept_changed' => array(), 'failed' => array()));
    foreach ($pending as $f => $sha) {
        $path = WPMU_PLUGIN_DIR . '/' . $f;
        if (!hash_equals((string) $sha, (string) hash_file('sha256', $path))) { $log['kept_changed'][$f] = current_time('mysql'); continue; }
        if (@unlink($path)) { $log['removed'][$f] = current_time('mysql'); unset($log['kept_changed'][$f]); }
        else { $log['failed'][$f] = current_time('mysql'); }
    }
    update_option('sas_suite_handover', $log, false);
    if (function_exists('sas_upd_log')) {
        sas_upd_log('Commerce Suite hand-over: ' . count($log['removed']) . ' must-use files removed, ' . count($log['kept_changed']) . ' kept (changed), ' . count($log['failed']) . ' failed.');
    }
});
