<?php
// GoatedNoobie City: small admin tool for fixing data by hand. Runs only from a shell on the server:
//   php /var/www/gn/site/deploy/gn-admin.php <command> [arguments]
// Commands:
//   find <name>                    list accounts whose name contains <name> (id, provider, name)
//   show <uid>                     scores, coins, eggs, achievements and the last 30 ledger lines
//   set-lap <uid> <ms>             set the race best to <ms> (0 removes it from the board)
//   set-score <uid> <game> <value> set any board value (race, tetris, racing, dish, snack; 0 removes it)
//   clean-ach <uid>                remove achievement ids that are not in gnpass.json
//   set-eggs <uid> <i,i,...>       set the golden tagines found (indexes 0-4), e.g. set-eggs 12 2,4
//   reverse <ledger id> [...]      undo ledger lines: adds the opposite amount and notes it
// Every change is printed. Nothing runs from the web.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../api/_gp.php';

$cmd = $argv[1] ?? ''; $db = gp_db();
function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, $s . PHP_EOL); exit(1); }
function uid_arg(string $v): int { if (!ctype_digit($v)) fail('uid must be a number'); $q = gn_db()->prepare('SELECT id FROM users WHERE id=?'); $q->execute([(int)$v]); if (!$q->fetchColumn()) fail('no user ' . $v); return (int)$v; }
function set_score(int $uid, string $game, int $v): void {
    if (!isset(GN_GAMES[$game])) fail('game must be one of: ' . implode(', ', array_keys(GN_GAMES)));
    $db = gn_db();
    if ($v <= 0) $db->prepare('DELETE FROM scores WHERE uid=? AND game=?')->execute([$uid, $game]);
    else {
        $up = gn_is_mysql() ? 'INSERT INTO scores (uid, game, value, at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value), at=VALUES(at)'
                            : 'INSERT INTO scores (uid, game, value, at) VALUES (?,?,?,?) ON CONFLICT(uid, game) DO UPDATE SET value=excluded.value, at=excluded.at';
        $db->prepare($up)->execute([$uid, $game, $v, time()]);
    }
    if ($game === 'race') { if ($v > 0) gp_count_set($uid, 'vbest_lap', 'all', $v); else $db->prepare("DELETE FROM gp_count WHERE uid=? AND k IN ('vbest_lap','best_lap')")->execute([$uid]); }
    $p = gn_load_progress($uid); if ($game === 'race') $p['lap'] = max(0, $v); if ($game === 'dish') $p['dish'] = max(0, $v);
    if ($game === 'tetris') $p['brick'][0] = max(0, $v); if ($game === 'racing') $p['brick'][1] = max(0, $v); gn_save_progress($uid, $p);
    gn_notify_live([$game]);
    out("user $uid: $game = " . ($v > 0 ? $v : 'removed'));
}

switch ($cmd) {
    case 'find':
        $q = $db->prepare('SELECT id, provider, name FROM users WHERE LOWER(name) LIKE ? ORDER BY id LIMIT 50'); $q->execute(['%' . strtolower($argv[2] ?? '') . '%']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) out($r['id'] . "\t" . $r['provider'] . "\t" . $r['name']);
        break;
    case 'show':
        $uid = uid_arg($argv[2] ?? '');
        $q = $db->prepare('SELECT game, value FROM scores WHERE uid=?'); $q->execute([$uid]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) out('score ' . $r['game'] . ' = ' . $r['value']);
        $w = gp_wallet($uid); out('coins ' . $w['coins'] . ', xp ' . $w['xp']);
        $p = gn_load_progress($uid); out('eggs ' . json_encode($p['eggs']) . ', achievements ' . json_encode(array_keys((array)$p['ach'])));
        $q = $db->prepare('SELECT id, amount, reason, at FROM gp_ledger WHERE uid=? ORDER BY id DESC LIMIT 30'); $q->execute([$uid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) out('ledger #' . $r['id'] . "\t" . gmdate('Y-m-d H:i', (int)$r['at']) . "\t" . $r['amount'] . "\t" . $r['reason']);
        break;
    case 'set-lap':
        set_score(uid_arg($argv[2] ?? ''), 'race', (int)($argv[3] ?? -1)); break;
    case 'set-score':
        set_score(uid_arg($argv[2] ?? ''), (string)($argv[3] ?? ''), (int)($argv[4] ?? -1)); break;
    case 'clean-ach':
        $uid = uid_arg($argv[2] ?? ''); $p = gn_load_progress($uid);   // loading already keeps only known ids
        $q = $db->prepare('SELECT data FROM progress WHERE uid=?'); $q->execute([$uid]); $raw = json_decode((string)$q->fetchColumn(), true) ?: [];
        $gone = array_diff(array_keys((array)($raw['ach'] ?? [])), array_keys((array)$p['ach']));
        gn_save_progress($uid, $p);
        $known = gn_achievement_ids(); $q = $db->prepare('SELECT k FROM gp_once WHERE uid=? AND k LIKE ?'); $q->execute([$uid, 'ach:%']);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $k) if (!in_array(substr($k, 4), $known, true)) { $db->prepare('DELETE FROM gp_once WHERE uid=? AND k=?')->execute([$uid, $k]); $gone[] = $k; }
        out("user $uid: removed " . ($gone ? implode(', ', $gone) : 'nothing'));
        break;
    case 'set-eggs':
        $uid = uid_arg($argv[2] ?? ''); $eggs = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($argv[3] ?? ''))), fn($e) => $e >= 0 && $e < 5)));
        $p = gn_load_progress($uid); $p['eggs'] = $eggs; gn_save_progress($uid, $p);
        $db->prepare('DELETE FROM gp_once WHERE uid=? AND k LIKE ?')->execute([$uid, 'egg:%']);
        foreach ($eggs as $e) gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'egg:' . $e, time()]);
        out("user $uid: eggs = " . json_encode($eggs));
        break;
    case 'reverse':
        $ids = array_slice($argv, 2); if (!$ids) fail('give one or more ledger ids');
        foreach ($ids as $id) {
            if (!ctype_digit($id)) fail('ledger id must be a number: ' . $id);
            $q = $db->prepare('SELECT uid, amount, reason FROM gp_ledger WHERE id=?'); $q->execute([(int)$id]); $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) { out("ledger #$id: not found"); continue; }
            if (gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [(int)$r['uid'], 'reversed:' . $id, time()]) === false) { out("ledger #$id: already reversed"); continue; }
            gn_tx_begin();
            $amt = -(int)$r['amount'];
            $db->prepare('UPDATE gp_wallet SET coins=coins+?, updated=? WHERE uid=?')->execute([$amt, time(), (int)$r['uid']]);
            if ((int)$r['amount'] > 0) $db->prepare('UPDATE gp_wallet SET earned=CASE WHEN earned>? THEN earned-? ELSE 0 END, xp=CASE WHEN xp>? THEN xp-? ELSE 0 END WHERE uid=?')->execute([(int)$r['amount'], (int)$r['amount'], (int)$r['amount'], (int)$r['amount'], (int)$r['uid']]);
            $db->prepare('INSERT INTO gp_ledger (uid, amount, reason, at) VALUES (?,?,?,?)')->execute([(int)$r['uid'], $amt, 'reversed #' . $id . ' (' . substr($r['reason'], 0, 80) . ')', time()]);
            gn_tx_commit();
            out("ledger #$id: reversed {$r['amount']} for user {$r['uid']} ({$r['reason']})");
        }
        break;
    default:
        out(trim(substr((string)file_get_contents(__FILE__), 6, 1100)));
}
