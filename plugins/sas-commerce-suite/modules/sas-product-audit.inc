<?php
/** SAS Product Audit: read-only list of every product and whether it is on, or going to, eBay. */
if (!defined('ABSPATH')) exit;

add_action('admin_menu', function () {
    add_submenu_page('woocommerce', 'SAS Product Audit', 'SAS Product Audit', 'manage_woocommerce', 'sas-product-audit', 'sas_product_audit_page');
}, 60);

function sas_product_audit_page() {
    if (!current_user_can('manage_woocommerce')) return;
    $ids = get_posts(array('post_type' => 'product', 'post_status' => array('publish', 'draft', 'pending', 'private', 'future'), 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC'));
    $rows = array('ebay' => array(), 'none' => array());
    foreach ($ids as $id) {
        $offer = (string) get_post_meta($id, '_sas_ebay_offer_id', true);
        $listing = (string) get_post_meta($id, '_sas_ebay_listing_id', true);
        $st = (string) get_post_meta($id, '_sas_ebay_status', true);
        $intake = (bool) get_post_meta($id, '_sas_intake_item_id', true);
        $p = wc_get_product($id);
        $r = array('id' => $id, 'title' => get_the_title($id), 'status' => get_post_status($id), 'price' => $p ? $p->get_price() : '', 'stock' => $p ? $p->get_stock_status() : '',
            'ebay' => $st ?: ($offer ? 'draft' : ''), 'offer' => $offer, 'listing' => $listing, 'intake' => $intake, 'modified' => get_post_field('post_modified', $id));
        $rows[($offer || $listing || $st) ? 'ebay' : 'none'][] = $r;
    }
    echo '<div class="wrap"><h1>SAS Product Audit</h1><p>Every product on the website (not in the bin), split by whether it is linked to eBay through the SAS connector. Read-only.</p>';
    foreach (array('none' => 'NOT linked to eBay', 'ebay' => 'Linked to eBay (published or draft)') as $k => $label) {
        echo '<h2>' . esc_html($label) . ' (' . count($rows[$k]) . ')</h2><table class="widefat striped"><thead><tr><th>ID</th><th>Title</th><th>Site status</th><th>Price</th><th>Stock</th><th>eBay</th><th>Offer / listing</th><th>From intake</th><th>Last changed</th></tr></thead><tbody>';
        foreach ($rows[$k] as $r) {
            echo '<tr><td>#' . (int) $r['id'] . '</td><td>' . esc_html($r['title']) . '</td><td>' . esc_html($r['status']) . '</td><td>' . esc_html($r['price'] !== '' ? '£' . $r['price'] : '—') . '</td><td>' . esc_html($r['stock']) . '</td><td>' . esc_html($r['ebay'] ?: '—') . '</td><td>' . esc_html(trim($r['offer'] . ' ' . $r['listing']) ?: '—') . '</td><td>' . ($r['intake'] ? 'yes' : '') . '</td><td>' . esc_html($r['modified']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div>';
}
