<?php
/**
 * Plugin Name: SAS Alert Email Notifier
 * Description: Sends important SAS Commerce alerts to the site administration/sales mailbox when a new warning or critical alert is created.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'added_post_meta', function( $meta_id, $object_id, $meta_key, $meta_value ) {
    if ( $meta_key !== '_sas_alert_status' || $meta_value !== 'open' || get_post_type( $object_id ) !== 'sas_ops_alert' ) { return; }
    if ( get_post_meta( $object_id, '_sas_alert_email_sent', true ) ) { return; }
    $severity = (string) get_post_meta( $object_id, '_sas_alert_severity', true );
    if ( ! in_array( $severity, array( 'warning','critical' ), true ) ) { return; }
    $to = 'sell@specialistauctionservices.com';
    $subject = '[SAS ' . strtoupper( $severity ) . '] ' . get_the_title( $object_id );
    $body = (string) get_post_meta( $object_id, '_sas_alert_message', true );
    $body .= "\n\nOpen WooCommerce → Alerts Centre to review this alert.";
    if ( wp_mail( $to, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) ) ) {
        update_post_meta( $object_id, '_sas_alert_email_sent', current_time( 'mysql' ) );
    }
}, 20, 4 );
