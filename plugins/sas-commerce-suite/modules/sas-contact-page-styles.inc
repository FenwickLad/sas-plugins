<?php
/**
 * Plugin Name: SAS Contact Page Styles
 * Description: Front-end styles for the Elementor Contact page.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'wp_enqueue_scripts', function () {
    if ( ! is_page( 'contact' ) ) {
        return;
    }

    $css = <<<'CSS'
.sas-contact-hero,.sas-contact-hero *,.sas-contact-routes,.sas-contact-routes *,.sas-contact-check,.sas-contact-check *,.sas-contact-faq,.sas-contact-faq *{box-sizing:border-box}
.sas-contact-hero,.sas-contact-routes,.sas-contact-check,.sas-contact-faq{--navy:#0b1f5e;--deep:#071747;--gold:#b58a2a;--muted:#667085;--line:#dfe4ec;font-family:Arial,Helvetica,sans-serif}
.sas-contact-hero{color:#fff;background:radial-gradient(circle at 84% 16%,rgba(255,255,255,.12),transparent 30%),linear-gradient(135deg,var(--deep),var(--navy));padding:94px 0 86px}
.sas-contact-hero__in,.sas-contact-routes__in,.sas-contact-check__in,.sas-contact-faq__in{width:min(1180px,calc(100% - 40px));margin:auto}
.sas-contact-hero__in{display:grid;grid-template-columns:1.2fr .8fr;gap:52px;align-items:center}
.sas-contact-hero__k,.sas-contact-routes__k,.sas-contact-check__k,.sas-contact-faq__k{margin:0 0 12px;color:var(--gold);font-size:12px;font-weight:800;letter-spacing:1.4px;text-transform:uppercase}
.sas-contact-hero__k{color:#e1bd63}
.sas-contact-hero h1{margin:0;max-width:760px;color:#fff;font-size:clamp(44px,6vw,72px);line-height:1.02;letter-spacing:-2.5px}
.sas-contact-hero__lead{margin:22px 0 0;max-width:740px;color:rgba(255,255,255,.82);font-size:19px;line-height:1.7}
.sas-contact-hero__btn,.sas-contact-check__btn,.sas-contact-faq__btn{display:inline-flex;align-items:center;justify-content:center;min-height:50px;padding:0 20px;border-radius:8px;background:var(--gold);color:#fff!important;font-size:14px;font-weight:800;text-decoration:none!important}
.sas-contact-hero__btn{margin-top:30px}
.sas-contact-hero__card{padding:30px;border:1px solid rgba(255,255,255,.18);border-radius:16px;background:rgba(255,255,255,.08);box-shadow:0 20px 50px rgba(0,0,0,.16)}
.sas-contact-hero__card h2{margin:0 0 16px;color:#fff;font-size:25px}.sas-contact-hero__card p{margin:0;color:rgba(255,255,255,.78);line-height:1.7}.sas-contact-hero__email{display:block;margin-top:18px;color:#fff!important;font-size:20px;font-weight:800;text-decoration:none!important;overflow-wrap:anywhere}
.sas-contact-routes,.sas-contact-check,.sas-contact-faq{padding:82px 0}.sas-contact-routes,.sas-contact-faq{background:#fff}.sas-contact-check{background:#f6f8fb}
.sas-contact-routes h2,.sas-contact-check h2,.sas-contact-faq h2{margin:0;color:var(--deep);font-size:clamp(34px,4vw,52px);line-height:1.06;letter-spacing:-1.8px}
.sas-contact-routes__intro,.sas-contact-check__intro{max-width:760px;margin:16px 0 36px;color:var(--muted);font-size:17px;line-height:1.7}.sas-contact-check__intro{margin-bottom:0}
.sas-contact-routes__grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:22px}
.sas-contact-routes__card{padding:30px;border:1px solid var(--line);border-radius:14px;background:#fff;box-shadow:0 10px 30px rgba(14,30,70,.06)}
.sas-contact-routes__tag{display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;margin-bottom:19px;border-radius:10px;background:var(--navy);color:#fff;font-weight:800}
.sas-contact-routes__card h3{margin:0 0 10px;color:var(--deep);font-size:23px}.sas-contact-routes__card p{margin:0;color:var(--muted);line-height:1.7}.sas-contact-routes__link{display:inline-flex;margin-top:20px;color:var(--navy)!important;font-weight:800;text-decoration:none!important}.sas-contact-routes__link:hover{text-decoration:underline!important}
.sas-contact-check__in{display:grid;grid-template-columns:1fr .85fr;gap:46px;align-items:start}.sas-contact-check ul{margin:28px 0 0;padding:0;list-style:none}.sas-contact-check li{position:relative;padding:15px 0 15px 38px;border-bottom:1px solid var(--line);color:#475467;line-height:1.6}.sas-contact-check li:before{content:'✓';position:absolute;left:0;top:14px;display:flex;align-items:center;justify-content:center;width:25px;height:25px;border-radius:7px;background:var(--navy);color:#fff;font-size:12px;font-weight:800}.sas-contact-check__note{padding:30px;border:1px solid var(--line);border-radius:16px;background:#fff;box-shadow:0 12px 32px rgba(14,30,70,.06)}.sas-contact-check__note h3{margin:0 0 12px;color:var(--deep);font-size:26px}.sas-contact-check__note p{margin:0;color:var(--muted);line-height:1.7}.sas-contact-check__btn{margin-top:22px}
.sas-contact-faq__list{display:grid;gap:14px;max-width:980px;margin-top:34px}.sas-contact-faq details{border:1px solid var(--line);border-radius:12px;background:#fff}.sas-contact-faq summary{position:relative;padding:20px 58px 20px 22px;color:var(--deep);font-size:17px;font-weight:800;cursor:pointer;list-style:none}.sas-contact-faq summary::-webkit-details-marker{display:none}.sas-contact-faq summary:after{content:'+';position:absolute;right:20px;top:50%;transform:translateY(-50%);display:flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;background:var(--navy);color:#fff}.sas-contact-faq details[open] summary:after{content:'−'}.sas-contact-faq__answer{padding:0 22px 22px;border-top:1px solid #edf0f5;color:var(--muted);line-height:1.7}.sas-contact-faq__answer p{margin:18px 0 0}.sas-contact-faq__cta{display:flex;align-items:center;justify-content:space-between;gap:28px;margin-top:48px;padding:34px;border-radius:16px;background:linear-gradient(135deg,var(--deep),var(--navy));color:#fff}.sas-contact-faq__cta h3{margin:0;color:#fff;font-size:28px}.sas-contact-faq__cta p{margin:8px 0 0;color:rgba(255,255,255,.76)}.sas-contact-faq__btn{white-space:nowrap}
@media(max-width:900px){.sas-contact-hero__in,.sas-contact-check__in{grid-template-columns:1fr}}
@media(max-width:760px){.sas-contact-routes__grid{grid-template-columns:1fr}.sas-contact-faq__cta{align-items:stretch;flex-direction:column}}
@media(max-width:680px){.sas-contact-hero,.sas-contact-routes,.sas-contact-check,.sas-contact-faq{padding:62px 0}.sas-contact-hero__in,.sas-contact-routes__in,.sas-contact-check__in,.sas-contact-faq__in{width:min(100% - 28px,1180px)}.sas-contact-hero__btn,.sas-contact-check__btn,.sas-contact-faq__btn{width:100%}}
CSS;

    wp_register_style( 'sas-contact-page', false, array(), '1.0.1' );
    wp_enqueue_style( 'sas-contact-page' );
    wp_add_inline_style( 'sas-contact-page', $css );
}, 30 );
