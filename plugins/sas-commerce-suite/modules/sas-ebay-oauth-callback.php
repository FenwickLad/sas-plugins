<?php
/**
 * Plugin Name: SAS eBay OAuth Callback
 * Description: Handles eBay OAuth accepted/declined redirects for Specialist Auction Services.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'sas-ebay/v1', '/oauth/callback', array(
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => 'sas_ebay_oauth_callback',
        'permission_callback' => '__return_true',
    ) );

    register_rest_route( 'sas-ebay/v1', '/oauth/declined', array(
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => 'sas_ebay_oauth_declined',
        'permission_callback' => '__return_true',
    ) );
} );

function sas_ebay_oauth_html_response( $title, $message, $status = 200 ) {
    $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title></head><body style="margin:0;background:#f3f6fb;font-family:Arial,Helvetica,sans-serif;color:#172033"><main style="max-width:720px;margin:70px auto;padding:0 20px"><div style="background:#fff;border:1px solid #dbe2ee;border-radius:14px;padding:34px;box-shadow:0 16px 40px rgba(7,23,71,.08)"><div style="font-weight:800;letter-spacing:2px;color:#b58a2a;font-size:12px;margin-bottom:10px">SPECIALIST AUCTION SERVICES</div><h1 style="margin:0 0 14px;color:#071747;font-size:32px">' . esc_html( $title ) . '</h1><p style="font-size:17px;line-height:1.7;margin:0">' . wp_kses_post( $message ) . '</p><p style="margin:24px 0 0"><a href="' . esc_url( admin_url() ) . '" style="display:inline-block;background:#0b1f5e;color:#fff;text-decoration:none;padding:12px 18px;border-radius:8px;font-weight:700">Return to WordPress</a></p></div></main></body></html>';
    return new WP_REST_Response( $html, $status, array( 'Content-Type' => 'text/html; charset=UTF-8' ) );
}

function sas_ebay_oauth_callback( WP_REST_Request $request ) {
    $code  = (string) $request->get_param( 'code' );
    $state = (string) $request->get_param( 'state' );
    $error = (string) $request->get_param( 'error' );

    update_option( 'sas_ebay_oauth_last_callback', array(
        'received_at' => current_time( 'mysql' ),
        'has_code'    => $code !== '',
        'state'       => sanitize_text_field( $state ),
        'error'       => sanitize_text_field( $error ),
    ), false );

    if ( $error !== '' ) {
        return sas_ebay_oauth_html_response( 'eBay connection was not completed', 'eBay returned: <strong>' . esc_html( $error ) . '</strong>. No account connection was saved.', 400 );
    }

    if ( $code === '' ) {
        return sas_ebay_oauth_html_response( 'eBay callback received', 'The callback endpoint is working, but no OAuth authorisation code was included.', 400 );
    }

    // Store the short-lived code temporarily. The main connector will exchange it for tokens.
    set_transient( 'sas_ebay_oauth_authorization_code', $code, 10 * MINUTE_IN_SECONDS );

    return sas_ebay_oauth_html_response( 'eBay authorisation received', 'The SAS website received the eBay authorisation successfully. You can now return to the SAS administration area to complete the connection.' );
}

function sas_ebay_oauth_declined( WP_REST_Request $request ) {
    update_option( 'sas_ebay_oauth_last_decline', array(
        'received_at' => current_time( 'mysql' ),
    ), false );

    return sas_ebay_oauth_html_response( 'eBay access declined', 'No changes were made. You can return to WordPress and start the eBay connection again whenever you are ready.' );
}
