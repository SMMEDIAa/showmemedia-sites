<?php
/* "Latest post" pop-up: newest Instagram post across the store accounts.
   Turned on by adding long-lived Instagram tokens to the private config.php. Cached for 15 minutes. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

try {
  $tokens = array_filter(array_map('trim', (array)ph_config()['instagram_tokens']));
  if (!$tokens) { http_response_code(204); exit; }   // not set up: the page shows nothing

  $cache = ph_private_dir() . '/latest-post.json';
  if (is_file($cache) && filemtime($cache) > time() - 900) {
    $c = json_decode((string)file_get_contents($cache), true);
    if (is_array($c) && !empty($c['id'])) ph_json($c);
    http_response_code(204); exit;
  }

  $best = null;
  foreach ($tokens as $t) {
    $url = 'https://graph.instagram.com/me/media?fields=id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,username&limit=1&access_token=' . urlencode($t);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
    $res = curl_exec($ch); curl_close($ch);
    $p = (json_decode((string)$res, true)['data'][0] ?? null);
    if (!$p || empty($p['timestamp'])) continue;
    if (!$best || strtotime($p['timestamp']) > strtotime($best['timestamp'])) $best = $p;
  }
  $out = $best ? ['source' => 'instagram', 'id' => (string)$best['id'], 'caption' => mb_substr((string)($best['caption'] ?? ''), 0, 280),
    'url' => ph_https_url($best['permalink'] ?? ''), 'image' => ph_https_url(($best['media_type'] ?? '') === 'VIDEO' ? ($best['thumbnail_url'] ?? '') : ($best['media_url'] ?? '')),
    'timestamp' => (string)$best['timestamp'], 'username' => ph_one_line((string)($best['username'] ?? ''), 60)] : ['id' => ''];
  @file_put_contents($cache, json_encode($out));
  if (!$best) { http_response_code(204); exit; }
  ph_json($out);
} catch (Throwable $e) {
  error_log('[latest-post] ' . $e->getMessage());
  ph_json(['error' => 'Unavailable.'], 404);
}
