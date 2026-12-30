<?php
/**
 * Plugin Name: SAS Supplier Live Evidence
 * Description: Deterministic, fail-closed supplier-page evidence collector for Product Scout candidates.
 * Version: 0.2.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_Supplier_Live_Evidence' ) ) {
final class SAS_Supplier_Live_Evidence {
    const MAX_BODY = 1500000;
    const TTL = 21600; // 6 hours

    private static function meta( $id, $key, $default = '' ) {
        $v = get_post_meta( $id, '_sas_scout_' . $key, true );
        return $v === '' ? $default : $v;
    }

    private static function clean_text( $html ) {
        $html = preg_replace( '#<script\b[^>]*>.*?</script>#is', ' ', $html );
        $html = preg_replace( '#<style\b[^>]*>.*?</style>#is', ' ', $html );
        $text = html_entity_decode( wp_strip_all_tags( $html, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return trim( $text );
    }

    private static function snippet( $text, $needle, $radius = 120 ) {
        $pos = stripos( $text, $needle );
        if ( $pos === false ) return '';
        $start = max( 0, $pos - $radius );
        return trim( substr( $text, $start, strlen( $needle ) + ( 2 * $radius ) ) );
    }

    private static function host_is_public( $url ) {
        $scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || $host === '' ) return false;
        if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) return false;
        if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
            return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
        }
        return true;
    }

    private static function fetch( $url ) {
        $profiles = array(
            array(
                'ua' => 'SpecialistAuctionServices-SupplierVerifier/1.1 (+https://specialistauctionservices.com/)',
                'headers' => array(
                    'Accept' => 'text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'en-GB,en;q=0.9',
                    'Cache-Control' => 'no-cache',
                ),
            ),
            array(
                'ua' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
                'headers' => array(
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                    'Accept-Language' => 'en-GB,en;q=0.9',
                    'Upgrade-Insecure-Requests' => '1',
                    'Sec-Fetch-Site' => 'none',
                    'Sec-Fetch-Mode' => 'navigate',
                    'Sec-Fetch-Dest' => 'document',
                ),
            ),
        );
        $last = null;
        foreach ( $profiles as $profile ) {
            $last = wp_safe_remote_get( $url, array(
                'timeout' => 30,
                'redirection' => 3,
                'user-agent' => $profile['ua'],
                'headers' => $profile['headers'],
                'limit_response_size' => self::MAX_BODY,
            ) );
            if ( is_wp_error( $last ) ) continue;
            $code = (int) wp_remote_retrieve_response_code( $last );
            if ( ! in_array( $code, array( 403, 429, 503 ), true ) ) break;
        }
        return $last;
    }

    private static function extract_jsonld_availability( $html ) {
        $found = array();
        if ( ! preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m ) ) return $found;
        foreach ( $m[1] as $raw ) {
            $d = json_decode( html_entity_decode( trim( $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true );
            if ( ! is_array( $d ) ) continue;
            $stack = array( $d );
            while ( $stack ) {
                $node = array_pop( $stack );
                if ( ! is_array( $node ) ) continue;
                if ( isset( $node['availability'] ) && is_scalar( $node['availability'] ) ) $found[] = (string) $node['availability'];
                foreach ( $node as $v ) if ( is_array( $v ) ) $stack[] = $v;
            }
        }
        return array_values( array_unique( $found ) );
    }

    private static function extract_commercial_terms( $text ) {
        $out = array(
            'delivery_charge_gbp' => null,
            'free_delivery_threshold_gbp' => null,
            'minimum_order_gbp' => null,
            'evidence' => array(),
        );
        $patterns = array(
            'delivery_charge_gbp' => array(
                '/(?:delivery|shipping|carriage|postage)(?:\s+(?:charge|cost|fee))?\s*(?:is|of|from|:)?\s*£\s*([0-9]+(?:\.[0-9]{1,2})?)/i',
                '/£\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:delivery|shipping|carriage|postage)/i',
            ),
            'free_delivery_threshold_gbp' => array(
                '/free\s+(?:delivery|shipping|carriage)(?:\s+on)?\s+(?:orders?\s+)?(?:over|above|from)\s*£\s*([0-9]+(?:\.[0-9]{1,2})?)/i',
            ),
            'minimum_order_gbp' => array(
                '/(?:minimum|min\.?)(?:\s+order)?(?:\s+value)?\s*(?:is|of|:)?\s*£\s*([0-9]+(?:\.[0-9]{1,2})?)/i',
                '/(?:minimum\s+spend|orders?\s+under)\s*£\s*([0-9]+(?:\.[0-9]{1,2})?)/i',
            ),
        );
        foreach ( $patterns as $key => $regexes ) {
            foreach ( $regexes as $rx ) {
                if ( preg_match( $rx, $text, $m, PREG_OFFSET_CAPTURE ) ) {
                    $out[$key] = (float) $m[1][0];
                    $pos = (int) $m[0][1];
                    $start = max( 0, $pos - 100 );
                    $out['evidence'][$key] = trim( substr( $text, $start, min( 320, strlen($text)-$start ) ) );
                    break;
                }
            }
        }
        if ( preg_match( '/free\s+(?:delivery|shipping|carriage)(?!\s+(?:over|above|from))/i', $text ) && $out['delivery_charge_gbp'] === null ) {
            $out['delivery_charge_gbp'] = 0.0;
            $out['evidence']['delivery_charge_gbp'] = self::snippet( $text, 'free delivery', 140 );
        }
        return $out;
    }

    private static function identity( $id, $text ) {
        $identifiers = array_filter( array_unique( array_map( 'trim', array(
            (string) self::meta( $id, 'sku', '' ),
            (string) self::meta( $id, 'model', '' ),
            (string) self::meta( $id, 'ean', '' ),
            (string) self::meta( $id, 'gtin', '' ),
            (string) self::meta( $id, 'mpn', '' ),
        ) ) ) );
        $matched = array();
        foreach ( $identifiers as $v ) if ( strlen( $v ) >= 4 && stripos( $text, $v ) !== false ) $matched[] = $v;

        $title = strtolower( html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        $tokens = preg_split( '/[^a-z0-9]+/', $title );
        $tokens = array_values( array_unique( array_filter( $tokens, function($t){ return strlen($t) >= 4; } ) ) );
        $hits = 0;
        $lt = strtolower( $text );
        foreach ( $tokens as $t ) if ( strpos( $lt, $t ) !== false ) $hits++;
        $ratio = $tokens ? $hits / count( $tokens ) : 0;

        $exact = ! empty( $matched ) || ( count( $tokens ) >= 3 && $ratio >= 0.75 );
        return array( 'exact'=>$exact, 'matched_identifiers'=>$matched, 'title_token_ratio'=>round($ratio,3) );
    }

    public static function verify_candidate( $id, $force = false ) {
        $id = absint( $id );
        if ( ! $id || get_post_type( $id ) !== 'sas_scout_item' ) return new WP_Error( 'sas_live_evidence_bad_candidate', 'Invalid Product Scout candidate.' );

        $last = (string) self::meta( $id, 'live_evidence_checked_at', '' );
        $status = (string) self::meta( $id, 'live_evidence_status', '' );
        if ( ! $force && $last && $status === 'passed' ) {
            $ts = strtotime( $last );
            if ( $ts && ( time() - $ts ) <= self::TTL ) return array( 'status'=>'passed', 'cached'=>true );
        }

        $url = trim( (string) self::meta( $id, 'source_url', '' ) );
        if ( $url === '' || ! self::host_is_public( $url ) ) {
            return self::store_fail( $id, 'Supplier URL missing, invalid, or not public.' );
        }

        $started = microtime( true );
        $r = self::fetch( $url );
        if ( is_wp_error( $r ) ) return self::store_fail( $id, 'Supplier page fetch failed: ' . $r->get_error_message() );

        $code = (int) wp_remote_retrieve_response_code( $r );
        $body = (string) wp_remote_retrieve_body( $r );
        $final_url = $url;
        $content_type = strtolower( (string) wp_remote_retrieve_header( $r, 'content-type' ) );
        $elapsed_ms = (int) round( ( microtime( true ) - $started ) * 1000 );

        if ( $code < 200 || $code >= 300 ) return self::store_fail( $id, 'Supplier page returned HTTP ' . $code . '.', array('http_code'=>$code,'elapsed_ms'=>$elapsed_ms) );
        if ( $body === '' ) return self::store_fail( $id, 'Supplier page returned an empty body.', array('http_code'=>$code,'elapsed_ms'=>$elapsed_ms) );

        $text = self::clean_text( $body );
        $lower = strtolower( $text );
        $challenge_terms = array( 'enable javascript', 'checking your browser', 'verify you are human', 'access denied', 'captcha', 'cloudflare ray id' );
        $challenge = '';
        foreach ( $challenge_terms as $term ) if ( strpos( $lower, $term ) !== false ) { $challenge = $term; break; }
        if ( $challenge ) return self::store_fail( $id, 'Supplier page appears to be a browser/challenge page: ' . $challenge . '.', array('http_code'=>$code,'elapsed_ms'=>$elapsed_ms) );

        $identity = self::identity( $id, $text );
        if ( empty( $identity['exact'] ) ) return self::store_fail( $id, 'Supplier page product identity could not be matched confidently.', array('http_code'=>$code,'elapsed_ms'=>$elapsed_ms,'identity'=>$identity) );

        $jsonld = self::extract_jsonld_availability( $body );
        $schema_in = false; $schema_out = false;
        foreach ( $jsonld as $a ) {
            $la = strtolower( $a );
            if ( strpos( $la, 'instock' ) !== false || strpos( $la, 'limitedavailability' ) !== false || strpos( $la, 'preorder' ) !== false ) $schema_in = true;
            if ( strpos( $la, 'outofstock' ) !== false || strpos( $la, 'soldout' ) !== false || strpos( $la, 'discontinued' ) !== false ) $schema_out = true;
        }

        $out_terms = array( 'out of stock', 'sold out', 'currently unavailable', 'temporarily unavailable', 'discontinued', 'no longer available' );
        $in_terms = array( 'in stock', 'available now', 'available for delivery', 'ready to dispatch', 'ships today', 'add to basket', 'add to cart' );
        $out_hits = array(); $in_hits = array();
        foreach ( $out_terms as $t ) if ( strpos( $lower, $t ) !== false ) $out_hits[$t] = self::snippet( $text, $t );
        foreach ( $in_terms as $t ) if ( strpos( $lower, $t ) !== false ) $in_hits[$t] = self::snippet( $text, $t );

        $add_to_cart = (bool) preg_match( '/(?:add\s+to\s+(?:basket|cart)|name=["\']add-to-cart["\']|class=["\'][^"\']*(?:add_to_cart|add-to-cart))/i', $body );
        $disabled_cart = (bool) preg_match( '/(?:add\s+to\s+(?:basket|cart)).{0,160}(?:disabled|aria-disabled=["\']true["\'])/is', $body );

        $conflict = ( $schema_in || $in_hits || ( $add_to_cart && ! $disabled_cart ) ) && ( $schema_out || $out_hits );
        $available = false;
        $reason = '';
        if ( $conflict ) {
            $reason = 'Conflicting in-stock and out-of-stock evidence on supplier page.';
        } elseif ( $schema_out || $out_hits ) {
            $reason = 'Supplier page explicitly indicates out of stock/unavailable.';
        } elseif ( $schema_in && ! $disabled_cart ) {
            $available = true;
        } elseif ( ! empty( $in_hits ) && $add_to_cart && ! $disabled_cart ) {
            $available = true;
        } else {
            $reason = 'Supplier page did not provide sufficient deterministic in-stock/orderable evidence.';
        }

        $stock_qty = null;
        if ( preg_match( '/(?:only\s+)?([0-9]{1,5})\s+(?:in stock|left in stock|available)/i', $text, $qm ) ) $stock_qty = (int) $qm[1];
        if ( $available && $stock_qty === null ) $stock_qty = 1;

        $commercial = self::extract_commercial_terms( $text );
        $evidence = array(
            'status' => $available ? 'passed' : 'failed',
            'checked_at' => current_time( 'mysql' ),
            'source_url' => $url,
            'final_url' => $final_url,
            'http_code' => $code,
            'content_type' => substr( $content_type, 0, 120 ),
            'elapsed_ms' => $elapsed_ms,
            'body_bytes' => strlen( $body ),
            'identity' => $identity,
            'schema_availability' => $jsonld,
            'in_stock_hits' => array_values( $in_hits ),
            'out_of_stock_hits' => array_values( $out_hits ),
            'add_to_cart_present' => $add_to_cart,
            'add_to_cart_disabled' => $disabled_cart,
            'conflict' => $conflict,
            'available' => $available,
            'stock_qty_floor' => $stock_qty,
            'delivery_charge_gbp' => $commercial['delivery_charge_gbp'],
            'free_delivery_threshold_gbp' => $commercial['free_delivery_threshold_gbp'],
            'minimum_order_gbp' => $commercial['minimum_order_gbp'],
            'commercial_evidence' => $commercial['evidence'],
            'reason' => $reason,
        );
        self::store( $id, $evidence );
        return $evidence;
    }

    private static function store_fail( $id, $reason, $extra = array() ) {
        $evidence = array_merge( array(
            'status' => 'failed',
            'checked_at' => current_time( 'mysql' ),
            'available' => false,
            'stock_qty_floor' => null,
            'reason' => $reason,
        ), $extra );
        self::store( $id, $evidence );
        return $evidence;
    }

    private static function store( $id, $evidence ) {
        update_post_meta( $id, '_sas_scout_live_evidence_status', sanitize_key( (string)($evidence['status'] ?? 'failed') ) );
        update_post_meta( $id, '_sas_scout_live_evidence_checked_at', (string)($evidence['checked_at'] ?? current_time('mysql')) );
        update_post_meta( $id, '_sas_scout_live_evidence_available', ! empty($evidence['available']) ? '1' : '0' );
        update_post_meta( $id, '_sas_scout_live_evidence_stock_qty', is_numeric($evidence['stock_qty_floor'] ?? null) ? (string)(int)$evidence['stock_qty_floor'] : '' );
        update_post_meta( $id, '_sas_scout_live_evidence_reason', sanitize_text_field( (string)($evidence['reason'] ?? '') ) );
        update_post_meta( $id, '_sas_scout_live_evidence_json', wp_slash( wp_json_encode( $evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
        update_post_meta( $id, '_sas_scout_live_evidence_delivery_charge', is_numeric($evidence['delivery_charge_gbp'] ?? null) ? (string)(float)$evidence['delivery_charge_gbp'] : '' );
        update_post_meta( $id, '_sas_scout_live_evidence_free_delivery_threshold', is_numeric($evidence['free_delivery_threshold_gbp'] ?? null) ? (string)(float)$evidence['free_delivery_threshold_gbp'] : '' );
        update_post_meta( $id, '_sas_scout_live_evidence_min_order', is_numeric($evidence['minimum_order_gbp'] ?? null) ? (string)(float)$evidence['minimum_order_gbp'] : '' );
    }
}
}
