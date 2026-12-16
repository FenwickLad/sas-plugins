<?php
/**
 * Plugin Name: SAS Homepage Listings Fix
 * Description: Improves the homepage Ending Soon / Newly Listed / Buy It Now section, selecting the first populated tab and styling empty states.
 * Version: 0.1.0
 * Author: Specialist Auction Services
 * Requires PHP: 7.4
 */

defined('ABSPATH') || exit;

define('SAS_HOME_LISTINGS_FIX_VERSION', '0.1.0');
define('SAS_HOME_LISTINGS_FIX_URL', plugin_dir_url(__FILE__));

add_action('wp_enqueue_scripts', static function (): void {
    if (!is_front_page()) {
        return;
    }

    wp_enqueue_style(
        'sas-homepage-listings-fix',
        SAS_HOME_LISTINGS_FIX_URL . 'assets/homepage-listings-fix.css',
        [],
        SAS_HOME_LISTINGS_FIX_VERSION
    );

    wp_enqueue_script(
        'sas-homepage-listings-fix',
        SAS_HOME_LISTINGS_FIX_URL . 'assets/homepage-listings-fix.js',
        [],
        SAS_HOME_LISTINGS_FIX_VERSION,
        true
    );
}, 100);
