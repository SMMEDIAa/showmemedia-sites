<?php
/* Pizza Haus website: shared server helpers.
   Files whose names start with "_" can't be opened from the web (see .htaccess). */
declare(strict_types=1);
date_default_timezone_set('America/Chicago');

/* ---------- Settings (can be overridden in the private config.php) ---------- */
const PH_DEFAULTS = [
  'notify_email'      => 'alex.cyberstacker@gmail.com',  // party bookings go here
  'jobs_email'        => 'alex.cyberstacker@gmail.com',  // job applications go here
  'from_email'        => 'no-reply@pizzahaus.org',
  'anthropic_api_key' => '',                             // "Ask us" helper stays hidden until this is set
  'anthropic_model'   => 'claude-haiku-5-5',
  'instagram_tokens'  => [],                             // "latest post" pop-up (optional)
  'square_access_token' => '',                           // website checkout stays off until this is set
  'square_environment'  => 'production',
  'online_stores'       => ['wardsville', 'stmartins', 'jeffcity'],  // stores that take website orders
  'square_locations'    => ['stmartins' => '', 'wardsville' => '', 'jeffcity' => '', 'westphalia' => ''],  // Square location ID per store (found by address if left blank)
];

function ph_config_template(array $v): string {
  $ex = function ($val) use (&$ex) {   // short-array style, e.g. ['a', 'b']
    if (!is_array($val)) return var_export($val, true);
    $list = array_is_list($val);
    return '[' . implode(', ', array_map(fn($k, $i) => ($list ? '' : var_export($k, true) . ' => ') . $ex($i), array_keys($val), $val)) . ']';
  };
  $x = fn($k) => $ex($v[$k] ?? PH_DEFAULTS[$k]);
  return "<?php\n/* Pizza Haus website settings.\n"
    . "   This file lives OUTSIDE the public website folder, so nobody can open it from the web.\n"
    . "   Paste a value between the quotes, save, and the website uses it right away. */\n"
    . "return [\n"
    . "  // Where party room bookings are emailed\n  'notify_email' => " . $x('notify_email') . ",\n\n"
    . "  // Where job applications are emailed\n  'jobs_email' => " . $x('jobs_email') . ",\n\n"
    . "  // ONLINE ORDERING (Square)\n"
    . "  // 1) Production Access Token: Square Developer Dashboard > your app > Credentials > Production\n"
    . "  'square_access_token' => " . $x('square_access_token') . ",\n\n"
    . "  // 2) Location ID for each store: Square Developer Dashboard > your app > Locations (they usually start with L).\n"
    . "  //    Leave one blank and the website finds it by the store's address.\n"
    . "  'square_locations' => [\n"
    . "    'stmartins'  => " . $ex(($v['square_locations'] ?? [])['stmartins'] ?? '') . ",   // St. Martins\n"
    . "    'wardsville' => " . $ex(($v['square_locations'] ?? [])['wardsville'] ?? '') . ",   // Wardsville\n"
    . "    'jeffcity'   => " . $ex(($v['square_locations'] ?? [])['jeffcity'] ?? '') . ",   // Jefferson City (E McCarty)\n"
    . "    'westphalia' => " . $ex(($v['square_locations'] ?? [])['westphalia'] ?? '') . ",   // Westphalia (also add 'westphalia' to online_stores below)\n"
    . "  ],\n\n"
    . "  // Stores that take website orders (wardsville, stmartins, westphalia, jeffcity)\n"
    . "  'online_stores' => " . $x('online_stores') . ",\n\n"
    . "  // \"Ask us\" chat helper: paste an Anthropic API key here to turn it on (leave '' to keep it hidden)\n"
    . "  'anthropic_api_key' => " . $x('anthropic_api_key') . ",\n\n"
    . "  // Instagram \"latest post\" pop-up (optional): one long-lived Instagram token per account, like ['token1', 'token2']\n"
    . "  'instagram_tokens' => " . $x('instagram_tokens') . ",\n"
    . "];\n";
}

