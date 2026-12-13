<?php
// GNPASS shared functions: GNCOINS wallet (GNBANK), pass tiers, shop, locker, missions and ideas.
// The server decides every coin. Visitors only report what they did; daily caps keep it fair.
declare(strict_types=1);
require_once __DIR__ . '/_lib.php';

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
// MySQL: lock this player's balance row for the rest of the transaction (SQLite is already locked by BEGIN IMMEDIATE)
function gp_wallet_lock(int $uid): void { gp_wallet($uid); if (gn_is_mysql()) { $q = gp_db()->prepare('SELECT coins FROM gp_wallet WHERE uid=? FOR UPDATE'); $q->execute([$uid]); } }
// take coins only if the player has them, in one statement: never goes below zero, even with parallel requests
function gp_spend(int $uid, int $amount, string $reason): bool {
    if ($amount <= 0) return true; $db = gp_db(); gp_wallet($uid);
    $st = $db->prepare('UPDATE gp_wallet SET coins=coins-?, spent=spent+?, updated=? WHERE uid=? AND coins>=?'); $st->execute([$amount, $amount, time(), $uid, $amount]);
    if ($st->rowCount() < 1) return false;
    $db->prepare('INSERT INTO gp_ledger (uid, amount, reason, at) VALUES (?,?,?,?)')->execute([$uid, -$amount, substr($reason, 0, 120), time()]);
    return true;
}
// add (or take, negative) coins; earning also gives pass XP
function gp_add(int $uid, int $amount, string $reason, bool $xp = true): void {
    if ($amount === 0) return; $db = gp_db(); gp_wallet($uid);
    if ($amount > 0) $db->prepare('UPDATE gp_wallet SET coins=coins+?, earned=earned+?, xp=xp+?, updated=? WHERE uid=?')->execute([$amount, $amount, $xp ? $amount * gp_xp_mult($uid) : 0, time(), $uid]);
    else $db->prepare('UPDATE gp_wallet SET coins=coins+?, spent=spent-?, updated=? WHERE uid=?')->execute([$amount, $amount, time(), $uid]);
    $db->prepare('INSERT INTO gp_ledger (uid, amount, reason, at) VALUES (?,?,?,?)')->execute([$uid, $amount, substr($reason, 0, 120), time()]);
}
function gp_today(): string { return gmdate('Y-m-d'); }
// ---------- Lucky Wheel: one free spin a day per account (the day turns at midnight in Morocco) ----------
// The order is the order of the slices on the wheel; w = weight (out of 100).
const GP_WHEEL = [['id' => 'c50', 'w' => 26], ['id' => 'xp2', 'w' => 15], ['id' => 'c100', 'w' => 20], ['id' => 'outfit', 'w' => 10],
    ['id' => 'c250', 'w' => 9], ['id' => 'tier', 'w' => 12], ['id' => 'c500', 'w' => 5], ['id' => 'skin', 'w' => 3]];
const GP_WHEEL_SKIN = 'skin_lucky', GP_XP2_SECS = 1800;
// city-wide news (e.g. someone won the Jackpot skin): last few events in a small file, pages poll api/news.php
function gp_news_file(): string { $d = gn_data_dir(); if (!is_dir($d)) @mkdir($d, 0770, true); return $d . '/news.json'; }
function gp_news_put(array $n): string {
    $f = gp_news_file(); $fh = fopen($f, 'c+'); if (!$fh) return ''; flock($fh, LOCK_EX);
    $all = json_decode((string)stream_get_contents($fh), true); if (!is_array($all)) $all = [];
    $n['id'] = bin2hex(random_bytes(6)); $n['at'] = time(); $all[] = $n; $all = array_slice(array_values(array_filter($all, fn($e) => ($e['at'] ?? 0) > time() - 3600)), -10);
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($all)); fflush($fh); flock($fh, LOCK_UN); fclose($fh); @chmod($f, 0640); return $n['id'];
}
function gp_wheel_tz(): DateTimeZone { return new DateTimeZone('Africa/Casablanca'); }
function gp_wheel_day(): string { return (new DateTime('now', gp_wheel_tz()))->format('Y-m-d'); }
function gp_wheel_next(): int { $d = new DateTime('tomorrow', gp_wheel_tz()); return $d->getTimestamp(); }
function gp_wheel_table(): void { static $done = false; if ($done) return; $done = true;
    gp_db()->exec('CREATE TABLE IF NOT EXISTS gp_wheel (uid INT NOT NULL, day VARCHAR(10) NOT NULL, seg INT NOT NULL, prize VARCHAR(16) NOT NULL, item VARCHAR(40) NOT NULL, amount INT NOT NULL, at INT NOT NULL, PRIMARY KEY (uid, day))'); }
