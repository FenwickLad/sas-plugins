<?php
/**
 * Plugin Name: SAS My Account Content Spacing
 * Description: Adds internal spacing to the WooCommerce account content panel.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'wp_enqueue_scripts', function () {
    if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
        return;
    }

    $css = <<<'CSS'
body.woocommerce-account .woocommerce-MyAccount-content {
    padding: 30px 34px 34px;
    border: 1px solid #d8dfeb;
    border-radius: 4px;
    background: #fff;
    box-shadow: 0 8px 24px rgba(14,30,70,.05);
}

body.woocommerce-account .woocommerce-MyAccount-content .woocommerce-message,
body.woocommerce-account .woocommerce-MyAccount-content .woocommerce-info,
body.woocommerce-account .woocommerce-MyAccount-content .woocommerce-error {
    margin-left: 0;
    margin-right: 0;
}

body.woocommerce-account .woocommerce-MyAccount-content > p {
    margin: 0 0 22px;
}

body.woocommerce-account .woocommerce-MyAccount-content > p:last-child {
    margin-bottom: 0;
}

@media (max-width: 700px) {
    body.woocommerce-account .woocommerce-MyAccount-content {
        padding: 22px 20px 26px;
    }
}
CSS;

    wp_register_style( 'sas-my-account-content-spacing', false, array( 'sas-my-account-layout' ), '1.0.0' );
    wp_enqueue_style( 'sas-my-account-content-spacing' );
    wp_add_inline_style( 'sas-my-account-content-spacing', $css );
}, 70 );
