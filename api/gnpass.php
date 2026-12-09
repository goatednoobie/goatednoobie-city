<?php
// GNPASS: GNCOINS wallet (GNBANK), pass tiers, shop, locker, missions and ideas.
// The server decides every coin. Visitors only report what they did; daily caps keep it fair.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';

// ---------------- requests ----------------
$u = gn_user();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    if (!$u) gn_json(['ok' => true, 'guest' => true]);
    if (($_GET['a'] ?? '') === 'review') {
        if (!gp_is_mod($u)) gn_json(['error' => 'forbidden'], 403);
        $q = gp_db()->prepare('SELECT i.id, i.text, i.at, u.name, u.provider FROM gp_ideas i JOIN users u ON u.id=i.uid WHERE i.status=? ORDER BY i.id ASC LIMIT 50'); $q->execute(['pending']);
        gn_json(['ok' => true, 'ideas' => $q->fetchAll(PDO::FETCH_ASSOC)]);
    }
    gn_json(gp_state($u));
}
$b = gn_require_post();
if (!$u) gn_json(['error' => 'signed_out'], 401);
$uid = $u['id']; $c = gp_cat(); $a = (string)($b['a'] ?? ''); $got = 0; $msg = null;
try {
    $db = gp_db(); $db->beginTransaction();
    if ($a === 'event') {
        $t = (string)($b['type'] ?? ''); $E = $c['earn'];
        if ($t === 'lap') {
            $ms = (int)($b['ms'] ?? 0);
            if ($ms >= 7000 && $ms <= 600000) {
                if (gp_count_add($uid, 'lap', gp_today()) <= $E['lap']['perDay']) $got += gp_earn($uid, $E['lap']['coins'], 'lap');
                $best = gp_count_get($uid, 'best_lap', 'all');
                if ($best && $ms < $best && gp_count_add($uid, 'pb', gp_today()) <= $E['pb']['perDay']) { $got += gp_earn($uid, $E['pb']['coins'], 'personal best'); gp_mission_progress($uid, 'pb'); }
                if (!$best || $ms < $best) gp_count_set($uid, 'best_lap', 'all', $ms);
                gp_mission_progress($uid, 'lap');
            }
        } elseif ($t === 'tetris' || $t === 'racing') {
            $score = max(0, min(9999999, (int)($b['score'] ?? 0)));
            if (gp_count_add($uid, $t, gp_today()) <= $E[$t]['perDay']) $got += gp_earn($uid, min($E[$t]['max'], intdiv($score, $E[$t]['per'])), $t);
            gp_mission_progress($uid, $t);
        } elseif ($t === 'dish') {
            if (!empty($b['correct'])) { if (gp_count_add($uid, 'dish', gp_today()) <= $E['dish']['perDay']) $got += gp_earn($uid, $E['dish']['coins'], 'rate the dish'); gp_mission_progress($uid, 'dish'); }
        } elseif ($t === 'snack') {
            if (gp_count_add($uid, 'snack', gp_today()) <= $E['snack']['perDay']) $got += gp_earn($uid, $E['snack']['coins'], 'snack shop day');
            gp_mission_progress($uid, 'snack');
        } elseif ($t === 'egg') {
            $i = (int)($b['i'] ?? -1);
            if ($i >= 0 && $i < 5 && gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'egg:' . $i, time()])) $got += gp_earn($uid, $E['egg']['coins'], 'golden tagine');
        } elseif ($t === 'ach') {
            $id = (string)($b['id'] ?? '');
            if (in_array($id, $c['achievements'], true) && gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'ach:' . $id, time()])) $got += gp_earn($uid, $E['ach']['coins'], 'trophy: ' . $id);
        } elseif ($t === 'visit') {
            $id = (string)($b['id'] ?? '');
            if (in_array($id, $c['buildings'], true) && gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'visit:' . $id, time()])) $got += gp_earn($uid, $E['visit']['coins'], 'first visit: ' . $id);
        }
    } elseif ($a === 'claim') {
        $n = (int)($b['tier'] ?? 0); $w = gp_wallet($uid);
        if ($n < 1 || $n > count($c['tiers']) || intdiv($w['xp'], (int)$c['xpPerTier']) < $n) $msg = 'locked';
        elseif (!gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'tier:' . $n, time()])) $msg = 'claimed';
        else { $r = $c['tiers'][$n - 1]; if (!empty($r['coins'])) gp_add($uid, (int)$r['coins'], 'pass tier ' . $n, false); if (!empty($r['item'])) gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [$uid, $r['item'], time()]); }
    } elseif ($a === 'buy') {
        $id = (string)($b['item'] ?? ''); $it = $c['items'][$id] ?? null; $w = gp_wallet($uid);
        if (!$it || !is_int($it['price'] ?? null) || $it['price'] <= 0) $msg = 'not_for_sale';
        elseif (in_array($id, gp_owned($uid), true)) $msg = 'owned';
        elseif ($w['coins'] < $it['price']) $msg = 'poor';
        else { gp_add($uid, -$it['price'], 'bought: ' . $id); gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [$uid, $id, time()]); }
    } elseif ($a === 'equip') {
        $want = is_array($b['loadout'] ?? null) ? $b['loadout'] : []; $own = array_flip(gp_owned($uid)); $cur = gp_loadout($uid);
        foreach ($c['defaults'] as $slot => $def) { $v = (string)($want[$slot] ?? $cur[$slot]); if (isset($own[$v]) && ($c['items'][$v]['slot'] ?? '') === $slot) $cur[$slot] = $v; }
        gp_wallet($uid); $db->prepare('UPDATE gp_wallet SET loadout=? WHERE uid=?')->execute([json_encode($cur), $uid]);
    } elseif ($a === 'idea') {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($b['text'] ?? ''))));
        if (mb_strlen($text) < 10) $msg = 'short';
        elseif (gp_count_add($uid, 'idea', gp_today()) > 3) $msg = 'limit';
        else $db->prepare('INSERT INTO gp_ideas (uid, text, status, at) VALUES (?,?,?,?)')->execute([$uid, mb_substr($text, 0, 600), 'pending', time()]);
    } elseif ($a === 'review') {
        if (!gp_is_mod($u)) { $db->rollBack(); gn_json(['error' => 'forbidden'], 403); }
        $id = (int)($b['id'] ?? 0); $ok = !empty($b['approve']); $reward = $ok ? max(10, min(1000, (int)($b['reward'] ?? 100))) : 0;
        $q = $db->prepare('SELECT uid, status FROM gp_ideas WHERE id=?'); $q->execute([$id]); $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'pending') $msg = 'gone';
        else {
            $db->prepare('UPDATE gp_ideas SET status=?, reward=?, note=?, reviewed=?, reviewer=? WHERE id=?')->execute([$ok ? 'approved' : 'declined', $reward, mb_substr(trim((string)($b['note'] ?? '')), 0, 200), time(), $uid, $id]);
            if ($ok) gp_add((int)$row['uid'], $reward, 'idea approved');
        }
    } elseif ($a === 'grant') {
        // mods only: top up their own wallet for testing (no pass XP)
        if (!gp_is_mod($u)) { $db->rollBack(); gn_json(['error' => 'forbidden'], 403); }
        gp_add($uid, max(1, min(5000, (int)($b['amount'] ?? 0))), 'mod test coins', false);
    } elseif ($a === 'drop') {
        // mods only: remove an item from their own locker (testing)
        if (!gp_is_mod($u)) { $db->rollBack(); gn_json(['error' => 'forbidden'], 403); }
        $db->prepare('DELETE FROM gp_owned WHERE uid=? AND item=?')->execute([$uid, (string)($b['item'] ?? '')]);
    } else $msg = 'unknown';
    $db->commit();
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('gn gnpass: ' . $e->getMessage()); gn_json(['error' => 'server'], 500);
}
$out = gp_state($u); $out['got'] = $got; if ($msg) $out['msg'] = $msg;
gn_json($out);