// double XP: "until" timestamp kept in gp_count (k=xp2, period=boost)
function gp_xp_until(int $uid): int { return gp_count_get($uid, 'xp2', 'boost'); }
function gp_xp_mult(int $uid): int { static $m = []; if (!isset($m[$uid])) $m[$uid] = gp_xp_until($uid) > time() ? 2 : 1; return $m[$uid]; }
function gp_wheel_state(int $uid): array {
    gp_wheel_table(); $q = gp_db()->prepare('SELECT seg, prize, item, amount, at FROM gp_wheel WHERE uid=? AND day=?'); $q->execute([$uid, gp_wheel_day()]); $r = $q->fetch(PDO::FETCH_ASSOC);
    return ['spun' => (bool)$r, 'last' => $r ? ['seg' => (int)$r['seg'], 'prize' => $r['prize'], 'item' => $r['item'], 'amount' => (int)$r['amount']] : null, 'next' => gp_wheel_next(), 'xp2' => max(0, gp_xp_until($uid))];
}
// called inside the GNPASS transaction; returns the result or null when today's spin is already used
function gp_wheel_spin(int $uid): ?array {
    gp_wheel_table(); $day = gp_wheel_day();
    $q = gp_db()->prepare('SELECT 1 FROM gp_wheel WHERE uid=? AND day=?'); $q->execute([$uid, $day]); if ($q->fetchColumn()) return null;
    $tot = array_sum(array_column(GP_WHEEL, 'w')); $r = random_int(1, $tot); $seg = 0;
    foreach (GP_WHEEL as $i => $s) { $r -= $s['w']; if ($r <= 0) { $seg = $i; break; } }
    $prize = GP_WHEEL[$seg]['id']; $item = ''; $amount = 0; $c = gp_cat(); $own = array_flip(gp_owned($uid));
    if ($prize === 'skin' && isset($own[GP_WHEEL_SKIN])) { $prize = 'c500'; $seg = array_search('c500', array_column(GP_WHEEL, 'id'), true); }   // already has it: the jackpot instead
    if ($prize === 'outfit') {
        $pool = []; foreach ($c['items'] as $id => $it) if (in_array($it['slot'] ?? '', ['top', 'bottom', 'shoes', 'hat', 'back'], true) && empty($it['award']) && ($it['price'] ?? null) !== 0 && !isset($own[$id])) $pool[] = $id;
        if ($pool) $item = $pool[random_int(0, count($pool) - 1)]; else { $prize = 'c250'; $seg = array_search('c250', array_column(GP_WHEEL, 'id'), true); }
    }
    if (!gp_ignore_insert('gp_wheel', ['uid', 'day', 'seg', 'prize', 'item', 'amount', 'at'], [$uid, $day, $seg, $prize, '', 0, time()])) return null;   // a parallel spin got there first
    if ($prize[0] === 'c') { $amount = (int)substr($prize, 1); gp_add($uid, $amount, 'lucky wheel'); }
    elseif ($prize === 'xp2') { $until = max(time(), gp_xp_until($uid)) + GP_XP2_SECS; gp_count_set($uid, 'xp2', 'boost', $until); $amount = $until; }
    elseif ($prize === 'tier') { $amount = (int)$c['xpPerTier']; gp_db()->prepare('UPDATE gp_wallet SET xp=xp+?, updated=? WHERE uid=?')->execute([$amount, time(), $uid]); }
    elseif ($prize === 'outfit') gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [$uid, $item, time()]);
    elseif ($prize === 'skin') { $item = GP_WHEEL_SKIN; gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [$uid, $item, time()]); }
    gp_db()->prepare('UPDATE gp_wheel SET seg=?, prize=?, item=?, amount=? WHERE uid=? AND day=?')->execute([$seg, $prize, $item, $amount, $uid, $day]);
    return ['seg' => $seg, 'prize' => $prize, 'item' => $item, 'amount' => $amount];
}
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
// Roles: admins come from gn-config.php ('admins', default the streamer's Kick account) and can
// name moderators in the game; 'mods' in the config are moderators too.
// roles the broadcaster asked for, applied once (after that they can be changed in the Moderation panel)
const GP_SEED_ROLES = [['kick', 'blarje', 'mod'], ['kick', 'goatednoobiebot', 'mod']];
function gp_roles_table(): void {
    static $done = false; if ($done) return; $done = true;
    $db = gp_db(); $db->exec('CREATE TABLE IF NOT EXISTS roles (uid INT PRIMARY KEY, role ' . (gn_is_mysql() ? 'VARCHAR(16)' : 'TEXT') . ' NOT NULL, by_uid INT NOT NULL, at INT NOT NULL)');
    foreach (GP_SEED_ROLES as [$prov, $name, $role]) {
        $q = $db->prepare('SELECT id FROM users WHERE provider=? AND LOWER(name)=?'); $q->execute([$prov, $name]); $id = (int)$q->fetchColumn();
        if ($id && gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [0, 'seedrole:' . $prov . ':' . $name, time()])) gp_ignore_insert('roles', ['uid', 'role', 'by_uid', 'at'], [$id, $role, 0, time()]);
    }
}
function gp_cfg_has(string $key, array $def, array $u): bool {
    foreach ((gn_config()[$key] ?? $def) as $m) { $m = strtolower((string)$m); if ($m === (string)$u['id'] || $m === strtolower($u['provider'] . ':' . $u['name'])) return true; }
    return false;
}
// Roles, highest first: broadcaster (the streamer's Kick account, from gn-config 'broadcaster'),
// admin, mod. The broadcaster names admins and mods; admins name mods; mods name nobody.
const GP_RANK = ['' => 0, 'mod' => 1, 'admin' => 2, 'broadcaster' => 3];
function gp_role(?array $u): string {
    if (!$u) return '';
    if (gp_cfg_has('broadcaster', ['kick:goatednoobie'], $u)) return 'broadcaster';
    if (gp_cfg_has('admins', [], $u)) return 'admin';
    if (gp_cfg_has('mods', [], $u)) return 'mod';
    gp_roles_table(); $q = gp_db()->prepare('SELECT role FROM roles WHERE uid=?'); $q->execute([$u['id']]); $r = $q->fetchColumn();
    return in_array($r, ['admin', 'mod'], true) ? $r : '';
}
// owner tools (Hard refresh, Sub test in the Moderation panel): only this Kick account
const GP_DEV = [['kick', 'blarje']];
function gp_is_dev(?array $u): bool {
    if (!$u) return false; $hit = false;
    foreach (GP_DEV as [$p, $n]) if (strtolower((string)$u['provider']) === $p && strtolower((string)$u['name']) === $n) $hit = true;
    if (!$hit) return false;
    // pinned to the account that first used it: if the name is ever renamed and taken by someone else, they get nothing
    $f = gn_data_dir() . '/owner.json'; $o = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    if (is_array($o) && !empty($o['uid'])) return (int)$o['uid'] === (int)$u['id'];
    @file_put_contents($f, json_encode(['uid' => (int)$u['id'], 'at' => time()]), LOCK_EX); @chmod($f, 0600);
    return true;
}
function gp_rank(string $r): int { return GP_RANK[$r] ?? 0; }
function gp_is_mod(?array $u): bool { return gp_role($u) !== ''; }
function gp_is_admin(?array $u): bool { return gp_rank(gp_role($u)) >= 2; }
// server mutes for voice chat
function gp_mutes_table(): void { gp_db()->exec('CREATE TABLE IF NOT EXISTS voice_mutes (uid INT PRIMARY KEY, until INT NOT NULL, by_uid INT NOT NULL, at INT NOT NULL)'); }
function gp_muted_until(int $uid): int { gp_mutes_table(); $q = gp_db()->prepare('SELECT until FROM voice_mutes WHERE uid=?'); $q->execute([$uid]); $t = (int)$q->fetchColumn(); return $t > time() ? $t : 0; }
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
        'missions' => $miss, 'wheel' => gp_wheel_state($uid), 'today' => gp_count_get($uid, 'earned', gp_today()), 'cap' => (int)$c['dailyCap'], 'ideas' => $q->fetchAll(PDO::FETCH_ASSOC), 'mod' => gp_is_mod($u), 'role' => gp_role($u), 'tools' => gp_is_dev($u)];
}


