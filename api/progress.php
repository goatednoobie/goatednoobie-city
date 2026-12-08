<?php
// Saves a signed-in player's progress (merged with what is already stored) and updates their leaderboard scores.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
$body = gn_require_post();
$u = gn_user();
if (!$u) gn_json(['error' => 'signed_out'], 401);
$merged = gn_merge_progress(gn_load_progress($u['id']), gn_clean_progress($body['progress'] ?? []));
gn_save_progress($u['id'], $merged);
gn_json(['ok' => true, 'progress' => $merged]);
