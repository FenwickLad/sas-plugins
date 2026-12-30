<?php
/**
 * Plugin Name: SAS Product Scout Shelved
 * Description: Hides retired retail-arbitrage scout interfaces without deleting research or affecting eBay, WooCommerce, auctions or stock management.
 */
if (!defined('ABSPATH')) { exit; }
add_action('admin_menu', function () {
    global $menu, $submenu;
    $terms = array('product scout','amazon arbitrage','arbitrage scout','sourcing evidence','purchase readiness','stock purchase','supplier purchase queue','supplier feed mapping','trend intelligence','category intelligence');
    foreach ((array)$menu as $entry) {
        $title = strtolower(wp_strip_all_tags((string)($entry[0] ?? '')));
        $slug = (string)($entry[2] ?? '');
        foreach ($terms as $term) { if (strpos($title,$term)!==false) { remove_menu_page($slug); break; } }
    }
    foreach ((array)$submenu as $parent=>$entries) {
        foreach ((array)$entries as $entry) {
            $title = strtolower(wp_strip_all_tags((string)($entry[0] ?? '')));
            $slug = (string)($entry[2] ?? '');
            foreach ($terms as $term) { if (strpos($title,$term)!==false) { remove_submenu_page($parent,$slug); break; } }
        }
    }
}, PHP_INT_MAX);
