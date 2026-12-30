<?php
/**
 * Plugin Name: SAS AI Settings
 * Description: Secure admin settings for SAS AI processing credentials and model configuration.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class SAS_AI_Settings {
    const KEY_OPT = 'sas_openai_api_key';
    const MODEL_OPT = 'sas_openai_model';

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_post_sas_ai_save_settings', array( __CLASS__, 'save' ) );
        add_action( 'admin_post_sas_ai_test_connection', array( __CLASS__, 'test' ) );
    }

    public static function menu() {
        add_submenu_page(
            'woocommerce',
            'SAS AI Settings',
            'SAS AI Settings',
            'manage_woocommerce',
            'sas-ai-settings',
            array( __CLASS__, 'render' )
        );
    }

    private static function masked_key( $key ) {
        $key = (string) $key;
        if ( $key === '' ) return 'Not configured';
        $len = strlen( $key );
        if ( $len <= 10 ) return str_repeat( '•', max( 4, $len ) );
        return substr( $key, 0, 7 ) . str_repeat( '•', min( 24, $len - 11 ) ) . substr( $key, -4 );
    }

    public static function save() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_ai_save_settings' );

        $new_key = isset( $_POST['sas_openai_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['sas_openai_api_key'] ) ) ) : '';
        $model = isset( $_POST['sas_openai_model'] ) ? sanitize_text_field( wp_unslash( $_POST['sas_openai_model'] ) ) : 'gpt-5.1';

        if ( $new_key !== '' ) {
            update_option( self::KEY_OPT, $new_key, false );
            update_option( 'sas_openai_api_key_updated_at', current_time( 'mysql' ), false );
        }
        update_option( self::MODEL_OPT, $model ?: 'gpt-5.1', false );

        wp_safe_redirect( admin_url( 'admin.php?page=sas-ai-settings&saved=1' ) );
        exit;
    }

    public static function test() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'sas_ai_test_connection' );

        $key = (string) get_option( self::KEY_OPT, '' );
        if ( $key === '' ) {
            update_option( 'sas_openai_test_result', array( 'ok' => false, 'message' => 'No OpenAI API key is configured.', 'time' => current_time( 'mysql' ) ), false );
            wp_safe_redirect( admin_url( 'admin.php?page=sas-ai-settings&tested=1' ) );
            exit;
        }

        $response = wp_remote_get( 'https://api.openai.com/v1/models', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $key,
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            $result = array( 'ok' => false, 'message' => $response->get_error_message(), 'time' => current_time( 'mysql' ) );
        } else {
            $code = wp_remote_retrieve_response_code( $response );
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( $code >= 200 && $code < 300 ) {
                $result = array( 'ok' => true, 'message' => 'Connection successful. OpenAI API key is valid.', 'time' => current_time( 'mysql' ) );
            } else {
                $message = $body['error']['message'] ?? ( 'OpenAI returned HTTP ' . $code . '.' );
                $result = array( 'ok' => false, 'message' => $message, 'time' => current_time( 'mysql' ) );
            }
        }

        update_option( 'sas_openai_test_result', $result, false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-ai-settings&tested=1' ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $key = (string) get_option( self::KEY_OPT, '' );
        $model = (string) get_option( self::MODEL_OPT, 'gpt-5.1' );
        $test = get_option( 'sas_openai_test_result', array() );
        ?>
        <div class="wrap">
            <h1>SAS AI Settings</h1>
            <p>Server-side AI credentials for the SAS Intake processor. The API key is never exposed in the mobile intake page source.</p>

            <?php if ( isset( $_GET['saved'] ) ) : ?>
                <div class="notice notice-success"><p>AI settings saved.</p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['tested'] ) && is_array( $test ) && ! empty( $test ) ) : ?>
                <div class="notice <?php echo ! empty( $test['ok'] ) ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $test['message'] ?? '' ); ?><?php if ( ! empty( $test['time'] ) ) echo ' (' . esc_html( $test['time'] ) . ')'; ?></p></div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:900px">
                <?php wp_nonce_field( 'sas_ai_save_settings' ); ?>
                <input type="hidden" name="action" value="sas_ai_save_settings">
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="sas_openai_api_key">OpenAI API key</label></th>
                        <td>
                            <input type="password" id="sas_openai_api_key" name="sas_openai_api_key" class="regular-text" autocomplete="new-password" placeholder="Paste a new key to replace the current one">
                            <p class="description">Current: <code><?php echo esc_html( self::masked_key( $key ) ); ?></code></p>
                            <p class="description">Leaving this field blank keeps the existing key.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sas_openai_model">Default model</label></th>
                        <td>
                            <input type="text" id="sas_openai_model" name="sas_openai_model" value="<?php echo esc_attr( $model ); ?>" class="regular-text">
                            <p class="description">Used by the forthcoming SAS Intake AI processor. This can be changed later without editing code.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button( 'Save AI Settings' ); ?>
            </form>

            <hr style="margin:28px 0">
            <h2>Connection test</h2>
            <p>This checks the saved key from the server without displaying or sending it to the browser.</p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'sas_ai_test_connection' ); ?>
                <input type="hidden" name="action" value="sas_ai_test_connection">
                <?php submit_button( 'Test OpenAI Connection', 'secondary', 'submit', false ); ?>
            </form>
        </div>
        <?php
    }
}

SAS_AI_Settings::init();
