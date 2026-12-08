<?php
// TEMPORARY diagnostic: tests the Google Maps key. DELETE THIS FILE after use. Never upload it.
require_once __DIR__ . '/config.local.php';
$key = getenv('GOOGLE_MAPS_PLATFORM_KEY') ?: '';
header('Content-Type: text/html; charset=utf-8');

function post_json($url, $body, $headers = []) {
    if (!function_exists('curl_init')) return ['status' => 0, 'body' => 'PHP curl extension missing'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_SSL_VERIFYPEER => false]);
    $out = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['status' => $status, 'body' => $out === false ? $err : $out];
}
function short($s) { return substr(preg_replace('/\s+/', ' ', (string) $s), 0, 300); }

$placeholder = ($key === '' || strpos($key, 'PASTE_') === 0);
$tiles  = $placeholder ? null : post_json('https://tile.googleapis.com/v1/createSession?key=' . urlencode($key), ['mapType' => 'roadmap', 'language' => 'en-US', 'region' => 'PH']);
$routes = $placeholder ? null : post_json('https://routes.googleapis.com/directions/v2:computeRoutes',
    ['origin' => ['location' => ['latLng' => ['latitude' => 14.7584, 'longitude' => 120.9575]]],
     'destination' => ['location' => ['latLng' => ['latitude' => 14.7410, 'longitude' => 120.9634]]], 'travelMode' => 'DRIVING'],
    ['X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: routes.distanceMeters']);
?>
<!doctype html><meta charset="utf-8"><title>Maps key check</title>
<body style="font:14px monospace;padding:16px">
<h3>Google Maps key check (temporary)</h3>
<pre id="out">
key in config.local.php : <?php echo $placeholder ? 'MISSING / PLACEHOLDER' : 'present, length ' . strlen($key); ?>

[SERVER] Map Tiles createSession : <?php echo $tiles ? 'HTTP ' . $tiles['status'] . ' ' . short(str_replace($key, '<key>', $tiles['body'])) : 'skipped'; ?>

[SERVER] Routes computeRoutes    : <?php echo $routes ? 'HTTP ' . $routes['status'] . ' ' . short(str_replace($key, '<key>', $routes['body'])) : 'skipped'; ?>

</pre>
<pre id="browser">[BROWSER] running...</pre>
<script>
const KEY = <?php echo json_encode($placeholder ? '' : $key); ?>;
const out = document.getElementById('browser');
(async () => {
  if (!KEY) { out.textContent = '[BROWSER] skipped (no key)'; return; }
  let lines = [];
  try {
    const r = await fetch('https://tile.googleapis.com/v1/createSession?key=' + encodeURIComponent(KEY), {
      method: 'POST', headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({mapType: 'roadmap', language: 'en-US', region: 'PH'})});
    const t = await r.text();
    lines.push('[BROWSER] createSession : HTTP ' + r.status + ' ' + t.replace(KEY, '<key>').replace(/\s+/g, ' ').slice(0, 300));
    if (r.ok) {
      const s = JSON.parse(t).session;
      const tr = await fetch('https://tile.googleapis.com/v1/2dtiles/12/3427/1914?session=' + encodeURIComponent(s) + '&key=' + encodeURIComponent(KEY));
      lines.push('[BROWSER] one tile      : HTTP ' + tr.status + ' ' + (tr.headers.get('content-type') || ''));
      if (!tr.ok) lines.push((await tr.text()).replace(KEY, '<key>').replace(/\s+/g, ' ').slice(0, 300));
    }
  } catch (e) { lines.push('[BROWSER] createSession : FAILED ' + e); }
  out.textContent = lines.join('\n');
})();
</script>
</body>
