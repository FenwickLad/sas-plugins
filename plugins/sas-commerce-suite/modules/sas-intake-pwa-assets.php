<?php
/**
 * Plugin Name: SAS Intake PWA Assets
 * Description: Serves the SAS Intake web app manifest and service worker.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'init', function () {
    add_rewrite_rule( '^sas-intake\.webmanifest$', 'index.php?sas_intake_manifest=1', 'top' );
    add_rewrite_rule( '^sas-intake-sw\.js$', 'index.php?sas_intake_sw=1', 'top' );
    add_rewrite_tag( '%sas_intake_manifest%', '1' );
    add_rewrite_tag( '%sas_intake_sw%', '1' );
} );

add_action( 'template_redirect', function () {
    if ( get_query_var( 'sas_intake_manifest' ) ) {
        nocache_headers();
        header( 'Content-Type: application/manifest+json; charset=UTF-8' );
        echo wp_json_encode( array(
            'name' => 'SAS Stock Intake',
            'short_name' => 'SAS Intake',
            'description' => 'Mobile stock intake for Specialist Auction Services',
            'start_url' => '/intake/',
            'scope' => '/intake/',
            'display' => 'standalone',
            'background_color' => '#f3f6fb',
            'theme_color' => '#071747',
            'orientation' => 'portrait-primary'
        ), JSON_UNESCAPED_SLASHES );
        exit;
    }

    if ( get_query_var( 'sas_intake_sw' ) ) {
        nocache_headers();
        header( 'Content-Type: application/javascript; charset=UTF-8' );
        echo <<<'JS'
const CACHE='sas-intake-v1';
const APP='/intake/';
self.addEventListener('install',event=>{event.waitUntil(caches.open(CACHE).then(c=>c.addAll([APP])));self.skipWaiting();});
self.addEventListener('activate',event=>{event.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k!==CACHE).map(k=>caches.delete(k)))));self.clients.claim();});
self.addEventListener('fetch',event=>{
  const req=event.request;
  if(req.method!=='GET') return;
  const url=new URL(req.url);
  if(url.origin!==location.origin) return;
  if(url.pathname.startsWith('/wp-json/sas-intake/')) return;
  event.respondWith(fetch(req).then(res=>{const copy=res.clone();caches.open(CACHE).then(c=>c.put(req,copy));return res;}).catch(()=>caches.match(req).then(r=>r||caches.match(APP))));
});
JS;
        exit;
    }
} );

add_action( 'wp_head', function () {
    if ( is_page( 'intake' ) ) {
        echo '<link rel="manifest" href="' . esc_url( home_url('/sas-intake.webmanifest') ) . '">';
        echo '<meta name="theme-color" content="#071747">';
        echo '<meta name="mobile-web-app-capable" content="yes">';
        echo '<meta name="apple-mobile-web-app-capable" content="yes">';
        echo '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">';
        echo '<meta name="apple-mobile-web-app-title" content="SAS Intake">';
    }
}, 5 );
