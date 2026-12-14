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
$uid = $u['id']; $c = gp_cat(); $a = (string)($b['a'] ?? ''); $got = 0; $msg = null; $spin = null; $t = (string)($b['type'] ?? '');
// Rate limit: at most 90 GNPASS writes a minute per account.
if (!gp_rate($uid, 'rq', 90)) gn_json(['error' => 'slow_down'], 429);
// Slow look-ups at the live server happen before the transaction, so the write lock is held briefly.
$laps = [];
if ($a === 'event' && $t === 'lap') {
    for ($k = 0; $k < 6; $k++) {           // the live server may need a moment to see the finish line
        $j = gn_live('/_alaps?uid=' . $uid . '&since=' . ((time() - 900) * 1000));
        $laps = array_values(array_filter($j['laps'] ?? [], fn($l) => is_array($l) && (int)($l['ms'] ?? 0) >= 3500));
        $q = gp_db()->prepare('SELECT k FROM gp_once WHERE uid=? AND k LIKE ?'); $q->execute([$uid, 'lap:%']); $paid = array_flip($q->fetchAll(PDO::FETCH_COLUMN));
        $laps = array_values(array_filter($laps, fn($l) => !isset($paid['lap:' . (int)$l['at']])));
        if ($laps || $j === null) break; usleep(300000);
    }
}
// GN Kitchen: shifts the live server saw this account play (the browser's score is never used)
$kit = [];
if ($a === 'event' && $t === 'kitchen') { $j = gn_live('/_akit?uid=' . $uid . '&since=' . ((time() - 3600) * 1000)); $kit = array_values(array_filter($j['kit'] ?? [], fn($k) => is_array($k) && isset($k['at'], $k['score'], $k['stars']))); }
$near = null;
if ($a === 'event' && $t === 'egg') { $i = $b['i'] ?? -1; if (is_int($i) && $i >= 0 && $i < count(GP_EGGS)) $near = gp_was_near($uid, GP_EGGS[$i][0], GP_EGGS[$i][1], 4.5, 30); }
if ($a === 'event' && $t === 'visit') { $id = (string)($b['id'] ?? ''); if (isset(GP_DOORS[$id])) $near = gp_was_near($uid, GP_DOORS[$id][0], GP_DOORS[$id][1], 9, 120); elseif (in_array($id, $c['buildings'], true)) $near = (time() * 1000 - (int)(gp_seen($uid)['live'] ?? 0)) < 600000; }
$achOk = ($a === 'event' && $t === 'ach') ? gp_ach_ok($uid, (string)($b['id'] ?? '')) : false;
gh_db();   // tables exist before the transaction (MySQL commits on CREATE TABLE)
try {
    $db = gp_db(); gn_tx_begin(); gp_wallet_lock($uid);
    if ($a === 'event') {
        $E = $c['earn'];
        if ($t === 'lap') {
            // pays only for laps the live server timed itself. The time on the player's screen is used only when it
            // agrees with the server's own timing to within 0.15 s (both time the same crossing), so the board shows what they saw.
            $cms = $b['ms'] ?? 0; $cms = is_int($cms) ? $cms : 0; $near = -1; $nd = 151;
            if ($cms >= 3500) foreach ($laps as $i => $l) { $d = abs((int)$l['ms'] - $cms); if ($d < $nd) { $nd = $d; $near = $i; } }
            foreach ($laps as $i => $l) {
                $ms = $i === $near ? $cms : (int)$l['ms']; if (!gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'lap:' . (int)$l['at'], time()])) continue;
                gp_count_add($uid, 'vlaps', 'all');
                if (gp_count_add($uid, 'lap', gp_today()) <= $E['lap']['perDay']) $got += gp_earn($uid, $E['lap']['coins'], 'lap');
                $best = gp_count_get($uid, 'vbest_lap', 'all');
                if ($best && $ms < $best && gp_count_add($uid, 'pb', gp_today()) <= $E['pb']['perDay']) { $got += gp_earn($uid, $E['pb']['coins'], 'personal best'); gp_mission_progress($uid, 'pb'); }
                if (!$best || $ms < $best) gp_count_set($uid, 'vbest_lap', 'all', $ms);
                gp_mission_progress($uid, 'lap');
                gn_score_better($uid, 'race', $ms);
            }
            if (!$laps) $msg = 'unverified';
        } elseif ($t === 'tetris' || $t === 'racing') {
            // a score must follow a game start the server saw, and can't be bigger than that much play allows
            $score = $b['score'] ?? 0; $score = is_int($score) ? max(0, min(9999999, $score)) : 0; $el = gp_game_take($t);
            if ($el === null || $el < 5) $msg = 'unverified';
            else {
                $cap = $t === 'tetris' ? 1000 + (int)(150 * $el) : 200 + (int)(40 * $el); $score = min($score, $cap);
                if (gp_count_add($uid, $t, gp_today()) <= $E[$t]['perDay']) $got += gp_earn($uid, min($E[$t]['max'], intdiv($score, $E[$t]['per'])), $t);
                gp_mission_progress($uid, $t);
                gn_score_better($uid, $t, $score);
            }
        } elseif ($t === 'kitchen') {
            $K = $E['kitchen'] ?? ['coins' => [5, 15, 30, 50], 'perDay' => 8];
            foreach ($kit as $k) {
                if (!gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'kit:' . (int)$k['at'], time()])) continue;
                $stars = max(0, min(3, (int)$k['stars'])); if ((int)$k['score'] <= 0) continue;   // nothing served, nothing paid
                if (gp_count_add($uid, 'snack', gp_today()) <= (int)$K['perDay']) $got += gp_earn($uid, (int)$K['coins'][$stars], 'GN Kitchen shift (' . $stars . '★)');
                $days = gp_count_add($uid, 'snack_days', 'all'); gp_mission_progress($uid, 'snack'); gn_score_better($uid, 'snack', $days);
            }
            if (!$kit) $msg = 'unverified';
        } elseif ($t === 'snack') {
            $el = gp_game_take('snack');
            if ($el === null || $el < 30 || $el > 10800) $msg = 'unverified';
            else {
                $days = gp_count_add($uid, 'snack_days', 'all');
                if (gp_count_add($uid, 'snack', gp_today()) <= $E['snack']['perDay']) $got += gp_earn($uid, $E['snack']['coins'], 'snack shop day');
                gp_mission_progress($uid, 'snack');
                gn_score_better($uid, 'snack', $days + 1);
            }
        } elseif ($t === 'dish') {
            $msg = 'use_dish_api';     // the dish game is scored by /api/dish.php now
        } elseif ($t === 'egg') {
            $i = $b['i'] ?? -1;
            if (!$near) $msg = 'unverified';
            elseif (gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'egg:' . $i, time()])) $got += gp_earn($uid, $E['egg']['coins'], 'golden tagine');
        } elseif ($t === 'ach') {
            $id = (string)($b['id'] ?? '');
            if (!in_array($id, $c['achievements'], true)) $msg = 'unknown';
            elseif (!$achOk) $msg = 'unverified';
            elseif (gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'ach:' . $id, time()])) $got += gp_earn($uid, $E['ach']['coins'], 'trophy: ' . $id);
        } elseif ($t === 'visit') {
            $id = (string)($b['id'] ?? '');
            if (!in_array($id, $c['buildings'], true)) $msg = 'unknown';
            elseif (!$near) $msg = 'unverified';
            elseif (gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'visit:' . $id, time()])) $got += gp_earn($uid, $E['visit']['coins'], 'first visit: ' . $id);
        } elseif ($t === 'gstart') {
            $g = (string)($b['g'] ?? ''); if (in_array($g, ['tetris', 'racing', 'snack'], true)) gp_game_start($g); else $msg = 'unknown';
        } else $msg = 'unknown';
    } elseif ($a === 'claim') {
        $n = $b['tier'] ?? 0; $n = is_int($n) ? $n : 0; $w = gp_wallet($uid);
        if ($n < 1 || $n > count($c['tiers']) || intdiv($w['xp'], (int)$c['xpPerTier']) < $n) $msg = 'locked';
        elseif (!gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'tier:' . $n, time()])) $msg = 'claimed';
        else { $r = $c['tiers'][$n - 1]; if (!empty($r['coins'])) gp_add($uid, (int)$r['coins'], 'pass tier ' . $n, false); if (!empty($r['item'])) { if (($c['items'][$r['item']]['slot'] ?? '') === 'furn') { gh_furn_add($uid, $r['item']); gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'tf:' . $n, time()]); } else gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [$uid, $r['item'], time()]); } }
    } elseif ($a === 'spin') {
        $spin = gp_wheel_spin($uid); if (!$spin) $msg = 'spun';
    } elseif ($a === 'buy') {
        $id = (string)($b['item'] ?? ''); $it = $c['items'][$id] ?? null;
        if (!$it || !is_int($it['price'] ?? null) || $it['price'] <= 0) $msg = 'not_for_sale';
        elseif (in_array($id, gp_owned($uid), true)) $msg = 'owned';
        elseif (!gp_spend($uid, $it['price'], 'bought: ' . $id)) $msg = 'poor';
        else gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [$uid, $id, time()]);
    } elseif ($a === 'equip') {
        $want = is_array($b['loadout'] ?? null) ? $b['loadout'] : []; $own = array_flip(gp_owned($uid)); $cur = gp_loadout($uid);
        foreach ($c['defaults'] as $slot => $def) { $v = (string)($want[$slot] ?? $cur[$slot]); if (isset($own[$v]) && ($c['items'][$v]['slot'] ?? '') === $slot) $cur[$slot] = $v; }
        $db->prepare('UPDATE gp_wallet SET loadout=? WHERE uid=?')->execute([json_encode($cur), $uid]);
    } elseif ($a === 'idea') {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($b['text'] ?? ''))));
        if (mb_strlen($text) < 10) $msg = 'short';
        elseif (gp_count_add($uid, 'idea', gp_today()) > 3) $msg = 'limit';
        else $db->prepare('INSERT INTO gp_ideas (uid, text, status, at) VALUES (?,?,?,?)')->execute([$uid, mb_substr($text, 0, 600), 'pending', time()]);
    } elseif ($a === 'review') {
        if (!gp_is_mod($u)) { gn_tx_rollback(); gn_json(['error' => 'forbidden'], 403); }
        $id = $b['id'] ?? 0; $id = is_int($id) ? $id : 0; $ok = !empty($b['approve']); $reward = $ok ? max(10, min(1000, (int)($b['reward'] ?? 100))) : 0;
        $q = $db->prepare('SELECT uid, status FROM gp_ideas WHERE id=?'); $q->execute([$id]); $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'pending') $msg = 'gone';
        else {
            $st = $db->prepare('UPDATE gp_ideas SET status=?, reward=?, note=?, reviewed=?, reviewer=? WHERE id=? AND status=?');
            $st->execute([$ok ? 'approved' : 'declined', $reward, mb_substr(trim((string)($b['note'] ?? '')), 0, 200), time(), $uid, $id, 'pending']);
            if ($ok && $st->rowCount() > 0) gp_add((int)$row['uid'], $reward, 'idea approved');
        }
    } elseif ($a === 'grant') {
        // broadcaster only: top up their own wallet for testing (no pass XP)
        if (gp_role($u) !== 'broadcaster') { gn_tx_rollback(); gn_json(['error' => 'forbidden'], 403); }
        gp_add($uid, max(1, min(5000, (int)($b['amount'] ?? 0))), 'mod test coins', false);
    } elseif ($a === 'drop') {
        // broadcaster only: remove an item from their own locker (testing)
        if (gp_role($u) !== 'broadcaster') { gn_tx_rollback(); gn_json(['error' => 'forbidden'], 403); }
        $db->prepare('DELETE FROM gp_owned WHERE uid=? AND item=?')->execute([$uid, (string)($b['item'] ?? '')]);
    } else $msg = 'unknown';
    gn_tx_commit();
} catch (Throwable $e) {
    gn_tx_rollback();
    error_log('gn gnpass: ' . $e->getMessage()); gn_json(['error' => 'server'], 500);
}
if ($a === 'equip' || $a === 'drop') gp_tell_look($uid);
$out = gp_state($u); $out['got'] = $got; if ($msg) $out['msg'] = $msg; if (!empty($spin)) { if ($spin['prize'] === 'skin') { $spin['news'] = gp_news_put(['type' => 'jackpot', 'name' => mb_substr((string)$u['name'], 0, 24)]);
    // the bot announces the jackpot in the Kick chat (Kick players get an @mention)
    try { require_once __DIR__ . '/_kickbot.php'; $nm = mb_substr((string)$u['name'], 0, 24); $who = ($u['provider'] ?? '') === 'kick' ? '@' . $nm : $nm;
        kb_say("🎰 JACKPOT! $who just won the exclusive Jackpot skin on the Lucky Wheel 🐐👑 Free spin every day at goatednoobie.live"); } catch (Throwable $t) { error_log('jackpot chat: ' . $t->getMessage()); } } $out['spin'] = $spin; }
gn_json($out);
