<?php
/**
 * TEMPORARY DIAGNOSTIC (round 2) - DELETE THIS FILE AFTER USE.
 *
 * Round 1 showed EVERY PayMongo call answering 401 "Received non-200 response: 404",
 * even a harmless lookup. So this round checks the KEY and WHO is answering:
 *   1. A fingerprint of the key Hostinger is using (length, last 4, short hash,
 *      hidden-character check). Never the key itself.
 *   2. The same harmless lookup sent three ways: real key / deliberately fake key /
 *      no key at all, with the reply HEADERS, so we can see whether PayMongo is
 *      really looking at the key or something in front of it is answering.
 *
 * Open it like:  https://YOUR-SITE/zz_paymongo_probe.php?k=<the token in this file>
 */
header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex');

const PROBE_TOKEN = '6ad4c6f7fa3416ee3b52d150';
if (!hash_equals(PROBE_TOKEN, (string) ($_GET['k'] ?? ''))) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/includes/payment_helper.php';   // also loads payment-local-config.php (the key)
$key = (string) getenv('PAYMONGO_SECRET_KEY');
if ($key === '') { exit("PAYMONGO_SECRET_KEY is not set on this server.\n"); }
if (strpos($key, 'sk_test_') !== 0) { exit("Refusing to run: this is not a TEST key (must start with sk_test_).\n"); }

echo "PayMongo probe round 2 | PHP " . PHP_VERSION . "\n";
echo str_repeat('=', 78) . "\n";

// ---- 1. Key fingerprint (safe to share: no usable part of the key) -------------
$len      = strlen($key);
$bad      = preg_match('/[^A-Za-z0-9_]/', $key) ? 'YES (hidden space / quote / line break found!)' : 'no';
$trimDiff = ($key !== trim($key, " \t\r\n\"'")) ? 'YES' : 'no';
echo "\n### KEY FINGERPRINT (what this server is really sending)\n";
echo "length        : {$len}\n";
echo "last 4 chars  : " . substr($key, -4) . "\n";
echo "short hash    : " . substr(sha1($key), 0, 8) . "\n";
echo "odd characters: {$bad}\n";
echo "needs trimming: {$trimDiff}\n";
echo "env source    : " . (getenv('PAYMONGO_SECRET_KEY') !== false ? 'PAYMONGO_SECRET_KEY is set' : 'not set') . "\n";

// ---- 2. One harmless lookup, sent three ways, headers included ------------------
function probe_lookup(?string $authKey): array
{
    $headers = ['Accept: application/json'];
    if ($authKey !== null) {
        $headers[] = 'Authorization: Basic ' . base64_encode($authKey . ':');
    }
    $ch = curl_init('https://api.paymongo.com/v1/checkout_sessions/cs_does_not_exist_000');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,      // keep the reply headers so we can see who answered
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_USERAGENT      => 'BloominousWeb/1.0 (PHP/' . PHP_VERSION . ')',
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $raw   = curl_exec($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $ip    = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
    $err   = curl_error($ch);
    curl_close($ch);
    $raw = is_string($raw) ? $raw : '';
    return [$code, substr($raw, 0, $hsize), substr($raw, $hsize), $ip, $err];
}

$tests = [
    'A) REAL key from this server'            => $key,
    'B) deliberately FAKE key (sk_test_xxx)'  => 'sk_test_' . str_repeat('x', 24),
    'C) NO key at all (no Authorization)'     => null,
];

foreach ($tests as $label => $k) {
    [$code, $hdrs, $body, $ip, $err] = probe_lookup($k);
    echo "\n### {$label}\n";
    echo "HTTP {$code} | answered by IP {$ip}" . ($err !== '' ? " | curl error: {$err}" : '') . "\n";
    // Only the headers that say WHO answered. Nothing secret is in them.
    foreach (preg_split('/\r?\n/', $hdrs) as $line) {
        if (preg_match('/^(server|via|cf-ray|x-request-id|x-amzn|content-type|www-authenticate)\b/i', $line)) {
            echo "  " . trim($line) . "\n";
        }
    }
    echo "  body: " . substr(preg_replace('/\s+/', ' ', $body), 0, 400) . "\n";
}

echo "\nDONE. Now delete zz_paymongo_probe.php from the server.\n";
