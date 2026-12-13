<?php
// Houses: buy one of the city's houses, buy furniture, decorate inside (floor, walls, ceiling, furniture placement).
// The server checks every coin, every house and every piece of furniture; the browser only sends what it wants.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';

const GH_FLOORS = ['zellige', 'wood', 'marble', 'tiles', 'carpet', 'concrete'];
const GH_W = 11.95;      // half size of the room inside (the room is 24 x 20)
const GH_D = 9.95;
const GH_MAX = 150;     // furniture pieces in one house
const GH_GN = '165_181'; // the GN house: GoatedNoobie's own, never for sale
const GH_MK = '241_121'; // Cety Mokoko: the developer's house (Kick cety01), never for sale

function gh_list(): array {
    static $h = null;
    if ($h === null) { $j = json_decode((string)@file_get_contents(dirname(__DIR__) . '/houses.json'), true) ?: []; $h = [];
        foreach ($j['list'] ?? [] as $r) $h[(string)$r['id']] = $r; }
    return $h;
}
function gh_furn_items(): array { $o = []; foreach (gp_cat()['items'] as $id => $it) if (($it['slot'] ?? '') === 'furn') $o[$id] = $it; return $o; }
function gh_inv_raw(int $uid): array {
    $q = gh_db()->prepare('SELECT item, qty FROM gh_furn WHERE uid=? AND qty>0'); $q->execute([$uid]); $o = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['item']] = (int)$r['qty'];
    return $o;
}
// the owner of the GN house / Cety Mokoko has unlimited pieces of their own special furniture
const GH_INF = 99;
function gh_inv(int $uid): array {
    $o = gh_inv_raw($uid); $mine = gh_mine($uid); $flag = $mine === GH_GN ? 'gn' : ($mine === GH_MK ? 'mk' : '');
    if ($flag) foreach (gp_cat()['items'] as $id => $it) if (!empty($it[$flag]) && ($it['slot'] ?? '') === 'furn') $o[$id] = GH_INF;
    return $o;
}
// furniture from pass tiers claimed before furniture existed: given once
function gh_backfill(int $uid): void {
    $c = gp_cat(); $q = gp_db()->prepare('SELECT k FROM gp_once WHERE uid=? AND k LIKE ?'); $q->execute([$uid, 'tier:%']);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $k) { $n = (int)substr($k, 5); $it = $c['tiers'][$n - 1]['item'] ?? '';
        if ($it !== '' && (($c['items'][$it]['slot'] ?? '') === 'furn') && gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'tf:' . $n, time()])) gh_furn_add($uid, $it); }
}
// the GN house belongs to the streamer's Kick account (goatednoobie), the broadcaster
function gh_gn_uid(?array $u): int {
    if ($u && gp_role($u) === 'broadcaster') return (int)$u['id'];   // the broadcaster account itself is asking
    $q = gp_db()->prepare("SELECT id FROM users WHERE provider='kick' AND LOWER(name)='goatednoobie' ORDER BY last DESC, id DESC LIMIT 1"); $q->execute(); return (int)($q->fetchColumn() ?: 0); }
