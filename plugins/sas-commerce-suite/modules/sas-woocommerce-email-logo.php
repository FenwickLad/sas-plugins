<?php
/**
 * Plugin Name: SAS WooCommerce Email Logo
 * Description: Displays and styles the SAS logo in WooCommerce transactional emails.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter( 'woocommerce_email_styles', function ( $css ) {
    $css .= <<<'CSS'

/* SAS email logo */
#template_header_image {
    padding: 24px 34px 10px !important;
    background: #071747 !important;
    text-align: left !important;
}

#template_header_image p {
    margin: 0 !important;
}

#template_header_image img {
    display: block !important;
    width: 84px !important;
    max-width: 84px !important;
    height: auto !important;
    margin: 0 !important;
    border: 0 !important;
}

#template_header h1:before {
    display: none !important;
    content: none !important;
}

#template_header h1,
#template_header h1 a {
    padding-top: 12px !important;
}

@media only screen and (max-width: 700px) {
    #template_header_image {
        padding-left: 22px !important;
        padding-right: 22px !important;
    }

    #template_header_image img {
        width: 72px !important;
        max-width: 72px !important;
    }
}
CSS;

    return $css;
}, 40 );
