<?php
/**
 * Plugin Name: SAS OpenAI Rate Limit Hardening
 * Description: Global OpenAI request guard for SAS: lowers excessive token reservations, retries 429/5xx responses with backoff, and records diagnostics.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_OpenAI_Rate_Limit_Hardening' ) ) {
final class SAS_OpenAI_Rate_Limit_Hardening {
    private static $retrying = false;

    public static function init() {
        add_filter( 'http_request_args', array( __CLASS__, 'shape_request' ), 99, 2 );
        add_filter( 'http_response', array( __CLASS__, 'retry_response' ), 99, 3 );
        add_filter( 'pre_http_request', array( __CLASS__, 'respect_circuit_breaker' ), 5, 3 );
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 65 );
    }

    private static function is_openai( $url ) {
        return strpos( (string) $url, 'https://api.openai.com/' ) === 0;
    }

    private static function log( $event, $data = array() ) {
        $logs = get_option( 'sas_openai_hardening_log', array() );
        if ( ! is_array( $logs ) ) { $logs = array(); }
        array_unshift( $logs, array(
            'time' => current_time( 'mysql' ),
            'event' => sanitize_key( $event ),
            'data' => is_array( $data ) ? $data : array( 'message' => (string) $data ),
        ) );
        update_option( 'sas_openai_hardening_log', array_slice( $logs, 0, 100 ), false );
    }

    private static function decode_body( $body ) {
        if ( is_array( $body ) ) { return $body; }
        if ( ! is_string( $body ) || $body === '' ) { return null; }
        $decoded = json_decode( $body, true );
        return is_array( $decoded ) ? $decoded : null;
    }

    private static function count_images( $payload ) {
        $count = 0;
        if ( empty( $payload['input'] ) || ! is_array( $payload['input'] ) ) { return 0; }
        foreach ( $payload['input'] as $message ) {
            foreach ( (array) ( $message['content'] ?? array() ) as $content ) {
                if ( ( $content['type'] ?? '' ) === 'input_image' ) { $count++; }
            }
        }
        return $count;
    }

    public static function shape_request( $args, $url ) {
        if ( ! self::is_openai( $url ) || strpos( $url, '/v1/responses' ) === false ) { return $args; }
        $payload = self::decode_body( $args['body'] ?? '' );
        if ( ! is_array( $payload ) ) { return $args; }

        // Explicit output cap prevents a single Responses request reserving an unnecessarily huge token budget.
        if ( ! isset( $payload['max_output_tokens'] ) || (int) $payload['max_output_tokens'] > 8000 ) {
            $payload['max_output_tokens'] = 8000;
        }

        // Intake requests can contain very large base64 images. Keep the first four and lower detail
        // after the first two; this preserves identification quality while sharply reducing TPM bursts.
        $seen = 0;
        if ( ! empty( $payload['input'] ) && is_array( $payload['input'] ) ) {
            foreach ( $payload['input'] as $mi => $message ) {
                if ( empty( $message['content'] ) || ! is_array( $message['content'] ) ) { continue; }
                $new_content = array();
                foreach ( $message['content'] as $content ) {
                    if ( ( $content['type'] ?? '' ) !== 'input_image' ) {
                        $new_content[] = $content;
                        continue;
                    }
                    $seen++;
                    if ( $seen > 4 ) { continue; }
                    if ( $seen > 2 ) { $content['detail'] = 'low'; }
                    $new_content[] = $content;
                }
                $payload['input'][$mi]['content'] = $new_content;
            }
        }

        $args['body'] = wp_json_encode( $payload );
        $args['timeout'] = max( 180, isset( $args['timeout'] ) ? (int) $args['timeout'] : 0 );
        $args['headers']['X-SAS-OpenAI-Hardened'] = '1';

        self::log( 'request_shaped', array(
            'endpoint' => parse_url( $url, PHP_URL_PATH ),
            'images_before' => self::count_images( self::decode_body( $args['body'] ) ?: array() ),
            'max_output_tokens' => 8000,
        ) );
        return $args;
    }

    private static function retry_after_seconds( $response ) {
        $headers = wp_remote_retrieve_headers( $response );
        $retry = 0;
        if ( $headers && isset( $headers['retry-after'] ) ) {
            $raw = (string) $headers['retry-after'];
            if ( is_numeric( $raw ) ) { $retry = (float) $raw; }
            else {
                $ts = strtotime( $raw );
                if ( $ts ) { $retry = max( 0, $ts - time() ); }
            }
        }
        if ( $retry <= 0 ) {
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            $msg = is_array( $body ) ? (string) ( $body['error']['message'] ?? '' ) : '';
            if ( preg_match( '/try again in\s+([0-9.]+)s/i', $msg, $m ) ) { $retry = (float) $m[1]; }
        }
        return $retry;
    }

    private static function is_retryable_code( $code ) {
        return in_array( (int) $code, array( 429, 500, 502, 503, 504 ), true );
    }

    public static function retry_response( $response, $args, $url ) {
        if ( self::$retrying || ! self::is_openai( $url ) || is_wp_error( $response ) ) { return $response; }
        $code = wp_remote_retrieve_response_code( $response );
        if ( ! self::is_retryable_code( $code ) ) { return $response; }

        self::$retrying = true;
        try {
            $delays = array( 1.0, 2.5, 5.0 );
            $server_retry = self::retry_after_seconds( $response );
            $last = $response;

            foreach ( $delays as $attempt => $base_delay ) {
                $delay = $attempt === 0 && $server_retry > 0 ? $server_retry : $base_delay;
                $delay = min( 10.0, max( 0.5, $delay ) );
                $delay += mt_rand( 0, 400 ) / 1000;
                self::log( 'retry_wait', array( 'attempt' => $attempt + 1, 'http' => $code, 'delay_s' => round( $delay, 3 ) ) );
                usleep( (int) round( $delay * 1000000 ) );

                $last = wp_remote_request( $url, $args );
                if ( is_wp_error( $last ) ) {
                    self::log( 'retry_transport_error', array( 'attempt' => $attempt + 1, 'message' => $last->get_error_message() ) );
                    continue;
                }
                $code = wp_remote_retrieve_response_code( $last );
                if ( ! self::is_retryable_code( $code ) ) {
                    self::log( 'retry_recovered', array( 'attempt' => $attempt + 1, 'http' => $code ) );
                    delete_option( 'sas_openai_circuit_until' );
                    return $last;
                }
                $server_retry = self::retry_after_seconds( $last );
            }

            if ( ! is_wp_error( $last ) && wp_remote_retrieve_response_code( $last ) === 429 ) {
                $until = time() + max( 15, (int) ceil( self::retry_after_seconds( $last ) ) );
                update_option( 'sas_openai_circuit_until', $until, false );
                self::log( 'circuit_open', array( 'until' => $until ) );
            }
            return $last;
        } finally {
            self::$retrying = false;
        }
    }

    public static function respect_circuit_breaker( $pre, $args, $url ) {
        if ( self::$retrying || ! self::is_openai( $url ) ) { return $pre; }
        $until = (int) get_option( 'sas_openai_circuit_until', 0 );
        if ( $until > time() ) {
            return new WP_Error( 'sas_openai_rate_limited', 'OpenAI is temporarily rate limited. SAS has paused new AI calls until ' . date_i18n( 'H:i:s', $until ) . ' and will retry queued jobs.' );
        }
        if ( $until ) { delete_option( 'sas_openai_circuit_until' ); }
        return $pre;
    }

    public static function menu() {
        add_submenu_page( 'woocommerce', 'SAS OpenAI Reliability', 'OpenAI Reliability', 'manage_woocommerce', 'sas-openai-reliability', array( __CLASS__, 'render' ) );
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
        $logs = get_option( 'sas_openai_hardening_log', array() );
        $until = (int) get_option( 'sas_openai_circuit_until', 0 );
        ?>
        <div class="wrap"><h1>SAS OpenAI Reliability</h1>
        <p>Global protection is active for SAS OpenAI requests: output-token caps, image payload reduction, 429/5xx retry with jittered backoff, and a short circuit breaker after repeated rate limiting.</p>
        <p><strong>Circuit:</strong> <?php echo $until > time() ? 'Paused until ' . esc_html( date_i18n( 'H:i:s', $until ) ) : 'Ready'; ?></p>
        <table class="widefat striped"><thead><tr><th>Time</th><th>Event</th><th>Details</th></tr></thead><tbody>
        <?php foreach ( array_slice( is_array($logs)?$logs:array(), 0, 30 ) as $row ) : ?><tr><td><?php echo esc_html($row['time']??''); ?></td><td><?php echo esc_html($row['event']??''); ?></td><td><code><?php echo esc_html(wp_json_encode($row['data']??array())); ?></code></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php
    }
}
SAS_OpenAI_Rate_Limit_Hardening::init();
}
