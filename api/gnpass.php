<?php
// GNPASS: GNCOINS wallet (GNBANK), pass tiers, shop, locker, missions and ideas.
// The server decides every coin. Visitors only report what they did; daily caps keep it fair.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

function gp_cat(): array {
    static $c = null;
    if ($c === null) { $c = json_decode((string)@file_get_contents(dirname(__DIR__) . '/gnpass.json'), true) ?: []; }
    return $c;
}
function gp_db(): PDO {
    static $ready = false; $db = gn_db();
    if ($ready) return $db;
    $my = gn_is_mysql(); $auto = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT'; $txt = $my ? 'VARCHAR(190)' : 'TEXT';
    $db->exec("CREATE TABLE IF NOT EXISTS gp_wallet (uid INT PRIMARY KEY, coins INT NOT NULL DEFAULT 0, xp INT NOT NULL DEFAULT 0, earned INT NOT NULL DEFAULT 0, spent INT NOT NULL DEFAULT 0, loadout TEXT, updated INT NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS gp_ledger (id $auto, uid INT NOT NULL, amount INT NOT NULL, reason $txt NOT NULL, at INT NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS gp_owned (uid INT NOT NULL, item $txt NOT NULL, at INT NOT NULL, PRIMARY KEY (uid, item))");
    $db->exec("CREATE TABLE IF NOT EXISTS gp_once (uid INT NOT NULL, k $txt NOT NULL, at INT NOT NULL, PRIMARY KEY (uid, k))");
    $db->exec("CREATE TABLE IF NOT EXISTS gp_count (uid INT NOT NULL, k $txt NOT NULL, period $txt NOT NULL, n INT NOT NULL, PRIMARY KEY (uid, k, period))");
    $db->exec("CREATE TABLE IF NOT EXISTS gp_ideas (id $auto, uid INT NOT NULL, text TEXT NOT NULL, status $txt NOT NULL, reward INT NOT NULL DEFAULT 0, note TEXT, at INT NOT NULL, reviewed INT NOT NULL DEFAULT 0, reviewer INT NOT NULL DEFAULT 0)");
    if (!$my) { $db->exec('CREATE INDEX IF NOT EXISTS gp_ledger_uid ON gp_ledger (uid, id)'); $db->exec('CREATE INDEX IF NOT EXISTS gp_ideas_status ON gp_ideas (status, id)'); }
    $ready = true; return $db;
}
function gp_ignore_insert(string $table, array $cols, array $vals): bool {
    $sql = (gn_is_mysql() ? 'INSERT IGNORE INTO ' : 'INSERT OR IGNORE INTO ') . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $st = gp_db()->prepare($sql); $st->execute($vals); return $st->rowCount() > 0;
}
function gp_wallet(int $uid): array {
    $db = gp_db(); gp_ignore_insert('gp_wallet', ['uid', 'coins', 'xp', 'earned', 'spent', 'loadout', 'updated'], [$uid, 0, 0, 0, 0, '{}', time()]);
    $q = $db->prepare('SELECT coins, xp, earned, spent, loadout FROM gp_wallet WHERE uid=?'); $q->execute([$uid]); $w = $q->fetch(PDO::FETCH_ASSOC);
    return ['coins' => (int)$w['coins'], 'xp' => (int)$w['xp'], 'earned' => (int)$w['earned'], 'spent' => (int)$w['spent'], 'loadout' => json_decode((string)$w['loadout'], true) ?: []];
}
// add (or take, negative) coins; earning also gives pass XP
function gp_add(int $uid, int $amount, string $reason, bool $xp = true): void {
    if ($amount === 0) return; $db = gp_db(); gp_wallet($uid);
    if ($amount > 0) $db->prepare('UPDATE gp_wallet SET coins=coins+?, earned=earned+?, xp=xp+?, updated=? WHERE uid=?')->execute([$amount, $amount, $xp ? $amount : 0, time(), $uid]);
    else $db->prepare('UPDATE gp_wallet SET coins=coins+?, spent=spent-?, updated=? WHERE uid=?')->execute([$amount, $amount, time(), $uid]);
    $db->prepare('INSERT INTO gp_ledger (uid, amount, reason, at) VALUES (?,?,?,?)')->execute([$uid, $amount, substr($reason, 0, 120), time()]);
}
function gp_today(): string { return gmdate('Y-m-d'); }
function gp_week(): string { return gmdate('o-\WW'); }
function gp_count_get(int $uid, string $k, string $p): int { $q = gp_db()->prepare('SELECT n FROM gp_count WHERE uid=? AND k=? AND period=?'); $q->execute([$uid, $k, $p]); return (int)$q->fetchColumn(); }
function gp_count_add(int $uid, string $k, string $p, int $by = 1): int {
    $db = gp_db(); if (!gp_ignore_insert('gp_count', ['uid', 'k', 'period', 'n'], [$uid, $k, $p, $by])) $db->prepare('UPDATE gp_count SET n=n+? WHERE uid=? AND k=? AND period=?')->execute([$by, $uid, $k, $p]);
    return gp_count_get($uid, $k, $p);
}
function gp_count_set(int $uid, string $k, string $p, int $v): void { $db = gp_db(); if (!gp_ignore_insert('gp_count', ['uid', 'k', 'period', 'n'], [$uid, $k, $p, $v])) $db->prepare('UPDATE gp_count SET n=? WHERE uid=? AND k=? AND period=?')->execute([$v, $uid, $k, $p]); }
// today's 3 daily missions and this week's 2 weekly missions (same for everyone, rotate by date)
function gp_missions(): array {
    $c = gp_cat(); $pick = function (array $pool, string $seed, int $n) { usort($pool, fn($a, $b) => strcmp(md5($seed . $a['id']), md5($seed . $b['id']))); return array_slice($pool, 0, $n); };
    return ['daily' => $pick($c['missions']['daily'] ?? [], gp_today(), 3), 'weekly' => $pick($c['missions']['weekly'] ?? [], gp_week(), 2)];
}
function gp_mission_progress(int $uid, string $type): void {
    $m = gp_missions();
    foreach (['daily' => gp_today(), 'weekly' => gp_week()] as $kind => $period) {
        $n = gp_count_add($uid, 'm:' . $type, $period);
        foreach ($m[$kind] as $ms) if ($ms['type'] === $type && $n >= $ms['need'] && gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'mission:' . $period . ':' . $ms['id'], time()])) gp_add($uid, (int)$ms['reward'], 'mission:' . $ms['id']);
    }
}
// coins earned from gameplay today, capped per day
function gp_earn(int $uid, int $coins, string $reason): int {
    $cap = (int)(gp_cat()['dailyCap'] ?? 800); $done = gp_count_get($uid, 'earned', gp_today()); $coins = max(0, min($coins, $cap - $done));
    if ($coins > 0) { gp_count_add($uid, 'earned', gp_today(), $coins); gp_add($uid, $coins, $reason); }
    return $coins;
}
function gp_is_mod(?array $u): bool {
    if (!$u) return false; $mods = gn_config()['mods'] ?? ['kick:goatednoobie'];
    foreach ($mods as $m) { $m = strtolower((string)$m); if ($m === (string)$u['id'] || $m === strtolower($u['provider'] . ':' . $u['name'])) return true; }
    return false;
}
function gp_owned(int $uid): array {
    $c = gp_cat(); $own = [];
    foreach ($c['items'] as $id => $it) if (($it['price'] ?? null) === 0) $own[] = $id;
    $q = gp_db()->prepare('SELECT item FROM gp_owned WHERE uid=?'); $q->execute([$uid]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) if (isset($c['items'][$id])) $own[] = $id;
    return array_values(array_unique($own));
}
function gp_loadout(int $uid, ?array $w = null): array {
    $c = gp_cat(); $w = $w ?? gp_wallet($uid); $own = array_flip(gp_owned($uid)); $out = [];
    foreach ($c['defaults'] as $slot => $def) { $v = $w['loadout'][$slot] ?? $def; $out[$slot] = (isset($own[$v]) && ($c['items'][$v]['slot'] ?? '') === $slot) ? $v : $def; }
    return $out;
}
function gp_state(array $u): array {
    $uid = $u['id']; $c = gp_cat(); $w = gp_wallet($uid); $per = (int)$c['xpPerTier'];
    $q = gp_db()->prepare('SELECT k FROM gp_once WHERE uid=? AND k LIKE ?'); $q->execute([$uid, 'tier:%']); $claimed = array_map(fn($k) => (int)substr($k, 5), $q->fetchAll(PDO::FETCH_COLUMN));
    $q = gp_db()->prepare('SELECT amount, reason, at FROM gp_ledger WHERE uid=? ORDER BY id DESC LIMIT 40'); $q->execute([$uid]); $ledger = $q->fetchAll(PDO::FETCH_ASSOC);
    $m = gp_missions(); $miss = [];
    foreach (['daily' => gp_today(), 'weekly' => gp_week()] as $kind => $period) foreach ($m[$kind] as $ms) {
        $n = gp_count_get($uid, 'm:' . $ms['type'], $period);
        $miss[] = ['id' => $ms['id'], 'kind' => $kind, 't' => $ms['t'], 'need' => $ms['need'], 'have' => min($n, $ms['need']), 'reward' => $ms['reward']];
    }
    $q = gp_db()->prepare('SELECT id, text, status, reward, note, at FROM gp_ideas WHERE uid=? ORDER BY id DESC LIMIT 20'); $q->execute([$uid]);
    return ['ok' => true, 'coins' => $w['coins'], 'xp' => $w['xp'], 'earned' => $w['earned'], 'spent' => $w['spent'], 'tier' => min(count($c['tiers']), intdiv($w['xp'], $per)),
        'claimed' => $claimed, 'owned' => gp_owned($uid), 'loadout' => gp_loadout($uid, $w), 'ledger' => array_map(fn($r) => ['a' => (int)$r['amount'], 'r' => $r['reason'], 't' => (int)$r['at']], $ledger),
        'missions' => $miss, 'today' => gp_count_get($uid, 'earned', gp_today()), 'cap' => (int)$c['dailyCap'], 'ideas' => $q->fetchAll(PDO::FETCH_ASSOC), 'mod' => gp_is_mod($u)];
}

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
