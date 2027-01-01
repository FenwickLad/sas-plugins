<?php
/**
 * Plugin Name: SAS Intake AI Processor
 * Description: Automatically identifies, researches and enriches SAS intake items with Claude (OpenAI as fallback), then updates linked WooCommerce drafts for review.
 * Version: 0.2.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class SAS_Intake_AI_Processor {
    const NS = 'sas-intake/v1';

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
        add_action( 'save_post_sas_intake_item', array( __CLASS__, 'queue_on_capture' ), 30, 3 );
        add_action( 'sas_intake_process_item', array( __CLASS__, 'cron_process' ), 10, 1 );
        add_action( 'admin_post_sas_intake_ai_process', array( __CLASS__, 'admin_process' ) );
        add_action( 'admin_post_sas_intake_apply_prices', array( __CLASS__, 'admin_apply_prices' ) );
        add_action( 'admin_post_sas_intake_add_hint', array( __CLASS__, 'admin_add_hint' ) );
        add_action( 'add_meta_boxes_sas_intake_item', array( __CLASS__, 'intake_metabox' ) );
        add_action( 'add_meta_boxes_product', array( __CLASS__, 'product_metabox' ) );
        add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
    }

    public static function cron_schedules( $schedules ) { return $schedules; }

    public static function routes() {
        register_rest_route( self::NS, '/items/(?P<id>\d+)/process', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array( __CLASS__, 'rest_process' ),
            'permission_callback' => function( WP_REST_Request $request ) {
                if ( class_exists( 'SAS_Intake_API' ) ) return SAS_Intake_API::permission( $request );
                return current_user_can( 'manage_woocommerce' );
            },
        ) );
        register_rest_route( self::NS, '/items/(?P<id>\d+)/ai-result', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array( __CLASS__, 'rest_result' ),
            'permission_callback' => function( WP_REST_Request $request ) {
                if ( class_exists( 'SAS_Intake_API' ) ) return SAS_Intake_API::permission( $request );
                return current_user_can( 'manage_woocommerce' );
            },
        ) );
    }

    public static function queue_on_capture( $post_id, $post, $update ) {
        if ( wp_is_post_revision( $post_id ) || $post->post_status !== 'publish' ) return;
        if ( get_post_meta( $post_id, '_sas_ai_auto_queue_done', true ) ) return;
        update_post_meta( $post_id, '_sas_ai_auto_queue_done', 1 );
        update_post_meta( $post_id, '_sas_intake_status', 'ai_queued' );
        wp_schedule_single_event( time() + 8, 'sas_intake_process_item', array( $post_id ) );
    }

    private static function key() { return trim( (string) get_option( 'sas_openai_api_key', '' ) ); }
    private static function model() {
        $m = trim( (string) get_option( 'sas_openai_model', 'gpt-5.6' ) );
        return $m ?: 'gpt-5.6';
    }

    private static function claude_key() { return trim( (string) get_option( 'sas_anthropic_api_key', '' ) ); }
    private static function claude_model() {
        $m = trim( (string) get_option( 'sas_intake_claude_model', '' ) );
        return $m !== '' ? $m : 'claude-sonnet-5-6';
    }
    /* Claude unless switched off or no Claude key; OpenAI is the fallback. */
    private static function provider() {
        $p = (string) get_option( 'sas_intake_ai_provider', 'claude' );
        if ( $p === 'openai' && self::key() !== '' ) return 'openai';
        if ( self::claude_key() !== '' ) return 'claude';
        return self::key() !== '' ? 'openai' : '';
    }

    /* Photo for Claude: the local file when it is still on the server (under 5MB), otherwise its R2/web address. */
    private static function claude_image_block( $attachment_id ) {
        $mime = get_post_mime_type( $attachment_id );
        if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) return null;
        $path = get_attached_file( $attachment_id );
        if ( $path && is_readable( $path ) && filesize( $path ) && filesize( $path ) <= 5 * 1024 * 1024 ) {
            $data = file_get_contents( $path );
            if ( $data !== false ) return array( 'type' => 'image', 'source' => array( 'type' => 'base64', 'media_type' => $mime, 'data' => base64_encode( $data ) ) );
        }
        $url = wp_get_attachment_image_url( $attachment_id, 'large' ) ?: wp_get_attachment_url( $attachment_id );
        if ( $url && strpos( $url, 'https://' ) === 0 ) return array( 'type' => 'image', 'source' => array( 'type' => 'url', 'url' => $url ) );
        return null;
    }

    private static function call_claude( $item ) {
        $content = array();
        $image_count = 0;
        foreach ( array_slice( self::attachment_ids( $item->ID ), 0, 6 ) as $attachment_id ) {
            $block = self::claude_image_block( $attachment_id );
            if ( ! $block ) continue;
            $content[] = $block; $image_count++;
        }
        $content[] = array( 'type' => 'text', 'text' => self::prompt( $item ) );
        $messages = array( array( 'role' => 'user', 'content' => $content ) );
        $body = null; $texts = array();
        for ( $turn = 0; $turn < 4; $turn++ ) {
            $response = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
                'timeout' => 180,
                'headers' => array( 'x-api-key' => self::claude_key(), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json' ),
                'body' => wp_json_encode( array(
                    'model' => self::claude_model(),
                    'max_tokens' => 8000,
                    'messages' => $messages,
                    'tools' => array( array( 'type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 6, 'user_location' => array( 'type' => 'approximate', 'country' => 'GB' ) ) ),
                ) ),
            ) );
            if ( is_wp_error( $response ) ) throw new Exception( $response->get_error_message() );
            $code = wp_remote_retrieve_response_code( $response );
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( $code < 200 || $code >= 300 ) throw new Exception( $body['error']['message'] ?? ( 'Claude returned HTTP ' . $code ) );
            $texts = array();
            foreach ( (array) ( $body['content'] ?? array() ) as $block ) {
                $t = (string) ( $block['type'] ?? '' );
                if ( $t === 'server_tool_use' || $t === 'web_search_tool_result' ) { $texts = array(); continue; } // keep only the answer written after the last search
                if ( $t === 'text' && isset( $block['text'] ) ) $texts[] = (string) $block['text'];
            }
            if ( ( $body['stop_reason'] ?? '' ) !== 'pause_turn' ) break;
            $messages[] = array( 'role' => 'assistant', 'content' => $body['content'] ); // long web research: let Claude continue
        }
        return array( 'text' => implode( "\n", $texts ), 'id' => (string) ( $body['id'] ?? '' ), 'model' => (string) ( $body['model'] ?? self::claude_model() ), 'images' => $image_count );
    }

    private static function attachment_ids( $item_id ) {
        $ids = get_post_meta( $item_id, '_sas_intake_attachment_ids', true );
        if ( ! is_array( $ids ) ) return array();
        return array_values( array_filter( array_map( 'absint', $ids ) ) );
    }

    private static function image_data_url( $attachment_id ) {
        $path = get_attached_file( $attachment_id );
        if ( ! $path || ! is_readable( $path ) ) { // file now lives on R2 only
            $url = wp_get_attachment_image_url( $attachment_id, 'large' ) ?: wp_get_attachment_url( $attachment_id );
            return ( $url && strpos( $url, 'https://' ) === 0 ) ? $url : null;
        }
        $size = filesize( $path );
        if ( ! $size || $size > 12 * 1024 * 1024 ) return null;
        $mime = get_post_mime_type( $attachment_id );
        if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) return null;
        $data = file_get_contents( $path );
        if ( $data === false ) return null;
        return 'data:' . $mime . ';base64,' . base64_encode( $data );
    }

    private static function prompt( $item ) {
        $condition = (string) get_post_meta( $item->ID, '_sas_intake_condition', true );
        $sale_type = (string) get_post_meta( $item->ID, '_sas_intake_sale_type', true );
        return "You are the stock identification and catalogue assistant for Specialist Auction Services in the UK.\n\n"
            . "Analyse the supplied item photos and operator notes. Identify the physical item as accurately as the evidence allows. Use web research when useful to verify manufacturer specifications and establish indicative current UK market pricing. Do not invent serial numbers, dates, model numbers, specifications, or comparable sales. Distinguish visible/confirmed facts from inference.\n\n"
            . "Operator title hint: " . $item->post_title . "\n"
            . "Operator notes: " . $item->post_content . "\n"
            . "Condition note: " . $condition . "\n"
            . "Preferred sale type: " . $sale_type . "\n"
            . "Quantity available: " . max( 1, (int) get_post_meta( $item->ID, '_sas_intake_quantity', true ) ) . " (all prices are per single unit)\n\n"
            . "Return ONLY valid JSON, with this exact top-level structure:\n"
            . '{"identification":{"product_type":"","brand":"","model":"","mpn_reference":"","serial_number":"","year_build_date":"","confidence":0,"confidence_reason":""},'
            . '"listing":{"title":"","short_description":"","full_description":"","condition_summary":"","keywords":[]},'
            . '"specifications":[{"name":"","value":"","certainty":"confirmed|inferred|needs_review"}],'
            . '"pricing":{"currency":"GBP","low":null,"typical":null,"high":null,"recommended_sas":null,"recommended_ebay":null,"pricing_confidence":0,"pricing_notes":""},'
            . '"comparables":[{"title":"","price":null,"currency":"GBP","source":"","url":"","status":"asking|sold|retail|unknown"}],'
            . '"research_sources":[{"title":"","url":"","used_for":""}],'
            . '"review":{"warnings":[],"questions":[]}}' . "\n\n"
            . "Rules: confidence values are integers 0-100. Keep listing title under 80 characters where practical. UK English. Pricing is guidance only. Prefer sold/completed evidence when available; otherwise clearly label asking or retail prices. Never claim a comparable is sold unless the source establishes that. If pricing evidence is weak, leave price fields null or lower pricing confidence. Keep URLs only when actually found during research. "
            . "Buyer-facing text (listing fields, brand, model and specification values) must read as a finished shop listing: never add certainty notes such as \"operator-stated\", \"not verified\", \"unconfirmed\" or \"inferred\" in brackets or otherwise; put any doubts in review.warnings instead. "
            . "Because items are also sold on eBay, never mention viewing or inspection before purchase, anything available separately, by negotiation or at additional cost, services beyond the item itself, phone numbers, emails or websites. "
            . "condition_summary must agree with the condition note. If the operator notes state a vehicle make, model or year, put them in the title and add specifications named \"Fits\" and, where stated, \"Removed from\"; never guess vehicle fitment from photos.";
    }

    private static function extract_output_text( $body ) {
        if ( isset( $body['output_text'] ) && is_string( $body['output_text'] ) ) return $body['output_text'];
        if ( ! empty( $body['output'] ) && is_array( $body['output'] ) ) {
            foreach ( $body['output'] as $output ) {
                if ( ( $output['type'] ?? '' ) !== 'message' || empty( $output['content'] ) ) continue;
                foreach ( $output['content'] as $content ) {
                    if ( ( $content['type'] ?? '' ) === 'output_text' && isset( $content['text'] ) ) return (string) $content['text'];
                }
            }
        }
        return '';
    }

    private static function clean_json( $text ) {
        $text = trim( $text );
        $text = preg_replace( '/^```(?:json)?\s*/i', '', $text );
        $text = preg_replace( '/\s*```$/', '', $text );
        $decoded = json_decode( $text, true );
        if ( is_array( $decoded ) ) return $decoded;
        $start = strpos( $text, '{' ); $end = strrpos( $text, '}' );
        if ( $start !== false && $end !== false && $end > $start ) {
            $decoded = json_decode( substr( $text, $start, $end - $start + 1 ), true );
            if ( is_array( $decoded ) ) return $decoded;
        }
        return null;
    }

    public static function process( $item_id, $force = false ) {
        $item_id = absint( $item_id );
        $item = get_post( $item_id );
        if ( ! $item || $item->post_type !== 'sas_intake_item' ) return new WP_Error( 'sas_ai_missing_item', 'Intake item not found.' );
        if ( ! $force && get_post_meta( $item_id, '_sas_ai_processing_lock', true ) ) return new WP_Error( 'sas_ai_busy', 'This item is already being processed.' );
        $provider = self::provider();
        if ( $provider === '' ) return new WP_Error( 'sas_ai_no_key', 'No Claude or OpenAI API key is configured.' );
        $key = self::key();

        update_post_meta( $item_id, '_sas_ai_processing_lock', time() );
        update_post_meta( $item_id, '_sas_intake_status', 'ai_processing' );
        delete_post_meta( $item_id, '_sas_ai_last_error' );

        try {
          if ( $provider === 'claude' ) {
            $c = self::call_claude( $item );
            $text = $c['text']; $image_count = $c['images'];
            $body = array( 'id' => $c['id'], 'model' => $c['model'] );
          } else {
            $content = array( array( 'type' => 'input_text', 'text' => self::prompt( $item ) ) );
            $image_count = 0;
            foreach ( array_slice( self::attachment_ids( $item_id ), 0, 6 ) as $attachment_id ) {
                $url = self::image_data_url( $attachment_id );
                if ( ! $url ) continue;
                $content[] = array( 'type' => 'input_image', 'image_url' => $url, 'detail' => 'high' );
                $image_count++;
            }

            $payload = array(
                'model' => self::model(),
                'input' => array( array( 'role' => 'user', 'content' => $content ) ),
                'tools' => array( array( 'type' => 'web_search' ) ),
                'tool_choice' => 'auto',
                'store' => false,
            );

            $response = wp_remote_post( 'https://api.openai.com/v1/responses', array(
                'timeout' => 180,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $key,
                    'Content-Type' => 'application/json',
                ),
                'body' => wp_json_encode( $payload ),
            ) );

            if ( is_wp_error( $response ) ) throw new Exception( $response->get_error_message() );
            $code = wp_remote_retrieve_response_code( $response );
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( $code < 200 || $code >= 300 ) {
                $msg = $body['error']['message'] ?? ( 'OpenAI returned HTTP ' . $code );
                throw new Exception( $msg );
            }

            $text = self::extract_output_text( $body );
          }
            $result = self::clean_json( $text );
            if ( ! is_array( $result ) ) throw new Exception( 'AI response did not contain valid JSON.' );

            update_post_meta( $item_id, '_sas_ai_result', $result );
            update_post_meta( $item_id, '_sas_ai_processed_at', current_time( 'mysql' ) );
            update_post_meta( $item_id, '_sas_ai_response_id', sanitize_text_field( $body['id'] ?? '' ) );
            update_post_meta( $item_id, '_sas_ai_model_used', sanitize_text_field( $body['model'] ?? self::model() ) );
            update_post_meta( $item_id, '_sas_ai_provider_used', $provider );
            update_post_meta( $item_id, '_sas_ai_image_count', $image_count );
            update_post_meta( $item_id, '_sas_intake_status', 'ai_ready' );

            self::apply_to_product( $item_id, $result );
            return array( 'ok' => true, 'item_id' => $item_id, 'result' => $result );
        } catch ( Throwable $e ) {
            update_post_meta( $item_id, '_sas_intake_status', 'ai_error' );
            update_post_meta( $item_id, '_sas_ai_last_error', $e->getMessage() );
            return new WP_Error( 'sas_ai_processing_failed', $e->getMessage() );
        } finally {
            delete_post_meta( $item_id, '_sas_ai_processing_lock' );
        }
    }

    private static function apply_to_product( $item_id, $result ) {
        $product_id = absint( get_post_meta( $item_id, '_sas_intake_product_id', true ) );
        if ( ! $product_id || get_post_type( $product_id ) !== 'product' ) return;
        if ( function_exists( 'sas_clean_ai_result' ) ) $result = sas_clean_ai_result( $result );
        $listing = is_array( $result['listing'] ?? null ) ? $result['listing'] : array();
        $pricing = is_array( $result['pricing'] ?? null ) ? $result['pricing'] : array();
        $ident = is_array( $result['identification'] ?? null ) ? $result['identification'] : array();
        $specs = is_array( $result['specifications'] ?? null ) ? $result['specifications'] : array();

        $update = array( 'ID' => $product_id );
        if ( ! empty( $listing['title'] ) ) $update['post_title'] = sanitize_text_field( $listing['title'] );
        if ( ! empty( $listing['short_description'] ) ) $update['post_excerpt'] = wp_kses_post( $listing['short_description'] );
        if ( ! empty( $listing['full_description'] ) ) $update['post_content'] = wp_kses_post( wpautop( $listing['full_description'] ) );
        if ( count( $update ) > 1 ) wp_update_post( $update );

        update_post_meta( $product_id, '_sas_ai_result', $result );
        update_post_meta( $product_id, '_sas_ai_identification', $ident );
        update_post_meta( $product_id, '_sas_ai_specs', $specs );
        update_post_meta( $product_id, '_sas_ai_pricing', $pricing );
        update_post_meta( $product_id, '_sas_ai_review_required', 1 );
        if ( isset( $pricing['recommended_sas'] ) && is_numeric( $pricing['recommended_sas'] ) ) update_post_meta( $product_id, '_sas_suggested_price', (string) $pricing['recommended_sas'] );
        if ( isset( $pricing['recommended_ebay'] ) && is_numeric( $pricing['recommended_ebay'] ) ) update_post_meta( $product_id, '_sas_suggested_ebay_price', (string) $pricing['recommended_ebay'] );
        self::apply_prices( $product_id, $pricing, false );
        if ( class_exists( 'SAS_Ebay_Prepare' ) && get_post_meta( $product_id, '_sas_ebay_status', true ) !== 'published' ) SAS_Ebay_Prepare::schedule( $product_id, 15 );
        if ( ! empty( $ident['brand'] ) ) update_post_meta( $product_id, '_sas_ai_brand', sanitize_text_field( $ident['brand'] ) );
        if ( ! empty( $ident['model'] ) ) update_post_meta( $product_id, '_sas_ai_model', sanitize_text_field( $ident['model'] ) );
        if ( ! empty( $ident['mpn_reference'] ) ) update_post_meta( $product_id, '_sas_ai_mpn', sanitize_text_field( $ident['mpn_reference'] ) );
    }

    /**
     * Put the researched prices on the (draft) product. Without $force, only fills a price that is still empty,
     * so a price someone typed is never overwritten.
     */
    public static function apply_prices( $product_id, $pricing, $force = false ) {
        $product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
        if ( ! $product || ! is_array( $pricing ) ) return array();
        $done = array();
        $sas = $pricing['recommended_sas'] ?? ( $pricing['typical'] ?? null );
        if ( is_numeric( $sas ) && (float) $sas > 0 && ( $force || $product->get_regular_price() === '' ) ) {
            $product->set_regular_price( wc_format_decimal( $sas, 2 ) );
            $product->save();
            update_post_meta( $product_id, '_sas_price_source', 'ai:' . current_time( 'mysql' ) );
            $done['website'] = (float) $sas;
        }
        $ebay = $pricing['recommended_ebay'] ?? null;
        if ( is_numeric( $ebay ) && (float) $ebay > 0 && ( $force || get_post_meta( $product_id, '_sas_ebay_price', true ) === '' ) ) {
            update_post_meta( $product_id, '_sas_ebay_price', wc_format_decimal( $ebay, 2 ) );
            $done['ebay'] = (float) $ebay;
        }
        return $done;
    }

    public static function admin_apply_prices() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        $pid = absint( $_GET['product_id'] ?? 0 );
        check_admin_referer( 'sas_intake_apply_prices_' . $pid );
        $done = self::apply_prices( $pid, get_post_meta( $pid, '_sas_ai_pricing', true ), true );
        wp_safe_redirect( add_query_arg( array( 'page' => 'sas-intake-queue', 'sas_prices_applied' => $done ? 1 : 0 ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /** Add a correction or hint from the team, then research the item again (and re-prepare for eBay). */
    public static function admin_add_hint() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        $id = absint( $_POST['item_id'] ?? 0 );
        check_admin_referer( 'sas_intake_add_hint_' . $id );
        $hint = sanitize_textarea_field( wp_unslash( $_POST['hint'] ?? '' ) );
        $item = get_post( $id );
        if ( $item && $item->post_type === 'sas_intake_item' && $hint !== '' ) {
            wp_update_post( array( 'ID' => $id, 'post_content' => trim( $item->post_content . "\n\nCorrection from SAS team (trust this over the photos): " . $hint ) ) );
            $pid = absint( get_post_meta( $id, '_sas_intake_product_id', true ) );
            if ( $pid && get_post_meta( $pid, '_sas_ebay_status', true ) !== 'published' ) {
                // Let the new identification choose a fresh category and specifics; replace AI-set prices, keep any the team typed.
                delete_post_meta( $pid, '_sas_ebay_category_id' );
                delete_post_meta( $pid, '_sas_ebay_category_name' );
                delete_post_meta( $pid, '_sas_ebay_required_aspects' );
                $p = wc_get_product( $pid );
                if ( $p && ( get_post_meta( $pid, '_sas_price_source', true ) || $p->get_regular_price() === '' ) ) {
                    $p->set_regular_price( '' ); $p->save();
                    delete_post_meta( $pid, '_sas_ebay_price' );
                }
            }
            update_post_meta( $id, '_sas_intake_status', 'ai_queued' );
            wp_schedule_single_event( time() + 3, 'sas_intake_process_item', array( $id ) );
        }
        wp_safe_redirect( add_query_arg( array( 'page' => 'sas-intake-queue', 'sas_hint_added' => 1 ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public static function hint_form( $item_id ) {
        return '<details style="margin-top:8px"><summary style="cursor:pointer;color:#2271b1">Wrong item? Tell the AI what it is</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:6px">'
            . wp_nonce_field( 'sas_intake_add_hint_' . $item_id, '_wpnonce', true, false )
            . '<input type="hidden" name="action" value="sas_intake_add_hint"><input type="hidden" name="item_id" value="' . (int) $item_id . '">'
            . '<textarea name="hint" rows="3" style="width:100%" placeholder="e.g. Pair of static caravan corner steady legs, 24 inch, used. Similar: eBay 392336440206"></textarea>'
            . '<button class="button button-small" type="submit">Research again with this</button></form></details>';
    }

    /** Short pricing panel for the Intake Queue cards. */
    public static function pricing_panel( $item_id, $product_id ) {
        $result = get_post_meta( $item_id, '_sas_ai_result', true );
        if ( ! is_array( $result ) ) {
            $st = (string) get_post_meta( $item_id, '_sas_intake_status', true );
            if ( in_array( $st, array( 'ai_queued', 'ai_processing' ), true ) ) return '';
            return '<div style="margin-top:10px"><a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_intake_ai_process&item_id=' . $item_id ), 'sas_intake_ai_process_' . $item_id ) ) . '">Research now</a></div>';
        }
        $p = is_array( $result['pricing'] ?? null ) ? $result['pricing'] : array();
        $f = function ( $v ) { return is_numeric( $v ) ? '£' . number_format( (float) $v, 2 ) : '—'; };
        $h = '<div style="margin-top:10px;padding:10px;border-radius:8px;background:#f5f8ff;border:1px solid #dbe2ee">';
        $h .= '<strong>AI price research</strong> (confidence ' . (int) ( $p['pricing_confidence'] ?? 0 ) . '%)<br>';
        $h .= 'Market range: ' . $f( $p['low'] ?? null ) . ' – ' . $f( $p['high'] ?? null ) . ' (typical ' . $f( $p['typical'] ?? null ) . ')<br>';
        $h .= 'Suggested website price: <strong>' . $f( $p['recommended_sas'] ?? null ) . '</strong><br>';
        $h .= 'Suggested eBay price: <strong>' . $f( $p['recommended_ebay'] ?? null ) . '</strong><br>';
        $comps = is_array( $result['comparables'] ?? null ) ? count( $result['comparables'] ) : 0;
        $h .= 'Comparables found: ' . $comps;
        if ( ! empty( $p['pricing_notes'] ) ) $h .= '<br><em>' . esc_html( wp_trim_words( $p['pricing_notes'], 45 ) ) . '</em>';
        if ( $product_id && function_exists( 'wc_get_product' ) && ( $prod = wc_get_product( $product_id ) ) ) {
            $h .= '<br>Product now: website ' . $f( $prod->get_regular_price() ) . ', eBay ' . $f( get_post_meta( $product_id, '_sas_ebay_price', true ) ?: $prod->get_regular_price() );
            if ( is_numeric( $p['recommended_sas'] ?? null ) || is_numeric( $p['recommended_ebay'] ?? null ) ) {
                $h .= '<br><a class="button button-small" style="margin-top:6px" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_intake_apply_prices&product_id=' . $product_id ), 'sas_intake_apply_prices_' . $product_id ) ) . '">Apply suggested prices</a>';
            }
        }
        $h .= ' <a class="button button-small" style="margin-top:6px" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sas_intake_ai_process&item_id=' . $item_id ), 'sas_intake_ai_process_' . $item_id ) ) . '">Research again</a>';
        return $h . self::hint_form( $item_id ) . '</div>';
    }

    public static function cron_process( $item_id ) { self::process( $item_id, false ); }

    public static function rest_process( WP_REST_Request $request ) {
        $result = self::process( absint( $request['id'] ), true );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public static function rest_result( WP_REST_Request $request ) {
        $id = absint( $request['id'] );
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== 'sas_intake_item' ) return new WP_Error( 'sas_ai_missing_item', 'Intake item not found.', array( 'status' => 404 ) );
        return rest_ensure_response( array(
            'item_id' => $id,
            'status' => get_post_meta( $id, '_sas_intake_status', true ),
            'processed_at' => get_post_meta( $id, '_sas_ai_processed_at', true ),
            'error' => get_post_meta( $id, '_sas_ai_last_error', true ),
            'result' => get_post_meta( $id, '_sas_ai_result', true ),
        ) );
    }

    public static function admin_process() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        $id = absint( $_GET['item_id'] ?? 0 );
        check_admin_referer( 'sas_intake_ai_process_' . $id );
        $r = self::process( $id, true );
        $url = get_edit_post_link( $id, 'raw' );
        $url = add_query_arg( is_wp_error( $r ) ? array( 'sas_ai_error' => rawurlencode( $r->get_error_message() ) ) : array( 'sas_ai_done' => 1 ), $url );
        wp_safe_redirect( $url ); exit;
    }

    public static function intake_metabox() {
        add_meta_box( 'sas-intake-ai-result', 'SAS AI Identification & Research', array( __CLASS__, 'render_intake_metabox' ), 'sas_intake_item', 'normal', 'high' );
    }
    public static function product_metabox() {
        add_meta_box( 'sas-product-ai-result', 'SAS AI Intake Research', array( __CLASS__, 'render_product_metabox' ), 'product', 'normal', 'default' );
    }

    private static function render_result_html( $result ) {
        if ( ! is_array( $result ) || empty( $result ) ) { echo '<p>No AI result yet.</p>'; return; }
        $i=$result['identification']??array(); $p=$result['pricing']??array(); $r=$result['review']??array();
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">';
        foreach ( array('Product type'=>'product_type','Brand'=>'brand','Model'=>'model','Reference / MPN'=>'mpn_reference','Serial'=>'serial_number','Year / build date'=>'year_build_date','Confidence'=>'confidence') as $label=>$key ) {
            $v=$i[$key]??''; if($key==='confidence'&&$v!=='')$v.='%'; echo '<div style="padding:10px;border:1px solid #dbe2ee;border-radius:8px"><strong>'.esc_html($label).'</strong><br>'.esc_html($v!==''?$v:'—').'</div>';
        }
        echo '</div>';
        if ( is_array($p) && !empty($p) ) { echo '<h3>Suggested pricing</h3><p>'; foreach(array('Low'=>'low','Typical'=>'typical','High'=>'high','Recommended SAS'=>'recommended_sas','Recommended eBay'=>'recommended_ebay') as $label=>$key){$v=$p[$key]??null;echo '<strong>'.esc_html($label).':</strong> '.(is_numeric($v)?'£'.esc_html(number_format((float)$v,2)):'—').' &nbsp; ';} echo '</p>'; if(!empty($p['pricing_notes']))echo '<p>'.esc_html($p['pricing_notes']).'</p>'; }
        if ( !empty($result['comparables']) && is_array($result['comparables']) ) { echo '<h3>Comparables</h3><ul>'; foreach(array_slice($result['comparables'],0,8) as $c){$title=$c['title']??'Comparable';$price=$c['price']??null;$url=$c['url']??'';echo '<li>'.($url?'<a target="_blank" rel="noopener" href="'.esc_url($url).'">'.esc_html($title).'</a>':esc_html($title)).(is_numeric($price)?' — £'.esc_html(number_format((float)$price,2)):'').(!empty($c['status'])?' ('.esc_html($c['status']).')':'').'</li>';} echo '</ul>'; }
        if ( !empty($r['warnings']) ) echo '<p><strong>Warnings:</strong> '.esc_html(implode(' · ',(array)$r['warnings'])).'</p>';
        if ( !empty($r['questions']) ) echo '<p><strong>Needs review:</strong> '.esc_html(implode(' · ',(array)$r['questions'])).'</p>';
    }

    public static function render_intake_metabox( $post ) {
        $status = get_post_meta( $post->ID, '_sas_intake_status', true );
        $error = get_post_meta( $post->ID, '_sas_ai_last_error', true );
        echo '<p><strong>Status:</strong> '.esc_html($status ?: 'captured').'</p>';
        if($error) echo '<div style="padding:10px;background:#fff1f0;color:#7a271a;border-left:4px solid #b42318">'.esc_html($error).'</div>';
        self::render_result_html( get_post_meta( $post->ID, '_sas_ai_result', true ) );
        $url=wp_nonce_url(admin_url('admin-post.php?action=sas_intake_ai_process&item_id='.$post->ID),'sas_intake_ai_process_'.$post->ID);
        echo '<p><a class="button button-primary" href="'.esc_url($url).'">Run / Re-run AI Processing</a></p>';
    }

    public static function render_product_metabox( $post ) { self::render_result_html( get_post_meta( $post->ID, '_sas_ai_result', true ) ); }
}

SAS_Intake_AI_Processor::init();
