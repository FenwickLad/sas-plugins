<?php
/**
 * Plugin Name: SAS eBay OAuth Token Exchange
 * Description: Exchanges the temporary eBay OAuth authorization code for production access and refresh tokens.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'sas_ebay_exchange_oauth_code', function () {
    $code = get_transient( 'sas_ebay_oauth_authorization_code' );
    $client_id = (string) get_option( 'sas_ebay_client_id', '' );
    $client_secret = (string) get_option( 'sas_ebay_client_secret', '' );
    $runame = (string) get_option( 'sas_ebay_runame', '' );

    if ( ! $code || ! $client_id || ! $client_secret || ! $runame ) {
        update_option( 'sas_ebay_token_exchange_status', array(
            'ok' => false,
            'time' => current_time( 'mysql' ),
            'message' => 'Missing authorization code or eBay OAuth credentials.'
        ), false );
        return;
    }

    $response = wp_remote_post( 'https://api.ebay.com/identity/v1/oauth2/token', array(
        'timeout' => 30,
        'headers' => array(
            'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $client_secret ),
            'Content-Type'  => 'application/x-www-form-urlencoded',
        ),
        'body' => array(
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $runame,
        ),
    ) );

    if ( is_wp_error( $response ) ) {
        update_option( 'sas_ebay_token_exchange_status', array(
            'ok' => false,
            'time' => current_time( 'mysql' ),
            'message' => $response->get_error_message()
        ), false );
        return;
    }

    $status = wp_remote_retrieve_response_code( $response );
    $body = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( $status !== 200 || ! is_array( $body ) || empty( $body['access_token'] ) ) {
        update_option( 'sas_ebay_token_exchange_status', array(
            'ok' => false,
            'time' => current_time( 'mysql' ),
            'http_status' => $status,
            'message' => is_array( $body ) ? ( $body['error_description'] ?? $body['error'] ?? 'Unknown eBay token error' ) : 'Invalid eBay token response'
        ), false );
        return;
    }

    update_option( 'sas_ebay_access_token', $body['access_token'], false );
    update_option( 'sas_ebay_access_token_expires_in', (int) ( $body['expires_in'] ?? 0 ), false );
    update_option( 'sas_ebay_access_token_created_at', time(), false );

    if ( ! empty( $body['refresh_token'] ) ) {
        update_option( 'sas_ebay_refresh_token', $body['refresh_token'], false );
        update_option( 'sas_ebay_refresh_token_expires_in', (int) ( $body['refresh_token_expires_in'] ?? 0 ), false );
    }

    if ( ! empty( $body['scope'] ) ) {
        update_option( 'sas_ebay_oauth_scope', $body['scope'], false );
    }

    delete_transient( 'sas_ebay_oauth_authorization_code' );

    update_option( 'sas_ebay_token_exchange_status', array(
        'ok' => true,
        'time' => current_time( 'mysql' ),
        'has_refresh_token' => ! empty( $body['refresh_token'] ),
        'access_expires_in' => (int) ( $body['expires_in'] ?? 0 ),
        'refresh_expires_in' => (int) ( $body['refresh_token_expires_in'] ?? 0 ),
        'scope' => (string) ( $body['scope'] ?? '' ),
    ), false );
} );
