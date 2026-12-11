<?php
// Live ticket: ties this browser's live connection to the signed-in account. The live server then
// shows the account's real name and its saved outfit (only items the player owns), lets the player
// talk on voice chat, and records what it sees (laps, places) for the coin and leaderboard checks.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';

$u = gn_user();
if (!$u) gn_json(['ok' => true, 'guest' => true]);
$tk = bin2hex(random_bytes(16));
$r = gn_live('/_vjoin', ['tk' => $tk, 'uid' => $u['id'], 'name' => $u['name'], 'look' => gp_loadout($u['id']), 'mute' => gp_muted_until($u['id']) * 1000, 'role' => gp_role($u)]);
gn_json(($r && !empty($r['ok'])) ? ['ok' => true, 'tk' => $tk] : ['ok' => false, 'error' => 'offline']);
