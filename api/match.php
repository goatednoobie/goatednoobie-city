<?php
// 3v3 matches on the fenced pitch: 5 GNCOINS to play. The winning team gets their 5 back plus 5 from
// the losers (10 each). A draw, or a match that never started, gives everyone their 5 back.
// The live server runs the game; this file only moves coins and asks the live server how a ticket ended.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';

const MT_FEE = 5;
const MT_WIN = 10;

function mt_db(): PDO {
    static $ready = false; $db = gp_db();
    if ($ready) return $db;
    $txt = gn_is_mysql() ? 'VARCHAR(64)' : 'TEXT';
    $db->exec("CREATE TABLE IF NOT EXISTS mt_tickets (tk $txt PRIMARY KEY, uid INT NOT NULL, status $txt NOT NULL, payout INT NOT NULL DEFAULT 0, created INT NOT NULL, settled INT NOT NULL DEFAULT 0)");
    $ready = true; return $db;
}
function mt_live(string $path, ?array $body = null): ?array {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init('http://127.0.0.1:8787' . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 400, CURLOPT_TIMEOUT_MS => 1200];
    if ($body !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json']];
    curl_setopt_array($ch, $o); $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($r === false || $code !== 200) return null;
    $j = json_decode((string)$r, true); return is_array($j) ? $j : null;
}
// look at this person's open tickets and pay out the ones that have ended
function mt_settle(int $uid): array {
    $db = mt_db(); $now = time(); $got = [];
    $q = $db->prepare("SELECT tk, created FROM mt_tickets WHERE uid=? AND status='open'"); $q->execute([$uid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $r = mt_live('/_mres?tk=' . $t['tk']);
        if ($r === null) continue;                                   // live server unreachable: try later
        $st = $r['st'] ?? 'unknown'; $res = null;
        if ($st === 'done') $res = $r['r'] ?? 'draw';
        elseif ($st === 'refund' || ($st === 'unknown' && $now - (int)$t['created'] > 120)) $res = 'refund';
        if ($res === null) continue;
        $pay = $res === 'win' ? MT_WIN : ($res === 'loss' ? 0 : MT_FEE);
        $db->beginTransaction();
        $u = $db->prepare("UPDATE mt_tickets SET status=?, payout=?, settled=? WHERE tk=? AND status='open'"); $u->execute([$res, $pay, $now, $t['tk']]);
        if ($u->rowCount() > 0 && $pay > 0) gp_add($uid, $pay, $res === 'win' ? '3v3 win' : ($res === 'draw' ? '3v3 draw (fee back)' : '3v3 fee back'), false);
        $db->commit();
        if ($u->rowCount() > 0) $got[] = ['r' => $res, 'pay' => $pay];
    }
    return $got;
}
function mt_state(array $u, array $got = []): array {
    $q = mt_db()->prepare("SELECT tk FROM mt_tickets WHERE uid=? AND status='open' ORDER BY created DESC LIMIT 1"); $q->execute([$u['id']]);
    $tk = $q->fetchColumn();
    return ['ok' => true, 'fee' => MT_FEE, 'win' => MT_WIN, 'tk' => $tk ?: null, 'coins' => gp_wallet($u['id'])['coins'], 'settled' => $got];
}

$u = gn_user();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if (!$u) gn_json(['ok' => true, 'guest' => true, 'fee' => MT_FEE, 'win' => MT_WIN]);
    gn_json(mt_state($u, mt_settle($u['id'])));
}
$b = gn_require_post();
if (!$u) gn_json(['error' => 'signed_out'], 401);
$uid = $u['id']; $a = (string)($b['a'] ?? ''); $msg = null;
try {
    $got = mt_settle($uid); $db = mt_db();
    if ($a === 'join') {
        $q = $db->prepare("SELECT COUNT(*) FROM mt_tickets WHERE uid=? AND status='open'"); $q->execute([$uid]);
        if ((int)$q->fetchColumn() > 0) $msg = 'already';
        elseif (gp_wallet($uid)['coins'] < MT_FEE) $msg = 'coins';
        else {
            $tk = bin2hex(random_bytes(16));
            $db->beginTransaction();
            gp_add($uid, -MT_FEE, '3v3 match fee');
            $db->prepare("INSERT INTO mt_tickets (tk, uid, status, created) VALUES (?,?,?,?)")->execute([$tk, $uid, 'open', time()]);
            $db->commit();
            $r = mt_live('/_mjoin', ['tk' => $tk, 'uid' => $uid, 'name' => $u['name']]);
            if (!$r || empty($r['ok'])) {   // live server down: give the coins straight back
                $db->beginTransaction();
                $db->prepare("UPDATE mt_tickets SET status='refund', payout=?, settled=? WHERE tk=?")->execute([MT_FEE, time(), $tk]);
                gp_add($uid, MT_FEE, '3v3 fee back', false); $db->commit(); $msg = 'offline';
            }
        }
    } elseif ($a === 'leave') {
        $q = $db->prepare("SELECT tk FROM mt_tickets WHERE uid=? AND status='open'"); $q->execute([$uid]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $tk) {
            $r = mt_live('/_mleave', ['tk' => $tk]);
            if ($r && !empty($r['ok'])) { $got = array_merge($got, mt_settle($uid)); $still = $db->prepare("SELECT status FROM mt_tickets WHERE tk=?"); $still->execute([$tk]);
                if ($still->fetchColumn() === 'open') { $db->beginTransaction(); $u2 = $db->prepare("UPDATE mt_tickets SET status='refund', payout=?, settled=? WHERE tk=? AND status='open'"); $u2->execute([MT_FEE, time(), $tk]); if ($u2->rowCount()) gp_add($uid, MT_FEE, '3v3 fee back', false); $db->commit(); } }
            else $msg = 'playing';
        }
    } else $msg = 'unknown';
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('gn match: ' . $e->getMessage()); gn_json(['error' => 'server'], 500);
}
$out = mt_state($u, $got ?? []); if ($msg) $out['msg'] = $msg;
gn_json($out);
