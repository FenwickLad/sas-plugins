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

/* Permanently delete draft products that are not linked to eBay and did not come from SAS Intake. */
function sas_product_audit_cleanup_ids() {
    $ids = get_posts(array('post_type' => 'product', 'post_status' => 'draft', 'posts_per_page' => -1, 'fields' => 'ids'));
    $out = array();
    foreach ($ids as $id) {
        if (get_post_meta($id, '_sas_ebay_offer_id', true) || get_post_meta($id, '_sas_ebay_listing_id', true) || get_post_meta($id, '_sas_ebay_status', true) || get_post_meta($id, '_sas_intake_item_id', true)) continue;
        $out[] = (int) $id;
    }
    return $out;
}

add_action('admin_post_sas_product_audit_cleanup', function () {
    if (!current_user_can('delete_products') && !current_user_can('manage_woocommerce')) wp_die('Not allowed.');
    check_admin_referer('sas_product_audit_cleanup');
    $ids = sas_product_audit_cleanup_ids();
    $done = 0; $failed = 0;
    foreach ($ids as $id) {
        $p = wc_get_product($id);
        $ok = $p ? $p->delete(true) : (bool) wp_delete_post($id, true);
        $ok ? $done++ : $failed++;
    }
    update_option('sas_product_audit_cleanup_log', array('time' => current_time('mysql'), 'deleted' => $done, 'failed' => $failed, 'ids' => $ids), false);
    wp_safe_redirect(add_query_arg(array('page' => 'sas-product-audit', 'sas_cleaned' => $done, 'sas_failed' => $failed), admin_url('admin.php')));
    exit;
});

add_action('admin_notices', function () {
    if (($_GET['page'] ?? '') !== 'sas-product-audit') return;
    if (isset($_GET['sas_cleaned'])) {
        echo '<div class="notice notice-success"><p>' . (int) $_GET['sas_cleaned'] . ' product(s) permanently deleted' . (!empty($_GET['sas_failed']) ? ', ' . (int) $_GET['sas_failed'] . ' failed' : '') . '.</p></div>';
        return;
    }
    $n = count(sas_product_audit_cleanup_ids());
    if ($n) echo '<div class="notice notice-warning"><p>' . $n . ' draft product(s) are not linked to eBay and did not come from SAS Intake. <a class="button button-link-delete" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sas_product_audit_cleanup'), 'sas_product_audit_cleanup')) . '">Permanently delete these ' . $n . ' drafts</a></p></div>';
});
