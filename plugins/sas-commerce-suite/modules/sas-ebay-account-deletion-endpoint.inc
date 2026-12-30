<?php
/**
 * Plugin Name: SAS eBay Account Deletion Endpoint
 * Description: Handles eBay Marketplace Account Deletion verification challenges and notifications.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'sas-ebay/v1', '/account-deletion', array(
        array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'sas_ebay_account_deletion_verify',
            'permission_callback' => '__return_true',
        ),
        array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'sas_ebay_account_deletion_receive',
            'permission_callback' => '__return_true',
        ),
    ) );
} );

function sas_ebay_account_deletion_endpoint_url() {
    return rest_url( 'sas-ebay/v1/account-deletion' );
}

function sas_ebay_account_deletion_token() {
    $token = get_option( 'sas_ebay_account_deletion_verification_token', '' );
    return is_string( $token ) ? trim( $token ) : '';
}

function sas_ebay_account_deletion_verify( WP_REST_Request $request ) {
    $challenge = (string) $request->get_param( 'challenge_code' );
    $token     = sas_ebay_account_deletion_token();
    $endpoint  = sas_ebay_account_deletion_endpoint_url();

    if ( $challenge === '' || $token === '' ) {
        return new WP_REST_Response( array( 'error' => 'Missing challenge_code or verification token.' ), 400 );
    }

    $hash = hash( 'sha256', $challenge . $token . $endpoint );

    return new WP_REST_Response( array( 'challengeResponse' => $hash ), 200 );
}

function sas_ebay_account_deletion_receive( WP_REST_Request $request ) {
    $raw  = $request->get_body();
    $data = json_decode( $raw, true );

    if ( ! is_array( $data ) ) {
        return new WP_REST_Response( array( 'error' => 'Invalid JSON payload.' ), 400 );
    }

    $payload = array(
        'received_at' => current_time( 'mysql' ),
        'headers'     => array(
            'user_agent' => sanitize_text_field( (string) $request->get_header( 'user-agent' ) ),
        ),
        'payload'     => $data,
    );

    update_option( 'sas_ebay_account_deletion_last_notification', $payload, false );

    // Keep a short rolling log for audit purposes.
    $log = get_option( 'sas_ebay_account_deletion_notification_log', array() );
    if ( ! is_array( $log ) ) {
        $log = array();
    }
    $log[] = $payload;
    if ( count( $log ) > 50 ) {
        $log = array_slice( $log, -50 );
    }
    update_option( 'sas_ebay_account_deletion_notification_log', $log, false );

    /**
     * Fires after an eBay marketplace account deletion notification is received.
     * Future eBay integration code can hook here to anonymise/remove locally-held buyer data.
     */
    do_action( 'sas_ebay_account_deletion_received', $data );

    return new WP_REST_Response( array( 'status' => 'received' ), 200 );
}