// ---------- what the server can check for itself ----------
// Golden tagine spots and building doors, copied from the game's map (x, z).
const GP_EGGS = [[-30, -15], [-27, -31], [52, -32], [30, 8], [-47.84, 43.82], [66, -12], [-70, -10], [0, -62], [20, 55], [-45, -45]];
const GP_DOORS = ['race' => [34.08, -37.67], 'crusty' => [-2.9, 24.5], 'panda' => [24.5, -2.3], 'jamila' => [-3.4, -23.2], 'hanout' => [39.18, 41.72],
    'yt' => [20, 32.4], 'tt' => [-26, 26.6], 'live' => [32.4, -21], 'insta' => [5.45, -5.45], 'rate' => [-5.45, 5.45], 'snack' => [8.83, -12.61]];
// was this player (live connection tied to their account) within r metres of (x, z) in the last few seconds?
function gp_was_near(int $uid, float $x, float $z, float $r, int $secs): bool {
    $j = gn_live('/_anear?uid=' . $uid . '&x=' . $x . '&z=' . $z . '&r=' . $r . '&s=' . $secs);
    return is_array($j) && !empty($j['near']);
}
function gp_seen(int $uid): array { return gn_live('/_aseen?uid=' . $uid) ?? ['live' => 0, 'veh' => [], 'sea' => 0, 'laps' => 0]; }
// an achievement only pays when the server saw it happen; the rest stay trophies without coins
function gp_ach_ok(int $uid, string $id): bool {
    $once = function (string $k) use ($uid) { $q = gp_db()->prepare('SELECT 1 FROM gp_once WHERE uid=? AND k=?'); $q->execute([$uid, $k]); return (bool)$q->fetchColumn(); };
    switch ($id) {
        case 'lid': return !empty(gp_seen($uid)['live']);
        case 'ride': foreach (gp_seen($uid)['veh'] ?? [] as $v) if ($v === 'bike' || str_starts_with((string)$v, 'kar')) return true; return false;
        case 'drive': foreach (gp_seen($uid)['veh'] ?? [] as $v) if ($v !== 'bike' && !str_starts_with((string)$v, 'kar')) return true; return false;
        case 'sea': return !empty(gp_seen($uid)['sea']);
        case 'lap': return gp_count_get($uid, 'vlaps', 'all') > 0;
        case 'eggs': for ($i = 0; $i < 10; $i++) if (!$once('egg:' . $i)) return false; return true;
        case 'socials': foreach (['insta', 'yt', 'tt', 'live'] as $b) if (!$once('visit:' . $b)) return false; return true;
        case 'critic': return $once('critic_ok');
        default: return false;   // air, crash, boom, goat, night, chef: nothing the server can observe
    }
}
// a brick game or snack day starts: remember when, on the server
function gp_game_start(string $g): void { gn_session(); $_SESSION['gs'][$g] = microtime(true); }
function gp_game_take(string $g): ?float { gn_session(); $t = $_SESSION['gs'][$g] ?? null; unset($_SESSION['gs'][$g]); return is_numeric($t) ? microtime(true) - (float)$t : null; }
function gp_tell_look(int $uid): void { gn_live('/_alook', ['uid' => $uid, 'look' => gp_loadout($uid)]); }
// per-minute rate limit for an account; old minute counters are cleared now and then
// ---------- voice reports: a player reports someone from the voice chat; mods see them in the Moderation panel ----------
const GP_REPORT_WHY = ['insult', 'spam', 'other'];
function gp_reports_table(): void { static $d = false; if ($d) return; $d = true; $auto = gn_is_mysql() ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    gp_db()->exec("CREATE TABLE IF NOT EXISTS voice_reports (id $auto, reporter INT NOT NULL, target INT NOT NULL, tname VARCHAR(64) NOT NULL, why VARCHAR(16) NOT NULL, x INT NOT NULL DEFAULT 0, z INT NOT NULL DEFAULT 0, at INT NOT NULL, done INT NOT NULL DEFAULT 0)"); }
// open reports of the last 2 days, one entry per reported player (most recent first)
function gp_reports_open(): array {
    gp_reports_table(); $q = gp_db()->prepare('SELECT r.target, r.tname, r.why, r.at, u.name AS rname FROM voice_reports r LEFT JOIN users u ON u.id=r.reporter WHERE r.done=0 AND r.at>? ORDER BY r.at DESC LIMIT 300'); $q->execute([time() - 172800]);
    $g = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $t = (int)$r['target'];
        if (!isset($g[$t])) $g[$t] = ['uid' => $t, 'name' => (string)$r['tname'], 'n' => 0, 'why' => [], 'by' => [], 'last' => (int)$r['at']];
        $g[$t]['n']++; $w = (string)$r['why']; $g[$t]['why'][$w] = ($g[$t]['why'][$w] ?? 0) + 1;
        if ($r['rname'] && count($g[$t]['by']) < 4 && !in_array($r['rname'], $g[$t]['by'], true)) $g[$t]['by'][] = (string)$r['rname']; }
    return array_values($g);
}
function gp_reports_close(int $uid): void { gp_reports_table(); gp_db()->prepare('UPDATE voice_reports SET done=1 WHERE target=? AND done=0')->execute([$uid]); }
// one-time fix asked by the broadcaster (2026-12-11): refund Nossair999's last farm plot renewal (1000 GNCOINS) and take that week back
// one time: give the owner (Kick: Blarje) the three super cars to test
function gp_fix_owner_cars(): void {
    try {
        if (!gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [0, 'fix:owner-cars-20261212', time()])) return;
        $q = gp_db()->prepare("SELECT id FROM users WHERE provider='kick' AND LOWER(name)='blarje'"); $q->execute();
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uid) foreach (['car_atlas', 'car_sahara', 'car_viper'] as $it) gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [(int)$uid, $it, time()]);
        error_log('gn fix: owner cars given');
    } catch (Throwable $t) { error_log('gn owner cars failed: ' . $t->getMessage()); }
}
// one time: take the three test super cars back from the owner (Kick: Blarje); an equipped one falls back to "no super car"
function gp_fix_owner_cars_remove(): void {
    try {
        if (!gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [0, 'fix:owner-cars-remove-20261212', time()])) return;
        $q = gp_db()->prepare("SELECT id FROM users WHERE provider='kick' AND LOWER(name)='blarje'"); $q->execute();
        $d = gp_db()->prepare("DELETE FROM gp_owned WHERE uid=? AND item IN ('car_atlas','car_sahara','car_viper')");
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uid) $d->execute([(int)$uid]);
        error_log('gn fix: owner cars removed');
    } catch (Throwable $t) { error_log('gn owner cars remove failed: ' . $t->getMessage()); }
}
// one time: reset the race-track leaderboard (lap times). The old rows are kept in scores_race_bak_20261212.
function gp_fix_race_reset(string $tag = '20261212'): void {
    try {
        if (!preg_match('~^[0-9a-z]{1,16}$~', $tag) || !gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [0, 'fix:reset-race-' . $tag, time()])) return;
        $db = gn_db();
        $db->exec("CREATE TABLE IF NOT EXISTS scores_race_bak_$tag AS SELECT * FROM scores WHERE game='race'");
        $n = $db->exec("DELETE FROM scores WHERE game='race'");
        error_log('gn fix: race leaderboard reset, ' . (int)$n . ' rows moved to scores_race_bak_' . $tag);
        gn_notify_live(['race']);
    } catch (Throwable $t) { error_log('gn race reset failed: ' . $t->getMessage()); }
}
function gp_fix_once(): void {
    try {
        if (!gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [0, 'fix:refund-renew-nossair999', time()])) return;
        $db = gp_db(); $q = $db->prepare('SELECT id FROM users WHERE LOWER(name)=?'); $q->execute(['nossair999']);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uid) { $uid = (int)$uid;
            $l = $db->prepare("SELECT id, amount, reason FROM gp_ledger WHERE uid=? AND reason LIKE 'farm plot % renewed' ORDER BY id DESC LIMIT 1"); $l->execute([$uid]); $r = $l->fetch(PDO::FETCH_ASSOC);
            if (!$r || (int)$r['amount'] >= 0) { error_log('gn fix: no renewal found for uid ' . $uid); continue; }
            $amt = -(int)$r['amount']; $plot = (int)preg_replace('/\D+/', '', explode(' renewed', (string)$r['reason'])[0]);
            $db->prepare('UPDATE gp_wallet SET coins=coins+?, spent=spent-?, updated=? WHERE uid=?')->execute([$amt, $amt, time(), $uid]);
            $db->prepare('INSERT INTO gp_ledger (uid, amount, reason, at) VALUES (?,?,?,?)')->execute([$uid, $amt, 'refund: ' . $r['reason'], time()]);
            if ($plot > 0) $db->prepare('UPDATE fm_plots SET until=until-? WHERE id=? AND uid=? AND until>?')->execute([604800, $plot, $uid, time() + 604800]);
            error_log('gn fix: refunded ' . $amt . ' to uid ' . $uid . ' (plot ' . $plot . ')');
        }
    } catch (Throwable $t) { error_log('gn fix failed: ' . $t->getMessage()); }
}
function gp_rate(int $uid, string $k, int $limit): bool {
    $p = gmdate('YmdHi'); $n = gp_count_add($uid, $k, $p);
    if (random_int(1, 200) === 1) gp_db()->prepare("DELETE FROM gp_count WHERE k IN ('rq','prog','frq') AND period < ?")->execute([gmdate('YmdHi', time() - 600)]);
    return $n <= $limit;
}

// ---------- houses: tables + furniture inventory (shared with the pass, which can give furniture) ----------
function gh_db(): PDO {
    static $ready = false; $db = gp_db(); if ($ready) return $db;
    $txt = gn_is_mysql() ? 'VARCHAR(40)' : 'TEXT';
    $db->exec("CREATE TABLE IF NOT EXISTS gh_house (hid $txt PRIMARY KEY, uid INT NOT NULL, data TEXT, at INT NOT NULL, upd INT NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS gh_furn (uid INT NOT NULL, item $txt NOT NULL, qty INT NOT NULL DEFAULT 0, PRIMARY KEY (uid, item))");
    $ready = true; return $db;
}
function gh_furn_add(int $uid, string $item, int $n = 1): void {
    $db = gh_db(); gp_ignore_insert('gh_furn', ['uid', 'item', 'qty'], [$uid, $item, 0]);
    $db->prepare('UPDATE gh_furn SET qty=qty+? WHERE uid=? AND item=?')->execute([$n, $uid, $item]);
}

