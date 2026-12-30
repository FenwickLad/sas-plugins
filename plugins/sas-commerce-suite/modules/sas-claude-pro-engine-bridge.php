<?php
/**
 * Plugin Name: SAS Claude Pro Engine Bridge
 * Description: Permission-scoped client for the local SAS FastAPI Claude Code/Pro engine. Uses a separate SAS token and never exposes port 8787 publicly.
 * Version: 0.2.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_Claude_Pro_Engine_Bridge' ) ) {
final class SAS_Claude_Pro_Engine_Bridge {
    const BASE_URL = 'http://127.0.0.1:8787';
    const API_PREFIX = '/v1/sas/claude';
    const TOKEN_OPT = 'sas_claude_engine_token';
    const SETTINGS_OPT = 'sas_claude_engine_settings';
    const STATUS_OPT = 'sas_claude_engine_last_status';

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 50 );
        add_action( 'admin_post_sas_claude_engine_save', array( __CLASS__, 'save' ) );
        add_action( 'admin_post_sas_claude_engine_test', array( __CLASS__, 'test' ) );
    }

    public static function settings() {
        $defaults = array(
            'enabled' => 0,
            'site_id' => 'specialistauctionservices.com',
            'allow_code_jobs' => 0,
            'allow_review_jobs' => 1,
            'allow_supplier_analysis' => 1,
            'allow_product_matching' => 1,
            'allow_stock_interpretation' => 1,
            'model' => 'claude-sonnet-5',
        );
        $saved = get_option( self::SETTINGS_OPT, array() );
        return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
    }

    public static function token() {
        return trim( (string) get_option( self::TOKEN_OPT, '' ) );
    }

    private static function allowed_path( $method, $path ) {
        $method = strtoupper( $method );
        $p = preg_quote( self::API_PREFIX, '#' );
        $patterns = array(
            'GET' => array(
                '#^' . $p . '/status$#',
                '#^' . $p . '/code-job/[a-f0-9]+$#',
                '#^' . $p . '/code-result/[a-f0-9]+$#',
            ),
            'POST' => array(
                '#^' . $p . '/code-submit$#',
            ),
        );
        foreach ( $patterns[$method] ?? array() as $pattern ) {
            if ( preg_match( $pattern, $path ) ) return true;
        }
        return false;
    }

    private static function request( $method, $path, $body = null, $timeout = 60 ) {
        $settings = self::settings();
        if ( empty( $settings['enabled'] ) ) return new WP_Error( 'sas_claude_disabled', 'SAS Claude engine bridge is disabled.' );
        if ( ! self::allowed_path( $method, $path ) ) return new WP_Error( 'sas_claude_path_denied', 'Claude engine path is not allow-listed for SAS.' );

        $token = self::token();
        if ( $token === '' ) return new WP_Error( 'sas_claude_token_missing', 'SAS Claude engine token is not configured.' );

        $args = array(
            'method' => strtoupper( $method ),
            'timeout' => max( 5, min( 240, (int) $timeout ) ),
            'redirection' => 0,
            'headers' => array(
                'X-SAS-Claude-Token' => $token,
                'Accept' => 'application/json',
            ),
        );
        if ( $body !== null ) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode( $body );
        }

        $response = wp_remote_request( self::BASE_URL . $path, $args );
        if ( is_wp_error( $response ) ) return $response;

        $code = wp_remote_retrieve_response_code( $response );
        $raw = wp_remote_retrieve_body( $response );
        $json = json_decode( $raw, true );
        if ( $code < 200 || $code >= 300 ) {
            $message = is_array( $json ) ? ( $json['detail'] ?? $json['message'] ?? '' ) : '';
            if ( ! $message ) $message = 'Claude engine returned HTTP ' . $code . '.';
            return new WP_Error( 'sas_claude_http_' . $code, sanitize_text_field( $message ), array( 'status' => $code ) );
        }
        return is_array( $json ) ? $json : array( 'raw' => $raw );
    }

    private static function selected_model() {
        $s = self::settings();
        $model = (string) ( $s['model'] ?? 'claude-sonnet-5' );
        return in_array( $model, array( 'claude-sonnet-5', 'claude-opus-5' ), true ) ? $model : 'claude-sonnet-5';
    }

    private static function bounded_prompt( $prompt, array $context = array() ) {
        $text = trim( (string) $prompt );
        if ( $context ) {
            $extra = wp_json_encode( $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            if ( is_string( $extra ) && $extra !== '' ) $text .= "\n\nCONTEXT PROVIDED BY SAS WORDPRESS:\n" . $extra;
        }
        if ( strlen( $text ) > 11900 ) $text = substr( $text, 0, 11900 );
        return $text;
    }

    public static function status() {
        return self::request( 'GET', self::API_PREFIX . '/status', null, 20 );
    }

    public static function submit_review( $prompt, array $context = array() ) {
        $settings = self::settings();
        if ( empty( $settings['allow_review_jobs'] ) ) return new WP_Error( 'sas_claude_scope_denied', 'Review jobs are disabled for SAS.' );
        return self::request( 'POST', self::API_PREFIX . '/code-submit', array(
            'prompt' => self::bounded_prompt( $prompt, $context ),
            'model' => self::selected_model(),
        ), 60 );
    }

    public static function submit_code_job( $prompt, array $context = array() ) {
        $settings = self::settings();
        if ( empty( $settings['allow_code_jobs'] ) ) return new WP_Error( 'sas_claude_scope_denied', 'Code jobs are disabled for SAS.' );
        return self::request( 'POST', self::API_PREFIX . '/code-submit', array(
            'prompt' => self::bounded_prompt( $prompt, $context ),
            'model' => self::selected_model(),
        ), 60 );
    }

    public static function job_status( $job_id ) {
        $job_id = strtolower( preg_replace( '/[^a-fA-F0-9]/', '', (string) $job_id ) );
        if ( $job_id === '' ) return new WP_Error( 'sas_claude_bad_job', 'Invalid Claude job ID.' );
        return self::request( 'GET', self::API_PREFIX . '/code-job/' . $job_id, null, 30 );
    }

    public static function job_result( $job_id ) {
        $job_id = strtolower( preg_replace( '/[^a-fA-F0-9]/', '', (string) $job_id ) );
        if ( $job_id === '' ) return new WP_Error( 'sas_claude_bad_job', 'Invalid Claude job ID.' );
        return self::request( 'GET', self::API_PREFIX . '/code-result/' . $job_id, null, 30 );
    }

    public static function menu() {
        add_submenu_page( 'woocommerce', 'Claude Pro Engine', 'Claude Pro Engine', 'manage_woocommerce', 'sas-claude-pro-engine', array( __CLASS__, 'render' ) );
    }

    public static function save() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_claude_engine_save' );
        $model = sanitize_text_field( wp_unslash( $_POST['model'] ?? 'claude-sonnet-5' ) );
        if ( ! in_array( $model, array( 'claude-sonnet-5', 'claude-opus-5' ), true ) ) $model = 'claude-sonnet-5';
        $settings = array(
            'enabled' => ! empty( $_POST['enabled'] ) ? 1 : 0,
            'site_id' => 'specialistauctionservices.com',
            'allow_code_jobs' => ! empty( $_POST['allow_code_jobs'] ) ? 1 : 0,
            'allow_review_jobs' => ! empty( $_POST['allow_review_jobs'] ) ? 1 : 0,
            'allow_supplier_analysis' => ! empty( $_POST['allow_supplier_analysis'] ) ? 1 : 0,
            'allow_product_matching' => ! empty( $_POST['allow_product_matching'] ) ? 1 : 0,
            'allow_stock_interpretation' => ! empty( $_POST['allow_stock_interpretation'] ) ? 1 : 0,
            'model' => $model,
        );
        update_option( self::SETTINGS_OPT, $settings, false );
        $new_token = trim( (string) wp_unslash( $_POST['token'] ?? '' ) );
        if ( $new_token !== '' ) update_option( self::TOKEN_OPT, $new_token, false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-claude-pro-engine&saved=1' ) );
        exit;
    }

    public static function test() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_claude_engine_test' );
        $result = self::status();
        $record = array( 'time' => current_time( 'mysql' ) );
        if ( is_wp_error( $result ) ) {
            $record['ok'] = false;
            $record['error'] = $result->get_error_message();
        } else {
            $record['ok'] = true;
            $record['status'] = $result;
        }
        update_option( self::STATUS_OPT, $record, false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-claude-pro-engine&tested=1' ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $s = self::settings();
        $last = get_option( self::STATUS_OPT, array() );
        ?>
        <div class="wrap"><h1>SAS Claude Pro Engine</h1>
        <p>Isolated SAS client for <code>127.0.0.1:8787/v1/sas/claude</code>. It uses <code>X-SAS-Claude-Token</code>; the Money Magnet production token is never used by this client.</p>
        <?php if ( isset($_GET['saved']) ) echo '<div class="notice notice-success"><p>Claude engine settings saved.</p></div>'; ?>
        <?php if ( isset($_GET['tested']) && is_array($last) ) { $ok = ! empty($last['ok']); echo '<div class="notice '.($ok?'notice-success':'notice-error').'\"><p>'.esc_html($ok?'Engine status check succeeded.':('Engine status check failed: '.($last['error']??'Unknown error'))).'</p></div>'; } ?>
        <div style="background:#fff;border:1px solid #dbe2ee;border-radius:14px;padding:18px;max-width:900px">
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('sas_claude_engine_save'); ?><input type="hidden" name="action" value="sas_claude_engine_save">
        <table class="form-table"><tbody>
        <tr><th>Enable bridge</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked(!empty($s['enabled'])); ?>> Enable SAS Claude Pro bridge</label></td></tr>
        <tr><th>SAS engine token</th><td><input type="password" class="regular-text" name="token" value="" autocomplete="new-password" placeholder="Leave blank to keep existing token"><p class="description">Use the dedicated 64-character SAS token. Stored server-side and never displayed back.</p></td></tr>
        <tr><th>Model</th><td><select name="model"><option value="claude-sonnet-5" <?php selected($s['model'],'claude-sonnet-5'); ?>>Claude Sonnet 5</option><option value="claude-opus-5" <?php selected($s['model'],'claude-opus-5'); ?>>Claude Opus 5</option></select></td></tr>
        <tr><th>Allowed scopes</th><td>
        <label><input type="checkbox" name="allow_review_jobs" value="1" <?php checked(!empty($s['allow_review_jobs'])); ?>> Architecture/review jobs</label><br>
        <label><input type="checkbox" name="allow_supplier_analysis" value="1" <?php checked(!empty($s['allow_supplier_analysis'])); ?>> Supplier-page analysis</label><br>
        <label><input type="checkbox" name="allow_product_matching" value="1" <?php checked(!empty($s['allow_product_matching'])); ?>> Product identity matching</label><br>
        <label><input type="checkbox" name="allow_stock_interpretation" value="1" <?php checked(!empty($s['allow_stock_interpretation'])); ?>> Ambiguous stock interpretation</label><br>
        <label><input type="checkbox" name="allow_code_jobs" value="1" <?php checked(!empty($s['allow_code_jobs'])); ?>> Bounded code jobs (OFF by default)</label>
        </td></tr>
        </tbody></table><?php submit_button('Save Claude Engine Settings'); ?></form>
        <hr><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('sas_claude_engine_test'); ?><input type="hidden" name="action" value="sas_claude_engine_test"><?php submit_button('Test Engine Status','secondary'); ?></form>
        </div></div>
        <?php
    }
}
SAS_Claude_Pro_Engine_Bridge::init();
}
