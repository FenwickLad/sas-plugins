<?php
/**
 * Plugin Name: SAS WooCommerce Email Theme
 * Description: Applies Specialist Auction Services branding to all WooCommerce transactional emails.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter( 'woocommerce_email_styles', function ( $css, $email ) {
    $sas_css = <<<'CSS'
/* Specialist Auction Services email branding */
body {
    margin: 0 !important;
    padding: 0 !important;
    background-color: #f3f6fb !important;
    color: #172033 !important;
    font-family: Arial, Helvetica, sans-serif !important;
}

#wrapper {
    width: 100% !important;
    padding: 34px 16px 46px !important;
    background-color: #f3f6fb !important;
}

#template_container {
    width: 100% !important;
    max-width: 680px !important;
    border: 1px solid #dbe2ee !important;
    border-radius: 14px !important;
    overflow: hidden !important;
    background-color: #ffffff !important;
    box-shadow: 0 18px 45px rgba(7, 23, 71, 0.10) !important;
}

#template_header {
    background: #071747 !important;
    border-bottom: 0 !important;
}

#template_header h1,
#template_header h1 a {
    margin: 0 !important;
    padding: 28px 34px 24px !important;
    color: #ffffff !important;
    font-size: 28px !important;
    line-height: 1.2 !important;
    font-weight: 800 !important;
    letter-spacing: -0.5px !important;
    text-decoration: none !important;
}

#template_header h1:before {
    content: "SAS";
    display: block;
    margin-bottom: 10px;
    color: #d1a23a;
    font-size: 14px;
    line-height: 1;
    font-weight: 800;
    letter-spacing: 4px;
}

#template_body td,
#body_content td {
    color: #172033 !important;
}

#body_content {
    background-color: #ffffff !important;
}

#body_content > table > tbody > tr > td,
#body_content_inner {
    padding: 34px !important;
}

#body_content_inner p {
    margin: 0 0 18px !important;
    color: #475467 !important;
    font-size: 16px !important;
    line-height: 1.75 !important;
}

#body_content_inner h1,
#body_content_inner h2,
#body_content_inner h3 {
    color: #071747 !important;
    font-weight: 800 !important;
    line-height: 1.25 !important;
}

#body_content_inner h2 {
    margin: 28px 0 14px !important;
    font-size: 24px !important;
}

#body_content_inner a {
    color: #0b1f5e !important;
    font-weight: 700 !important;
}

#body_content_inner a.button,
#body_content_inner .button,
#body_content_inner a[href*="reset_password"],
#body_content_inner a[href*="lost-password"],
#body_content_inner a[href*="my-account"] {
    display: inline-block !important;
    margin: 8px 0 6px !important;
    padding: 13px 20px !important;
    border-radius: 8px !important;
    background: #b58a2a !important;
    color: #ffffff !important;
    font-weight: 800 !important;
    text-decoration: none !important;
}

table.td,
.woocommerce-table,
.order_details {
    border-collapse: separate !important;
    border-spacing: 0 !important;
    border: 1px solid #dbe2ee !important;
    border-radius: 10px !important;
    overflow: hidden !important;
}

table.td th,
table.td td,
.woocommerce-table th,
.woocommerce-table td,
.order_details th,
.order_details td {
    padding: 13px 14px !important;
    border-color: #e6ebf2 !important;
    color: #172033 !important;
}

table.td th,
.woocommerce-table th,
.order_details th {
    background: #f6f8fb !important;
    color: #071747 !important;
    font-weight: 800 !important;
}

#template_footer {
    background: #071747 !important;
}

#template_footer td {
    padding: 24px 34px !important;
}

#template_footer #credit,
#template_footer #credit p,
#template_footer #credit a {
    color: rgba(255,255,255,0.72) !important;
    font-size: 12px !important;
    line-height: 1.7 !important;
    text-align: center !important;
    text-decoration: none !important;
}

@media only screen and (max-width: 700px) {
    #wrapper {
        padding: 18px 8px 28px !important;
    }

    #template_header h1,
    #body_content > table > tbody > tr > td,
    #body_content_inner,
    #template_footer td {
        padding-left: 22px !important;
        padding-right: 22px !important;
    }

    #template_header h1 {
        font-size: 24px !important;
    }
}
CSS;

    return $css . "\n" . $sas_css;
}, 20, 2 );

add_filter( 'woocommerce_email_footer_text', function ( $text ) {
    return 'Specialist Auction Services<br>Live auctions &bull; Buy It Now &bull; Specialist asset sales<br><a href="https://specialistauctionservices.com/">specialistauctionservices.com</a>';
} );

add_filter( 'woocommerce_email_from_name', function () {
    return 'Specialist Auction Services';
} );

add_filter( 'woocommerce_email_from_address', function () {
    return 'sell@specialistauctionservices.com';
} );
