<?php
/* Website checkout -> Square.
   GET  /api/checkout -> {enabled, stores}   (website checkout turns on when a Square access token is in config.php)
   POST /api/checkout {store, customer:{name,phone,email}, note, cart:[...]}
        -> re-prices every line on the server, creates a Square payment link for the whole order,
           and returns {url, wait}. Square sends the customer back to /?order=success&store=..&wait=MIN-MAX */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_pricing.php';
require __DIR__ . '/_square.php';

try {
  $cfg = ph_config();
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    ph_json(['enabled' => sq_enabled(), 'stores' => sq_enabled() ? array_values(array_intersect(array_keys(PH_STORES), (array)$cfg['online_stores'])) : []]);
  }
  if (!sq_enabled()) ph_json(['error' => "Online ordering isn't turned on yet. Please call your closest store to order."], 503);
  if (!ph_rate_ok('checkout', 12, 3600)) ph_json(['error' => 'Too many checkout attempts from this connection. Please call the store.'], 429);

  $in = ph_body_json();
  $store = (string)($in['store'] ?? '');
  if (!isset(PH_STORES[$store])) ph_json(['error' => 'Please pick a store.'], 422);
  $s = PH_STORES[$store];
  $loc = sq_location_for($store);
  if (!$loc) ph_json(['error' => "Pizza Haus {$s['name']} doesn't take online orders yet. Please call to order."], 409);

  $c = (array)($in['customer'] ?? []);
  $name = ph_one_line($c['name'] ?? '', 60);
  $digits = preg_replace('/\D/', '', (string)($c['phone'] ?? ''));
  if (strlen($digits) === 11 && $digits[0] === '1') $digits = substr($digits, 1);
  $email = ph_one_line($c['email'] ?? '', 254);
  $note = ph_clean($in['note'] ?? '', 300);
  if ($name === '') ph_json(['error' => 'Please enter your name.'], 422);
  if (strlen($digits) !== 10) ph_json(['error' => 'Please enter a 10-digit phone number.'], 422);
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) ph_json(['error' => 'Please enter a valid email.'], 422);

  $cart = $in['cart'] ?? null;
  if (!is_array($cart) || !array_is_list($cart) || !$cart) ph_json(['error' => 'Your order is empty.'], 422);
  if (count($cart) > 40) ph_json(['error' => 'That order is too big to place online. Please call the store.'], 422);
  $lines = [];
  try { foreach ($cart as $line) $lines[] = price_line($line); }
  catch (PriceError $e) { ph_json(['error' => 'Something in your order is out of date. Please refresh the page, rebuild that item and try again.', 'why' => $e->getMessage()], 422); }
  foreach ($lines as $l) if ($l['lunch'] && !lunch_open()) ph_json(['error' => 'Lunch specials are only available Monday–Friday, 11 AM–2 PM. Please remove them from your order.'], 422);

  $active = 0;
  try { $active = sq_active_orders($loc); } catch (Throwable $e) { error_log('[checkout] wait: ' . $e->getMessage()); }
  $wait = wait_range($active);
  if (!can_order_now((int)pm()['WAIT']['baseMax'])) ph_json(['error' => "Pizza Haus {$s['name']} isn't taking online orders right now. Online ordering runs during store hours, until about 30 minutes before close."], 409);

  $items = array_map(fn($l) => [
    'name' => mb_substr($l['name'], 0, 500),
    'quantity' => (string)$l['qty'],
    'base_price_money' => ['amount' => (int)round($l['unit'] * 100), 'currency' => 'USD'],
    'note' => mb_substr($l['detail'], 0, 1900),
  ], $lines);

  $order = [
    'location_id' => $loc,
    'reference_id' => 'WEB-' . strtoupper(bin2hex(random_bytes(3))),
    'line_items' => $items,
    'fulfillments' => [[
      'type' => 'PICKUP', 'state' => 'PROPOSED',
      'pickup_details' => [
        'recipient' => ['display_name' => $name, 'email_address' => $email, 'phone_number' => '+1' . $digits],
        'schedule_type' => 'ASAP',
        'prep_time_duration' => 'PT' . $wait['max'] . 'M',
        'note' => $note !== '' ? mb_substr($note, 0, 500) : 'Website order',
      ],
    ]],
  ];
  $taxes = [];
  try { $taxes = sq_location_taxes($loc); } catch (Throwable $e) { error_log('[checkout] taxes: ' . $e->getMessage()); }
  if ($taxes) $order['taxes'] = array_map(fn($id, $i) => ['uid' => 'tax-' . $i, 'catalog_object_id' => $id, 'scope' => 'ORDER'], $taxes, array_keys($taxes));
  $fee = (float)(pm()['CARD_FEE']['online'] ?? 0);
  if ($fee > 0) $order['service_charges'] = [['uid' => 'card-fee', 'name' => 'Credit card fee (' . rtrim(rtrim(number_format($fee, 2), '0'), '.') . '%)',
    'percentage' => (string)$fee, 'calculation_phase' => 'TOTAL_PHASE', 'taxable' => false]];

  $back = ph_site_url() . '/?order=success&store=' . $store . '&wait=' . $wait['min'] . '-' . $wait['max'];
  $res = sq_req('POST', '/v2/online-checkout/payment-links', [
    'idempotency_key' => bin2hex(random_bytes(16)),
    'description' => 'Pizza Haus ' . $s['name'] . ' pickup order',
    'order' => $order,
    'checkout_options' => ['redirect_url' => $back, 'ask_for_shipping_address' => false],
    'pre_populated_data' => ['buyer_email' => $email, 'buyer_phone_number' => '+1' . $digits],
    'payment_note' => 'Pizza Haus website order ' . $order['reference_id'],
  ]);
  $url = $res['payment_link']['url'] ?? ($res['payment_link']['long_url'] ?? '');
  if (!$url) throw new SquareError('No payment link returned');
  ph_json(['url' => $url, 'wait' => $wait['min'] . '-' . $wait['max']]);
} catch (Throwable $e) {
  error_log('[checkout] ' . $e->getMessage());
  ph_json(['error' => "Sorry, online ordering isn't working right now."], 502);
}
