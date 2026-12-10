<?php
// Voice chat ticket: only signed-in visitors can talk. Each call hands the live server a fresh
// one-time ticket for this person; the browser passes it over the live connection.
declare(strict_types=1);
require_once __DIR__ . '/_lib.php';

$u = gn_user();
if (!$u) gn_json(['ok' => true, 'guest' => true]);
$tk = bin2hex(random_bytes(16)); $ok = false;
if (function_exists('curl_init')) {
    $ch = curl_init('http://127.0.0.1:8787/_vjoin');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 400, CURLOPT_TIMEOUT_MS => 1200, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['tk' => $tk, 'uid' => $u['id']]), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    $r = curl_exec($ch); $j = is_string($r) ? json_decode($r, true) : null; $ok = is_array($j) && !empty($j['ok']);
}
gn_json($ok ? ['ok' => true, 'tk' => $tk] : ['ok' => false, 'error' => 'offline']);
