<?php
/**
 * Plugin Name: SAS Contact Card Hover
 * Description: Adds a lift interaction to Contact page enquiry cards.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'wp_enqueue_scripts', function () {
    if ( ! is_page( 'contact' ) ) {
        return;
    }

    wp_register_style( 'sas-contact-card-hover', false, array( 'sas-contact-page' ), '1.0.0' );
    wp_enqueue_style( 'sas-contact-card-hover' );
    wp_add_inline_style( 'sas-contact-card-hover', '
        .sas-contact-routes__card {
            transition: transform .25s ease, box-shadow .25s ease, border-color .25s ease;
            will-change: transform;
        }
        .sas-contact-routes__card:hover,
        .sas-contact-routes__card:focus-within {
            transform: translateY(-8px);
            border-color: rgba(11,31,94,.24);
            box-shadow: 0 22px 45px rgba(14,30,70,.14);
        }
        .sas-contact-routes__card:hover .sas-contact-routes__tag,
        .sas-contact-routes__card:focus-within .sas-contact-routes__tag {
            transform: scale(1.06);
        }
        .sas-contact-routes__tag {
            transition: transform .25s ease;
        }
        @media (prefers-reduced-motion: reduce) {
            .sas-contact-routes__card,
            .sas-contact-routes__tag {
                transition: none;
            }
            .sas-contact-routes__card:hover,
            .sas-contact-routes__card:focus-within {
                transform: none;
            }
        }
    ' );
}, 40 );
