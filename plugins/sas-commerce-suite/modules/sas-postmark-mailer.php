<?php
/**
 * Plugin Name: SAS Postmark Mailer
 * Description: Routes WordPress and WooCommerce email through Postmark SMTP and records basic delivery diagnostics.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function sas_postmark_server_token() {
    $token = get_option( 'sas_postmark_server_token', '' );
    return is_string( $token ) ? trim( $token ) : '';
}

add_action( 'phpmailer_init', function ( $phpmailer ) {
    $token = sas_postmark_server_token();
    if ( $token === '' ) {
        return;
    }

    $phpmailer->isSMTP();
    $phpmailer->Host       = 'smtp.postmarkapp.com';
    $phpmailer->Port       = 587;
    $phpmailer->SMTPAuth   = true;
    $phpmailer->SMTPSecure = 'tls';
    $phpmailer->Username   = $token;
    $phpmailer->Password   = $token;
    $phpmailer->Timeout    = 20;
    $phpmailer->CharSet    = 'UTF-8';
}, 20 );

add_filter( 'wp_mail_from', function () {
    return 'sell@specialistauctionservices.com';
}, 20 );

add_filter( 'wp_mail_from_name', function () {
    return 'Specialist Auction Services';
}, 20 );

add_action( 'wp_mail_failed', function ( $error ) {
    update_option( 'sas_postmark_last_failure', array(
        'time'    => current_time( 'mysql' ),
        'message' => $error instanceof WP_Error ? $error->get_error_message() : 'Unknown mail error',
    ), false );
} );

add_action( 'wp_mail_succeeded', function ( $mail_data ) {
    update_option( 'sas_postmark_last_success', array(
        'time'    => current_time( 'mysql' ),
        'to'      => isset( $mail_data['to'] ) ? (array) $mail_data['to'] : array(),
        'subject' => isset( $mail_data['subject'] ) ? sanitize_text_field( $mail_data['subject'] ) : '',
    ), false );
} );

add_action( 'sas_postmark_send_test', function () {
    $recipient = get_option( 'admin_email' );
    if ( ! is_email( $recipient ) ) {
        update_option( 'sas_postmark_last_failure', array(
            'time'    => current_time( 'mysql' ),
            'message' => 'The WordPress administration email address is invalid.',
        ), false );
        return;
    }

    wp_mail(
        $recipient,
        'Specialist Auction Services email delivery test',
        "This is a Postmark delivery test from Specialist Auction Services.\n\nIf you received this message, WordPress and WooCommerce email routing is active."
    );
} );
