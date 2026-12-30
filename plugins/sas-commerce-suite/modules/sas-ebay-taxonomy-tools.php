<?php
/**
 * Plugin Name: SAS eBay Taxonomy Tools
 * Description: Automatic eBay UK category suggestions and item-specific metadata for WooCommerce products.
 * Version: 1.0.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function sas_ebay_taxonomy_app_token() {
    $token   = (string) get_transient( 'sas_ebay_taxonomy_app_token' );
    if ( $token ) return $token;

    $client_id = (string) get_option( 'sas_ebay_client_id', '' );
    $secret    = (string) get_option( 'sas_ebay_client_secret', '' );
    if ( ! $client_id || ! $secret ) return new WP_Error( 'sas_ebay_taxonomy_auth', 'Missing eBay Production Client ID or Client Secret.' );

    $response = wp_remote_post( 'https://api.ebay.com/identity/v1/oauth2/token', array(
        'timeout' => 30,
        'headers' => array(
            'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ),
            'Content-Type'  => 'application/x-www-form-urlencoded',
        ),
        'body' => array(
            'grant_type' => 'client_credentials',
            'scope'      => 'https://api.ebay.com/oauth/api_scope',
        ),
    ) );
    if ( is_wp_error( $response ) ) return $response;
    $status = wp_remote_retrieve_response_code( $response );
    $body   = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( $status !== 200 || empty( $body['access_token'] ) ) {
        return new WP_Error( 'sas_ebay_taxonomy_token', is_array($body) && !empty($body['error_description']) ? $body['error_description'] : 'Could not obtain eBay application token.' );
    }
    $ttl = max( 300, (int)($body['expires_in'] ?? 7200) - 300 );
    set_transient( 'sas_ebay_taxonomy_app_token', $body['access_token'], $ttl );
    return $body['access_token'];
}

function sas_ebay_taxonomy_get( $path, $query = array() ) {
    $token = sas_ebay_taxonomy_app_token();
    if ( is_wp_error( $token ) ) return $token;
    $url = 'https://api.ebay.com/commerce/taxonomy/v1/' . ltrim( $path, '/' );
    if ( $query ) $url = add_query_arg( $query, $url );
    $response = wp_remote_get( $url, array(
        'timeout' => 40,
        'headers' => array(
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'Accept-Language' => 'en-GB',
        ),
    ) );
    if ( is_wp_error( $response ) ) return $response;
    $status = wp_remote_retrieve_response_code( $response );
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( $status < 200 || $status >= 300 ) {
        $message = 'eBay Taxonomy API error (HTTP ' . $status . ').';
        if ( is_array($body) && !empty($body['errors'][0]['longMessage']) ) $message = $body['errors'][0]['longMessage'];
        elseif ( is_array($body) && !empty($body['errors'][0]['message']) ) $message = $body['errors'][0]['message'];
        return new WP_Error( 'sas_ebay_taxonomy_api', $message, $body );
    }
    return is_array( $body ) ? $body : array();
}

function sas_ebay_taxonomy_tree_id() {
    $tree_id = (string) get_option( 'sas_ebay_category_tree_id', '' );
    if ( $tree_id ) return $tree_id;
    $res = sas_ebay_taxonomy_get( 'get_default_category_tree_id', array( 'marketplace_id' => 'EBAY_GB' ) );
    if ( is_wp_error( $res ) ) return $res;
    $tree_id = (string) ( $res['categoryTreeId'] ?? '' );
    if ( ! $tree_id ) return new WP_Error( 'sas_ebay_no_tree', 'eBay did not return a UK category tree ID.' );
    update_option( 'sas_ebay_category_tree_id', $tree_id, false );
    return $tree_id;
}

function sas_ebay_suggest_categories_for_product( $product_id ) {
    $product = wc_get_product( $product_id );
    if ( ! $product ) return new WP_Error( 'sas_ebay_product', 'WooCommerce product not found.' );
    $tree = sas_ebay_taxonomy_tree_id();
    if ( is_wp_error( $tree ) ) return $tree;

    $parts = array( $product->get_name() );
    $short = wp_strip_all_tags( $product->get_short_description() );
    if ( $short ) $parts[] = mb_substr( $short, 0, 220 );
    foreach ( array( 'Brand', 'Model', 'Manufacturer', 'MPN' ) as $attr_name ) {
        $value = $product->get_attribute( $attr_name );
        if ( $value ) $parts[] = $attr_name . ' ' . $value;
    }
    $query = trim( implode( ' ', array_filter( $parts ) ) );
    if ( $query === '' ) return new WP_Error( 'sas_ebay_no_query', 'The product needs a title or identifying information.' );

    $res = sas_ebay_taxonomy_get( 'category_tree/' . rawurlencode( $tree ) . '/get_category_suggestions', array( 'q' => $query ) );
    if ( is_wp_error( $res ) ) return $res;
    $suggestions = array_slice( $res['categorySuggestions'] ?? array(), 0, 5 );
    update_post_meta( $product_id, '_sas_ebay_category_suggestions', $suggestions );
    update_post_meta( $product_id, '_sas_ebay_category_suggestions_at', current_time( 'mysql' ) );
    return $suggestions;
}

function sas_ebay_aspects_for_category( $category_id ) {
    $tree = sas_ebay_taxonomy_tree_id();
    if ( is_wp_error( $tree ) ) return $tree;
    return sas_ebay_taxonomy_get( 'category_tree/' . rawurlencode( $tree ) . '/get_item_aspects_for_category', array( 'category_id' => $category_id ) );
}

function sas_ebay_required_aspects_summary( $category_id ) {
    $res = sas_ebay_aspects_for_category( $category_id );
    if ( is_wp_error( $res ) ) return $res;
    $out = array();
    foreach ( $res['aspects'] ?? array() as $aspect ) {
        $constraint = $aspect['aspectConstraint'] ?? array();
        $name = (string) ( $aspect['localizedAspectName'] ?? '' );
        if ( ! $name ) continue;
        $required = !empty( $constraint['aspectRequired'] );
        $recommended = !empty( $constraint['aspectUsage'] ) && $constraint['aspectUsage'] === 'RECOMMENDED';
        if ( ! $required && ! $recommended ) continue;
        $values = array();
        foreach ( array_slice( $aspect['aspectValues'] ?? array(), 0, 20 ) as $v ) {
            if ( isset($v['localizedValue']) ) $values[] = (string)$v['localizedValue'];
        }
        $out[] = array(
            'name' => $name,
            'required' => $required,
            'mode' => (string)($constraint['aspectMode'] ?? ''),
            'values' => $values,
        );
    }
    return $out;
}

add_action( 'admin_post_sas_ebay_suggest_category', function () {
    $id = absint( $_GET['product_id'] ?? 0 );
    if ( ! $id || ! current_user_can( 'edit_post', $id ) ) wp_die( 'Not allowed.' );
    check_admin_referer( 'sas_ebay_suggest_category_' . $id );
    $res = sas_ebay_suggest_categories_for_product( $id );
    update_option( 'sas_ebay_admin_notice', array(
        'message' => is_wp_error($res) ? $res->get_error_message() : 'eBay category suggestions updated.',
        'type' => is_wp_error($res) ? 'error' : 'success',
        'time' => time(),
    ), false );
    wp_safe_redirect( get_edit_post_link( $id, 'raw' ) );
    exit;
} );

add_action( 'admin_post_sas_ebay_apply_category', function () {
    $id = absint( $_GET['product_id'] ?? 0 );
    $category_id = sanitize_text_field( wp_unslash( $_GET['category_id'] ?? '' ) );
    if ( ! $id || ! $category_id || ! current_user_can( 'edit_post', $id ) ) wp_die( 'Not allowed.' );
    check_admin_referer( 'sas_ebay_apply_category_' . $id . '_' . $category_id );
    update_post_meta( $id, '_sas_ebay_category_id', $category_id );
    $summary = sas_ebay_required_aspects_summary( $category_id );
    if ( ! is_wp_error( $summary ) ) update_post_meta( $id, '_sas_ebay_required_aspects', $summary );
    update_option( 'sas_ebay_admin_notice', array(
        'message' => is_wp_error($summary) ? 'Category selected, but item specifics could not be loaded: ' . $summary->get_error_message() : 'eBay category selected and item-specific requirements loaded.',
        'type' => is_wp_error($summary) ? 'error' : 'success',
        'time' => time(),
    ), false );
    wp_safe_redirect( get_edit_post_link( $id, 'raw' ) );
    exit;
} );

add_action( 'add_meta_boxes', function () {
    add_meta_box( 'sas-ebay-taxonomy', 'SAS eBay Category & Item Specifics', 'sas_ebay_render_taxonomy_box', 'product', 'normal', 'high' );
}, 25 );

function sas_ebay_render_taxonomy_box( $post ) {
    $id = $post->ID;
    $selected = (string) get_post_meta( $id, '_sas_ebay_category_id', true );
    $suggestions = get_post_meta( $id, '_sas_ebay_category_suggestions', true );
    $requirements = get_post_meta( $id, '_sas_ebay_required_aspects', true );
    if ( ! is_array($suggestions) ) $suggestions = array();
    if ( ! is_array($requirements) ) $requirements = array();

    echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url('admin-post.php?action=sas_ebay_suggest_category&product_id=' . $id), 'sas_ebay_suggest_category_' . $id ) ) . '">Suggest eBay Category</a></p>';
    echo '<p><strong>Selected category ID:</strong> ' . ( $selected ? '<code>' . esc_html($selected) . '</code>' : 'None yet' ) . '</p>';

    if ( $suggestions ) {
        echo '<table class="widefat striped"><thead><tr><th>Suggested category</th><th>Path</th><th></th></tr></thead><tbody>';
        foreach ( $suggestions as $suggestion ) {
            $cat = $suggestion['category'] ?? array();
            $cid = (string)($cat['categoryId'] ?? '');
            $name = (string)($cat['categoryName'] ?? '');
            $path = array();
            foreach ( array_reverse($suggestion['categoryTreeNodeAncestors'] ?? array()) as $ancestor ) {
                if ( !empty($ancestor['categoryName']) ) $path[] = $ancestor['categoryName'];
            }
            if ( $name ) $path[] = $name;
            $apply = $cid ? wp_nonce_url( admin_url('admin-post.php?action=sas_ebay_apply_category&product_id=' . $id . '&category_id=' . rawurlencode($cid)), 'sas_ebay_apply_category_' . $id . '_' . $cid ) : '';
            echo '<tr><td><strong>' . esc_html($name) . '</strong><br><code>' . esc_html($cid) . '</code></td><td>' . esc_html(implode(' → ', $path)) . '</td><td>' . ( $apply ? '<a class="button" href="' . esc_url($apply) . '">Use this category</a>' : '' ) . '</td></tr>';
        }
        echo '</tbody></table>';
    } else {
        echo '<p class="description">Click Suggest eBay Category and eBay will return the closest UK leaf categories based on the product title and identifying information.</p>';
    }

    if ( $requirements ) {
        echo '<h4 style="margin-top:20px">Required / recommended item specifics</h4><table class="widefat striped"><thead><tr><th>Specific</th><th>Priority</th><th>Example allowed values</th></tr></thead><tbody>';
        foreach ( $requirements as $row ) {
            echo '<tr><td>' . esc_html($row['name'] ?? '') . '</td><td>' . ( !empty($row['required']) ? '<strong>Required</strong>' : 'Recommended' ) . '</td><td>' . esc_html(implode(', ', array_slice($row['values'] ?? array(), 0, 8))) . '</td></tr>';
        }
        echo '</tbody></table><p class="description">These values come directly from eBay for the selected category. Enter the actual item-specific values in the SAS eBay Listing box before creating the final draft.</p>';
    }
}

add_action( 'sas_ebay_taxonomy_self_test', function () {
    $tree = sas_ebay_taxonomy_tree_id();
    $result = array( 'time' => current_time('mysql') );
    if ( is_wp_error($tree) ) {
        $result['ok'] = false; $result['error'] = $tree->get_error_message();
    } else {
        $result['ok'] = true; $result['categoryTreeId'] = $tree;
        $sample = sas_ebay_taxonomy_get( 'category_tree/' . rawurlencode($tree) . '/get_category_suggestions', array('q'=>'Makita DHS680 circular saw') );
        $result['sample_ok'] = !is_wp_error($sample);
        if ( is_wp_error($sample) ) $result['sample_error'] = $sample->get_error_message();
        else $result['sample_count'] = count($sample['categorySuggestions'] ?? array());
    }
    update_option( 'sas_ebay_taxonomy_self_test_result', $result, false );
} );
