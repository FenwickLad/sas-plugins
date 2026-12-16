<?php
// Usage: SAS_SRC=<folder holding plugin folders> SAS_KEY=<private key file> php tools/publish.php [--push] <plugin-folder> [...]   (or --all)
// Zips each plugin, signs "slug|version|sha256" with the private key, updates manifest.json and (with --push) commits and pushes.
$repo = dirname(__DIR__); $src = getenv('SAS_SRC') ?: "$repo/plugins"; $keyfile = getenv('SAS_KEY') ?: '';
if ($keyfile === '' || !is_file($keyfile)) { fwrite(STDERR, "Signing key not found (set SAS_KEY). Only a session holding the private key can publish releases.\n"); exit(1); }
$sec = base64_decode(trim(file_get_contents($keyfile)));
$args = array_slice($argv, 1); $push = in_array('--push', $args, true); $args = array_values(array_diff($args, array('--push')));
if ($args === array('--all')) { $args = array(); foreach (glob("$src/sas-*", GLOB_ONLYDIR) as $d) $args[] = basename($d); }
if (!$args) { fwrite(STDERR, "No plugins given.\n"); exit(1); }
@mkdir("$repo/releases", 0775, true);
$mfile = "$repo/manifest.json";
$mf = is_file($mfile) ? json_decode(file_get_contents($mfile), true) : array();
$mf['plugins'] = $mf['plugins'] ?? array();
foreach ($args as $slug) {
    if (!preg_match('/^sas-[a-z0-9-]+$/', $slug)) { fwrite(STDERR, "Bad slug $slug\n"); exit(1); }
    $main = "$src/$slug/$slug.php"; if (!is_file($main)) { fwrite(STDERR, "Missing $main\n"); exit(1); }
    if (!preg_match('/^\s*\*\s*Version:\s*([0-9.]+)/mi', file_get_contents($main), $m)) { fwrite(STDERR, "No version in $slug\n"); exit(1); }
    $ver = $m[1]; $zip = "$repo/releases/$slug-$ver.zip"; @unlink($zip);
    exec('cd ' . escapeshellarg($src) . ' && zip -rqX ' . escapeshellarg($zip) . ' ' . escapeshellarg($slug), $o, $rc); if ($rc) { fwrite(STDERR, "zip failed for $slug\n"); exit(1); }
    $sha = hash_file('sha256', $zip); $sig = base64_encode(sodium_crypto_sign_detached("$slug|$ver|$sha", $sec));
    $mf['plugins'][$slug] = array('version' => $ver, 'sha256' => $sha, 'signature' => $sig);
    echo "$slug $ver  $sha\n";
}
$mf['updated'] = gmdate('c'); ksort($mf['plugins']);
file_put_contents($mfile, json_encode($mf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if ($push) {
    $g = 'git -C ' . escapeshellarg($repo) . ' ';
    passthru($g . 'add -A && ' . $g . '-c user.name=Claude -c user.email=noreply@anthropic.com commit -q -m ' . escapeshellarg("Release: " . implode(', ', $args)) . ' && ' . $g . '-c push.negotiate=true push -q origin main 2>&1', $rc);
    echo $rc ? "PUSH FAILED\n" : "Pushed.\n";
}
