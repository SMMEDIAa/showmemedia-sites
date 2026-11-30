<?php
/* Pickup wait time. Online ordering is off, so this always returns the standard 25-30 minutes.
   (The website falls back to the same numbers on its own if this isn't reachable.) */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
[$open, $close] = PH_HOURS[(int)date('w')];
$h = (int)date('G') + (int)date('i') / 60;
ph_json(['min' => 25, 'max' => 30, 'canOrder' => $h >= $open && $h + 0.5 <= $close]);
