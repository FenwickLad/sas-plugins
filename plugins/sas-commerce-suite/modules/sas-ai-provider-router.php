<?php
/**
 * Plugin Name: SAS AI Provider Router
 * Description: Routes SAS research requests between OpenAI and Anthropic Claude, with automatic fallback, while preserving existing module response formats.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_AI_Provider_Router' ) ) {
final class SAS_AI_Provider_Router {
    private static $routing = false;

    public static function init() {
        add_filter( 'pre_http_request', array( __CLASS__, 'maybe_route_primary' ), 5, 3 );
        add_filter( 'http_response', array( __CLASS__, 'maybe_fallback' ), 80, 3 );
    }

    private static function is_openai_responses_url( $url ) {
        return is_string( $url ) && strpos( $url, 'https://api.openai.com/v1/responses' ) === 0;
    }

    private static function provider_settings() {
        if ( class_exists( 'SAS_AI_Provider_Manager' ) ) {
            return SAS_AI_Provider_Manager::settings();
        }
        $saved = get_option( 'sas_ai_provider_settings', array() );
        return is_array( $saved ) ? $saved : array();
    }

    private static function extract_prompt( $args ) {
        $body = $args['body'] ?? '';
        if ( is_string( $body ) ) { $body = json_decode( $body, true ); }
        if ( ! is_array( $body ) ) { return ''; }
        foreach ( (array) ( $body['input'] ?? array() ) as $message ) {
            foreach ( (array) ( $message['content'] ?? array() ) as $content ) {
                if ( ( $content['type'] ?? '' ) === 'input_text' && isset( $content['text'] ) ) {
                    return (string) $content['text'];
                }
            }
        }
        return '';
    }

    private static function detect_module( $prompt ) {
        $p = strtolower( (string) $prompt );
        if ( strpos( $p, 'top 100 opportunity atlas' ) !== false || strpos( $p, 'category discovery pass' ) !== false ) return 'category_atlas';
        if ( strpos( $p, 'category strategist for specialist auction services' ) !== false ) return 'category_intelligence';
        if ( strpos( $p, 'trend analyst for specialist auction services' ) !== false ) return 'trend_intelligence';
        if ( strpos( $p, 'amazon is used only as a provisional cost benchmark' ) !== false || strpos( $p, 'amazon.co.uk price is low enough' ) !== false ) return 'amazon_gap';
        if ( strpos( $p, 'research pass ' ) !== false && strpos( $p, 'specialist auction services' ) !== false ) return 'product_scout';
        return '';
    }

    private static function provider_for_module( $module ) {
        if ( class_exists( 'SAS_AI_Provider_Manager' ) && method_exists( 'SAS_AI_Provider_Manager', 'get_provider_for' ) ) {
            return SAS_AI_Provider_Manager::get_provider_for( $module );
        }
        $s = self::provider_settings();
        $key = $module . '_provider';
        $p = $s[$key] ?? 'inherit';
        if ( $p === 'inherit' || ! in_array( $p, array( 'openai', 'claude' ), true ) ) {
            $p = $s['primary_provider'] ?? 'openai';
        }
        return in_array( $p, array( 'openai', 'claude' ), true ) ? $p : 'openai';
    }

    private static function fallback_provider() {
        if ( class_exists( 'SAS_AI_Provider_Manager' ) && method_exists( 'SAS_AI_Provider_Manager', 'get_fallback_provider' ) ) {
            return SAS_AI_Provider_Manager::get_fallback_provider();
        }
        $s = self::provider_settings();
        $p = $s['fallback_provider'] ?? 'none';
        return in_array( $p, array( 'openai', 'claude', 'none' ), true ) ? $p : 'none';
    }

    private static function claude_key() {
        if ( class_exists( 'SAS_AI_Provider_Manager' ) && method_exists( 'SAS_AI_Provider_Manager', 'get_api_key' ) ) {
            return trim( (string) SAS_AI_Provider_Manager::get_api_key( 'claude' ) );
        }
        return trim( (string) get_option( 'sas_anthropic_api_key', '' ) );
    }

    private static function claude_model() {
        if ( class_exists( 'SAS_AI_Provider_Manager' ) && method_exists( 'SAS_AI_Provider_Manager', 'get_model' ) ) {
            $m = trim( (string) SAS_AI_Provider_Manager::get_model( 'claude' ) );
        } else {
            $s = self::provider_settings();
            $m = trim( (string) ( $s['claude_model'] ?? '' ) );
        }
        // Normalise the early UI shorthand to a valid Claude API model name.
        if ( $m === '' || $m === 'claude-sonnet-4-5' ) return 'claude-sonnet-4-6';
        return $m;
    }

    private static function claude_response_as_openai( $prompt, $module ) {
        $key = self::claude_key();
        if ( $key === '' ) {
            return new WP_Error( 'sas_claude_key_missing', 'Claude API key is not configured.' );
        }

        $payload = array(
            'model' => self::claude_model(),
            'max_tokens' => 8000,
            'messages' => array(
                array( 'role' => 'user', 'content' => $prompt ),
            ),
            'tools' => array(
                array(
                    'type' => 'web_search_20250305',
                    'name' => 'web_search',
                    'max_uses' => 8,
                    'user_location' => array(
                        'type' => 'approximate',
                        'country' => 'GB',
                        'timezone' => 'Europe/London',
                    ),
                ),
            ),
        );

        self::$routing = true;
        $response = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
            'timeout' => 240,
            'headers' => array(
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ),
            'body' => wp_json_encode( $payload ),
        ) );
        self::$routing = false;

        if ( is_wp_error( $response ) ) { return $response; }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body_raw = wp_remote_retrieve_body( $response );
        $body = json_decode( $body_raw, true );
        if ( $code < 200 || $code >= 300 ) {
            $message = is_array( $body ) ? ( $body['error']['message'] ?? ( 'Claude HTTP ' . $code ) ) : ( 'Claude HTTP ' . $code );
            return new WP_Error( 'sas_claude_api_error', $message, array( 'status' => $code ) );
        }

        $text = '';
        foreach ( (array) ( $body['content'] ?? array() ) as $block ) {
            if ( ( $block['type'] ?? '' ) === 'text' && isset( $block['text'] ) ) {
                $text .= ( $text === '' ? '' : "\n" ) . (string) $block['text'];
            }
        }
        if ( trim( $text ) === '' ) {
            return new WP_Error( 'sas_claude_empty_response', 'Claude returned no text output.' );
        }

        self::log_event( array(
            'time' => current_time( 'mysql' ),
            'module' => $module,
            'provider' => 'claude',
            'model' => self::claude_model(),
            'status' => 'success',
        ) );

        $synthetic = array(
            'id' => sanitize_text_field( $body['id'] ?? ( 'claude_' . wp_generate_password( 8, false, false ) ) ),
            'object' => 'response',
            'provider' => 'claude',
            'model' => sanitize_text_field( $body['model'] ?? self::claude_model() ),
            'output_text' => $text,
            'output' => array(
                array(
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => array(
                        array( 'type' => 'output_text', 'text' => $text ),
                    ),
                ),
            ),
        );

        return array(
            'headers' => new Requests_Utility_CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) ),
            'body' => wp_json_encode( $synthetic ),
            'response' => array( 'code' => 200, 'message' => 'OK' ),
            'cookies' => array(),
            'filename' => null,
        );
    }

    public static function maybe_route_primary( $preempt, $args, $url ) {
        if ( self::$routing || ! self::is_openai_responses_url( $url ) ) return $preempt;
        $prompt = self::extract_prompt( $args );
        $module = self::detect_module( $prompt );
        if ( $module === '' ) return $preempt;
        $provider = self::provider_for_module( $module );
        if ( $provider !== 'claude' ) return $preempt;

        $result = self::claude_response_as_openai( $prompt, $module );
        if ( is_wp_error( $result ) ) {
            self::log_event( array(
                'time' => current_time( 'mysql' ), 'module' => $module, 'provider' => 'claude', 'status' => 'error', 'message' => $result->get_error_message(),
            ) );
            return $result;
        }
        return $result;
    }

    private static function openai_failed( $response ) {
        if ( is_wp_error( $response ) ) return true;
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code === 429 || $code >= 500 ) return true;
        if ( $code >= 400 ) {
            $body = strtolower( (string) wp_remote_retrieve_body( $response ) );
            if ( strpos( $body, 'credit' ) !== false || strpos( $body, 'billing' ) !== false || strpos( $body, 'quota' ) !== false || strpos( $body, 'rate limit' ) !== false ) return true;
        }
        return false;
    }

    public static function maybe_fallback( $response, $args, $url ) {
        if ( self::$routing || ! self::is_openai_responses_url( $url ) ) return $response;
        $prompt = self::extract_prompt( $args );
        $module = self::detect_module( $prompt );
        if ( $module === '' ) return $response;
        if ( self::provider_for_module( $module ) !== 'openai' ) return $response;
        if ( ! self::openai_failed( $response ) ) return $response;
        if ( self::fallback_provider() !== 'claude' ) return $response;

        $fallback = self::claude_response_as_openai( $prompt, $module );
        if ( is_wp_error( $fallback ) ) {
            self::log_event( array(
                'time' => current_time( 'mysql' ), 'module' => $module, 'provider' => 'claude_fallback', 'status' => 'error', 'message' => $fallback->get_error_message(),
            ) );
            return $response;
        }
        self::log_event( array(
            'time' => current_time( 'mysql' ), 'module' => $module, 'provider' => 'claude_fallback', 'status' => 'success',
        ) );
        return $fallback;
    }

    private static function log_event( $event ) {
        $log = get_option( 'sas_ai_provider_router_log', array() );
        if ( ! is_array( $log ) ) $log = array();
        array_unshift( $log, $event );
        $log = array_slice( $log, 0, 100 );
        update_option( 'sas_ai_provider_router_log', $log, false );
    }
}
SAS_AI_Provider_Router::init();
}
