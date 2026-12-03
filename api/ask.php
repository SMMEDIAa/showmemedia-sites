<?php
/* "Ask us" helper. GET -> {enabled}; POST {messages:[{role,content}]} -> {answer, sources}
   Turned on by pasting an Anthropic API key into the private config.php. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

$cfg = ph_config();
$key = trim((string)$cfg['anthropic_api_key']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') ph_json(['enabled' => $key !== '']);
if ($key === '') ph_json(['error' => "Our online helper isn't available right now. Please call your closest store!"], 503);

try {
  ph_same_origin();
  if (!ph_rate_ok('ask-all', 400, 86400, true)) ph_json(['error' => "Our helper is taking a break for today. Please call your closest store!"], 429);   // daily cap protects the API bill
  if (!ph_rate_ok('ask', 30, 3600)) ph_json(['error' => "You've asked a lot of questions! Please call your closest store for more help."], 429);

  $in = ph_body_json();
  $msgs = [];
  foreach (array_slice((array)($in['messages'] ?? []), -10) as $m) {
    $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
    $content = ph_clean(is_string($m['content'] ?? null) ? $m['content'] : '', $role === 'user' ? 500 : 1500);
    if ($content === '') continue;
    if ($msgs && end($msgs)['role'] === $role) { $msgs[count($msgs) - 1]['content'] .= "\n" . $content; continue; }
    $msgs[] = ['role' => $role, 'content' => $content];
  }
  while ($msgs && $msgs[0]['role'] !== 'user') array_shift($msgs);
  if (!$msgs || end($msgs)['role'] !== 'user') ph_json(['error' => 'Please type a question.'], 422);

  $facts = (string)@file_get_contents(__DIR__ . '/_facts.txt');
  $today = date('l, F j, Y g:i A') . ' (Central time)';
  $system = "You are the friendly helper on the Pizza Haus website. Pizza Haus is a family-run thin crust pizza place with 4 stores around Jefferson City, Missouri.\n"
    . "Answer questions about Pizza Haus food, toppings, ingredients, allergens, hours, locations, catering, party rooms, seasonings and jobs. Politely decline anything unrelated.\n"
    . "Rules:\n- Use the facts below. Never make up prices, menu items, hours or policies. If you don't know, say so and suggest calling the closest store.\n"
    . "- For ingredient or product details that aren't in the facts, you may search usfoods.com and performancefoodservice.com (Roma). Say the store can confirm, since products can change.\n"
    . "- For serious allergies or celiac disease, always recommend calling the store before ordering.\n"
    . "- You can't take orders or book rooms. Point people to the Order button, the party room calendar on the Catering page, or the store's phone number.\n"
    . "- Keep answers short: 1-4 sentences. Plain text, no headings.\n"
    . "Now: $today\n\nFACTS:\n" . $facts;

  $payload = [
    'model' => (string)$cfg['anthropic_model'],
    'max_tokens' => 600,
    'system' => $system,
    'messages' => $msgs,
    'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 2,
                 'allowed_domains' => ['usfoods.com', 'performancefoodservice.com']]],
  ];
  $ch = curl_init('https://api.anthropic.com/v1/messages');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
    CURLOPT_HTTPHEADER => ['content-type: application/json', 'anthropic-version: 2023-06-01', 'x-api-key: ' . $key],
    CURLOPT_POSTFIELDS => json_encode($payload)]);
  $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $d = json_decode((string)$res, true);
  if ($code !== 200 || !is_array($d)) { error_log('[ask] API ' . $code . ' ' . substr((string)$res, 0, 300)); ph_json(['error' => "Sorry, I'm having trouble right now. Please call your closest store."], 502); }

  $answer = ''; $sources = [];
  foreach ((array)($d['content'] ?? []) as $b) {
    if (($b['type'] ?? '') !== 'text') continue;
    $answer .= $b['text'];
    foreach ((array)($b['citations'] ?? []) as $c) {
      $u = ph_https_url($c['url'] ?? '');
      if ($u !== '') $sources[$u] = ['url' => $u, 'title' => ph_one_line((string)($c['title'] ?? $u), 120)];
    }
  }
  $answer = trim($answer);
  if ($answer === '') $answer = "Sorry, I'm not sure. Please call your closest store.";
  ph_json(['answer' => $answer, 'sources' => array_slice(array_values($sources), 0, 3)]);
} catch (Throwable $e) {
  error_log('[ask] ' . $e->getMessage());
  ph_json(['error' => "Sorry, I'm having trouble right now. Please call your closest store."], 500);
}
