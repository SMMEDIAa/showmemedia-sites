<?php
/* Server copy of the website's price math (pricing.js inside index.html).
   Every online order is re-priced here before it goes to Square, so a customer
   can't change a price in their browser. Menu data comes from _menu.json, which is
   exported from the same pricing code the website uses. */
declare(strict_types=1);

function pm(): array {
  static $m = null;
  if ($m === null) $m = json_decode((string)file_get_contents(__DIR__ . '/_menu.json'), true);
  return $m;
}
class PriceError extends Exception {}
function pfail(string $msg): never { throw new PriceError($msg); }
function r2(float $n): float { return round($n * 100) / 100; }
function is_map($v): bool { return is_array($v) && ($v === [] || !array_is_list($v)); }
function arr($v): array { return is_array($v) ? $v : []; }

const PH_CRUSTS = ['regular', 'gf', 'cauli'];
const PH_BAKES = ['Regular', 'Well done'];

function ph_size(string $k): ?array { foreach (pm()['SIZES'] as $s) if ($s['k'] === $k) return $s; return null; }
function ph_toppable(): array { $m = pm(); return array_merge($m['MEATS'], $m['VEGGIES'], $m['CHEESES'], $m['DRIZZLES']); }
function spec_halves(array $spec): int { $h = arr($spec['halves'] ?? []); return (!empty($h['L']) ? 1 : 0) + (!empty($h['R']) ? 1 : 0); }
function half_price(array $sz): float { return ceil($sz['top'] * 100 / 2) / 100; }
function byo_extra(array $spec, string $k): bool {
  if (!in_array($k, arr($spec['extra'] ?? []), true)) return false;
  if ($k === 'Mozzarella') return !empty($spec['mozz']);
  if (in_array($k, pm()['BASES'], true)) return ($spec['base'] ?? '') === $k;
  return in_array($k, arr($spec['tops'] ?? []), true);
}
function byo_side(array $spec, string $k): string { return arr($spec['side'] ?? [])[$k] ?? 'W'; }
function byo_units(array $spec): array {
  $full = 0; $half = 0; $ns = spec_halves($spec);
  $sauce = (($spec['base'] ?? '') !== 'Red Sauce' ? 1 : 0) + (byo_extra($spec, (string)$spec['base']) ? 1 : 0);
  if ($ns === 0) $full += $sauce; elseif ($ns === 1) $half += $sauce;
  if (byo_extra($spec, 'Mozzarella')) $full++;
  foreach (arr($spec['tops'] ?? []) as $t) { $n = byo_extra($spec, $t) ? 2 : 1; if (byo_side($spec, $t) === 'W') $full += $n; else $half += $n; }
  return [$full, $half];
}
function byo_price(array $spec): float {
  $sz = ph_size($spec['size']); [$full, $half] = byo_units($spec);
  $specialty = ($sz['spec'] - $sz['cheese']) * spec_halves($spec) / 2;
  return r2($sz['cheese'] + $specialty + ($spec['crust'] === 'regular' ? 0 : 2.50) + $full * $sz['top'] + $half * half_price($sz));
}
function halves_detail(array $spec): array {
  $h = arr($spec['halves'] ?? []); $rm = arr($spec['removed'] ?? []); $xh = arr($spec['extraHot'] ?? []);
  $no = function ($k) use ($rm, $xh) {
    $s = in_array($k, $xh, true) ? ' EXTRA HOT (Inferno drizzle instead of ranch)' : '';
    $r = arr($rm[$k] ?? []); if ($r) $s .= ' (NO ' . implode(', NO ', $r) . ')';
    return $s;
  };
  if (!empty($h['L']) && ($h['L'] ?? null) === ($h['R'] ?? null)) return ["WHOLE PIZZA: {$h['L']}" . $no('L')];
  return array_values(array_filter([!empty($h['L']) ? "LEFT HALF: {$h['L']}" . $no('L') : '', !empty($h['R']) ? "RIGHT HALF: {$h['R']}" . $no('R') : '']));
}
function byo_detail(array $spec): string {
  $sz = ph_size($spec['size']);
  $ex = fn($k) => byo_extra($spec, $k) ? 'Extra ' : '';
  $side = fn($k) => byo_side($spec, $k) === 'L' ? ' (left half)' : (byo_side($spec, $k) === 'R' ? ' (right half)' : '');
  $crust = $spec['crust'] === 'gf' ? 'Gluten Free' : ($spec['crust'] === 'cauli' ? 'Cauliflower GF' : 'hand-crimped thin');
  $lines = ["{$sz['label']} {$sz['inch']}, {$crust} crust" . ($spec['bake'] === 'Well done' ? ', WELL DONE (extra crispy)' : '')];
  $lines = array_merge($lines, halves_detail($spec));
  $ns = spec_halves($spec); $h = arr($spec['halves'] ?? []);
  if ($ns !== 2) $lines[] = $ex($spec['base']) . $spec['base'] . ($ns === 1 ? ' (' . (!empty($h['L']) ? 'right' : 'left') . ' half)' : '');
  $lines[] = !empty($spec['mozz']) ? (byo_extra($spec, 'Mozzarella') ? 'Extra cheese' : 'Mozzarella') : 'NO mozzarella';
  $tops = array_map(fn($t) => $ex($t) . $t . $side($t), arr($spec['tops'] ?? []));
  if ($tops) $lines[] = implode(', ', $tops);
  return implode(' · ', $lines);
}
function byo_validate($spec): void {
  $m = pm();
  if (!is_map($spec) || $spec === []) pfail('bad pizza');
  if (!is_string($spec['size'] ?? null) || !ph_size($spec['size'])) pfail('bad size');
  if (!in_array($spec['crust'] ?? null, PH_CRUSTS, true)) pfail('bad crust');
  if ($spec['crust'] !== 'regular' && $spec['size'] !== 's') pfail('specialty crust is Small only');
  if (!in_array($spec['bake'] ?? null, PH_BAKES, true)) pfail('bad bake');
  if (!in_array($spec['base'] ?? null, $m['BASES'], true)) pfail('bad sauce');
  if (!is_bool($spec['mozz'] ?? null)) pfail('bad cheese');
  $tops = $spec['tops'] ?? []; $extra = $spec['extra'] ?? []; $side = $spec['side'] ?? [];
  $toppable = ph_toppable();
  if (!is_array($tops) || !array_is_list($tops) || count($tops) > count($toppable) || count(array_unique($tops)) !== count($tops)) pfail('bad toppings');
  foreach ($tops as $t) if (!in_array($t, $toppable, true)) pfail('bad toppings');
  if (!is_array($extra) || !array_is_list($extra)) pfail('bad extra');
  foreach ($extra as $k) if (!($k === 'Mozzarella' || in_array($k, $m['BASES'], true) || in_array($k, $tops, true))) pfail('bad extra');
  if (!is_map($side)) pfail('bad side');
  foreach ($side as $k => $v) if (!in_array($k, $tops, true) || !in_array($v, ['L', 'W', 'R'], true)) pfail('bad side');
  $h = $spec['halves'] ?? [];
  if (!is_map($h)) pfail('bad half');
  foreach ($h as $k => $v) {
    if (!in_array($k, ['L', 'R'], true)) pfail('bad half');
    if ($v && !isset($m['SPECIALTY_RECIPES'][$v])) pfail('bad half');
  }
  if (spec_halves($spec) === 2 && ($spec['base'] !== 'Red Sauce' || in_array($spec['base'], $extra, true))) pfail('sauce comes with the specialties');
  $xh = $spec['extraHot'] ?? [];
  if (!is_array($xh) || !array_is_list($xh)) pfail('bad extra hot');
  foreach ($xh as $k) if (!in_array($k, ['L', 'R'], true) || ($h[$k] ?? null) !== 'Hot Chick') pfail('bad extra hot');
  $rm = $spec['removed'] ?? [];
  if (!is_map($rm)) pfail('bad removed topping');
  foreach ($rm as $k => $v) {
    if (!in_array($k, ['L', 'R'], true) || empty($h[$k]) || !is_array($v) || !array_is_list($v) || count(array_unique($v)) !== count($v)) pfail('bad removed topping');
    foreach ($v as $t) if (!in_array($t, $m['SPECIALTY_RECIPES'][$h[$k]]['tops'], true)) pfail('bad removed topping');
  }
}

