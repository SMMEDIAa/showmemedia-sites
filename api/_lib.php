<?php
/* ShowMeMedia website: shared server helpers.
   Files whose names start with "_" can't be opened from the web (see .htaccess). */
declare(strict_types=1);
/* Never show PHP errors to visitors; they go to the server log instead */
ini_set('display_errors', '0'); ini_set('display_startup_errors', '0'); ini_set('log_errors', '1');
header_remove('X-Powered-By');
date_default_timezone_set('America/Chicago');

/* ---------- Settings (can be overridden in the private config.php) ---------- */
const SMM_DEFAULTS = [
  // Every website quote request is emailed to each address here
  'notify_emails' => ['alex@show-me-media.com', 'alex.cyberstacker@gmail.com'],
  'from_email'    => 'no-reply@show-me-media.com',
];

/* ---------- Private folder + config ---------- */
function smm_private_dir(): string {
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

function smm_config(): array {
  static $cfg = null;
  if ($cfg !== null) return $cfg;
  $user = [];
  try {
    $file = smm_private_dir() . '/smm-config.php';
    if (is_file($file)) { $u = include $file; if (is_array($u)) $user = $u; }
    else {
      @file_put_contents($file, "<?php\n/* ShowMeMedia website settings. This file is outside the public website folder.\n"
        . "   notify_emails: every quote request from the website is emailed to each address. */\nreturn [\n"
        . "  'notify_emails' => " . var_export(SMM_DEFAULTS['notify_emails'], true) . ",\n];\n");
      @chmod($file, 0640);
    }
  } catch (Throwable $e) { /* fall back to defaults */ }
  $cfg = array_merge(SMM_DEFAULTS, $user);
  return $cfg;
}

/* ---------- HTTP helpers ---------- */
function smm_json($data, int $code = 200): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}
/* Send the answer now, then run $after once the visitor already has it (for slow follow-up work).
   On a server that can't hand the answer over early, $after simply runs first and the answer follows. */
function smm_json_then($data, callable $after, int $code = 200): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  try {
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    $after();
  } catch (Throwable $e) { error_log('[after] ' . get_class($e)); }
  exit;
}
function smm_body_json(): array {
  $raw = file_get_contents('php://input', false, null, 0, 100000);
  $d = json_decode((string)$raw, true);
  return is_array($d) ? $d : [];
}
function smm_clean($s, int $max): string {
  $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s) ?? '');
  return mb_substr($s, 0, $max);
}
function smm_one_line($s, int $max): string { return smm_clean(str_replace(["\r", "\n"], ' ', (string)$s), $max); }
function smm_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0'); }

/* Form posts must come from our own pages: refuse posts sent from other websites */
function smm_same_origin(): void {
  $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
  if ($origin === '') return;
  $host = strtolower((string)parse_url($origin, PHP_URL_HOST));
  $self = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
  $self = preg_replace('/^www\./', '', $self); $host = preg_replace('/^www\./', '', $host);
  if ($host === '' || $host !== $self) smm_json(['error' => 'Not allowed.'], 403);
}

/* Simple limit: max $max hits per $window seconds for a given action.
   Counted per visitor (IP) unless $who names one shared counter for everyone. */
function smm_rate_ok(string $action, int $max, int $window, ?string $who = null): bool {
  $file = smm_private_dir() . '/ratelimit.json';
  $now = time(); $key = $action . ':' . hash('sha256', $who ?? smm_ip());
  $new = !is_file($file);
  $fh = fopen($file, 'c+');
  if (!$fh) return true;
  if ($new) @chmod($file, 0640);
  try {
    flock($fh, LOCK_EX);
    $d = json_decode(stream_get_contents($fh) ?: '[]', true);
    if (!is_array($d)) $d = [];
    foreach ($d as $k => $times) { $d[$k] = array_values(array_filter((array)$times, fn($t) => $t > $now - 86400)); if (!$d[$k]) unset($d[$k]); }
    $recent = array_filter($d[$key] ?? [], fn($t) => $t > $now - $window);
    $ok = count($recent) < $max;
    if ($ok) $d[$key][] = $now;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($d));
    return $ok;
  } finally { flock($fh, LOCK_UN); fclose($fh); }
}

