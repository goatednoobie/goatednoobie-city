<?php
// Saves a signed-in player's progress (merged with what is already stored).
// Leaderboard values in the saved progress (lap, brick, dish, snack day) come from the server's own
// verified records, never from the browser; achievements are limited to the known list and
// golden tagines to the ones the server confirmed.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';
$body = gn_require_post();
$u = gn_user();
if (!$u) gn_json(['error' => 'signed_out'], 401);
$uid = $u['id'];
if (!gp_rate($uid, 'prog', 30)) gn_json(['error' => 'slow_down'], 429);   // max 30 saves a minute
$merged = gn_merge_progress(gn_load_progress($uid), gn_clean_progress($body['progress'] ?? []));
// server truth for everything that counts
$q = gn_db()->prepare('SELECT game, value FROM scores WHERE uid=?'); $q->execute([$uid]); $sc = [];
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $sc[$r['game']] = (int)$r['value'];
$merged['lap'] = $sc['race'] ?? 0;
$merged['dish'] = $sc['dish'] ?? 0;
$merged['brick'] = [$sc['tetris'] ?? 0, $sc['racing'] ?? 0];
$q = gp_db()->prepare('SELECT k FROM gp_once WHERE uid=? AND k LIKE ?'); $q->execute([$uid, 'egg:%']);
$merged['eggs'] = array_values(array_filter(array_map(fn($k) => (int)substr($k, 4), $q->fetchAll(PDO::FETCH_COLUMN)), fn($e) => $e >= 0 && $e < 10));
gn_save_progress($uid, $merged);
gn_json(['ok' => true, 'progress' => $merged]);
