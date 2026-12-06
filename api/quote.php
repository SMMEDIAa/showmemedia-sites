<?php
/* "Get your free mockup" form: emails the request to Alex and keeps a copy on the server. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

const SMM_NEEDS = ['A website', 'Social media management', 'A website and social media', 'Not sure yet'];

try {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') smm_json(['error' => 'Method not allowed.'], 405);
  smm_same_origin();
  $in = smm_body_json();

  // Spam traps: a hidden field people never see, and forms sent faster than a person can type
  if (trim((string)($in['company_site'] ?? '')) !== '') smm_json(['ok' => true]);
  if (isset($in['elapsed']) && (int)$in['elapsed'] < 2500) smm_json(['ok' => true]);

  $name     = smm_one_line($in['name'] ?? '', 80);
  $business = smm_one_line($in['business'] ?? '', 120);
  $reach    = smm_one_line($in['reach'] ?? '', 120);
  $town     = smm_one_line($in['town'] ?? '', 80);
  $link     = smm_one_line($in['link'] ?? '', 300);
  $message  = smm_clean($in['message'] ?? '', 2000);
  $need     = in_array($in['need'] ?? '', SMM_NEEDS, true) ? (string)$in['need'] : 'Not sure yet';

  $isEmail = (bool)filter_var($reach, FILTER_VALIDATE_EMAIL);
  $isPhone = strlen(preg_replace('/\D/', '', $reach)) >= 10;
  if (mb_strlen($name) < 2 || mb_strlen($business) < 2) smm_json(['error' => 'Please add your name and your business name.'], 422);
  if (!$isEmail && !$isPhone) smm_json(['error' => 'Please add a phone number (with area code) or an email address.'], 422);
  if (!smm_rate_ok('quote', 5, 3600)) smm_json(['error' => 'Too many requests from this connection. Please call (573) 798-8254 instead.'], 429);

  $lead = compact('name', 'business', 'reach', 'town', 'need', 'link', 'message');
  $saved = smm_log_lead($lead);

  $core = "New free mockup request from show-me-media.com\n\n"
    . "Name: $name\nBusiness: $business\nContact: $reach\n"
    . ($town !== '' ? "Town: $town\n" : '')
    . "Looking for: $need\n"
    . ($link !== '' ? "Current site or page: $link\n" : '')
    . ($message !== '' ? "\nNotes:\n$message\n" : '')
    . "\nSent " . date('l, F j, Y \a\t g:i A') . " (Central)\n";
  $text = $core . ($isEmail ? "Reply to this email to answer them directly.\n" : "Call or text them back at the number above.\n");

  $subject = 'New mockup request: ' . $business . ($town !== '' ? " ($town)" : '');
  $sent = 0;
  foreach ((array)smm_config()['notify_emails'] as $to) {
    if (filter_var($to, FILTER_VALIDATE_EMAIL) && smm_mail((string)$to, $subject, $text, $isEmail ? $reach : null)) $sent++;
  }
  // Front Desk instant start (see _lib.php): when Alex has switched it on, this request also starts his Front Desk task.
  if ($sent > 0) {
    // The email is out, so thank the visitor first. The start runs right after, and they never wait for it.
    smm_json_then(['ok' => true], function () use ($core) { smm_start_frontdesk($core); });
  }
  // No email went out: starting the Front Desk is now the only way this request reaches Alex today
  if (smm_start_frontdesk($core)) {
    error_log('[quote] email failed; the Front Desk was started instead' . ($saved ? ' (saved to leads.jsonl)' : ''));
    smm_json(['ok' => true]);
  }
  error_log('[quote] email failed' . ($saved ? ' (saved to leads.jsonl)' : ''));
  smm_json(['error' => 'Sorry, that didn\'t go through.'], 502);
} catch (Throwable $e) {
  error_log('[quote] ' . $e->getMessage());
  smm_json(['error' => 'Sorry, that didn\'t go through.'], 500);
}
