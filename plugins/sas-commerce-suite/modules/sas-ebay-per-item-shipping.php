<?php
/**
 * Plugin Name: SAS eBay Per-Item Shipping
 * Description: Makes eBay postage a per-product decision and prevents accidental free shipping.
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'add_meta_boxes', function () {
    add_meta_box(
        'sas-ebay-shipping',
        'SAS eBay Shipping',
        'sas_ebay_render_shipping_box',
        'product',
        'side',
        'high'
    );
}, 20 );

function sas_ebay_render_shipping_box( $post ) {
    wp_nonce_field( 'sas_ebay_shipping_meta', 'sas_ebay_shipping_meta_nonce' );
    $mode = get_post_meta( $post->ID, '_sas_ebay_shipping_mode', true );
    $cost = get_post_meta( $post->ID, '_sas_ebay_shipping_cost', true );
    $additional = get_post_meta( $post->ID, '_sas_ebay_additional_shipping_cost', true );
    if ( $mode === '' ) $mode = 'set_per_item';
    ?>
    <p><label><strong>Postage method</strong></label><br>
        <select name="sas_ebay_shipping_mode" style="width:100%">
            <option value="set_per_item" <?php selected( $mode, 'set_per_item' ); ?>>Set postage for this item</option>
            <option value="free" <?php selected( $mode, 'free' ); ?>>Free postage</option>
        </select>
    </p>
    <p><label><strong>UK postage charge (£)</strong></label><br>
        <input type="number" min="0" step="0.01" name="sas_ebay_shipping_cost" value="<?php echo esc_attr( $cost ); ?>" style="width:100%" placeholder="e.g. 12.95">
    </p>
    <p><label><strong>Additional item postage (£)</strong></label><br>
        <input type="number" min="0" step="0.01" name="sas_ebay_additional_shipping_cost" value="<?php echo esc_attr( $additional ); ?>" style="width:100%" placeholder="Optional">
    </p>
    <p class="description">The base eBay policy provides the economy service and 3-business-day dispatch. This value overrides the postage charge for this individual listing. A listing cannot be published until postage is explicitly set or Free postage is selected.</p>
    <?php
}

add_action( 'save_post_product', function ( $post_id ) {
    if ( ! isset( $_POST['sas_ebay_shipping_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sas_ebay_shipping_meta_nonce'] ) ), 'sas_ebay_shipping_meta' ) ) return;
    if ( ! current_user_can( 'edit_post', $post_id ) ) return;

    $mode = isset( $_POST['sas_ebay_shipping_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['sas_ebay_shipping_mode'] ) ) : 'set_per_item';
    if ( ! in_array( $mode, array( 'set_per_item', 'free' ), true ) ) $mode = 'set_per_item';
    update_post_meta( $post_id, '_sas_ebay_shipping_mode', $mode );

    foreach ( array(
        '_sas_ebay_shipping_cost' => 'sas_ebay_shipping_cost',
        '_sas_ebay_additional_shipping_cost' => 'sas_ebay_additional_shipping_cost',
    ) as $meta => $field ) {
        $value = isset( $_POST[$field] ) ? wc_format_decimal( wp_unslash( $_POST[$field] ) ) : '';
        if ( $value === '' ) delete_post_meta( $post_id, $meta );
        else update_post_meta( $post_id, $meta, $value );
    }
}, 30 );

/**
 * Determine the product associated with an eBay create/update offer request.
 */
function sas_ebay_product_id_from_offer_request( $url, $body ) {
    if ( is_string( $body ) && $body !== '' ) {
        $json = json_decode( $body, true );
        if ( is_array( $json ) && ! empty( $json['sku'] ) ) {
            $product_id = wc_get_product_id_by_sku( (string) $json['sku'] );
            if ( $product_id ) return (int) $product_id;
        }
    }

    if ( preg_match( '#/sell/inventory/v1/offer/([^/?]+)$#', $url, $m ) ) {
        $offer_id = rawurldecode( $m[1] );
        global $wpdb;
        $product_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sas_ebay_offer_id' AND meta_value = %s LIMIT 1",
            $offer_id
        ) );
        if ( $product_id ) return (int) $product_id;
    }

    return 0;
}

/**
 * Override the flat-rate policy cost for each offer. eBay supports listing-level
 * shippingCostOverrides for a service defined by the fulfillment policy.
 */
add_filter( 'http_request_args', function ( $args, $url ) {
    if ( strpos( $url, 'https://api.ebay.com/sell/inventory/v1/offer' ) !== 0 ) return $args;
    $method = strtoupper( $args['method'] ?? 'GET' );
    if ( ! in_array( $method, array( 'POST', 'PUT' ), true ) ) return $args;
    if ( preg_match( '#/(publish|withdraw)(?:\?|$)#', $url ) ) return $args;

    $product_id = sas_ebay_product_id_from_offer_request( $url, $args['body'] ?? '' );
    if ( ! $product_id ) return $args;

    $body = json_decode( (string) ( $args['body'] ?? '' ), true );
    if ( ! is_array( $body ) ) return $args;

    $mode = (string) get_post_meta( $product_id, '_sas_ebay_shipping_mode', true );
    if ( $mode === '' ) $mode = 'set_per_item';
    $cost = get_post_meta( $product_id, '_sas_ebay_shipping_cost', true );
    $additional = get_post_meta( $product_id, '_sas_ebay_additional_shipping_cost', true );

    if ( ! isset( $body['listingPolicies'] ) || ! is_array( $body['listingPolicies'] ) ) {
        $body['listingPolicies'] = array();
    }

    if ( $mode === 'free' ) {
        $shipping_cost = '0.00';
        $additional_cost = '0.00';
    } elseif ( $cost !== '' ) {
        $shipping_cost = number_format( (float) $cost, 2, '.', '' );
        $additional_cost = $additional !== '' ? number_format( (float) $additional, 2, '.', '' ) : $shipping_cost;
    } else {
        // Leave the draft creatable, but publishing is blocked below until a charge is set.
        return $args;
    }

    $body['listingPolicies']['shippingCostOverrides'] = array(
        array(
            'shippingServiceType' => 'DOMESTIC',
            'priority' => 1,
            'shippingCost' => array(
                'value' => $shipping_cost,
                'currency' => 'GBP',
            ),
            'additionalShippingCost' => array(
                'value' => $additional_cost,
                'currency' => 'GBP',
            ),
        ),
    );

    $args['body'] = wp_json_encode( $body );
    return $args;
}, 20, 2 );

/**
 * Safety gate: never allow a live eBay publish to inherit the policy's £0 default
 * unless Free postage was deliberately selected.
 */
add_action( 'admin_post_sas_ebay_publish_offer', function () {
    $product_id = absint( $_GET['product_id'] ?? 0 );
    if ( ! $product_id ) return;

    $mode = (string) get_post_meta( $product_id, '_sas_ebay_shipping_mode', true );
    $cost = get_post_meta( $product_id, '_sas_ebay_shipping_cost', true );

    if ( $mode !== 'free' && $cost === '' ) {
        update_option( 'sas_ebay_admin_notice', array(
            'message' => 'Set the eBay postage charge for this item, or explicitly select Free postage, before publishing.',
            'type' => 'error',
            'time' => time(),
        ), false );
        wp_safe_redirect( get_edit_post_link( $product_id, 'raw' ) );
        exit;
    }
}, 1 );
