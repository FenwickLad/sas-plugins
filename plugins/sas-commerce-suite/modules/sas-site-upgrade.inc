<?php
/**
 * SAS site upgrade: diagnostics page (read only) and website improvements.
 */
defined('ABSPATH') || exit;

class SAS_Site_Upgrade {
    public static function init() {
        add_action('admin_menu', function () {
            add_submenu_page('woocommerce', 'SAS Site Upgrade', 'SAS Site Upgrade', 'manage_woocommerce', 'sas-site-upgrade', array(__CLASS__, 'page'));
        }, 62);
    }

    public static function page() {
        if (!current_user_can('manage_woocommerce')) return;
        echo '<div class="wrap"><h1>SAS Site Upgrade</h1>';
        $front = (int) get_option('page_on_front');
        $out = array('front' => $front, 'show_on_front' => get_option('show_on_front'), 'template' => get_page_template_slug($front), 'theme' => get_stylesheet());
        $content = (string) get_post_field('post_content', $front);
        $el = (string) get_post_meta($front, '_elementor_data', true);
        preg_match_all('/\[(products|featured_products|recent_products|sale_products|product_category|best_selling_products|top_rated_products|woocommerce_[a-z_]+|sas_[a-z_]+)[^\]]*\]/', $content . "\n" . stripslashes($el), $m);
        $out['shortcodes'] = array_values(array_unique($m[0]));
        $out['content_len'] = strlen($content);
        $out['elementor_len'] = strlen($el);
        $out['content_head'] = mb_substr($content, 0, 400);
        if ($el) {
            $types = array();
            $walk = function ($els) use (&$walk, &$types) { foreach ((array) $els as $e) { $t = $e['widgetType'] ?? ($e['elType'] ?? ''); $types[$t] = ($types[$t] ?? 0) + 1; if (!empty($e['elements'])) $walk($e['elements']); } };
            $walk(json_decode($el, true));
            $out['el_types'] = $types;
        }
        foreach (array('shop' => wc_get_page_id('shop'), 'auctions' => (int) (get_page_by_path('auctions') ? get_page_by_path('auctions')->ID : 0), 'ebay-listings' => (int) (get_page_by_path('ebay-listings') ? get_page_by_path('ebay-listings')->ID : 0)) as $k => $pid) {
            $c = (string) get_post_field('post_content', $pid);
            preg_match_all('/\[[a-z_]+[^\]]*\]/', $c, $mm);
            $out['page_' . $k] = array('id' => $pid, 'len' => strlen($c), 'shortcodes' => $mm[0], 'elementor' => (bool) get_post_meta($pid, '_elementor_data', true));
        }
        $cats = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => false));
        $out['cats'] = array();
        foreach ($cats as $t) $out['cats'][] = $t->term_id . ' ' . $t->slug . ' (' . $t->count . ')';
        $ids = get_posts(array('post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids'));
        $out['products'] = array();
        foreach ($ids as $id) {
            $p = wc_get_product($id); if (!$p) continue;
            $out['products'][] = array($id, $p->get_type(), get_post_status($id), mb_substr($p->get_name(), 0, 40), $p->get_regular_price(), get_post_meta($id, '_sas_ebay_price', true),
                get_post_meta($id, '_sas_ebay_listing_id', true) . '|' . get_post_meta($id, '_sas_ebay_item_id', true), $p->get_catalog_visibility(), $p->is_featured() ? 'F' : '', count($p->get_gallery_image_ids()) + ($p->get_image_id() ? 1 : 0),
                implode(',', wp_list_pluck(get_the_terms($id, 'product_cat') ?: array(), 'slug')), strlen($p->get_description()), $p->get_stock_quantity(), get_post_meta($id, '_sas_condition_label', true), get_post_meta($id, '_sas_ebay_shipping_cost', true) . '/' . get_post_meta($id, '_sas_postage_price', true));
        }
        $meta = array();
        foreach (array(77, 79, 946) as $id) { $all = get_post_meta($id); $meta[$id] = array_map(function ($v) { return mb_substr((string) $v[0], 0, 80); }, $all); }
        $out['meta'] = $meta;
        $out['wc'] = array('catalog_orderby' => get_option('woocommerce_default_catalog_orderby'), 'per_page' => get_option('woocommerce_catalog_columns') . 'x' . get_option('woocommerce_catalog_rows'));
        echo '<pre id="sas-diag" style="white-space:pre-wrap;font-size:11px">' . esc_html(wp_json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre></div>';
    }
}
SAS_Site_Upgrade::init();
