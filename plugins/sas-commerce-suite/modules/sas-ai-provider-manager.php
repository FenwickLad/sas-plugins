<?php
/**
 * Plugin Name: SAS AI Provider Manager
 * Description: Central provider settings for OpenAI and Anthropic Claude across SAS research modules.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_AI_Provider_Manager' ) ) {
final class SAS_AI_Provider_Manager {
    const OPT_CLAUDE_KEY = 'sas_anthropic_api_key';
    const OPT_SETTINGS   = 'sas_ai_provider_settings';

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 39 );
        add_action( 'admin_post_sas_ai_provider_save', array( __CLASS__, 'save' ) );
    }

    public static function menu() {
        add_submenu_page(
            'woocommerce',
            'SAS AI Provider Manager',
            'AI Provider Manager',
            'manage_woocommerce',
            'sas-ai-provider-manager',
            array( __CLASS__, 'render' )
        );
    }

    public static function defaults() {
        return array(
            'primary_provider' => 'openai',
            'fallback_provider' => 'claude',
            'openai_model' => (string) get_option( 'sas_openai_model', 'gpt-5.6-sol' ),
            'claude_model' => 'claude-sonnet-4-5',
            'category_atlas_provider' => 'inherit',
            'category_intelligence_provider' => 'inherit',
            'trend_intelligence_provider' => 'inherit',
            'product_scout_provider' => 'inherit',
            'amazon_gap_provider' => 'inherit',
            'supplier_finder_provider' => 'inherit',
        );
    }

    public static function settings() {
        $saved = get_option( self::OPT_SETTINGS, array() );
        return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
    }

    public static function get_provider_for( $module ) {
        $s = self::settings();
        $key = sanitize_key( $module ) . '_provider';
        $provider = isset( $s[$key] ) ? $s[$key] : 'inherit';
        if ( ! in_array( $provider, array( 'openai', 'claude', 'inherit' ), true ) ) {
            $provider = 'inherit';
        }
        return $provider === 'inherit' ? $s['primary_provider'] : $provider;
    }

    public static function get_fallback_provider() {
        $s = self::settings();
        return in_array( $s['fallback_provider'], array( 'openai', 'claude', 'none' ), true ) ? $s['fallback_provider'] : 'none';
    }

    public static function get_api_key( $provider ) {
        if ( $provider === 'claude' ) {
            return trim( (string) get_option( self::OPT_CLAUDE_KEY, '' ) );
        }
        return trim( (string) get_option( 'sas_openai_api_key', '' ) );
    }

    public static function get_model( $provider ) {
        $s = self::settings();
        if ( $provider === 'claude' ) {
            return trim( (string) $s['claude_model'] );
        }
        return trim( (string) $s['openai_model'] );
    }

    private static function clean_provider( $value, $allow_inherit = false ) {
        $allowed = $allow_inherit ? array( 'openai', 'claude', 'inherit' ) : array( 'openai', 'claude', 'none' );
        return in_array( $value, $allowed, true ) ? $value : ( $allow_inherit ? 'inherit' : 'none' );
    }

    public static function save() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Not allowed.' ); }
        check_admin_referer( 'sas_ai_provider_save' );

        $existing_claude = trim( (string) get_option( self::OPT_CLAUDE_KEY, '' ) );
        $claude_key = isset( $_POST['claude_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['claude_api_key'] ) ) ) : '';
        if ( $claude_key !== '' ) {
            update_option( self::OPT_CLAUDE_KEY, $claude_key, false );
        } elseif ( ! empty( $_POST['clear_claude_key'] ) ) {
            delete_option( self::OPT_CLAUDE_KEY );
        } elseif ( $existing_claude !== '' ) {
            update_option( self::OPT_CLAUDE_KEY, $existing_claude, false );
        }

        $openai_model = sanitize_text_field( wp_unslash( $_POST['openai_model'] ?? 'gpt-5.6-sol' ) );
        if ( $openai_model === '' ) { $openai_model = 'gpt-5.6-sol'; }
        update_option( 'sas_openai_model', $openai_model, false );

        $settings = array(
            'primary_provider' => self::clean_provider( sanitize_key( $_POST['primary_provider'] ?? 'openai' ), false ),
            'fallback_provider' => self::clean_provider( sanitize_key( $_POST['fallback_provider'] ?? 'claude' ), false ),
            'openai_model' => $openai_model,
            'claude_model' => sanitize_text_field( wp_unslash( $_POST['claude_model'] ?? 'claude-sonnet-4-5' ) ),
            'category_atlas_provider' => self::clean_provider( sanitize_key( $_POST['category_atlas_provider'] ?? 'inherit' ), true ),
            'category_intelligence_provider' => self::clean_provider( sanitize_key( $_POST['category_intelligence_provider'] ?? 'inherit' ), true ),
            'trend_intelligence_provider' => self::clean_provider( sanitize_key( $_POST['trend_intelligence_provider'] ?? 'inherit' ), true ),
            'product_scout_provider' => self::clean_provider( sanitize_key( $_POST['product_scout_provider'] ?? 'inherit' ), true ),
            'amazon_gap_provider' => self::clean_provider( sanitize_key( $_POST['amazon_gap_provider'] ?? 'inherit' ), true ),
            'supplier_finder_provider' => self::clean_provider( sanitize_key( $_POST['supplier_finder_provider'] ?? 'inherit' ), true ),
        );

        if ( $settings['primary_provider'] === 'none' ) { $settings['primary_provider'] = 'openai'; }
        if ( $settings['fallback_provider'] === $settings['primary_provider'] ) { $settings['fallback_provider'] = 'none'; }
        if ( $settings['claude_model'] === '' ) { $settings['claude_model'] = 'claude-sonnet-4-5'; }

        update_option( self::OPT_SETTINGS, $settings, false );
        wp_safe_redirect( admin_url( 'admin.php?page=sas-ai-provider-manager&saved=1' ) );
        exit;
    }

    private static function provider_select( $name, $value, $allow_inherit = true ) {
        $choices = $allow_inherit
            ? array( 'inherit' => 'Use primary provider', 'openai' => 'OpenAI', 'claude' => 'Claude' )
            : array( 'openai' => 'OpenAI', 'claude' => 'Claude', 'none' => 'None' );
        echo '<select name="' . esc_attr( $name ) . '">';
        foreach ( $choices as $k => $label ) {
            echo '<option value="' . esc_attr( $k ) . '" ' . selected( $value, $k, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select>';
    }

    public static function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
        $s = self::settings();
        $openai_present = trim( (string) get_option( 'sas_openai_api_key', '' ) ) !== '';
        $claude_present = trim( (string) get_option( self::OPT_CLAUDE_KEY, '' ) ) !== '';
        ?>
        <div class="wrap">
            <h1>SAS AI Provider Manager</h1>
            <p>Central settings for OpenAI and Claude. API keys are stored in non-autoload WordPress options and are not displayed back after saving.</p>
            <?php if ( isset( $_GET['saved'] ) ) : ?><div class="notice notice-success"><p>AI provider settings saved.</p></div><?php endif; ?>

            <div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(300px,1fr);gap:18px;max-width:1200px;align-items:start">
                <div style="background:#fff;border:1px solid #dbe2ee;border-radius:14px;padding:20px">
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'sas_ai_provider_save' ); ?>
                        <input type="hidden" name="action" value="sas_ai_provider_save">
                        <h2>Provider Accounts</h2>
                        <table class="form-table"><tbody>
                            <tr><th>OpenAI API key</th><td><strong><?php echo $openai_present ? 'Configured' : 'Not configured'; ?></strong><br><span class="description">Managed by the existing SAS AI Settings page.</span></td></tr>
                            <tr><th>Claude API key</th><td><input type="password" class="regular-text" name="claude_api_key" value="" autocomplete="new-password" placeholder="<?php echo $claude_present ? 'Configured — enter a new key only to replace it' : 'Paste SAS Claude API key'; ?>"><br><label><input type="checkbox" name="clear_claude_key" value="1"> Clear saved Claude key</label></td></tr>
                            <tr><th>OpenAI model</th><td><input type="text" class="regular-text" name="openai_model" value="<?php echo esc_attr( $s['openai_model'] ); ?>"></td></tr>
                            <tr><th>Claude model</th><td><input type="text" class="regular-text" name="claude_model" value="<?php echo esc_attr( $s['claude_model'] ); ?>"></td></tr>
                        </tbody></table>

                        <h2>Routing</h2>
                        <table class="form-table"><tbody>
                            <tr><th>Primary provider</th><td><?php self::provider_select( 'primary_provider', $s['primary_provider'], false ); ?></td></tr>
                            <tr><th>Fallback provider</th><td><?php self::provider_select( 'fallback_provider', $s['fallback_provider'], false ); ?></td></tr>
                        </tbody></table>

                        <h2>Per-module provider</h2>
                        <table class="form-table"><tbody>
                            <tr><th>Top 100 Category Atlas</th><td><?php self::provider_select( 'category_atlas_provider', $s['category_atlas_provider'] ); ?></td></tr>
                            <tr><th>Category Intelligence</th><td><?php self::provider_select( 'category_intelligence_provider', $s['category_intelligence_provider'] ); ?></td></tr>
                            <tr><th>Trend Intelligence</th><td><?php self::provider_select( 'trend_intelligence_provider', $s['trend_intelligence_provider'] ); ?></td></tr>
                            <tr><th>Product Scout</th><td><?php self::provider_select( 'product_scout_provider', $s['product_scout_provider'] ); ?></td></tr>
                            <tr><th>Amazon/eBay Gap Scout</th><td><?php self::provider_select( 'amazon_gap_provider', $s['amazon_gap_provider'] ); ?></td></tr>
                            <tr><th>Wholesale Supplier Finder</th><td><?php self::provider_select( 'supplier_finder_provider', $s['supplier_finder_provider'] ); ?></td></tr>
                        </tbody></table>
                        <?php submit_button( 'Save AI Provider Settings' ); ?>
                    </form>
                </div>

                <div style="background:#071747;color:#fff;border-radius:14px;padding:20px">
                    <h2 style="color:#fff;margin-top:0">Connection Status</h2>
                    <p>OpenAI: <strong><?php echo $openai_present ? 'Configured' : 'Missing'; ?></strong></p>
                    <p>Claude: <strong><?php echo $claude_present ? 'Configured' : 'Missing'; ?></strong></p>
                    <hr style="border-color:#30416f">
                    <p style="color:#d7def2">This manager is the central routing layer. Existing research modules can now be migrated one-by-one to call the selected provider without changing their admin workflow.</p>
                </div>
            </div>
        </div>
        <?php
    }
}
SAS_AI_Provider_Manager::init();
}
