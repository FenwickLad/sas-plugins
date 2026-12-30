<?php
/**
 * Safety and usability fixes for the SAS eBay auto lister (the "SAS eBay Connector"
 * must-use plugin and its helpers). Loaded by SAS eBay Listings Integration.
 *
 * 1. Shows eBay lister messages on product screens (they were only ever shown on the Connector page).
 * 2. Keeps a live listing marked "published" when it is updated, and asks before changing a live listing.
 * 3. Stops out-of-stock products being sent to eBay (the connector would list them with quantity 1).
 * 4. Lets each product choose its own eBay delivery policy (e.g. collection or courier).
 */
if (!defined('ABSPATH')) {
    exit;
}

/* ---------- 1. Messages on the product screen ---------- */
add_action('admin_notices', function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'product') {
        return;
    }
    $n = get_option('sas_ebay_admin_notice', array());
    if (!is_array($n) || empty($n['message']) || time() - (int) ($n['time'] ?? 0) > 300) {
        return;
    }
    $class = ($n['type'] ?? '') === 'error' ? 'notice-error' : 'notice-success';
    echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p><strong>eBay:</strong> ' . esc_html((string) $n['message']) . '</p></div>';
    update_option('sas_ebay_admin_notice', array(), false);
});

function sas_elg_notice(string $message, string $type, int $product_id): void {
    update_option('sas_ebay_admin_notice', array('message' => $message, 'type' => $type, 'time' => time()), false);
    wp_safe_redirect(get_edit_post_link($product_id, 'raw') ?: admin_url('edit.php?post_type=product'));
    exit;
}

/* ---------- 2. Live listings stay "published" ---------- */
add_filter('update_post_metadata', function ($check, $object_id, $meta_key, $meta_value) {
    if ($meta_key === '_sas_ebay_status' && $meta_value === 'draft' && get_post_meta($object_id, '_sas_ebay_status', true) === 'published') {
        return true; // the offer is live; updating it revises the live listing, it does not make it a draft
    }
    return $check;
}, 10, 4);

add_action('admin_footer', function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || !in_array($screen->id, array('product', 'woocommerce_page_sas-ebay-review-queue'), true)) {
        return;
    }
    ?>
    <script>
    (function () {
        var live = <?php echo wp_json_encode($screen->id === 'product' && get_post_meta((int) ($_GET['post'] ?? 0), '_sas_ebay_status', true) === 'published'); ?>;
        document.querySelectorAll('a[href*="action=sas_ebay_create_draft"]').forEach(function (a) {
            var card = a.closest('.sas-ebay-card');
            var isLive = live || (card && /Published/.test(card.textContent));
            if (!isLive) return;
            a.textContent = 'Update Live eBay Listing';
            a.addEventListener('click', function (e) {
                if (!confirm('This item is live on eBay. Updating it changes the live listing straight away (title, description, price, photos and postage). Continue?')) e.preventDefault();
            });
        });
    })();
    </script>
    <?php
});

/* ---------- 3. Out-of-stock guard ---------- */
function sas_elg_stock_problem(int $product_id): string {
    $p = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
    if (!$p) {
        return '';
    }
    $out = $p->managing_stock() ? ((int) $p->get_stock_quantity() <= 0) : ($p->get_stock_status() === 'outofstock');
    return $out ? 'This product is out of stock on the website, so nothing was sent to eBay. Update the stock first.' : '';
}
foreach (array('sas_ebay_create_draft' => 'sas_ebay_create_draft_', 'sas_ebay_publish_offer' => 'sas_ebay_publish_offer_') as $action => $nonce_prefix) {
    add_action('admin_post_' . $action, function () use ($nonce_prefix) {
        $id = absint($_GET['product_id'] ?? 0);
        if (!$id || !current_user_can('edit_post', $id) || !wp_verify_nonce((string) ($_GET['_wpnonce'] ?? ''), $nonce_prefix . $id)) {
            return; // the connector itself refuses these
        }
        $problem = sas_elg_stock_problem($id);
        if ($problem !== '') {
            sas_elg_notice($problem, 'error', $id);
        }
    }, 0);
}

