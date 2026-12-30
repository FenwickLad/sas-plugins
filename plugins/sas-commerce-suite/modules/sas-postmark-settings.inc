<?php
/**
 * Plugin Name: SAS Postmark Settings
 * Description: Adds a secure WordPress admin screen for updating the Postmark server token.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'admin_menu', function () {
    add_options_page(
        'SAS Email Delivery',
        'SAS Email Delivery',
        'manage_options',
        'sas-email-delivery',
        'sas_render_postmark_settings_page'
    );
} );

add_action( 'admin_init', function () {
    register_setting(
        'sas_postmark_settings_group',
        'sas_postmark_server_token',
        array(
            'type'              => 'string',
            'sanitize_callback' => 'sas_sanitize_postmark_token',
            'default'           => '',
        )
    );

    add_settings_section(
        'sas_postmark_main_section',
        'Postmark connection',
        function () {
            echo '<p>Enter a new Postmark <strong>Server API Token</strong>. Leave the field blank to keep the token already stored on the website.</p>';
        },
        'sas-email-delivery'
    );

    add_settings_field(
        'sas_postmark_server_token_field',
        'Server API Token',
        'sas_render_postmark_token_field',
        'sas-email-delivery',
        'sas_postmark_main_section'
    );
} );

function sas_sanitize_postmark_token( $value ) {
    $value = is_string( $value ) ? trim( $value ) : '';

    if ( $value === '' ) {
        return get_option( 'sas_postmark_server_token', '' );
    }

    if ( ! preg_match( '/^[A-Za-z0-9-]{20,100}$/', $value ) ) {
        add_settings_error(
            'sas_postmark_server_token',
            'sas_postmark_invalid_token',
            'The token format does not look valid. The existing token has been kept.',
            'error'
        );
        return get_option( 'sas_postmark_server_token', '' );
    }

    return $value;
}

function sas_render_postmark_token_field() {
    $has_token = (bool) get_option( 'sas_postmark_server_token', '' );
    ?>
    <input
        type="password"
        name="sas_postmark_server_token"
        id="sas_postmark_server_token"
        value=""
        class="regular-text"
        autocomplete="new-password"
        spellcheck="false"
        placeholder="<?php echo esc_attr( $has_token ? 'A token is already saved' : 'Paste the Postmark Server API Token' ); ?>"
    />
    <button type="button" class="button" id="sas-toggle-postmark-token">Show</button>
    <p class="description">For security, the saved token is never displayed. Entering a new token replaces it when you click Save Changes.</p>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var field = document.getElementById('sas_postmark_server_token');
        var button = document.getElementById('sas-toggle-postmark-token');
        if (!field || !button) return;
        button.addEventListener('click', function () {
            var showing = field.type === 'text';
            field.type = showing ? 'password' : 'text';
            button.textContent = showing ? 'Show' : 'Hide';
        });
    });
    </script>
    <?php
}

function sas_render_postmark_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $last_success = get_option( 'sas_postmark_last_success', array() );
    $last_failure = get_option( 'sas_postmark_last_failure', array() );
    ?>
    <div class="wrap">
        <h1>SAS Email Delivery</h1>
        <?php settings_errors(); ?>

        <form method="post" action="options.php">
            <?php
            settings_fields( 'sas_postmark_settings_group' );
            do_settings_sections( 'sas-email-delivery' );
            submit_button( 'Save Postmark Token' );
            ?>
        </form>

        <hr>
        <h2>Current delivery status</h2>
        <table class="widefat striped" style="max-width:900px">
            <tbody>
                <tr>
                    <th style="width:220px">Postmark token</th>
                    <td><?php echo get_option( 'sas_postmark_server_token', '' ) ? '<strong style="color:#137333">Configured</strong>' : '<strong style="color:#b32d2e">Not configured</strong>'; ?></td>
                </tr>
                <tr>
                    <th>From address</th>
                    <td><code>sell@specialistauctionservices.com</code></td>
                </tr>
                <tr>
                    <th>Last successful hand-off</th>
                    <td><?php echo ! empty( $last_success['time'] ) ? esc_html( $last_success['time'] ) : 'No success recorded yet.'; ?></td>
                </tr>
                <tr>
                    <th>Last recorded failure</th>
                    <td><?php echo ! empty( $last_failure['message'] ) ? esc_html( $last_failure['message'] ) : 'No failure recorded.'; ?></td>
                </tr>
            </tbody>
        </table>

        <p><strong>After changing the token:</strong> send a test email before revoking the old token in Postmark.</p>
    </div>
    <?php
}
