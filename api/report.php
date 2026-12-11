<?php
// Voice chat reports. POST (any signed-in player): report someone who is online, found by their live
// connection id (or exact name). GET (mods): how many reports are open, for the badge on the mod button.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';
$u = gn_user();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Cache-Control: no-store');
    if (!$u || !gp_is_mod($u)) gn_json(['ok' => true, 'n' => 0]);
    $open = gp_reports_open(); gn_json(['ok' => true, 'n' => array_sum(array_column($open, 'n')), 'top' => $open[0] ?? null]);
}
$b = gn_require_post();
if (!$u) gn_json(['error' => 'signed_out'], 401);
if (!gp_rate($u['id'], 'rep', 4)) gn_json(['error' => 'slow_down'], 429);
$id = (string)($b['id'] ?? ''); $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 40);
$why = (string)($b['why'] ?? 'other'); if (!in_array($why, GP_REPORT_WHY, true)) $why = 'other';
$players = (gn_live('/_aplayers') ?? [])['players'] ?? []; $t = null;
foreach ($players as $p) if ($id !== '' && ($p['id'] ?? '') === $id) { $t = $p; break; }
if (!$t && $name !== '') { $m = array_values(array_filter($players, fn($p) => ($p['name'] ?? '') === $name && !empty($p['uid']))); if (count($m) === 1) $t = $m[0]; }
if (!$t || empty($t['uid'])) gn_json(['error' => 'not_found'], 404);   // guests cannot talk, so they are never reported
if ((int)$t['uid'] === (int)$u['id']) gn_json(['error' => 'self'], 400);
gp_reports_table(); $db = gp_db();
$q = $db->prepare('SELECT 1 FROM voice_reports WHERE reporter=? AND target=? AND at>?'); $q->execute([$u['id'], (int)$t['uid'], time() - 600]);
if (!$q->fetchColumn()) $db->prepare('INSERT INTO voice_reports (reporter, target, tname, why, x, z, at, done) VALUES (?,?,?,?,?,?,?,0)')
    ->execute([$u['id'], (int)$t['uid'], mb_substr((string)($t['name'] ?? ''), 0, 64), $why, (int)($t['x'] ?? 0), (int)($t['z'] ?? 0), time()]);
gn_json(['ok' => true]);