function gh_paid(int $uid, string $hid): bool { $q = gp_db()->prepare('SELECT COUNT(*) FROM gp_ledger WHERE uid=? AND reason=? AND amount<0'); $q->execute([$uid, 'house ' . $hid]); return (int)$q->fetchColumn() > 0; }
// whoever paid for the GN house is refunded; a house the broadcaster bought before is refunded too and its decoration moves in if the GN house is still empty
function gh_special(?array $u = null): void {
    $own = gh_gn_uid($u); if (!$own) return; if (!$u || gp_role($u) !== 'broadcaster') { $row0 = gh_row(GH_GN); if ($row0) { $cur = ['id' => (int)$row0['uid'], 'provider' => '', 'name' => '']; $q0 = gp_db()->prepare('SELECT provider, name FROM users WHERE id=?'); $q0->execute([$cur['id']]); $r0 = $q0->fetch(PDO::FETCH_ASSOC); if ($r0 && gp_role(['id' => $cur['id'], 'provider' => $r0['provider'], 'name' => $r0['name']]) === 'broadcaster') return; } } $row = gh_row(GH_GN); if ($row && (int)$row['uid'] === $own) return;
    $H = gh_list(); $db = gh_db(); gn_tx_begin();
    try {
        $data = $row && $row['data'] ? (string)$row['data'] : json_encode(array_merge(gh_default(), ['lock' => true]));
        if ($row) { $prev = (int)$row['uid']; if (gh_paid($prev, GH_GN)) gp_add($prev, (int)($H[GH_GN]['p'] ?? 3000), 'house refund: the GN house is not for sale', false); $db->prepare('DELETE FROM gh_house WHERE hid=?')->execute([GH_GN]); }
        $q = $db->prepare('SELECT hid, data FROM gh_house WHERE uid=?'); $q->execute([$own]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $d = json_decode($data, true); if ($o['data'] && empty($d['it'])) $data = (string)$o['data'];
            if (gh_paid($own, (string)$o['hid'])) gp_add($own, (int)($H[$o['hid']]['p'] ?? 0), 'house refund: moved to the GN house', false);
            $db->prepare('DELETE FROM gh_house WHERE hid=?')->execute([$o['hid']]);
        }
        gp_ignore_insert('gh_house', ['hid', 'uid', 'data', 'at', 'upd'], [GH_GN, $own, $data, time(), time()]); gn_tx_commit();
    } catch (Throwable $e) { gn_tx_rollback(); error_log('gn house special: ' . $e->getMessage()); }
}
// the owner gets furniture to try everything (once): two of each piece, four chairs
// Cety Mokoko belongs to the Kick account cety01: whoever paid for it is refunded; a house cety01 bought before is refunded and its decoration moves in if this one is still empty
function gh_mk_uid(): int { $q = gp_db()->prepare("SELECT id FROM users WHERE provider='kick' AND LOWER(name)='cety01' ORDER BY last DESC, id DESC LIMIT 1"); $q->execute(); return (int)($q->fetchColumn() ?: 0); }
function gh_special_mk(): void {
    $own = gh_mk_uid(); if (!$own) return; $row = gh_row(GH_MK); if ($row && (int)$row['uid'] === $own) return;
    $H = gh_list(); $db = gh_db(); gn_tx_begin();
    try {
        $data = json_encode(gh_default());
        if ($row) { $prev = (int)$row['uid']; if (gh_paid($prev, GH_MK)) gp_add($prev, (int)($H[GH_MK]['p'] ?? 3000), 'house refund: Cety Mokoko is not for sale', false); $db->prepare('DELETE FROM gh_house WHERE hid=?')->execute([GH_MK]); }
        $q = $db->prepare('SELECT hid, data FROM gh_house WHERE uid=?'); $q->execute([$own]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) { if ($o['data']) $data = (string)$o['data']; if (gh_paid($own, (string)$o['hid'])) gp_add($own, (int)($H[$o['hid']]['p'] ?? 0), 'house refund: moved to Cety Mokoko', false); $db->prepare('DELETE FROM gh_house WHERE hid=?')->execute([$o['hid']]); }
        gp_ignore_insert('gh_house', ['hid', 'uid', 'data', 'at', 'upd'], [GH_MK, $own, $data, time(), time()]); gn_tx_commit();
    } catch (Throwable $e) { gn_tx_rollback(); error_log('gn house mk: ' . $e->getMessage()); }
}
// the Mokoko pieces (nobody else can get them) and a starting layout, once
function gh_mk_kit(array $u): void {
    $uid = (int)$u['id']; if (gh_mine($uid) !== GH_MK || !gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'mkhouse_kit', time()])) return;
    foreach (['furn_mk_logo', 'furn_mk_rug', 'furn_mk_desk', 'furn_mk_banana', 'furn_mk_swing', 'furn_mk_palm', 'furn_mk_poster', 'furn_mk_crate'] as $id) gh_furn_add($uid, $id, $id === 'furn_mk_palm' || $id === 'furn_mk_crate' ? 2 : 1);
    foreach (['furn_gchair', 'furn_speaker', 'furn_plant', 'furn_arcade', 'furn_neon'] as $id) gh_furn_add($uid, $id, $id === 'furn_speaker' || $id === 'furn_plant' ? 2 : 1);
    $d = gh_data(gh_row(GH_MK));
    if (empty($d['it'])) { $d = array_merge($d, ['f' => 'wood', 'fc' => '#6b3fa0', 'wc' => '#2a1446', 'cc' => '#b14cff', 'it' => [
        ['furn_mk_logo', 0, -9.93, 0, 3.7], ['furn_mk_poster', -11.94, -2, 2, 2.6], ['furn_mk_rug', 0, 0.5, 0, 0], ['furn_mk_banana', 0, 3.4, 4, 0], ['furn_mk_desk', -7.5, -8.6, 0, 0], ['furn_gchair', -7.5, -7.2, 4, 0],
        ['furn_mk_swing', 7, -2, 0, 0], ['furn_mk_palm', -11, -9, 0, 0], ['furn_mk_palm', 11, -9, 0, 0], ['furn_mk_crate', 9.5, 4, 1, 0], ['furn_mk_crate', 10.6, 5, 3, 0], ['furn_arcade', 4, -8.9, 0, 0],
        ['furn_speaker', -3.2, -9.2, 0, 0], ['furn_speaker', 3.2, -9.2, 0, 0], ['furn_plant', -11, 5, 0, 0]]]); }
    $d = gh_clean($d, gh_inv($uid)); gh_db()->prepare('UPDATE gh_house SET data=?, upd=? WHERE hid=?')->execute([json_encode($d), time(), GH_MK]);
}
function gh_owner_kit(array $u): void {
    if (!(gp_is_dev($u) || gp_role($u) === 'broadcaster') || !gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [(int)$u['id'], 'gnhouse_kit', time()])) return;
    foreach (gh_furn_items() as $id => $it) gh_furn_add((int)$u['id'], $id, $id === 'furn_chair' ? 4 : 2);
}
// the GN house's own pieces (nobody else can get them), its starting layout, and it starts closed to visitors (once)
function gh_gn_kit(array $u): void {
    $uid = (int)$u['id']; if (gh_mine($uid) !== GH_GN || !gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'gnhouse_kit2', time()])) return;
    foreach (['furn_gn_logo', 'furn_gn_rug', 'furn_gn_stream', 'furn_gn_trophy', 'furn_gn_sofa'] as $id) gh_furn_add($uid, $id, 1);
    $d = gh_data(gh_row(GH_GN)); $d['lock'] = true;
    if (empty($d['it'])) { $d = array_merge($d, ['f' => 'marble', 'fc' => '#2a2230', 'wc' => '#1d1b24', 'cc' => '#53fc18', 'it' => [
        ['furn_gn_logo', 0, -9.93, 0, 3.7], ['furn_gn_rug', 0, 0.5, 0, 0], ['furn_gn_sofa', 0, 3.2, 4, 0], ['furn_coffee', 0, 1.2, 0, 0],
        ['furn_gn_stream', -7.5, -8.4, 0, 0], ['furn_gchair', -7.5, -7.1, 4, 0], ['furn_gn_trophy', 7, -9.4, 0, 0], ['furn_goatstatue', 10.2, -8.2, 0, 0],
        ['furn_plant', -11, -9, 0, 0], ['furn_plant', 11, 4, 0, 0], ['furn_speaker', -3.2, -9.2, 0, 0], ['furn_speaker', 3.2, -9.2, 0, 0], ['furn_lamp', -2.4, 3.4, 0, 0]]]); }
    $d = gh_clean($d, gh_inv($uid)); gh_db()->prepare('UPDATE gh_house SET data=?, upd=? WHERE hid=?')->execute([json_encode($d), time(), GH_GN]);
}
function gh_row(string $hid): ?array { $q = gh_db()->prepare('SELECT h.uid, h.data, u.name FROM gh_house h LEFT JOIN users u ON u.id=h.uid WHERE h.hid=?'); $q->execute([$hid]); $r = $q->fetch(PDO::FETCH_ASSOC); return $r ?: null; }
function gh_mine(int $uid): ?string { $q = gh_db()->prepare('SELECT hid FROM gh_house WHERE uid=?'); $q->execute([$uid]); $h = $q->fetchColumn(); return $h === false ? null : (string)$h; }
function gh_default(): array { return ['f' => 'zellige', 'fc' => '#f3e6cf', 'wc' => '#f0cfa0', 'cc' => '#1f7a64', 'lock' => false, 'it' => []]; }
function gh_color($v, string $def): string { return is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $def; }
// a layout the browser sent, cleaned: known floor, real colours, furniture the owner really has, inside the room
function gh_clean($d, array $inv): array {
    $o = gh_default(); if (!is_array($d)) return $o; $F = gh_furn_items();
    if (in_array($d['f'] ?? '', GH_FLOORS, true)) $o['f'] = $d['f'];
    $o['fc'] = gh_color($d['fc'] ?? null, $o['fc']); $o['wc'] = gh_color($d['wc'] ?? null, $o['wc']); $o['cc'] = gh_color($d['cc'] ?? null, $o['cc']);
    $o['lock'] = !empty($d['lock']); $used = [];
    foreach (array_slice(is_array($d['it'] ?? null) ? $d['it'] : [], 0, GH_MAX) as $p) {
        if (!is_array($p) || count($p) < 4) continue; $id = (string)$p[0];
        if (!isset($F[$id]) || ($used[$id] ?? 0) >= ($inv[$id] ?? 0)) continue;
        $x = (float)$p[1]; $z = (float)$p[2]; $r = (int)$p[3]; $y = (float)($p[4] ?? 0);
        if (!is_finite($x) || !is_finite($z) || !is_finite($y)) continue;
        $used[$id] = ($used[$id] ?? 0) + 1;
        $o['it'][] = [$id, round(max(-GH_W, min(GH_W, $x)), 2), round(max(-GH_D, min(GH_D, $z)), 2), (($r % 8) + 8) % 8, round(max(0, min(4, $y)), 2)];
    }
    return $o;
}
function gh_data(?array $row): array { if (!$row) return gh_default(); $d = json_decode((string)$row['data'], true); return is_array($d) ? array_merge(gh_default(), $d) : gh_default(); }
function gh_owners(): array {
    $q = gh_db()->query('SELECT h.hid, u.name, h.data FROM gh_house h LEFT JOIN users u ON u.id=h.uid'); $o = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $d = json_decode((string)$r['data'], true); $o[$r['hid']] = ['n' => mb_substr((string)($r['name'] ?? '?'), 0, 24), 'l' => !empty($d['lock'])]; }
    return $o;
}
function gh_tell(string $hid, array $data, string $owner, bool $own = false): void { gn_live('/_ahouse', ['h' => $hid, 'd' => $data, 'o' => $owner, 'own' => $own]); }

