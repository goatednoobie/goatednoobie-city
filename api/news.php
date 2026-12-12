<?php
// City-wide news for open pages (polled every ~20 s): events from the last 10 minutes, with their age in seconds.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$f = gn_data_dir() . '/news.json';
$all = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
$out = [];
if (is_array($all)) foreach ($all as $e) {
    $age = time() - (int)($e['at'] ?? 0);
    if ($age >= 0 && $age < 600 && isset($e['id'], $e['type'])) $out[] = ['id' => (string)$e['id'], 'type' => (string)$e['type'], 'name' => (string)($e['name'] ?? ''), 'age' => $age];
}
$r = is_file($rf = gn_data_dir() . '/refresh.json') ? json_decode((string)@file_get_contents($rf), true) : null;   // id changes when the owner presses Hard refresh
echo json_encode(['news' => $out, 'refresh' => is_array($r) ? (string)($r['id'] ?? '') : '']);
