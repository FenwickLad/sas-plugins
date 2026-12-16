<?php
/**
 * Plugin Name: SAS Updater
 * Description: One-click updates for the Specialist Auction Services plugins from the private release repository. Only installs zips whose signature verifies.
 * Version: 0.1.0
 * Author: Specialist Auction Services
 */
if (!defined('ABSPATH')) exit;

define('SAS_UPD_VERSION', '0.1.0');
define('SAS_UPD_REPO', 'FenwickLad/sas-plugins');
define('SAS_UPD_PUBKEY', 'ricKM11zU+XY3K75YBIpcHniDx6Gl+SsdYVJrMa9mmw='); // Ed25519 public key (base64). Zips must be signed with the matching private key.

/* ---------- Token storage (read-only GitHub token, encrypted at rest) ---------- */
function sas_upd_key(): string { return hash('sha256', 'sas-upd|' . wp_salt('auth'), true); }
function sas_upd_enc(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $c = openssl_encrypt($plain, 'aes-256-gcm', sas_upd_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $c === false ? '' : base64_encode($iv . $tag . $c);
}
function sas_upd_dec(string $blob): string {
    $raw = base64_decode($blob, true); if (!$raw || strlen($raw) < 29) return '';
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', sas_upd_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? '' : $p;
}
function sas_upd_token(): string { return sas_upd_dec((string) get_option('sas_upd_token', '')); }
function sas_upd_log(string $m) { $l = get_option('sas_upd_log', array()); array_unshift($l, gmdate('Y-m-d H:i:s') . '  ' . $m); update_option('sas_upd_log', array_slice($l, 0, 30), false); }

/* ---------- GitHub access ---------- */
function sas_upd_api(string $path, string $accept = 'application/vnd.github.raw', string $to_file = '') {
    $tok = sas_upd_token(); if ($tok === '') return new WP_Error('tw_upd', 'No GitHub token saved.');
    $args = array('timeout' => 60, 'headers' => array('Authorization' => 'Bearer ' . $tok, 'Accept' => $accept, 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'sas-updater'));
    if ($to_file !== '') { $args['stream'] = true; $args['filename'] = $to_file; }
    $r = wp_remote_get('https://api.github.com/repos/' . SAS_UPD_REPO . '/contents/' . $path, $args);
    if (is_wp_error($r)) return $r;
    $code = (int) wp_remote_retrieve_response_code($r);
    if ($code !== 200) return new WP_Error('tw_upd', 'GitHub answered ' . $code . ' for ' . $path . '.');
    return $to_file !== '' ? true : wp_remote_retrieve_body($r);
}
function sas_upd_manifest(bool $force = false): array {
    $c = get_transient('sas_upd_manifest');
    if (!$force && is_array($c)) return $c;
    $raw = sas_upd_api('manifest.json');
    if (is_wp_error($raw)) { sas_upd_log('Manifest: ' . $raw->get_error_message()); set_transient('sas_upd_manifest', array(), 5 * MINUTE_IN_SECONDS); return array(); }
    $j = json_decode($raw, true); $out = array();
    foreach ((array) ($j['plugins'] ?? array()) as $slug => $e) {
        if (!preg_match('/^sas-[a-z0-9-]+$/', (string) $slug)) continue;
        if (!preg_match('/^\d+(\.\d+){1,3}$/', (string) ($e['version'] ?? ''))) continue;
        if (!preg_match('/^[a-f0-9]{64}$/', (string) ($e['sha256'] ?? ''))) continue;
        if (empty($e['signature'])) continue;
        $out[$slug] = array('version' => $e['version'], 'sha256' => $e['sha256'], 'signature' => $e['signature']);
    }
    set_transient('sas_upd_manifest', $out, 10 * MINUTE_IN_SECONDS);
    return $out;
}
function sas_upd_zip_path(string $slug, string $ver): string { return 'releases/' . $slug . '-' . $ver . '.zip'; }
function sas_upd_package_url(string $slug, string $ver): string { return 'https://api.github.com/repos/' . SAS_UPD_REPO . '/contents/' . sas_upd_zip_path($slug, $ver); }

/* Signature covers slug, version and the zip's sha256, so a changed zip or a swapped version never verifies. */
function sas_upd_verify(string $slug, string $ver, string $sha, string $sig_b64): bool {
    if (!function_exists('sodium_crypto_sign_verify_detached')) return false;
    $sig = base64_decode($sig_b64, true); $pub = base64_decode(SAS_UPD_PUBKEY, true);
    if (!$sig || !$pub || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) return false;
    return sodium_crypto_sign_verify_detached($sig, $slug . '|' . $ver . '|' . $sha, $pub);
}

/* ---------- Tell WordPress about new versions ---------- */
add_filter('pre_set_site_transient_update_plugins', function ($t) {
    if (!is_object($t)) return $t;
    if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $installed = get_plugins();
    foreach (sas_upd_manifest() as $slug => $e) {
        $file = $slug . '/' . $slug . '.php';
        if (!isset($installed[$file])) continue;
        $have = $installed[$file]['Version'];
        $item = (object) array('id' => 'sas-upd/' . $slug, 'slug' => $slug, 'plugin' => $file, 'new_version' => $e['version'], 'url' => '', 'package' => sas_upd_package_url($slug, $e['version']));
        if (version_compare($e['version'], $have, '>')) { $t->response[$file] = $item; unset($t->no_update[$file]); }
        else { $t->no_update[$file] = $item; unset($t->response[$file]); }
    }
    return $t;
});

/* ---------- Download and verify before WordPress installs ---------- */
add_filter('upgrader_pre_download', function ($reply, $package, $upgrader) {
    $prefix = 'https://api.github.com/repos/' . SAS_UPD_REPO . '/contents/releases/';
    if (!is_string($package) || strpos($package, $prefix) !== 0) return $reply;
    if (!preg_match('~/releases/(sas-[a-z0-9-]+)-(\d+(?:\.\d+){1,3})\.zip$~', $package, $m)) return new WP_Error('tw_upd', 'Unrecognised package name.');
    $slug = $m[1]; $ver = $m[2]; $man = sas_upd_manifest(true);
    if (empty($man[$slug]) || $man[$slug]['version'] !== $ver) return new WP_Error('tw_upd', 'That version is not in the signed manifest.');
    require_once ABSPATH . 'wp-admin/includes/file.php';
    $tmp = wp_tempnam($slug . '.zip'); if (!$tmp) return new WP_Error('tw_upd', 'Could not create a temporary file.');
    $r = sas_upd_api(sas_upd_zip_path($slug, $ver), 'application/vnd.github.raw', $tmp);
    if (is_wp_error($r)) { @unlink($tmp); sas_upd_log('Download failed: ' . $r->get_error_message()); return $r; }
    $sha = hash_file('sha256', $tmp);
    if (!hash_equals($man[$slug]['sha256'], (string) $sha) || !sas_upd_verify($slug, $ver, $sha, $man[$slug]['signature'])) {
        @unlink($tmp); sas_upd_log('REFUSED ' . $slug . ' ' . $ver . ': signature or checksum did not verify.');
        return new WP_Error('tw_upd', 'Update refused: the signature did not verify, so nothing was installed.');
    }
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive(); $ok = $z->open($tmp) === true && $z->locateName($slug . '/' . $slug . '.php') !== false; if ($z) $z->close();
        if (!$ok) { @unlink($tmp); sas_upd_log('REFUSED ' . $slug . ' ' . $ver . ': zip layout wrong.'); return new WP_Error('tw_upd', 'Update refused: the zip layout is wrong.'); }
    }
    sas_upd_log('Verified and handed to WordPress: ' . $slug . ' ' . $ver . '.');
    return $tmp;
}, 10, 3);

