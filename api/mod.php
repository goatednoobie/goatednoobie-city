<?php
// Moderator tools. Mods, admins and the broadcaster see who is online, can mute the voice chat of
// anyone ranked below them, and review ideas (in GNPASS). The broadcaster names admins and mods;
// admins name mods.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';

$u = gn_user();
$role = gp_role($u); $tools = gp_is_dev($u);
if ($role === '' && !$tools) gn_json(['error' => 'forbidden'], 403);
function mod_state(string $role): array {
    gp_mutes_table(); gp_roles_table(); $db = gp_db();
    $live = gn_live('/_aplayers') ?? ['players' => []];
    $mutes = []; foreach ($db->query('SELECT m.uid, m.until, u.name FROM voice_mutes m JOIN users u ON u.id=m.uid WHERE m.until > ' . time())->fetchAll(PDO::FETCH_ASSOC) as $r) $mutes[] = ['uid' => (int)$r['uid'], 'until' => (int)$r['until'], 'name' => $r['name']];
    $mods = []; foreach ($db->query("SELECT r.uid, r.role, u.name, u.provider FROM roles r JOIN users u ON u.id=r.uid ORDER BY u.name")->fetchAll(PDO::FETCH_ASSOC) as $r) $mods[] = ['uid' => (int)$r['uid'], 'role' => $r['role'], 'name' => $r['name']];
    $q = $db->query("SELECT COUNT(*) FROM gp_ideas WHERE status='pending'");
    $cvr = gn_live('/_acinema'); return ['ok' => true, 'cv' => $cvr['cv'] ?? null, 'role' => $role, 'tools' => $GLOBALS['tools'], 'reports' => gp_reports_open(), 'players' => $live['players'] ?? [], 'mutes' => $mutes, 'mods' => $mods, 'ideas' => (int)$q->fetchColumn(), 'live' => $live !== null];
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    // find any account by name (admins and the broadcaster), to give roles or mute people who are offline
    $qn = trim((string)($_GET['q'] ?? ''));
    if ($qn !== '') {
        if (gp_rank($role) < 2) gn_json(['error' => 'forbidden'], 403);
        $q = gn_db()->prepare('SELECT id, provider, name FROM users WHERE LOWER(name) LIKE ? ORDER BY LENGTH(name), id LIMIT 12'); $q->execute(['%' . strtolower(mb_substr($qn, 0, 30)) . '%']);
        $rows = array_map(fn($r) => ['uid' => (int)$r['id'], 'name' => $r['name'], 'provider' => $r['provider'], 'role' => gp_role(['id' => (int)$r['id'], 'provider' => $r['provider'], 'name' => $r['name']])], $q->fetchAll(PDO::FETCH_ASSOC));
        gn_json(['ok' => true, 'found' => $rows]);
    }
    gn_json($role !== '' ? mod_state($role) : ['ok' => true, 'role' => '', 'tools' => true, 'reports' => [], 'players' => [], 'mutes' => [], 'mods' => [], 'ideas' => 0, 'live' => true]);
}
$b = gn_require_post();
$a = (string)($b['a'] ?? '');
// owner tools: hard refresh every open page (they see a 10 s countdown), or play a test sub celebration for everyone
if ($a === 'hardrefresh' || $a === 'subtest') {
    if (!$tools) gn_json(['error' => 'not_allowed'], 403);
    if (!gp_rate((int)$u['id'], 'tool', 3)) gn_json(['error' => 'slow_down'], 429);
    if ($a === 'hardrefresh') {
        $d = gn_data_dir(); if (!is_dir($d)) @mkdir($d, 0775, true);
        @file_put_contents($d . '/refresh.json', json_encode(['id' => (string)time(), 'at' => time(), 'by' => $u['name']]), LOCK_EX);
    } else {
        require_once __DIR__ . '/_kickbot.php';
        $k = ['sub' => 'new', 'resub' => 'renew', 'gift' => 'gift'][(string)($b['kind'] ?? '')] ?? 'gift';   // the celebration's kinds: new, renew, gift
        $n = $b['count'] ?? 5; $n = is_int($n) ? max(1, min(100, $n)) : 5;
        kb_sub_push(['kind' => $k, 'name' => (string)$u['name'], 'count' => $k === 'gift' ? $n : 1, 'months' => $k === 'renew' ? 6 : 1]);
    }
    error_log('gn tools: ' . $u['name'] . ' ' . $a);
    $st = $role !== '' ? mod_state($role) : ['ok' => true, 'role' => '', 'tools' => true, 'reports' => [], 'players' => [], 'mutes' => [], 'mods' => [], 'ideas' => 0, 'live' => true];
    gn_json($st + ['done' => $a]);
}
// cinema screen: any mod, admin, the broadcaster (or the owner) puts a YouTube video on the cinema screen for everyone
if ($a === 'cinema') {
    if (!gp_rate((int)$u['id'], 'cine', 20)) gn_json(['error' => 'slow_down'], 429);
    $c = (string)($b['c'] ?? ''); $body = ['a' => $c, 'by' => (string)$u['name'], 'vol' => (int)($b['vol'] ?? 70)];
    if ($c === 'play') {
        $link = trim((string)($b['link'] ?? '')); $id = '';
        if (preg_match('~^[A-Za-z0-9_-]{11}$~', $link)) $id = $link;
        elseif (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~i', $link, $mm)) $id = $mm[1];
        if ($id === '') gn_json(['error' => 'bad_link'], 400);
        $body['id'] = $id;
    } elseif ($c === 'seek') { $body['pos'] = max(0, min(86400, (float)($b['pos'] ?? 0)));
    } elseif (!in_array($c, ['pause', 'resume', 'stop', 'vol'], true)) gn_json(['error' => 'bad'], 400);
    $r = gn_live('/_acinema', $body);
    if (!$r) gn_json(['error' => 'offline'], 503);
    error_log('gn cinema: ' . $u['name'] . ' ' . $c . ' ' . ($body['id'] ?? ''));
    gn_json(($role !== '' ? mod_state($role) : ['ok' => true, 'role' => '', 'tools' => true]) + ['cv' => $r['cv'] ?? null]);
}
if ($role === '') gn_json(['error' => 'forbidden'], 403);
$target = $b['uid'] ?? 0; $target = is_int($target) ? $target : 0; $msg = null;
$q = gn_db()->prepare('SELECT id, provider, name FROM users WHERE id=?'); $q->execute([$target]); $t = $q->fetch(PDO::FETCH_ASSOC);
if (!$t) gn_json(['error' => 'no_user'], 404);
$tRole = gp_role(['id' => (int)$t['id'], 'provider' => $t['provider'], 'name' => $t['name']]);
if ($a === 'mute' || $a === 'unmute') {
    if (gp_rank($tRole) >= gp_rank($role)) gn_json(['error' => 'not_allowed'], 403);   // only people below you
    gp_mutes_table(); $db = gp_db();
    if ($a === 'mute') {
        $min = $b['minutes'] ?? 10; $min = is_int($min) ? max(1, min(43200, $min)) : 10; $until = time() + $min * 60;
        $sql = gn_is_mysql() ? 'INSERT INTO voice_mutes (uid, until, by_uid, at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE until=VALUES(until), by_uid=VALUES(by_uid), at=VALUES(at)'
                             : 'INSERT INTO voice_mutes (uid, until, by_uid, at) VALUES (?,?,?,?) ON CONFLICT(uid) DO UPDATE SET until=excluded.until, by_uid=excluded.by_uid, at=excluded.at';
        $db->prepare($sql)->execute([$target, $until, $u['id'], time()]); gp_reports_close($target);   // muting handles their open reports
    } else { $db->prepare('DELETE FROM voice_mutes WHERE uid=?')->execute([$target]); $until = 0; }
    gn_live('/_amute', ['uid' => $target, 'until' => $until * 1000]);
    error_log('gn mod: ' . $u['name'] . ' ' . $a . ' ' . $t['name']);
} elseif ($a === 'rdone') {
    gp_reports_close($target); error_log('gn mod: ' . $u['name'] . ' dismissed reports on ' . $t['name']);
} elseif ($a === 'role') {
    // broadcaster: can give or remove admin and mod. admin: can give or remove mod (not touch admins). mod: nothing.
    $r = (string)($b['role'] ?? '');
    if (!in_array($r, ['admin', 'mod', ''], true)) $msg = 'bad_role';
    elseif ($tRole === 'broadcaster' || gp_rank($tRole) >= gp_rank($role) || gp_rank($r) >= gp_rank($role) || $role === 'mod') gn_json(['error' => 'not_allowed'], 403);
    else {
        gp_roles_table(); $db = gp_db();
        if ($r === '') $db->prepare('DELETE FROM roles WHERE uid=?')->execute([$target]);
        else { $sql = gn_is_mysql() ? 'INSERT INTO roles (uid, role, by_uid, at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE role=VALUES(role), by_uid=VALUES(by_uid), at=VALUES(at)'
                                    : 'INSERT INTO roles (uid, role, by_uid, at) VALUES (?,?,?,?) ON CONFLICT(uid) DO UPDATE SET role=excluded.role, by_uid=excluded.by_uid, at=excluded.at';
            $db->prepare($sql)->execute([$target, $r, $u['id'], time()]); }
        gn_live('/_arole', ['uid' => $target, 'role' => $r]);
        error_log('gn mod: ' . $u['name'] . ' set role ' . ($r ?: 'none') . ' for ' . $t['name']);
    }
} else $msg = 'unknown';
$out = mod_state($role); if ($msg) $out['msg'] = $msg;
gn_json($out);
