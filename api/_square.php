<?php
/* Square API helpers for website checkout. Uses the access token in the private config.php. */
declare(strict_types=1);

const PH_STORES = [  // for matching each store to its Square location by street number + ZIP
  'wardsville' => ['name' => 'Wardsville',     'num' => '6324', 'zip' => '65101', 'street' => '6324 State Hwy B',  'phone' => '573-635-8411'],
  'stmartins'  => ['name' => 'St. Martins',    'num' => '6819', 'zip' => '65109', 'street' => '6819 Bus 50 W',     'phone' => '573-893-1189'],
  'westphalia' => ['name' => 'Westphalia',     'num' => '132',  'zip' => '65085', 'street' => '132 E Main St',     'phone' => '573-207-6876'],
  'jeffcity'   => ['name' => 'Jefferson City', 'num' => '1508', 'zip' => '65101', 'street' => '1508 E McCarty St', 'phone' => '573-632-4287'],
];
const SQ_VERSION = '2025-01-23';

class SquareError extends Exception {}

function sq_enabled(): bool { return trim((string)ph_config()['square_access_token']) !== ''; }
function sq_base(): string { return (ph_config()['square_environment'] ?? 'production') === 'sandbox' ? 'https://connect.squareupsandbox.com' : 'https://connect.squareup.com'; }

function sq_req(string $method, string $path, ?array $body = null): array {
  if (function_exists('ph_test_square')) return ph_test_square($method, $path, $body);   // local tests only
  $ch = curl_init(sq_base() . $path);
  $headers = ['Authorization: Bearer ' . trim((string)ph_config()['square_access_token']), 'Square-Version: ' . SQ_VERSION, 'Accept: application/json'];
  $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method];
  if ($body !== null) { $headers[] = 'Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
  $opts[CURLOPT_HTTPHEADER] = $headers;
  curl_setopt_array($ch, $opts);
  $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
  $d = json_decode((string)$res, true);
  if ($code < 200 || $code >= 300 || !is_array($d)) {
    $e = $d['errors'][0] ?? null;
    throw new SquareError('Square ' . $method . ' ' . $path . ' -> ' . $code . ' ' . ($e ? ($e['code'] ?? '') . ': ' . ($e['detail'] ?? '') : $cerr), $code);
  }
  return $d;
}

/* small file cache in the private folder */
function sq_cache(string $key, int $ttl, callable $make) {
  $file = ph_private_dir() . '/cache-' . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.json';
  if (is_file($file) && filemtime($file) > time() - $ttl) { $d = json_decode((string)file_get_contents($file), true); if (is_array($d) && array_key_exists('v', $d)) return $d['v']; }
  $v = $make();
  @file_put_contents($file, json_encode(['v' => $v]));
  return $v;
}

/* store id => Square location id */
function sq_locations(): array {
  $override = (array)(ph_config()['square_locations'] ?? []);
  $found = sq_cache('locations', 43200, function () {
    $out = [];
    foreach ((sq_req('GET', '/v2/locations')['locations'] ?? []) as $loc) {
      if (($loc['status'] ?? '') !== 'ACTIVE') continue;
      $a = $loc['address'] ?? [];
      $num = strtok(trim((string)($a['address_line_1'] ?? '')), ' ');
      $zip = substr(preg_replace('/\D/', '', (string)($a['postal_code'] ?? '')), 0, 5);
      foreach (PH_STORES as $id => $s) if ($num === $s['num'] && $zip === $s['zip'] && !isset($out[$id])) $out[$id] = $loc['id'];
    }
    return $out;
  });
  $override = array_filter(array_map(fn($v) => trim((string)$v), $override));
  return array_merge($found, $override);
}
function sq_location_for(string $store): ?string {
  if (!sq_enabled() || !in_array($store, (array)ph_config()['online_stores'], true)) return null;
  return sq_locations()[$store] ?? null;
}

/* sales taxes set up in Square for this location (the ones that apply to custom amounts) */
function sq_location_taxes(string $loc): array {
  $all = sq_cache('taxes', 3600, function () {
    $out = []; $cursor = null;
    do {
      $d = sq_req('GET', '/v2/catalog/list?types=TAX' . ($cursor ? '&cursor=' . urlencode($cursor) : ''));
      foreach (($d['objects'] ?? []) as $o) {
        $t = $o['tax_data'] ?? [];
        if (!empty($o['is_deleted']) || ($t['enabled'] ?? true) === false || ($t['applies_to_custom_amounts'] ?? true) === false) continue;
        $out[] = ['id' => $o['id'], 'all' => (bool)($o['present_at_all_locations'] ?? false),
                  'in' => $o['present_at_location_ids'] ?? [], 'out' => $o['absent_at_location_ids'] ?? []];
      }
      $cursor = $d['cursor'] ?? null;
    } while ($cursor);
    return $out;
  });
  $ids = [];
  foreach ($all as $t) if (($t['all'] && !in_array($loc, $t['out'], true)) || in_array($loc, $t['in'], true)) $ids[] = $t['id'];
  return $ids;
}

/* paid pickup orders still waiting in the kitchen (cached 1 minute) */
function sq_active_orders(string $loc): int {
  return (int)sq_cache('active-' . $loc, 60, function () use ($loc) {
    $since = gmdate('Y-m-d\TH:i:s\Z', time() - 4 * 3600);
    $d = sq_req('POST', '/v2/orders/search', ['location_ids' => [$loc], 'limit' => 100, 'query' => ['filter' => [
      'state_filter' => ['states' => ['OPEN']],
      'fulfillment_filter' => ['fulfillment_types' => ['PICKUP'], 'fulfillment_states' => ['PROPOSED', 'RESERVED']],
      'date_time_filter' => ['created_at' => ['start_at' => $since]],
    ]]]);
    $n = 0;
    foreach (($d['orders'] ?? []) as $o) if (!empty($o['tenders'])) $n++;   // only orders that have been paid
    return $n;
  });
}
