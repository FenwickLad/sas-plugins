<?php
/**
 * Plugin Name: SAS Claude Max Bridge
 * Description: Safe local bridge scaffold for subscription-authenticated Claude Code/CLI usage. Does not expose credentials and does not use the Anthropic API key.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'SAS_Claude_Max_Bridge' ) ) {
final class SAS_Claude_Max_Bridge {
    const DIAG_HOOK = 'sas_claude_max_bridge_diagnostics';
    const DIAG_OPT  = 'sas_claude_max_bridge_diagnostics';

    public static function init() {
        add_action( self::DIAG_HOOK, array( __CLASS__, 'diagnostics' ) );
    }

    private static function shell_allowed() {
        $disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
        return function_exists( 'proc_open' ) && ! in_array( 'proc_open', $disabled, true );
    }

    private static function find_claude() {
        if ( ! self::shell_allowed() ) return '';
        $cmd = 'command -v claude 2>/dev/null';
        $descriptors = array(
            0 => array( 'pipe', 'r' ),
            1 => array( 'pipe', 'w' ),
            2 => array( 'pipe', 'w' ),
        );
        $proc = @proc_open( $cmd, $descriptors, $pipes );
        if ( ! is_resource( $proc ) ) return '';
        fclose( $pipes[0] );
        $out = trim( stream_get_contents( $pipes[1] ) );
        fclose( $pipes[1] );
        fclose( $pipes[2] );
        proc_close( $proc );
        return $out;
    }

    public static function diagnostics() {
        $path = self::find_claude();
        $result = array(
            'time' => current_time( 'mysql' ),
            'php_user' => function_exists( 'get_current_user' ) ? get_current_user() : '',
            'proc_open_available' => self::shell_allowed(),
            'claude_path' => $path,
            'claude_found' => $path !== '',
            'note' => $path ? 'Claude CLI detected. Authentication must still be verified under the web/PHP execution user.' : 'Claude CLI not detected from the WordPress/PHP environment.',
        );
        update_option( self::DIAG_OPT, $result, false );
    }
}
SAS_Claude_Max_Bridge::init();
}