/* ---------- Admin page: Tools > Plugin Updates ---------- */
add_action('admin_menu', function () { add_management_page('Plugin Updates', 'Plugin Updates', 'manage_options', 'sas-updater', 'sas_upd_page'); });
add_action('admin_post_sas_upd_save', function () {
    if (!current_user_can('manage_options')) wp_die('No access'); check_admin_referer('sas_upd_save');
    $t = trim((string) ($_POST['token'] ?? '')); if ($t !== '') update_option('sas_upd_token', sas_upd_enc($t), false);
    if (!empty($_POST['clear'])) delete_option('sas_upd_token');
    delete_transient('sas_upd_manifest'); wp_safe_redirect(admin_url('tools.php?page=sas-updater&saved=1')); exit;
});
add_action('admin_post_sas_upd_check', function () {
    if (!current_user_can('manage_options')) wp_die('No access'); check_admin_referer('sas_upd_check');
    delete_transient('sas_upd_manifest'); delete_site_transient('update_plugins'); wp_update_plugins();
    wp_safe_redirect(admin_url('tools.php?page=sas-updater&checked=1')); exit;
});
function sas_upd_page() {
    if (!current_user_can('manage_options')) return;
    if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $installed = get_plugins(); $man = sas_upd_manifest(); $has = sas_upd_token() !== '';
    echo '<div class="wrap"><h1>Plugin Updates</h1><p>New versions of the SAS plugins appear in the normal <a href="' . esc_url(admin_url('plugins.php')) . '">Plugins</a> screen as one-click updates. Each zip is signed, and the site refuses any that does not verify.</p>';
    if (!empty($_GET['saved'])) echo '<div class="notice notice-success"><p>Saved.</p></div>';
    if (!empty($_GET['checked'])) echo '<div class="notice notice-success"><p>Checked for updates.</p></div>';
    if (!function_exists('sodium_crypto_sign_verify_detached')) echo '<div class="notice notice-error"><p>This server has no libsodium, so updates cannot be verified and will be refused.</p></div>';
    echo '<h2>GitHub access</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="sas_upd_save">';
    wp_nonce_field('sas_upd_save');
    echo '<p>Read-only token for the private repository (' . esc_html(SAS_UPD_REPO) . '). Status: <strong>' . ($has ? 'saved' : 'not set') . '</strong></p><p><input type="password" name="token" class="regular-text" autocomplete="off" placeholder="' . ($has ? 'saved (hidden), type to replace' : 'paste token') . '"> ';
    echo '<button class="button button-primary">Save</button> <label><input type="checkbox" name="clear" value="1"> remove saved token</label></p></form>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="sas_upd_check">'; wp_nonce_field('sas_upd_check'); echo '<p><button class="button">Check for updates now</button></p></form>';
    echo '<h2>Plugins</h2><table class="widefat striped" style="max-width:760px"><thead><tr><th>Plugin</th><th>Installed</th><th>Available</th></tr></thead><tbody>';
    foreach ($man as $slug => $e) { $f = $slug . '/' . $slug . '.php'; $have = isset($installed[$f]) ? $installed[$f]['Version'] : 'not installed'; echo '<tr><td>' . esc_html($slug) . '</td><td>' . esc_html($have) . '</td><td>' . esc_html($e['version']) . '</td></tr>'; }
    if (!$man) echo '<tr><td colspan="3">Nothing available yet (or the token is missing or wrong).</td></tr>';
    echo '</tbody></table><h2>Log</h2><pre style="background:#fff;border:1px solid #ccd0d4;padding:10px;max-width:760px;white-space:pre-wrap">' . esc_html(implode("\n", (array) get_option('sas_upd_log', array())) ?: 'Nothing yet.') . '</pre></div>';
}
