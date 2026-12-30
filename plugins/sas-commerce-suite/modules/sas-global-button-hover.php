<?php
/**
 * Plugin Name: SAS Global Button Hover
 * Description: Adds a consistent lift effect to buttons across the website.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'wp_enqueue_scripts', function () {
    $css = <<<'CSS'
/* SAS global button hover */
:where(
    button,
    input[type="button"],
    input[type="submit"],
    input[type="reset"],
    .button,
    .btn,
    .elementor-button,
    .wp-element-button,
    .wp-block-button__link,
    .woocommerce a.button,
    .woocommerce button.button,
    .woocommerce input.button,
    .woocommerce #respond input#submit,
    .wc-block-components-button,
    .single_add_to_cart_button,
    .checkout-button,
    .sas-contact-hero__btn,
    .sas-contact-check__btn,
    .sas-contact-faq__btn
) {
    transition: transform .22s ease, box-shadow .22s ease, filter .22s ease;
    will-change: transform;
}

:where(
    button,
    input[type="button"],
    input[type="submit"],
    input[type="reset"],
    .button,
    .btn,
    .elementor-button,
    .wp-element-button,
    .wp-block-button__link,
    .woocommerce a.button,
    .woocommerce button.button,
    .woocommerce input.button,
    .woocommerce #respond input#submit,
    .wc-block-components-button,
    .single_add_to_cart_button,
    .checkout-button,
    .sas-contact-hero__btn,
    .sas-contact-check__btn,
    .sas-contact-faq__btn
):hover,
:where(
    button,
    input[type="button"],
    input[type="submit"],
    input[type="reset"],
    .button,
    .btn,
    .elementor-button,
    .wp-element-button,
    .wp-block-button__link,
    .woocommerce a.button,
    .woocommerce button.button,
    .woocommerce input.button,
    .woocommerce #respond input#submit,
    .wc-block-components-button,
    .single_add_to_cart_button,
    .checkout-button,
    .sas-contact-hero__btn,
    .sas-contact-check__btn,
    .sas-contact-faq__btn
):focus-visible {
    transform: translateY(-4px);
    box-shadow: 0 12px 24px rgba(7,23,71,.18);
    filter: brightness(1.03);
}

:where(
    button,
    input[type="button"],
    input[type="submit"],
    input[type="reset"],
    .button,
    .btn,
    .elementor-button,
    .wp-element-button,
    .wp-block-button__link,
    .woocommerce a.button,
    .woocommerce button.button,
    .woocommerce input.button,
    .woocommerce #respond input#submit,
    .wc-block-components-button,
    .single_add_to_cart_button,
    .checkout-button,
    .sas-contact-hero__btn,
    .sas-contact-check__btn,
    .sas-contact-faq__btn
):active {
    transform: translateY(-1px);
    box-shadow: 0 6px 14px rgba(7,23,71,.14);
}

@media (prefers-reduced-motion: reduce) {
    :where(
        button,
        input[type="button"],
        input[type="submit"],
        input[type="reset"],
        .button,
        .btn,
        .elementor-button,
        .wp-element-button,
        .wp-block-button__link,
        .woocommerce a.button,
        .woocommerce button.button,
        .woocommerce input.button,
        .woocommerce #respond input#submit,
        .wc-block-components-button,
        .single_add_to_cart_button,
        .checkout-button,
        .sas-contact-hero__btn,
        .sas-contact-check__btn,
        .sas-contact-faq__btn
    ) {
        transition: none;
    }

    :where(
        button,
        input[type="button"],
        input[type="submit"],
        input[type="reset"],
        .button,
        .btn,
        .elementor-button,
        .wp-element-button,
        .wp-block-button__link,
        .woocommerce a.button,
        .woocommerce button.button,
        .woocommerce input.button,
        .woocommerce #respond input#submit,
        .wc-block-components-button,
        .single_add_to_cart_button,
        .checkout-button,
        .sas-contact-hero__btn,
        .sas-contact-check__btn,
        .sas-contact-faq__btn
    ):hover,
    :where(
        button,
        input[type="button"],
        input[type="submit"],
        input[type="reset"],
        .button,
        .btn,
        .elementor-button,
        .wp-element-button,
        .wp-block-button__link,
        .woocommerce a.button,
        .woocommerce button.button,
        .woocommerce input.button,
        .woocommerce #respond input#submit,
        .wc-block-components-button,
        .single_add_to_cart_button,
        .checkout-button,
        .sas-contact-hero__btn,
        .sas-contact-check__btn,
        .sas-contact-faq__btn
    ):focus-visible {
        transform: none;
    }
}
CSS;

    wp_register_style( 'sas-global-button-hover', false, array(), '1.0.0' );
    wp_enqueue_style( 'sas-global-button-hover' );
    wp_add_inline_style( 'sas-global-button-hover', $css );
}, 50 );