/* ---------- Party rooms ---------- */
const PH_ROOMS = [
  'jeffcity'   => ['name' => 'Downstairs Room', 'store' => 'Jefferson City', 'street' => '1508 E McCarty St', 'city' => 'Jefferson City, MO 65101', 'phone' => '573-632-4287'],
  'westphalia' => ['name' => 'Upstairs Room',   'store' => 'Westphalia',     'street' => '132 E Main St',     'city' => 'Westphalia, MO 65085',     'phone' => '573-207-6876'],
  'stmartins'  => ['name' => 'The Porch',       'store' => 'St. Martins',    'street' => '6819 Bus 50 W',     'city' => 'Jefferson City, MO 65109', 'phone' => '573-893-1189'],
];
const PH_PARTY = [
  'hours'          => 2,    // each party is 2 hours
  'gap_hours'      => 5,    // party start times in the same room must be at least 5 hours apart
  'step_min'       => 30,   // start times every 30 minutes
  'min_days_ahead' => 1,    // no same-day online bookings (call the store instead)
  'max_days_ahead' => 180,
  'price_weekday'  => 50,   // Sun–Thu
  'price_weekend'  => 100,  // Fri & Sat
];
/* Store hours by day of week (0 = Sunday), [open hour, close hour] — same as the website */
const PH_HOURS = [0 => [11, 21], 1 => [11, 21], 2 => [11, 21], 3 => [11, 21], 4 => [11, 21], 5 => [11, 22], 6 => [11, 22]];

/* ---------- Private folder + config ---------- */
function ph_private_dir(): string {
  static $dir = null;
  if ($dir !== null) return $dir;
  $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
  if ($root === '') $root = dirname(__DIR__);
  foreach ([dirname($root) . '/private', $root . '/_private'] as $c) {
    if ((is_dir($c) || @mkdir($c, 0750, true)) && is_writable($c)) { $dir = $c; break; }
  }
  if ($dir === null) throw new RuntimeException('No writable private folder');
  if (str_starts_with($dir, $root . '/') && !is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
  return $dir;
}

function ph_config(): array {
  static $cfg = null;
  if ($cfg !== null) return $cfg;
  $user = [];
  try {
    $file = ph_private_dir() . '/config.php';
    if (is_file($file)) {
      if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);   // always read the newest copy after an edit
      clearstatcache(true, $file);
      $u = include $file; if (is_array($u)) $user = $u;
    }
    /* create the settings file, or add new settings to an older one (keeping what's already filled in) */
    if (!is_file($file) || !array_key_exists('square_access_token', $user) || !array_key_exists('square_locations', $user)) { @file_put_contents($file, ph_config_template($user)); @chmod($file, 0640); }
  } catch (Throwable $e) { /* fall back to defaults */ }
  $cfg = array_merge(PH_DEFAULTS, $user);
  return $cfg;
}

/* ---------- HTTP helpers ---------- */
function ph_json($data, int $code = 200): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}
function ph_body_json(): array {
  $raw = file_get_contents('php://input', false, null, 0, 200000);
  $d = json_decode((string)$raw, true);
  return is_array($d) ? $d : [];
}
function ph_clean(?string $s, int $max): string {
  $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s) ?? '');
  return mb_substr($s, 0, $max);
}
function ph_one_line(?string $s, int $max): string { return ph_clean(str_replace(["\r", "\n"], ' ', (string)$s), $max); }
function ph_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0'); }

/* Simple per-IP limit: max $max hits per $window seconds for a given action */
function ph_rate_ok(string $action, int $max, int $window): bool {
  $file = ph_private_dir() . '/ratelimit.json';
  $now = time(); $key = $action . ':' . hash('sha256', ph_ip());
  $ok = true;
  ph_locked_json($file, function (array $d) use ($key, $now, $max, $window, &$ok) {
    foreach ($d as $k => $times) { $d[$k] = array_values(array_filter((array)$times, fn($t) => $t > $now - 86400)); if (!$d[$k]) unset($d[$k]); }
    $recent = array_filter($d[$key] ?? [], fn($t) => $t > $now - $window);
    if (count($recent) >= $max) { $ok = false; return $d; }
    $d[$key][] = $now;
    return $d;
  });
  return $ok;
}