/* Keep a copy of every request on the server, so a lead is never lost even if an email is */
function smm_log_lead(array $lead): bool {
  try {
    $line = json_encode($lead + ['received' => date('c')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $file = smm_private_dir() . '/leads.jsonl'; $new = !is_file($file);
    $ok = @file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== false;
    if ($new) @chmod($file, 0640);   // leads hold names and phone numbers: owner and group only
    return $ok;
  } catch (Throwable $e) { return false; }
}

function smm_mail(string $to, string $subject, string $text, ?string $replyTo = null): bool {
  $from = (string)smm_config()['from_email'];
  $headers = ['From: ShowMeMedia Website <' . $from . '>', 'MIME-Version: 1.0',
              'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
  if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;
  $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
  $body = chunk_split(base64_encode($text));
  if (function_exists('smm_test_mail')) return smm_test_mail($to, $subject, $text, $replyTo);  // local tests only
  $h = implode("\r\n", $headers);
  $ok = @mail($to, $subj, $body, $h, '-f' . $from);
  if (!$ok) $ok = @mail($to, $subj, $body, $h);
  return $ok;
}

/* ---------- Front Desk instant start (optional) ----------
   A mockup request can start Alex's "ShowMeMedia Front Desk" task on claude.ai right away,
   so he has the call script within minutes instead of at the next hourly check.
   It is switched on by a small text file in the private folder, front-desk-trigger.txt,
   holding the task's Fire URL and its token. Alex pastes both himself: the token never goes
   in the website's code, in Drive or in a chat. With no file, or anything wrong in it,
   nothing is started and the request still reaches Alex by email. */
function smm_frontdesk_trigger(): ?array {
  try {
    $cfg = smm_config();
    $url = trim((string)($cfg['frontdesk_fire_url'] ?? ''));
    $token = trim((string)($cfg['frontdesk_fire_token'] ?? ''));
    if ($url === '' || $token === '') {
      $file = smm_private_dir() . '/front-desk-trigger.txt';
      if (!is_file($file)) {
        @file_put_contents($file, "# Front Desk instant start. Lines that begin with # are ignored.\n"
          . "# Paste the Fire URL on the next line and the token on the line after it. Then save.\n");
        @chmod($file, 0640);
        return null;
      }
      $perm = @fileperms($file);
      if ($perm !== false && ($perm & 0777) !== 0640) @chmod($file, 0640);   // it holds a token: owner and group only
      $raw = (string)preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($file, false, null, 0, 4000));
      $keep = [];
      foreach (preg_split('/\R/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && $line[0] !== '#') $keep[] = $line;
      }
      $text = implode("\n", $keep);
      $url = ''; $token = '';
      // The URL is the first https address; the token is what looks like one, wherever Alex pasted it
      if (preg_match('~https://[^\s"\'<>]+~i', $text, $m)) { $url = rtrim($m[0], '.,;'); $text = str_replace($m[0], ' ', $text); }
      if (preg_match('/sk-ant-[A-Za-z0-9_\-]{16,}/', $text, $m)) $token = $m[0];
      else foreach (preg_split('/\R/', $text) ?: [] as $line) {
        $line = trim((string)preg_replace('/^(?:(?:authorization|bearer|token)\b[\s:=]*)+/i', '', trim($line, " \t\"'")), " \t\"'");
        if ($line !== '' && stripos($line, 'http') !== 0) { $token = $line; break; }
      }
    }
    $token = trim((string)preg_replace('/^(?:(?:authorization|bearer)\b[\s:=]*)+/i', '', $token));
    $p = parse_url($url);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || strtolower((string)($p['host'] ?? '')) !== 'api.anthropic.com') return null;
    if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) return null;
    if (!str_ends_with(rtrim((string)($p['path'] ?? ''), '/'), '/fire')) return null;
    if (!preg_match('/^[\x21-\x7E]{20,400}$/', $token)) return null;
    return ['url' => $url, 'token' => $token];
  } catch (Throwable $e) { return null; }
}

/* Returns true only when the Front Desk task really started */
function smm_start_frontdesk(string $text): bool {
  try {
    $t = smm_frontdesk_trigger();
    if ($t === null) return false;
    // Shared limits, whoever sends the requests: at most 6 starts an hour and 20 a day
    if (!smm_rate_ok('frontdesk', 6, 3600, 'all') || !smm_rate_ok('frontdesk-day', 20, 86400, 'all')) {
      error_log('[frontdesk] start skipped: the hourly or daily limit is reached');
      return false;
    }
    $text = mb_substr($text, 0, 4000);
    if (function_exists('smm_test_fire')) return smm_test_fire($t['url'], $text);  // local tests only
    if (!function_exists('curl_init')) { error_log('[frontdesk] start skipped: this server has no curl'); return false; }
    $ch = curl_init($t['url']);
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $t['token'], 'anthropic-beta: experimental-cc-routine-2026-04-01',
                             'anthropic-version: 2023-06-01', 'Content-Type: application/json'],
      CURLOPT_POSTFIELDS => json_encode(['text' => $text], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
      CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6,
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    unset($ch);
    if ($code >= 200 && $code < 300) return true;
    error_log('[frontdesk] start failed: HTTP ' . $code . ($errno ? ' (curl ' . $errno . ')' : ''));   // the token is never logged
    return false;
  } catch (Throwable $e) { error_log('[frontdesk] ' . get_class($e)); return false; }
}
