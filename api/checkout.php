<?php
/* Online ordering is switched off on the website (ONLINE_ORDERING = false in index.html),
   so customers build their order and call it in. This endpoint answers politely if anything calls it. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
ph_json(['error' => 'Online ordering isn\'t turned on yet. Please call your closest store to place your order.'], 503);