/* ---------- 4. Per-item delivery policy ---------- */
function sas_elg_fulfilment_policies(): array {
    $all = get_option('sas_ebay_business_policies', array());
    $list = is_array($all) && isset($all['fulfillment']['fulfillmentPolicies']) ? (array) $all['fulfillment']['fulfillmentPolicies'] : array();
    $out = array();
    foreach ($list as $p) {
        $id = (string) ($p['fulfillmentPolicyId'] ?? '');
        if ($id === '') {
            continue;
        }
        $services = 0;
        foreach ((array) ($p['shippingOptions'] ?? array()) as $opt) {
            $services += count((array) ($opt['shippingServices'] ?? array()));
        }
        $out[$id] = array('name' => (string) ($p['name'] ?? $id), 'collection_only' => $services === 0);
    }
    return $out;
}

add_action('add_meta_boxes', function () {
    add_meta_box('sas-ebay-delivery-policy', 'SAS eBay Delivery Policy', function ($post) {
        wp_nonce_field('sas_elg_policy', 'sas_elg_policy_nonce');
        $chosen = (string) get_post_meta($post->ID, '_sas_ebay_fulfillment_policy_id', true);
        $default = (string) get_option('sas_ebay_fulfillment_policy_id', '');
        $policies = sas_elg_fulfilment_policies();
        echo '<select name="sas_elg_policy" style="width:100%"><option value="">Site default' . (isset($policies[$default]) ? ' (' . esc_html($policies[$default]['name']) . ')' : '') . '</option>';
        foreach ($policies as $id => $p) {
            echo '<option value="' . esc_attr($id) . '"' . selected($chosen, $id, false) . '>' . esc_html($p['name'] . ($p['collection_only'] ? ' (collection only)' : '')) . '</option>';
        }
        echo '</select><p class="description">Pick a different eBay delivery policy for this item, for example collection or courier for large items. New policies made in eBay Seller Hub appear here after "Download Business Policies" on the SAS eBay Connector page. A collection-only policy sets the postage to none automatically.</p>';
    }, 'product', 'side', 'high');
}, 21);

add_action('save_post_product', function ($post_id) {
    if (!isset($_POST['sas_elg_policy_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['sas_elg_policy_nonce'])), 'sas_elg_policy')) {
        return;
    }
    if (!current_user_can('edit_post', $post_id)) {
        return;
    }
    $id = sanitize_text_field(wp_unslash($_POST['sas_elg_policy'] ?? ''));
    $policies = sas_elg_fulfilment_policies();
    if ($id !== '' && isset($policies[$id])) {
        update_post_meta($post_id, '_sas_ebay_fulfillment_policy_id', $id);
        if ($policies[$id]['collection_only']) {
            update_post_meta($post_id, '_sas_ebay_shipping_mode', 'free'); // satisfies the postage gate; no postage applies
        }
    } else {
        delete_post_meta($post_id, '_sas_ebay_fulfillment_policy_id');
    }
}, 40); // after the per-item shipping box saves (30)

add_filter('http_request_args', function ($args, $url) {
    if (strpos($url, 'https://api.ebay.com/sell/inventory/v1/offer') !== 0) {
        return $args;
    }
    if (!in_array(strtoupper($args['method'] ?? 'GET'), array('POST', 'PUT'), true) || preg_match('#/(publish|withdraw)(?:\?|$)#', $url)) {
        return $args;
    }
    if (!function_exists('sas_ebay_product_id_from_offer_request')) {
        return $args;
    }
    $product_id = sas_ebay_product_id_from_offer_request($url, $args['body'] ?? '');
    $policy = $product_id ? (string) get_post_meta($product_id, '_sas_ebay_fulfillment_policy_id', true) : '';
    if ($policy === '') {
        return $args;
    }
    $body = json_decode((string) ($args['body'] ?? ''), true);
    if (!is_array($body)) {
        return $args;
    }
    $body['listingPolicies'] = is_array($body['listingPolicies'] ?? null) ? $body['listingPolicies'] : array();
    $body['listingPolicies']['fulfillmentPolicyId'] = $policy;
    $policies = sas_elg_fulfilment_policies();
    if (!empty($policies[$policy]['collection_only'])) {
        unset($body['listingPolicies']['shippingCostOverrides']); // nothing to override on a collection-only policy
    }
    $args['body'] = wp_json_encode($body);
    return $args;
}, 25, 2); // after the per-item postage filter (20)
