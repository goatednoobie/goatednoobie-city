<?php
// Deletes the signed-in player's account, progress and scores.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
gn_require_post();
$u = gn_user();
if (!$u) gn_json(['error' => 'signed_out'], 401);
$db = gn_db();
foreach (['DELETE FROM scores WHERE uid=?', 'DELETE FROM progress WHERE uid=?', 'DELETE FROM users WHERE id=?'] as $sql) $db->prepare($sql)->execute([$u['id']]);
gn_notify_live(['race', 'tetris', 'racing', 'dish', 'snack']);
gn_remember_clear($u['id']);
$_SESSION = [];
session_destroy();
gn_json(['ok' => true]);