function find_item(string $name): ?array { foreach (pm()['MORE'] as $it) if ($it['n'] === $name) return $it; return null; }
function size_idx(array $it, array $sel): int {
  if (isset($it['fixedSize'])) return (int)$it['fixedSize'];
  $gi = -1; foreach (arr($it['g'] ?? []) as $i => $g) if (!empty($g['set']) && $g['n'] === 'Size') { $gi = $i; break; }
  if ($gi < 0) return 2;
  if (isset($it['sizeMap'])) return (int)$it['sizeMap'][$sel[$gi]];
  return count($it['g'][$gi]['o']) === 5 ? (int)$sel[$gi] : 2;
}
function item_price(array $it, array $sel): float {
  $base = (float)($it['p'] ?? 0); $add = 0.0; $cup = pm()['CUP']; $sizes = pm()['SIZES'];
  foreach (arr($it['g'] ?? []) as $gi => $g) {
    $v = $sel[$gi];
    if ($g['t'] === 'one') { $o = $g['o'][$v]; if (!empty($g['set'])) $base = (float)$o[1]; else $add += (float)($o[1] ?? 0); }
    elseif ($g['t'] === 'many') { foreach ($v as $k) $add += (float)$g['o'][$k][1]; }
    elseif ($g['t'] === 'cups') { foreach ($v as $c) $add += ((int)($c['s'] ?? 0)) * $cup['s'] + ((int)($c['l'] ?? 0)) * $cup['l']; }
    elseif ($g['t'] === 'tops') { $add += count($v) * $sizes[size_idx($it, $sel)]['top']; }
  }
  return r2($base + $add);
}
function item_detail(array $it, array $sel): string {
  $out = [];
  foreach (arr($it['g'] ?? []) as $gi => $g) {
    $v = $sel[$gi];
    if ($g['t'] === 'one' && !empty($g['show'])) { $out[] = "{$g['n']}: {$g['o'][$v][0]}"; continue; }
    if ($g['t'] === 'one') {
      $o = $g['o'][$v][0];
      if ($o === 'Regular' || $o === 'Hand-crimped thin' || (!empty($g['skip0']) && $v === 0)) continue;
      $out[] = (preg_match('/amount|on wings/i', $g['n']) && !preg_match('/sauce|side/i', $o)) ? "$o sauce" : $o;
    } elseif ($g['t'] === 'many' && $v) {
      $out[] = (($g['n'] === 'Add toppings' || $g['n'] === 'Add veggies') ? 'ADD ' : '') . implode(', ', array_map(fn($k) => $g['o'][$k][0], $v));
    } elseif ($g['t'] === 'remove' && $v) {
      $out[] = implode(', ', array_map(fn($k) => "NO $k", $v));
    } elseif ($g['t'] === 'tops' && $v) {
      $out[] = $g['n'] === 'Add toppings' ? 'Add ' . implode(', ', $v) : "{$g['n']}: " . implode(', ', $v);
    } elseif ($g['t'] === 'cups') {
      $c = [];
      foreach ($v as $k => $q) { if (!empty($q['s'])) $c[] = "{$q['s']} small $k"; if (!empty($q['l'])) $c[] = "{$q['l']} large $k"; }
      if ($c) $out[] = 'Extra cups: ' . implode(', ', $c);
    }
  }
  return implode(' · ', $out);
}
function item_validate(array $it, $sel): void {
  $g = arr($it['g'] ?? []);
  if (!is_array($sel) || !array_is_list($sel) || count($sel) !== count($g)) pfail('bad options');
  foreach ($g as $gi => $grp) {
    $v = $sel[$gi];
    switch ($grp['t']) {
      case 'one': if (!is_int($v) || $v < 0 || $v >= count($grp['o'])) pfail('bad option'); break;
      case 'many':
        if (!is_array($v) || !array_is_list($v) || count(array_unique($v)) !== count($v)) pfail('bad add-on');
        foreach ($v as $k) if (!is_int($k) || $k < 0 || $k >= count($grp['o'])) pfail('bad add-on');
        break;
      case 'remove':
        if (!is_array($v) || !array_is_list($v) || count(array_unique($v)) !== count($v)) pfail('bad remove');
        foreach ($v as $k) if (!in_array($k, $grp['list'], true)) pfail('bad remove');
        break;
      case 'tops':
        if (!is_array($v) || !array_is_list($v) || count(array_unique($v)) !== count($v)) pfail('bad topping');
        foreach ($v as $t) if (!in_array($t, pm()['TOP_CHOICES'], true)) pfail('bad topping');
        break;
      case 'cups':
        if (!is_map($v)) pfail('bad cups');
        foreach ($v as $k => $q) {
          if (!in_array($k, $grp['list'], true) || !is_map($q)) pfail('bad cup');
          foreach (['s', 'l'] as $z) if (isset($q[$z]) && (!is_int($q[$z]) || $q[$z] < 0 || $q[$z] > 9)) pfail('bad cup count');
        }
        break;
      default: pfail('bad options');
    }
  }
  if (($it['cat'] ?? '') === 'specialty') {
    $ci = $si = -1;
    foreach ($g as $i => $x) { if ($x['n'] === 'Crust') $ci = $i; if ($x['n'] === 'Size') $si = $i; }
    if ($ci >= 0 && $sel[$ci] !== 0 && $sel[$si] !== 1) pfail('specialty crust is Small only');
  }
}
/* One cart line -> checked name, detail and unit price */
function price_line($line): array {
  if (!is_map($line)) pfail('bad line');
  $qty = $line['qty'] ?? null;
  if (!is_int($qty) || $qty < 1 || $qty > 20) pfail('bad quantity');
  if (($line['kind'] ?? '') === 'byo') { byo_validate($line['spec'] ?? null); return ['name' => 'Build Your Own Pizza', 'detail' => byo_detail($line['spec']), 'unit' => byo_price($line['spec']), 'qty' => $qty, 'lunch' => false]; }
  if (($line['kind'] ?? '') === 'item') {
    $it = is_string($line['name'] ?? null) ? find_item($line['name']) : null;
    if (!$it) pfail('unknown item');
    item_validate($it, $line['sel'] ?? null);
    return ['name' => $it['n'], 'detail' => item_detail($it, $line['sel']), 'unit' => item_price($it, $line['sel']), 'qty' => $qty, 'lunch' => !empty($it['lunch'])];
  }
  pfail('bad line');
}

/* Hours, lunch and wait time (same rules as the website) */
function central_now(): array { $d = new DateTime('now', new DateTimeZone('America/Chicago')); return ['day' => (int)$d->format('w'), 'h' => (int)$d->format('G') + (int)$d->format('i') / 60]; }
function lunch_open(): bool { $n = central_now(); $L = pm()['LUNCH']; return in_array($n['day'], $L['days'], true) && $n['h'] >= $L['from'] && $n['h'] < $L['to']; }
function can_order_now(int $readyInMin): bool { $n = central_now(); [$o, $c] = pm()['HOURS'][(string)$n['day']]; return $n['h'] >= $o && $n['h'] + $readyInMin / 60 <= $c; }
function wait_range(int $active): array { $w = pm()['WAIT']; $n = max(0, $active); return ['min' => $w['baseMin'] + $w['perOrder'] * $n, 'max' => $w['baseMax'] + $w['perOrder'] * $n]; }
