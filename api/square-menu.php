<?php
/* Read-only report of the Square menu (items, sizes, prices, topping/modifier lists) and locations,
   used to check that the website matches Square. Shows nothing secret: no token, no orders, no customers.
   GET /api/square-menu -> {enabled, locations, stores, items, modifier_lists}   (cached 10 minutes) */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_square.php';

try {
  if (!sq_enabled()) ph_json(['enabled' => false]);
  if (!ph_rate_ok('square-menu', 30, 3600)) ph_json(['error' => 'Too many requests.'], 429);

  $money = fn($m) => isset($m['amount']) ? round($m['amount'] / 100, 2) : null;
  $report = sq_cache('square-menu', 600, function () use ($money) {
    $locs = [];
    foreach ((sq_req('GET', '/v2/locations')['locations'] ?? []) as $l) {
      $locs[] = ['id' => $l['id'], 'name' => $l['name'] ?? '', 'status' => $l['status'] ?? '',
                 'address' => trim(($l['address']['address_line_1'] ?? '') . ', ' . ($l['address']['locality'] ?? '') . ' ' . ($l['address']['postal_code'] ?? ''), ', ')];
    }
    $objs = []; $cursor = null; $pages = 0;
    do {
      $d = sq_req('GET', '/v2/catalog/list?types=ITEM,MODIFIER_LIST,CATEGORY' . ($cursor ? '&cursor=' . urlencode($cursor) : ''));
      foreach (($d['objects'] ?? []) as $o) if (empty($o['is_deleted'])) $objs[] = $o;
      $cursor = $d['cursor'] ?? null;
    } while ($cursor && ++$pages < 30);

    $cats = []; $mls = [];
    foreach ($objs as $o) {
      if ($o['type'] === 'CATEGORY') $cats[$o['id']] = $o['category_data']['name'] ?? '';
      if ($o['type'] === 'MODIFIER_LIST') {
        $mls[$o['id']] = ['name' => $o['modifier_list_data']['name'] ?? '', 'selection' => $o['modifier_list_data']['selection_type'] ?? '',
          'modifiers' => array_map(fn($m) => ['name' => $m['modifier_data']['name'] ?? '', 'price' => $money($m['modifier_data']['price_money'] ?? []),
            'overrides' => array_map(fn($x) => ['location' => $x['location_id'] ?? '', 'sold_out' => $x['sold_out'] ?? null], $m['modifier_data']['location_overrides'] ?? [])],
            $o['modifier_list_data']['modifiers'] ?? [])];
      }
    }
    $items = [];
    foreach ($objs as $o) {
      if ($o['type'] !== 'ITEM') continue;
      $it = $o['item_data'];
      $catIds = array_map(fn($c) => $c['id'], $it['categories'] ?? []);
      if (!empty($it['category_id'])) $catIds[] = $it['category_id'];
      $items[] = [
        'name' => $it['name'] ?? '', 'description' => $it['description_plaintext'] ?? ($it['description'] ?? ''),
        'categories' => array_values(array_unique(array_filter(array_map(fn($id) => $cats[$id] ?? '', $catIds)))),
        'all_locations' => (bool)($o['present_at_all_locations'] ?? false),
        'locations' => $o['present_at_location_ids'] ?? [], 'not_at' => $o['absent_at_location_ids'] ?? [],
        'variations' => array_map(fn($v) => ['name' => $v['item_variation_data']['name'] ?? '', 'price' => $money($v['item_variation_data']['price_money'] ?? []),
          'location_prices' => array_values(array_filter(array_map(fn($x) => isset($x['price_money']) ? ['location' => $x['location_id'] ?? '', 'price' => $money($x['price_money'])] : null,
            $v['item_variation_data']['location_overrides'] ?? [])))], $it['variations'] ?? []),
        'modifier_lists' => array_map(fn($m) => $mls[$m['modifier_list_id']]['name'] ?? $m['modifier_list_id'], $it['modifier_list_info'] ?? []),
      ];
    }
    return ['locations' => $locs, 'items' => $items, 'modifier_lists' => array_values($mls)];
  });

  $stores = [];
  foreach (PH_STORES as $id => $s) $stores[$id] = ['name' => $s['name'], 'location' => sq_locations()[$id] ?? null,
    'online' => in_array($id, (array)ph_config()['online_stores'], true)];
  ph_json(['enabled' => true, 'checked' => date('c'), 'stores' => $stores] + $report);
} catch (Throwable $e) {
  error_log('[square-menu] ' . $e->getMessage());
  ph_json(['enabled' => true, 'error' => 'Could not read the Square menu: ' . preg_replace('/Bearer\s+\S+/', 'Bearer ***', $e->getMessage())], 502);
}
