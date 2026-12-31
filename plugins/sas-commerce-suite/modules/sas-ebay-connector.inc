<?php
/**
 * Plugin Name: SAS eBay Connector
 * Description: Production eBay Sell API connector for SAS WooCommerce products. Creates eBay inventory items/offers as drafts, refreshes OAuth tokens, discovers business policies, and publishes only on explicit approval.
 * Version: 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Plain-text title for eBay: decode HTML entities such as &amp; (WordPress stores "&" as "&amp;"). */
function sas_ebay_plain_title( $title ) {
    $t = wp_strip_all_tags( (string) $title );
    for ( $i = 0; $i < 3; $i++ ) { $d = html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); if ( $d === $t ) break; $t = $d; }
    return trim( preg_replace( '/\s+/', ' ', $t ) );
}

final class SAS_Ebay_Connector {
    const MARKETPLACE = 'EBAY_GB';
    const API_BASE = 'https://api.ebay.com';

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
        add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
        add_action( 'save_post_product', array( __CLASS__, 'save_product_meta' ), 10, 2 );
        add_action( 'admin_post_sas_ebay_test', array( __CLASS__, 'handle_test' ) );
        add_action( 'admin_post_sas_ebay_sync_policies', array( __CLASS__, 'handle_sync_policies' ) );
        add_action( 'admin_post_sas_ebay_create_draft', array( __CLASS__, 'handle_create_draft' ) );
        add_action( 'admin_post_sas_ebay_publish_offer', array( __CLASS__, 'handle_publish_offer' ) );
        add_action( 'admin_post_sas_ebay_withdraw_offer', array( __CLASS__, 'handle_withdraw_offer' ) );
        add_action( 'admin_post_sas_ebay_save_settings', array( __CLASS__, 'handle_save_settings' ) );
    }

    private static function option( $name, $default = '' ) {
        return get_option( 'sas_ebay_' . $name, $default );
    }

    private static function set_option( $name, $value ) {
        return update_option( 'sas_ebay_' . $name, $value, false );
    }

    public static function get_access_token() {
        $token = (string) self::option( 'access_token', '' );
        $created = (int) self::option( 'access_token_created_at', 0 );
        $expires = (int) self::option( 'access_token_expires_in', 0 );
        if ( $token && $created && $expires && time() < ( $created + $expires - 300 ) ) {
            return $token;
        }
        return self::refresh_access_token();
    }

    public static function refresh_access_token() {
        $client_id = (string) self::option( 'client_id', '' );
        $secret = (string) self::option( 'client_secret', '' );
        $refresh = (string) self::option( 'refresh_token', '' );
        if ( ! $client_id || ! $secret || ! $refresh ) {
            return new WP_Error( 'sas_ebay_auth_missing', 'Missing eBay OAuth credentials or refresh token.' );
        }
        $response = wp_remote_post( self::API_BASE . '/identity/v1/oauth2/token', array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ),
            'body' => array(
                'grant_type' => 'refresh_token',
                'refresh_token' => $refresh,
            ),
        ) );
        if ( is_wp_error( $response ) ) return $response;
        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code !== 200 || empty( $body['access_token'] ) ) {
            return new WP_Error( 'sas_ebay_refresh_failed', self::extract_error( $body, 'eBay access-token refresh failed.' ) );
        }
        self::set_option( 'access_token', $body['access_token'] );
        self::set_option( 'access_token_created_at', time() );
        self::set_option( 'access_token_expires_in', (int) ( $body['expires_in'] ?? 7200 ) );
        if ( ! empty( $body['scope'] ) ) self::set_option( 'oauth_scope', $body['scope'] );
        return $body['access_token'];
    }

    private static function api( $method, $path, $body = null, $headers = array() ) {
        $token = self::get_access_token();
        if ( is_wp_error( $token ) ) return $token;
        $defaults = array(
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Content-Language' => 'en-GB',
            'X-EBAY-C-MARKETPLACE-ID' => self::MARKETPLACE,
        );
        $args = array(
            'method' => strtoupper( $method ),
            'timeout' => 40,
            'headers' => array_merge( $defaults, $headers ),
        );
        if ( $body !== null ) $args['body'] = wp_json_encode( $body );
        $response = wp_remote_request( self::API_BASE . $path, $args );
        if ( is_wp_error( $response ) ) return $response;
        $status = wp_remote_retrieve_response_code( $response );
        $raw = wp_remote_retrieve_body( $response );
        $decoded = $raw !== '' ? json_decode( $raw, true ) : array();
        if ( $status < 200 || $status >= 300 ) {
            return new WP_Error( 'sas_ebay_api_error', self::extract_error( $decoded, 'eBay API error (HTTP ' . $status . ').' ), array( 'status' => $status, 'response' => $decoded ) );
        }
        return is_array( $decoded ) ? $decoded : array();
    }

    private static function extract_error( $body, $fallback ) {
        if ( is_array( $body ) ) {
            if ( ! empty( $body['error_description'] ) ) return (string) $body['error_description'];
            if ( ! empty( $body['errors'][0]['longMessage'] ) ) return (string) $body['errors'][0]['longMessage'];
            if ( ! empty( $body['errors'][0]['message'] ) ) return (string) $body['errors'][0]['message'];
            if ( ! empty( $body['error'] ) ) return is_string( $body['error'] ) ? $body['error'] : $fallback;
        }
        return $fallback;
    }

    public static function connection_test() {
        $results = array();
        $results['inventory'] = self::api( 'GET', '/sell/inventory/v1/inventory_item?limit=1' );
        $results['fulfillment'] = self::api( 'GET', '/sell/account/v1/fulfillment_policy?marketplace_id=' . self::MARKETPLACE );
        $results['payment'] = self::api( 'GET', '/sell/account/v1/payment_policy?marketplace_id=' . self::MARKETPLACE );
        $results['return'] = self::api( 'GET', '/sell/account/v1/return_policy?marketplace_id=' . self::MARKETPLACE );
        return $results;
    }

    public static function sync_policies() {
        $map = array(
            'fulfillment' => '/sell/account/v1/fulfillment_policy?marketplace_id=' . self::MARKETPLACE,
            'payment' => '/sell/account/v1/payment_policy?marketplace_id=' . self::MARKETPLACE,
            'return' => '/sell/account/v1/return_policy?marketplace_id=' . self::MARKETPLACE,
        );
        $all = array();
        foreach ( $map as $key => $path ) {
            $res = self::api( 'GET', $path );
            if ( is_wp_error( $res ) ) return $res;
            $all[$key] = $res;
        }
        self::set_option( 'business_policies', $all );
        self::set_option( 'business_policies_synced_at', current_time( 'mysql' ) );
        return $all;
    }

    private static function product_images( WC_Product $product ) {
        $ids = array_filter( array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() ) );
        $urls = array();
        foreach ( array_slice( $ids, 0, 12 ) as $id ) {
            $url = wp_get_attachment_image_url( $id, 'full' );
            if ( $url && strpos( $url, 'https://' ) === 0 ) $urls[] = $url;
        }
        return array_values( array_unique( $urls ) );
    }

    private static function product_aspects( $product_id ) {
        $json = (string) get_post_meta( $product_id, '_sas_ebay_aspects_json', true );
        $decoded = json_decode( $json, true );
        if ( ! is_array( $decoded ) ) return array();
        $aspects = array();
        foreach ( $decoded as $name => $values ) {
            $name = trim( wp_strip_all_tags( (string) $name ) );
            if ( $name === '' ) continue;
            if ( ! is_array( $values ) ) $values = array( $values );
            $vals = array_values( array_filter( array_map( function( $v ) { return trim( wp_strip_all_tags( (string) $v ) ); }, $values ) ) );
            if ( $vals ) $aspects[$name] = $vals;
        }
        return $aspects;
    }

    public static function create_or_update_draft( $product_id ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) return new WP_Error( 'sas_ebay_product_missing', 'WooCommerce product not found.' );
        $sku = $product->get_sku();
        if ( ! $sku ) {
            $sku = 'SAS-' . $product_id;
            $product->set_sku( $sku );
            $product->save();
        }
        $condition = (string) get_post_meta( $product_id, '_sas_ebay_condition', true );
        if ( ! $condition ) $condition = 'USED_EXCELLENT';
        $description = $product->get_description();
        if ( ! $description ) $description = $product->get_short_description();
        $inventory = array(
            'availability' => array(
                'shipToLocationAvailability' => array( 'quantity' => max( 1, (int) $product->get_stock_quantity() ?: 1 ) ),
            ),
            'condition' => $condition,
            'product' => array(
                'title' => mb_substr( sas_ebay_plain_title( $product->get_name() ), 0, 80 ),
                'description' => wp_kses_post( $description ),
                'imageUrls' => self::product_images( $product ),
                'aspects' => self::product_aspects( $product_id ),
            ),
        );
        $inv_res = self::api( 'PUT', '/sell/inventory/v1/inventory_item/' . rawurlencode( $sku ), $inventory );
        if ( is_wp_error( $inv_res ) ) return $inv_res;

        $offer_id = (string) get_post_meta( $product_id, '_sas_ebay_offer_id', true );
        $category_id = (string) get_post_meta( $product_id, '_sas_ebay_category_id', true );
        $merchant_location = (string) self::option( 'merchant_location_key', '' );
        $fulfillment = (string) self::option( 'fulfillment_policy_id', '' );
        $payment = (string) self::option( 'payment_policy_id', '' );
        $return = (string) self::option( 'return_policy_id', '' );
        $price = (string) get_post_meta( $product_id, '_sas_ebay_price', true );
        if ( $price === '' ) $price = (string) $product->get_price();

        $offer = array(
            'sku' => $sku,
            'marketplaceId' => self::MARKETPLACE,
            'format' => 'FIXED_PRICE',
            'listingDescription' => wp_kses_post( $description ),
            'availableQuantity' => max( 1, (int) $product->get_stock_quantity() ?: 1 ),
        );
        if ( $category_id ) $offer['categoryId'] = $category_id;
        if ( $merchant_location ) $offer['merchantLocationKey'] = $merchant_location;
        if ( $price !== '' ) $offer['pricingSummary'] = array( 'price' => array( 'value' => number_format( (float) $price, 2, '.', '' ), 'currency' => 'GBP' ) );
        $policies = array();
        if ( $fulfillment ) $policies['fulfillmentPolicyId'] = $fulfillment;
        if ( $payment ) $policies['paymentPolicyId'] = $payment;
        if ( $return ) $policies['returnPolicyId'] = $return;
        if ( $policies ) $offer['listingPolicies'] = $policies;

        if ( $offer_id ) {
            unset( $offer['sku'], $offer['marketplaceId'], $offer['format'] );
            $offer_res = self::api( 'PUT', '/sell/inventory/v1/offer/' . rawurlencode( $offer_id ), $offer );
        } else {
            $offer_res = self::api( 'POST', '/sell/inventory/v1/offer', $offer );
        }
        if ( is_wp_error( $offer_res ) ) return $offer_res;
        if ( ! $offer_id && ! empty( $offer_res['offerId'] ) ) {
            $offer_id = (string) $offer_res['offerId'];
            update_post_meta( $product_id, '_sas_ebay_offer_id', $offer_id );
        }
        // Revising a live listing must not mark it as a draft on the site.
        if ( get_post_meta( $product_id, '_sas_ebay_status', true ) !== 'published' ) update_post_meta( $product_id, '_sas_ebay_status', 'draft' );
        update_post_meta( $product_id, '_sas_ebay_last_sync', current_time( 'mysql' ) );
        return array( 'sku' => $sku, 'offerId' => $offer_id, 'inventory' => $inv_res, 'offer' => $offer_res );
    }

    public static function publish_offer( $product_id ) {
        $offer_id = (string) get_post_meta( $product_id, '_sas_ebay_offer_id', true );
        if ( ! $offer_id ) return new WP_Error( 'sas_ebay_no_offer', 'Create the eBay draft first.' );
        $res = self::api( 'POST', '/sell/inventory/v1/offer/' . rawurlencode( $offer_id ) . '/publish', array() );
        if ( is_wp_error( $res ) ) return $res;
        update_post_meta( $product_id, '_sas_ebay_status', 'published' );
        if ( ! empty( $res['listingId'] ) ) update_post_meta( $product_id, '_sas_ebay_listing_id', sanitize_text_field( $res['listingId'] ) );
        update_post_meta( $product_id, '_sas_ebay_last_sync', current_time( 'mysql' ) );
        return $res;
    }

    public static function withdraw_offer( $product_id ) {
        $offer_id = (string) get_post_meta( $product_id, '_sas_ebay_offer_id', true );
        if ( ! $offer_id ) return new WP_Error( 'sas_ebay_no_offer', 'No eBay offer ID is stored.' );
        $res = self::api( 'POST', '/sell/inventory/v1/offer/' . rawurlencode( $offer_id ) . '/withdraw', array() );
        if ( is_wp_error( $res ) ) return $res;
        update_post_meta( $product_id, '_sas_ebay_status', 'withdrawn' );
        return $res;
    }

    public static function admin_menu() {
        add_submenu_page( 'woocommerce', 'SAS eBay Connector', 'SAS eBay Connector', 'manage_woocommerce', 'sas-ebay-connector', array( __CLASS__, 'render_admin_page' ) );
    }

    public static function add_meta_box() {
        add_meta_box( 'sas-ebay-listing', 'SAS eBay Listing', array( __CLASS__, 'render_meta_box' ), 'product', 'side', 'high' );
    }

    public static function render_meta_box( $post ) {
        wp_nonce_field( 'sas_ebay_product_meta', 'sas_ebay_product_meta_nonce' );
        $category = get_post_meta( $post->ID, '_sas_ebay_category_id', true );
        $price = get_post_meta( $post->ID, '_sas_ebay_price', true );
        $condition = get_post_meta( $post->ID, '_sas_ebay_condition', true ) ?: 'USED_EXCELLENT';
        $aspects = get_post_meta( $post->ID, '_sas_ebay_aspects_json', true );
        $offer_id = get_post_meta( $post->ID, '_sas_ebay_offer_id', true );
        $listing_id = get_post_meta( $post->ID, '_sas_ebay_listing_id', true );
        $status = get_post_meta( $post->ID, '_sas_ebay_status', true ) ?: 'not sent';
        echo '<p><strong>Status:</strong> ' . esc_html( ucfirst( $status ) ) . '</p>';
        if ( $offer_id ) echo '<p><strong>Offer ID:</strong><br><code>' . esc_html( $offer_id ) . '</code></p>';
        if ( $listing_id ) echo '<p><strong>Listing ID:</strong><br><code>' . esc_html( $listing_id ) . '</code></p>';
        echo '<p><label><strong>eBay category ID</strong></label><br><input type="text" name="sas_ebay_category_id" value="' . esc_attr( $category ) . '" style="width:100%"></p>';
        echo '<p><label><strong>eBay price override (£)</strong></label><br><input type="number" step="0.01" min="0" name="sas_ebay_price" value="' . esc_attr( $price ) . '" style="width:100%" placeholder="Uses WooCommerce price"></p>';
        echo '<p><label><strong>Condition</strong></label><br><select name="sas_ebay_condition" style="width:100%">';
        foreach ( array( 'NEW' => 'New', 'LIKE_NEW' => 'Like new', 'NEW_OTHER' => 'New other', 'USED_EXCELLENT' => 'Used - excellent', 'USED_VERY_GOOD' => 'Used - very good', 'USED_GOOD' => 'Used - good', 'USED_ACCEPTABLE' => 'Used - acceptable', 'FOR_PARTS_OR_NOT_WORKING' => 'For parts / not working' ) as $value => $label ) {
            echo '<option value="' . esc_attr( $value ) . '" ' . selected( $condition, $value, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label><strong>Item specifics JSON</strong></label><br><textarea name="sas_ebay_aspects_json" rows="6" style="width:100%" placeholder=' . "'{\"Brand\":[\"Makita\"],\"Model\":[\"DHS680\"]}'" . '>' . esc_textarea( $aspects ) . '</textarea></p>';
        echo '<p><a class="button button-primary" style="width:100%;text-align:center;margin-bottom:8px" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_ebay_create_draft&product_id=' . $post->ID ), 'sas_ebay_create_draft_' . $post->ID ) ) . '">Create / Update eBay Draft</a></p>';
        if ( $offer_id ) {
            echo '<p><a class="button" style="width:100%;text-align:center;margin-bottom:8px" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_ebay_publish_offer&product_id=' . $post->ID ), 'sas_ebay_publish_offer_' . $post->ID ) ) . '" onclick="return confirm(\'Publish this offer live on eBay?\')">Publish Live on eBay</a></p>';
            echo '<p><a class="button" style="width:100%;text-align:center" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_ebay_withdraw_offer&product_id=' . $post->ID ), 'sas_ebay_withdraw_offer_' . $post->ID ) ) . '" onclick="return confirm(\'Withdraw this eBay offer?\')">Withdraw eBay Offer</a></p>';
        }
    }

    public static function save_product_meta( $post_id, $post ) {
        if ( ! isset( $_POST['sas_ebay_product_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sas_ebay_product_meta_nonce'] ) ), 'sas_ebay_product_meta' ) ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        $fields = array(
            '_sas_ebay_category_id' => 'sas_ebay_category_id',
            '_sas_ebay_price' => 'sas_ebay_price',
            '_sas_ebay_condition' => 'sas_ebay_condition',
        );
        foreach ( $fields as $meta => $field ) {
            if ( isset( $_POST[$field] ) ) update_post_meta( $post_id, $meta, sanitize_text_field( wp_unslash( $_POST[$field] ) ) );
        }
        if ( isset( $_POST['sas_ebay_aspects_json'] ) ) update_post_meta( $post_id, '_sas_ebay_aspects_json', wp_unslash( $_POST['sas_ebay_aspects_json'] ) );
    }

    private static function redirect_notice( $message, $type = 'success', $product_id = 0 ) {
        self::set_option( 'admin_notice', array( 'message' => $message, 'type' => $type, 'time' => time() ) );
        $url = $product_id ? get_edit_post_link( $product_id, 'raw' ) : admin_url( 'admin.php?page=sas-ebay-connector' );
        wp_safe_redirect( $url ); exit;
    }

    public static function handle_create_draft() {
        $id = absint( $_GET['product_id'] ?? 0 );
        if ( ! current_user_can( 'edit_post', $id ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'sas_ebay_create_draft_' . $id ) ) wp_die( 'Not allowed.' );
        $res = self::create_or_update_draft( $id );
        self::redirect_notice( is_wp_error( $res ) ? $res->get_error_message() : 'eBay draft created/updated successfully.', is_wp_error( $res ) ? 'error' : 'success', $id );
    }

    public static function handle_publish_offer() {
        $id = absint( $_GET['product_id'] ?? 0 );
        if ( ! current_user_can( 'edit_post', $id ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'sas_ebay_publish_offer_' . $id ) ) wp_die( 'Not allowed.' );
        $res = self::publish_offer( $id );
        self::redirect_notice( is_wp_error( $res ) ? $res->get_error_message() : 'eBay offer published successfully.', is_wp_error( $res ) ? 'error' : 'success', $id );
    }

    public static function handle_withdraw_offer() {
        $id = absint( $_GET['product_id'] ?? 0 );
        if ( ! current_user_can( 'edit_post', $id ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'sas_ebay_withdraw_offer_' . $id ) ) wp_die( 'Not allowed.' );
        $res = self::withdraw_offer( $id );
        self::redirect_notice( is_wp_error( $res ) ? $res->get_error_message() : 'eBay offer withdrawn.', is_wp_error( $res ) ? 'error' : 'success', $id );
    }

    public static function handle_test() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_ebay_test' );
        $res = self::connection_test();
        $errors = array();
        foreach ( $res as $name => $part ) if ( is_wp_error( $part ) ) $errors[] = ucfirst( $name ) . ': ' . $part->get_error_message();
        self::set_option( 'last_connection_test', array( 'time' => current_time( 'mysql' ), 'ok' => empty( $errors ), 'errors' => $errors ) );
        self::redirect_notice( $errors ? implode( ' | ', $errors ) : 'eBay Production connection and required Sell API scopes are working.', $errors ? 'error' : 'success' );
    }

    public static function handle_sync_policies() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_ebay_sync_policies' );
        $res = self::sync_policies();
        self::redirect_notice( is_wp_error( $res ) ? $res->get_error_message() : 'eBay business policies downloaded.', is_wp_error( $res ) ? 'error' : 'success' );
    }

    public static function handle_save_settings() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_ebay_save_settings' );
        foreach ( array( 'merchant_location_key', 'fulfillment_policy_id', 'payment_policy_id', 'return_policy_id' ) as $field ) {
            self::set_option( $field, sanitize_text_field( wp_unslash( $_POST[$field] ?? '' ) ) );
        }
        self::redirect_notice( 'eBay connector defaults saved.' );
    }

    private static function policy_options( $type, $selected ) {
        $all = self::option( 'business_policies', array() );
        $data = is_array( $all ) && isset( $all[$type] ) ? $all[$type] : array();
        $key = $type === 'fulfillment' ? 'fulfillmentPolicies' : ( $type === 'payment' ? 'paymentPolicies' : 'returnPolicies' );
        $idkey = $type === 'fulfillment' ? 'fulfillmentPolicyId' : ( $type === 'payment' ? 'paymentPolicyId' : 'returnPolicyId' );
        $html = '<option value="">Select a policy</option>';
        foreach ( $data[$key] ?? array() as $policy ) {
            $id = (string) ( $policy[$idkey] ?? '' );
            $name = (string) ( $policy['name'] ?? $id );
            if ( $id ) $html .= '<option value="' . esc_attr( $id ) . '" ' . selected( $selected, $id, false ) . '>' . esc_html( $name . ' (' . $id . ')' ) . '</option>';
        }
        return $html;
    }

    public static function render_admin_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $notice = self::option( 'admin_notice', array() );
        if ( is_array( $notice ) && ! empty( $notice['message'] ) && time() - (int) ( $notice['time'] ?? 0 ) < 120 ) {
            $class = ( $notice['type'] ?? '' ) === 'error' ? 'notice notice-error' : 'notice notice-success';
            echo '<div class="' . esc_attr( $class ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
            self::set_option( 'admin_notice', array() );
        }
        $test = self::option( 'last_connection_test', array() );
        $synced = self::option( 'business_policies_synced_at', '' );
        ?>
        <div class="wrap"><h1>SAS eBay Connector</h1>
        <p>Production connector for <strong>eBay UK</strong>. Products are created as <strong>draft offers</strong>; nothing is published until you click Publish Live on eBay.</p>
        <table class="widefat striped" style="max-width:980px;margin:20px 0"><tbody>
        <tr><th style="width:260px">Production OAuth</th><td><?php echo self::option('refresh_token') ? '<strong style="color:#137333">Connected</strong>' : '<strong style="color:#b32d2e">Not connected</strong>'; ?></td></tr>
        <tr><th>Marketplace</th><td>eBay UK (EBAY_GB)</td></tr>
        <tr><th>Last connection test</th><td><?php echo esc_html( $test['time'] ?? 'Not run yet' ); ?><?php if ( isset($test['ok']) ) echo $test['ok'] ? ' — OK' : ' — Failed'; ?></td></tr>
        <tr><th>Business policies synced</th><td><?php echo esc_html( $synced ?: 'Not yet' ); ?></td></tr>
        </tbody></table>
        <p><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=sas_ebay_test'), 'sas_ebay_test' ) ); ?>">Test eBay Connection</a> <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=sas_ebay_sync_policies'), 'sas_ebay_sync_policies' ) ); ?>">Download Business Policies</a></p>
        <hr><h2>Listing defaults</h2>
        <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>"><input type="hidden" name="action" value="sas_ebay_save_settings"><?php wp_nonce_field('sas_ebay_save_settings'); ?>
        <table class="form-table"><tbody>
        <tr><th><label>Merchant location key</label></th><td><input class="regular-text" name="merchant_location_key" value="<?php echo esc_attr( self::option('merchant_location_key') ); ?>"><p class="description">Required before publishing. We can create this once the dispatch/collection address is confirmed.</p></td></tr>
        <tr><th><label>Fulfilment policy</label></th><td><select name="fulfillment_policy_id"><?php echo self::policy_options('fulfillment', self::option('fulfillment_policy_id')); ?></select></td></tr>
        <tr><th><label>Payment policy</label></th><td><select name="payment_policy_id"><?php echo self::policy_options('payment', self::option('payment_policy_id')); ?></select></td></tr>
        <tr><th><label>Return policy</label></th><td><select name="return_policy_id"><?php echo self::policy_options('return', self::option('return_policy_id')); ?></select></td></tr>
        </tbody></table><?php submit_button('Save eBay Defaults'); ?></form>
        <hr><h2>Product workflow</h2><p>Open any WooCommerce product and use the <strong>SAS eBay Listing</strong> box. Add an eBay category ID, optional eBay-only price, condition and item specifics, then create/update the eBay draft. Publishing is a separate explicit action.</p>
        </div>
        <?php
    }
}

SAS_Ebay_Connector::init();
