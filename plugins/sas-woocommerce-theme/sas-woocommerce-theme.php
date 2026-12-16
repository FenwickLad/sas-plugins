<?php
/**
 * Plugin Name: SAS WooCommerce Theme
 * Description: Applies Specialist Auction Services branding to WooCommerce product, shop, basket, checkout and account interfaces.
 * Version: 0.1.3
 * Author: Specialist Auction Services
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 */

defined('ABSPATH') || exit;

define('SAS_WC_THEME_VERSION', '0.1.3');
define('SAS_WC_THEME_URL', plugin_dir_url(__FILE__));

add_action('wp_enqueue_scripts', static function (): void {
    if (is_admin()) {
        return;
    }

    wp_enqueue_style(
        'sas-woocommerce-theme',
        SAS_WC_THEME_URL . 'assets/sas-woocommerce.css',
        ['woocommerce-general'],
        SAS_WC_THEME_VERSION
    );
}, 99);

add_filter('body_class', static function (array $classes): array {
    if (function_exists('is_woocommerce') && (
        is_woocommerce() ||
        (function_exists('is_cart') && is_cart()) ||
        (function_exists('is_checkout') && is_checkout()) ||
        (function_exists('is_account_page') && is_account_page())
    )) {
        $classes[] = 'sas-woocommerce';
    }

    return $classes;
});
