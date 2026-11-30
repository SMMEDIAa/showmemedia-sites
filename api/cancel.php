<?php
/* Cancel a party booking from the link in the staff email.
   GET shows the booking with a Cancel button (so email link scanners can't cancel by accident); POST cancels it. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

function page(string $title, string $body): never {
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
     . '<title>' . htmlspecialchars($title) . ' · Pizza Haus</title><style>'
     . 'body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#fbf6ec;color:#221c19;margin:0;padding:32px 18px}'
     . '.card{max-width:520px;margin:0 auto;background:#fff;border:2px solid #e4d7c1;border-radius:16px;padding:22px 24px}'
     . 'h1{font-family:Georgia,serif;font-size:1.6rem;margin:0 0 12px}dl{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;margin:0 0 18px}dt{font-weight:700}dd{margin:0}'
     . 'button,a.btn{display:inline-block;border:0;border-radius:999px;padding:.8rem 1.4rem;font:inherit;font-weight:700;background:#a8321e;color:#fff;text-decoration:none;cursor:pointer}'
     . '.muted{color:#6f625a}</style></head><body><div class="card"><h1>' . htmlspecialchars($title) . '</h1>' . $body . '</div></body></html>';
  exit;
}

if (!preg_match('/^[a-f0-9]{32}$/', $token)) page('Link not valid', '<p>This cancel link isn\'t valid. Check that you copied the whole link from the email.</p>');

try {
  $file = ph_bookings_file();
  $all = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
  $found = null;
  foreach ($all as $b) if (hash_equals((string)($b['token'] ?? ''), $token)) { $found = $b; break; }
  if (!$found) page('Booking not found', '<p>We couldn\'t find that booking.</p>');

  $r = PH_ROOMS[$found['room']] ?? ['name' => $found['room'], 'store' => ''];
  $details = '<dl><dt>Booking</dt><dd>' . $h($found['id']) . '</dd>'
    . '<dt>Room</dt><dd>' . $h($r['name']) . ', Pizza Haus ' . $h($r['store']) . '</dd>'
    . '<dt>When</dt><dd>' . $h(ph_fmt_date($found['date'])) . ', ' . $h(ph_fmt_time((int)$found['start'])) . '</dd>'
    . '<dt>Name</dt><dd>' . $h($found['name']) . '</dd><dt>Phone</dt><dd>' . $h($found['phone']) . '</dd>'
    . '<dt>Guests</dt><dd>' . $h($found['guests']) . '</dd></dl>';

  if (($found['status'] ?? '') !== 'booked') page('Already cancelled', $details . '<p class="muted">This party was already cancelled, so the time is open on the website.</p>');

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    ph_locked_json($file, function (array $all) use ($token) {
      foreach ($all as &$b) if (hash_equals((string)($b['token'] ?? ''), $token)) { $b['status'] = 'cancelled'; $b['cancelled'] = date('c'); }
      return $all;
    });
    page('Party cancelled', $details . '<p>Done. This time is open again on the website. If the customer doesn\'t know yet, give them a call.</p>');
  }

  page('Cancel this party?', $details
    . '<form method="post"><input type="hidden" name="t" value="' . $h($token) . '"><button type="submit">Cancel this party</button></form>'
    . '<p class="muted">Cancelling opens the time back up for other people to book. It doesn\'t email the customer.</p>');
} catch (Throwable $e) {
  error_log('[cancel] ' . $e->getMessage());
  page('Something went wrong', '<p>Please try the link again in a minute.</p>');
}
