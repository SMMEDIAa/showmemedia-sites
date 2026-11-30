<?php
/* Pickup wait time: 25-30 minutes, plus 5 minutes for every paid pickup order still in the kitchen (from Square).
   GET /api/wait-time?store=stmartins -> {min, max, active, canOrder, online} */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_pricing.php';
require __DIR__ . '/_square.php';

$store = (string)($_GET['store'] ?? '');
$out = wait_range(0) + ['active' => 0];
try {
  if (sq_enabled() && isset(PH_STORES[$store])) {
    $loc = sq_location_for($store);
    if (!$loc) ph_json($out + ['canOrder' => false, 'online' => false]);
    $active = sq_active_orders($loc);
    $out = wait_range($active) + ['active' => $active];
  }
} catch (Throwable $e) { error_log('[wait-time] ' . $e->getMessage()); }
$out['canOrder'] = can_order_now((int)$out['max']);
ph_json($out);