$u = gn_user();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
gh_db(); gh_special($u); gh_special_mk();
if ($method === 'GET') {
    $a = (string)($_GET['a'] ?? '');
    if ($a === 'list') gn_json(['ok' => true, 'owners' => gh_owners()]);
    if ($a === 'get') {
        $hid = (string)($_GET['h'] ?? ''); $H = gh_list(); if (!isset($H[$hid])) gn_json(['error' => 'no_house'], 404);
        $row = gh_row($hid); $mine = $u && $row && (int)$row['uid'] === (int)$u['id'];
        gn_json(['ok' => true, 'h' => $hid, 'price' => (int)$H[$hid]['p'], 'owner' => $row ? mb_substr((string)($row['name'] ?? '?'), 0, 24) : null, 'mine' => $mine, 'd' => gh_data($row)]);
    }
    if (!$u) gn_json(['ok' => true, 'guest' => true]);
    gh_db(); gn_tx_begin(); try { gh_backfill((int)$u['id']); gh_owner_kit($u); gh_gn_kit($u); gh_mk_kit($u); gn_tx_commit(); } catch (Throwable $e) { gn_tx_rollback(); }
    gn_json(['ok' => true, 'house' => gh_mine((int)$u['id']), 'inv' => gh_inv((int)$u['id']), 'coins' => gp_wallet((int)$u['id'])['coins']]);
}
$b = gn_require_post();
if (!$u) gn_json(['error' => 'signed_out'], 401);
$uid = (int)$u['id']; $a = (string)($b['a'] ?? ''); $msg = null; $tell = null; $tellOwn = false;
if (!gp_rate($uid, 'house', 120)) gn_json(['error' => 'slow_down'], 429);
try {
    gh_db(); gn_tx_begin(); gp_wallet_lock($uid);
    if ($a === 'buy_house') {
        $hid = (string)($b['h'] ?? ''); $H = gh_list();
        if (!isset($H[$hid]) || $hid === GH_GN || $hid === GH_MK) $msg = 'no_house';
        elseif (gh_mine($uid) !== null) $msg = 'have_one';
        elseif (gh_row($hid)) $msg = 'taken';
        elseif (!gp_spend($uid, (int)$H[$hid]['p'], 'house ' . $hid)) $msg = 'poor';
        elseif (!gp_ignore_insert('gh_house', ['hid', 'uid', 'data', 'at', 'upd'], [$hid, $uid, json_encode(gh_default()), time(), time()])) { $msg = 'taken'; gn_tx_rollback(); gn_json(['ok' => true, 'msg' => 'taken']); }
        else { $tell = $hid; $tellOwn = true; }
    } elseif ($a === 'buy_furn') {
        $id = (string)($b['item'] ?? ''); $F = gh_furn_items(); $n = max(1, min(10, (int)($b['n'] ?? 1)));
        if (!isset($F[$id]) || !is_int($F[$id]['price'] ?? null) || $F[$id]['price'] <= 0) $msg = 'not_for_sale';
        elseif (array_sum(gh_inv($uid)) + $n > 300) $msg = 'full';
        elseif (!gp_spend($uid, $F[$id]['price'] * $n, 'furniture: ' . $id . ($n > 1 ? ' x' . $n : ''))) $msg = 'poor';
        else gh_furn_add($uid, $id, $n);
    } elseif ($a === 'save') {
        $hid = gh_mine($uid);
        if ($hid === null) $msg = 'no_house';
        else { $d = gh_clean($b['d'] ?? null, gh_inv($uid)); gh_db()->prepare('UPDATE gh_house SET data=?, upd=? WHERE hid=? AND uid=?')->execute([json_encode($d), time(), $hid, $uid]); $tell = $hid; }
    } else $msg = 'unknown';
    gn_tx_commit();
} catch (Throwable $e) {
    gn_tx_rollback(); error_log('gn house: ' . $e->getMessage()); gn_json(['error' => 'server'], 500);
}
$out = ['ok' => true, 'house' => gh_mine($uid), 'inv' => gh_inv($uid), 'coins' => gp_wallet($uid)['coins']];
if ($msg) $out['msg'] = $msg;
if ($tell) { $row = gh_row($tell); $d = gh_data($row); $out['d'] = $d; gh_tell($tell, $d, mb_substr((string)($u['name'] ?? '?'), 0, 24), $tellOwn); }
gn_json($out);
