<?php
/* Party room bookings.
   GET  /api/bookings?room=jeffcity&from=2026-12-01&to=2026-12-31  -> taken start times (no names or contact info)
   POST /api/bookings  {room,date,start,name,phone,email,guests,occasion,notes,website}  -> reserves the time */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

function ph_party_config(): array {
  [$min, $max] = ph_date_window();
  $rooms = [];
  foreach (PH_ROOMS as $id => $r) $rooms[$id] = ['name' => $r['name'], 'store' => $r['store'], 'phone' => $r['phone']];
  return ['hours' => PH_PARTY['hours'], 'gap' => PH_PARTY['gap_hours'], 'step' => PH_PARTY['step_min'],
          'minDate' => $min, 'maxDate' => $max, 'open' => PH_HOURS, 'priceWeekday' => PH_PARTY['price_weekday'],
          'priceWeekend' => PH_PARTY['price_weekend'], 'rooms' => $rooms];
}
function ph_is_date(string $s): bool {
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
  [$y, $m, $d] = array_map('intval', explode('-', $s));
  return checkdate($m, $d, $y);
}

try {
  $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

  if ($method === 'GET') {
    $room = (string)($_GET['room'] ?? '');
    if (!isset(PH_ROOMS[$room])) ph_json(['error' => 'Unknown room.'], 400);
    $from = (string)($_GET['from'] ?? ''); $to = (string)($_GET['to'] ?? '');
    if (!ph_is_date($from) || !ph_is_date($to) || $to < $from) ph_json(['error' => 'Bad dates.'], 400);
    $file = ph_bookings_file();
    $all = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $out = [];
    foreach ($all as $b) {
      if (($b['status'] ?? '') !== 'booked' || $b['room'] !== $room) continue;
      if ($b['date'] < $from || $b['date'] > $to) continue;
      $out[] = ['date' => $b['date'], 'start' => (int)$b['start']];
    }
    ph_json(['room' => $room, 'bookings' => $out, 'config' => ph_party_config()]);
  }

  if ($method !== 'POST') ph_json(['error' => 'Method not allowed.'], 405);

  ph_same_origin();
  $in = ph_body_json();
  if (!empty($in['website'])) ph_json(['ok' => true, 'id' => 'x']);   // spam bot filled the hidden field: pretend it worked

  $room = (string)($in['room'] ?? '');
  $date = (string)($in['date'] ?? '');
  $start = filter_var($in['start'] ?? null, FILTER_VALIDATE_INT);
  $name = ph_one_line($in['name'] ?? '', 80);
  $phoneDigits = preg_replace('/\D/', '', (string)($in['phone'] ?? ''));
  $email = ph_one_line($in['email'] ?? '', 254);
  $guests = filter_var($in['guests'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
  $occasion = ph_one_line($in['occasion'] ?? '', 80);
  $notes = ph_clean($in['notes'] ?? '', 600);

  if (strlen($phoneDigits) === 11 && $phoneDigits[0] === '1') $phoneDigits = substr($phoneDigits, 1);
  [$minDate, $maxDate] = ph_date_window();
  $checks = [
    [!isset(PH_ROOMS[$room]), 'Please pick a room.'],
    [!ph_is_date($date), 'Please pick a day.'],
    [ph_is_date($date) && $date < $minDate, 'Online booking starts tomorrow. For today, please call the store.'],
    [ph_is_date($date) && $date > $maxDate, 'That day is too far out to book online. Please call the store.'],
    [!ph_is_date($date) || $start === false || !in_array($start, ph_valid_starts($date), true), 'Please pick a start time.'],
    [mb_strlen($name) < 2, 'Please enter your name.'],
    [strlen($phoneDigits) !== 10, 'Please enter a 10-digit phone number.'],
    [!filter_var($email, FILTER_VALIDATE_EMAIL), 'Please enter a valid email.'],
    [$guests === false, 'Please enter how many guests are coming.'],
  ];
  foreach ($checks as [$bad, $msg]) if ($bad) ph_json(['error' => $msg], 422);

  if (!ph_rate_ok('book', 5, 3600)) ph_json(['error' => 'Too many bookings from this connection. Please call the store.'], 429);

  $gapMin = PH_PARTY['gap_hours'] * 60;
  $booking = null; $conflict = false;
  ph_locked_json(ph_bookings_file(), function (array $all) use ($room, $date, $start, $gapMin, $name, $phoneDigits, $email, $guests, $occasion, $notes, &$booking, &$conflict) {
    foreach ($all as $b) {
      if (($b['status'] ?? '') === 'booked' && $b['room'] === $room && $b['date'] === $date && abs((int)$b['start'] - $start) < $gapMin) { $conflict = true; return null; }
    }
    $booking = [
      'id' => 'PH-' . strtoupper(bin2hex(random_bytes(3))),
      'token' => bin2hex(random_bytes(16)),
      'status' => 'booked', 'room' => $room, 'date' => $date, 'start' => $start,
      'name' => $name, 'phone' => substr($phoneDigits, 0, 3) . '-' . substr($phoneDigits, 3, 3) . '-' . substr($phoneDigits, 6),
      'email' => $email, 'guests' => $guests, 'occasion' => $occasion, 'notes' => $notes,
      'created' => date('c'),
    ];
    $all[] = $booking;
    return $all;
  });
  if ($conflict) ph_json(['error' => 'Sorry, that time was just taken. Please pick another time.', 'taken' => true], 409);

  /* ---- emails ---- */
  $r = PH_ROOMS[$room];
  $when = ph_fmt_date($date) . ', ' . ph_fmt_time($start) . ' to ' . ph_fmt_time($start + PH_PARTY['hours'] * 60);
  $price = ph_day_price($date);
  $cancelUrl = ph_site_url() . '/api/cancel?t=' . $booking['token'];
  $cfg = ph_config();

  $staff = "New party room booking ({$booking['id']})\n\n"
    . "Room: {$r['name']}, Pizza Haus {$r['store']} ({$r['street']})\n"
    . "When: $when\n"
    . "Room price: \$$price for " . PH_PARTY['hours'] . " hours\n\n"
    . "Name: {$booking['name']}\nPhone: {$booking['phone']}\nEmail: {$booking['email']}\n"
    . "Guests: {$booking['guests']}\n"
    . ($occasion !== '' ? "Occasion: $occasion\n" : '')
    . ($notes !== '' ? "Notes: $notes\n" : '')
    . "\nReply to this email to reach the customer.\n"
    . "Need to cancel it and open the time back up? $cancelUrl\n";
  $mailedStaff = ph_mail((string)$cfg['notify_email'], "Party booked: {$r['name']} ({$r['store']}), " . date('D M j', strtotime($date)) . ' at ' . ph_fmt_time($start), $staff, $booking['email']);

  $first = explode(' ', $booking['name'])[0];
  $cust = "Hi $first,\n\nThanks for booking with Pizza Haus! Here are your party details:\n\n"
    . "Room: {$r['name']}, Pizza Haus {$r['store']}\n"
    . "Address: {$r['street']}, {$r['city']}\n"
    . "When: $when\n"
    . "Guests: {$booking['guests']}\n"
    . "Room price: \$$price for " . PH_PARTY['hours'] . " hours\n"
    . "Booking number: {$booking['id']}\n\n"
    . "Want to add pizza or catering for the group, or need to change something? Call the store at {$r['phone']}.\n\n"
    . "See you soon!\nPizza Haus\nhttps://pizzahaus.org\n";
  $mailedCust = ph_mail($booking['email'], "Your party at Pizza Haus {$r['store']}: " . date('D M j', strtotime($date)) . ' at ' . ph_fmt_time($start), $cust, (string)$cfg['notify_email']);

  ph_json(['ok' => true, 'id' => $booking['id'], 'room' => $room, 'date' => $date, 'start' => $start, 'price' => $price, 'emailed' => $mailedCust, 'notified' => $mailedStaff]);
} catch (Throwable $e) {
  error_log('[bookings] ' . $e->getMessage());
  ph_json(['error' => 'Sorry, something went wrong. Please call the store to book.'], 500);
}
