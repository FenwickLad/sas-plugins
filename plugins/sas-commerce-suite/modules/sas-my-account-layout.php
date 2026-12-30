<?php
/**
 * Plugin Name: SAS My Account Layout
 * Description: Improves spacing, alignment and responsive layout on the WooCommerce My Account page.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'wp_enqueue_scripts', function () {
    if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
        return;
    }

    $css = <<<'CSS'
/* SAS — WooCommerce My Account layout */
body.woocommerce-account main,
body.woocommerce-account .site-main,
body.woocommerce-account .content-area {
    width: 100%;
}

body.woocommerce-account .site-main,
body.woocommerce-account main.site-main {
    padding-top: 0;
    padding-bottom: 0;
}

body.woocommerce-account .page-header,
body.woocommerce-account .entry-header,
body.woocommerce-account .page-content,
body.woocommerce-account .entry-content {
    width: min(1260px, calc(100% - 48px));
    margin-left: auto;
    margin-right: auto;
}

body.woocommerce-account .page-header,
body.woocommerce-account .entry-header {
    padding-top: 34px;
    margin-bottom: 20px;
}

body.woocommerce-account .page-title,
body.woocommerce-account .entry-title {
    margin: 0;
    color: #172033;
    font-size: clamp(38px, 4vw, 50px);
    line-height: 1.08;
    letter-spacing: -1.5px;
}

body.woocommerce-account .page-content,
body.woocommerce-account .entry-content {
    padding-bottom: 54px;
}

body.woocommerce-account .woocommerce {
    display: grid;
    grid-template-columns: 300px minmax(0, 1fr);
    gap: 28px;
    align-items: start;
    width: 100%;
}

body.woocommerce-account .woocommerce::before,
body.woocommerce-account .woocommerce::after {
    display: none;
}

body.woocommerce-account .woocommerce-MyAccount-navigation,
body.woocommerce-account .woocommerce-MyAccount-content {
    float: none;
    width: auto;
    margin: 0;
}

body.woocommerce-account .woocommerce-MyAccount-navigation {
    position: relative;
}

body.woocommerce-account .woocommerce-MyAccount-navigation ul {
    margin: 0;
    padding: 0;
    overflow: hidden;
    border: 1px solid #d8dfeb;
    border-radius: 4px;
    background: #fff;
    list-style: none;
}

body.woocommerce-account .woocommerce-MyAccount-navigation li {
    margin: 0;
    border-bottom: 1px solid #d8dfeb;
}

body.woocommerce-account .woocommerce-MyAccount-navigation li:last-child {
    border-bottom: 0;
}

body.woocommerce-account .woocommerce-MyAccount-navigation a {
    display: flex;
    align-items: center;
    min-height: 57px;
    padding: 14px 18px;
    color: #0b1f5e;
    font-weight: 800;
    line-height: 1.35;
    text-decoration: none;
    transition: background-color .2s ease, color .2s ease, padding-left .2s ease;
}

body.woocommerce-account .woocommerce-MyAccount-navigation li.is-active a,
body.woocommerce-account .woocommerce-MyAccount-navigation a:hover,
body.woocommerce-account .woocommerce-MyAccount-navigation a:focus-visible {
    padding-left: 22px;
    background: #10276f;
    color: #fff;
}

body.woocommerce-account .woocommerce-MyAccount-content {
    min-width: 0;
}

body.woocommerce-account .woocommerce-MyAccount-content > *:first-child {
    margin-top: 0;
}

body.woocommerce-account .woocommerce-MyAccount-content > *:last-child {
    margin-bottom: 0;
}

body.woocommerce-account .woocommerce-MyAccount-content p {
    line-height: 1.65;
}

body.woocommerce-account .woocommerce-message,
body.woocommerce-account .woocommerce-info,
body.woocommerce-account .woocommerce-error {
    margin: 0 0 22px;
    padding: 20px 22px 20px 62px;
    border: 1px solid #d8dfeb;
    border-left: 4px solid #0b1f5e;
    border-radius: 3px;
    background: #fff;
    box-shadow: 0 8px 24px rgba(14,30,70,.06);
    line-height: 1.55;
}

body.woocommerce-account .woocommerce-message::before,
body.woocommerce-account .woocommerce-info::before,
body.woocommerce-account .woocommerce-error::before {
    top: 20px;
    left: 22px;
    color: #0b1f5e;
}

body.woocommerce-account .woocommerce-MyAccount-content form,
body.woocommerce-account .woocommerce-MyAccount-content .woocommerce-Addresses,
body.woocommerce-account .woocommerce-MyAccount-content .woocommerce-orders-table,
body.woocommerce-account .woocommerce-MyAccount-content .woocommerce-table {
    margin-top: 20px;
}

body.woocommerce-account .woocommerce-MyAccount-content input.input-text,
body.woocommerce-account .woocommerce-MyAccount-content input[type="text"],
body.woocommerce-account .woocommerce-MyAccount-content input[type="email"],
body.woocommerce-account .woocommerce-MyAccount-content input[type="password"],
body.woocommerce-account .woocommerce-MyAccount-content input[type="tel"],
body.woocommerce-account .woocommerce-MyAccount-content select,
body.woocommerce-account .woocommerce-MyAccount-content textarea {
    min-height: 48px;
    padding: 11px 13px;
    border: 1px solid #cfd7e5;
    border-radius: 4px;
    background: #fff;
}

body.woocommerce-account .woocommerce-MyAccount-content textarea {
    min-height: 130px;
}

body.woocommerce-account .woocommerce-MyAccount-content fieldset {
    margin: 28px 0 20px;
    padding: 22px;
    border: 1px solid #d8dfeb;
    border-radius: 4px;
}

body.woocommerce-account .woocommerce-MyAccount-content legend {
    padding: 0 8px;
    color: #0b1f5e;
    font-weight: 800;
}

@media (max-width: 900px) {
    body.woocommerce-account .page-header,
    body.woocommerce-account .entry-header,
    body.woocommerce-account .page-content,
    body.woocommerce-account .entry-content {
        width: min(100% - 32px, 1260px);
    }

    body.woocommerce-account .woocommerce {
        grid-template-columns: 1fr;
        gap: 22px;
    }

    body.woocommerce-account .woocommerce-MyAccount-navigation ul {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    body.woocommerce-account .woocommerce-MyAccount-navigation li {
        border-right: 1px solid #d8dfeb;
    }

    body.woocommerce-account .woocommerce-MyAccount-navigation li:nth-child(even) {
        border-right: 0;
    }
}

@media (max-width: 560px) {
    body.woocommerce-account .page-header,
    body.woocommerce-account .entry-header {
        padding-top: 26px;
        margin-bottom: 16px;
    }

    body.woocommerce-account .page-content,
    body.woocommerce-account .entry-content {
        width: min(100% - 24px, 1260px);
        padding-bottom: 40px;
    }

    body.woocommerce-account .woocommerce-MyAccount-navigation ul {
        grid-template-columns: 1fr;
    }

    body.woocommerce-account .woocommerce-MyAccount-navigation li,
    body.woocommerce-account .woocommerce-MyAccount-navigation li:nth-child(even) {
        border-right: 0;
    }

    body.woocommerce-account .woocommerce-message,
    body.woocommerce-account .woocommerce-info,
    body.woocommerce-account .woocommerce-error {
        padding: 18px 18px 18px 52px;
    }
}
CSS;

    wp_register_style( 'sas-my-account-layout', false, array(), '1.0.0' );
    wp_enqueue_style( 'sas-my-account-layout' );
    wp_add_inline_style( 'sas-my-account-layout', $css );
}, 60 );