/* Read-modify-write a JSON file under an exclusive lock, so two visitors can't clash */
function ph_locked_json(string $file, callable $fn) {
  $fh = fopen($file, 'c+');
  if (!$fh) throw new RuntimeException('Cannot open data file');
  try {
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $data = json_decode($raw ?: '[]', true);
    if (!is_array($data)) $data = [];
    $new = $fn($data);
    if (is_array($new)) {
      ftruncate($fh, 0); rewind($fh);
      fwrite($fh, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
      fflush($fh);
    }
    return $new;
  } finally { flock($fh, LOCK_UN); fclose($fh); }
}

/* ---------- Email ---------- */
function ph_mail(string $to, string $subject, string $text, ?string $replyTo = null, array $attachments = []): bool {
  $cfg = ph_config();
  $from = (string)$cfg['from_email'];
  $headers = ['From: Pizza Haus Website <' . $from . '>', 'MIME-Version: 1.0'];
  if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;
  $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
  if (!$attachments) {
    $headers[] = 'Content-Type: text/plain; charset=UTF-8';
    $headers[] = 'Content-Transfer-Encoding: base64';
    $body = chunk_split(base64_encode($text));
  } else {
    $b = '=_ph_' . bin2hex(random_bytes(12));
    $headers[] = 'Content-Type: multipart/mixed; boundary="' . $b . '"';
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n";
    foreach ($attachments as $a) {
      $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$a['name']);
      $body .= "--$b\r\nContent-Type: " . $a['type'] . "; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$name\"\r\n\r\n"
             . chunk_split(base64_encode($a['data'])) . "\r\n";
    }
    $body .= "--$b--\r\n";
  }
  $h = implode("\r\n", $headers);
  if (function_exists('ph_test_mail')) return ph_test_mail($to, $subject, $text, $replyTo, $attachments);  // used by local tests only
  $ok = @mail($to, $subj, $body, $h, '-f' . $from);
  if (!$ok) $ok = @mail($to, $subj, $body, $h);
  return $ok;
}

function ph_site_url(): string {
  $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'pizzahaus.org'));
  $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  return ($https ? 'https' : 'http') . '://' . $host;
}

/* ---------- Party booking helpers ---------- */
function ph_fmt_time(int $min): string {
  $h = intdiv($min, 60); $m = $min % 60;
  return (($h % 12) ?: 12) . ':' . str_pad((string)$m, 2, '0', STR_PAD_LEFT) . ($h >= 12 ? ' PM' : ' AM');
}
function ph_fmt_date(string $ymd): string { return date('l, F j, Y', strtotime($ymd . ' 12:00:00')); }
function ph_day_price(string $ymd): int {
  $dow = (int)date('w', strtotime($ymd . ' 12:00:00'));
  return ($dow === 5 || $dow === 6) ? PH_PARTY['price_weekend'] : PH_PARTY['price_weekday'];
}
function ph_date_window(): array {
  $today = new DateTimeImmutable('today', new DateTimeZone('America/Chicago'));
  return [$today->modify('+' . PH_PARTY['min_days_ahead'] . ' day')->format('Y-m-d'),
          $today->modify('+' . PH_PARTY['max_days_ahead'] . ' day')->format('Y-m-d')];
}
function ph_valid_starts(string $ymd): array {
  [$open, $close] = PH_HOURS[(int)date('w', strtotime($ymd . ' 12:00:00'))];
  $out = [];
  for ($m = $open * 60; $m <= $close * 60 - PH_PARTY['hours'] * 60; $m += PH_PARTY['step_min']) $out[] = $m;
  return $out;
}
function ph_bookings_file(): string { return ph_private_dir() . '/bookings.json'; }
