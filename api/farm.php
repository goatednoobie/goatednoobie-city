<?php
// GN Farm: rent a plot with GNCOINS, buy seeds in the city, grow, harvest,
// sell at the souk (prices change every day), or try to pinch a ripe crop from someone else.
// The server decides everything; the client only shows it.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';

const FM_PLOTS = 50;          // plots on the farm
const FM_BEDS = 4;            // rows per plot
const FM_RENT = 1000;         // GNCOINS per week
const FM_WEEK = 604800;
const FM_MAX_AHEAD = 1209600; // a plot can be paid up to two weeks ahead
const FM_STEAL_FEE = 60;      // (old flat fee, kept for old pages)
const FM_STEAL_ODDS = 30;     // % chance it works: 30 % win, 70 % caught and the fee is lost
const FM_STEAL_PCT = 15;      // the fee is 15 % of the crop's souk value
const FM_STEAL_TAKE = 75;     // a successful pinch takes 75 % of the bed
// fee for pinching a bed of this crop: worth it on average (30 % x 75 % of the value = 22.5 % back for a 15 % fee, still ahead on the worst souk day)
function fm_steal_fee(string $crop): int { $c = FM_CROPS[$crop] ?? null; return $c ? max(5, (int)round($c['units'] * $c['price'] * FM_STEAL_PCT / 100)) : FM_STEAL_FEE; }
const FM_STEAL_GRACE = 3600;  // owners get an hour after ripening before anyone can steal
const FM_STEALS_PER_DAY = 5;

// seed price, hours to grow, units per row, base souk price per unit
// Balanced so a harvest always pays more than its seed, even on the worst souk day (x0.8):
// fast crops reward players who come back often, slow crops reward players who come once a day.
// Profit per row per hour if harvested on time: mint ~6, cucumber ~5.3, tomato ~5, broccoli ~4.7, grapes ~4.2, kif ~3.7.
// A plot (4 rows) earns back its 1000 weekly rent in about 2-3 days of normal play.
const FM_CROPS = [
    'mint'     => ['seed' => 15,  'h' => 4,  'units' => 6,  'price' => 6],
    'cucumber' => ['seed' => 25,  'h' => 6,  'units' => 6,  'price' => 9],
    'tomato'   => ['seed' => 35,  'h' => 8,  'units' => 8,  'price' => 9],
    'broccoli' => ['seed' => 50,  'h' => 12, 'units' => 5,  'price' => 17],
    'grapes'   => ['seed' => 70,  'h' => 16, 'units' => 10, 'price' => 13],
    'kif'      => ['seed' => 100, 'h' => 24, 'units' => 6,  'price' => 30],
];

function fm_db(): PDO {
    static $ready = false; $db = gp_db();
    if ($ready) return $db;
    $my = gn_is_mysql(); $auto = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT'; $txt = $my ? 'VARCHAR(190)' : 'TEXT';
    $db->exec("CREATE TABLE IF NOT EXISTS fm_plots (id INT PRIMARY KEY, uid INT NOT NULL, until INT NOT NULL, since INT NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS fm_beds (plot INT NOT NULL, bed INT NOT NULL, crop $txt NOT NULL, planted INT NOT NULL, ready INT NOT NULL, units INT NOT NULL, stolen INT NOT NULL DEFAULT 0, PRIMARY KEY (plot, bed))");
    $db->exec("CREATE TABLE IF NOT EXISTS fm_inv (uid INT NOT NULL, item $txt NOT NULL, n INT NOT NULL, PRIMARY KEY (uid, item))");
    $db->exec("CREATE TABLE IF NOT EXISTS fm_tries (uid INT NOT NULL, plot INT NOT NULL, bed INT NOT NULL, planted INT NOT NULL, PRIMARY KEY (uid, plot, bed, planted))");
    $db->exec("CREATE TABLE IF NOT EXISTS fm_log (id $auto, uid INT NOT NULL, kind $txt NOT NULL, crop $txt NOT NULL, n INT NOT NULL, who $txt NOT NULL, at INT NOT NULL)");
    // one-time fix when the economy was rebalanced: crops already growing ripen on the new (faster) schedule,
    // and each row gives enough to pay back the old, more expensive seed with a profit
    if (gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [0, 'farm-rebalance-1', time()])) {
        foreach (['mint' => 6, 'cucumber' => 6, 'tomato' => 8, 'broccoli' => 6, 'grapes' => 14, 'kif' => 10] as $crop => $minUnits) {
            $h = FM_CROPS[$crop]['h'] * 3600;
            $db->prepare('UPDATE fm_beds SET ready=CASE WHEN ready>planted+? THEN planted+? ELSE ready END, units=CASE WHEN units<? THEN ? ELSE units END WHERE crop=?')->execute([$h, $h, $minUnits, $minUnits, $crop]);
        }
    }
    if (!$my) $db->exec('CREATE INDEX IF NOT EXISTS fm_log_uid ON fm_log (uid, id)');
    $ready = true; return $db;
}
// today's souk price: every crop moves between 80% and 130% of its base, the same for everyone all day
function fm_mult(string $crop, string $day): float { return 0.8 + (hexdec(substr(md5('gn-souk|' . $day . '|' . $crop), 0, 6)) % 51) / 100; }
function fm_price(string $crop, ?string $day = null): int { return max(1, (int)round(FM_CROPS[$crop]['price'] * fm_mult($crop, $day ?? gp_today()))); }
function fm_inv_get(int $uid): array {
    $q = fm_db()->prepare('SELECT item, n FROM fm_inv WHERE uid=? AND n>0'); $q->execute([$uid]); $o = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['item']] = (int)$r['n'];
    return $o;
}
function fm_inv_add(int $uid, string $item, int $n): void {
    if (!gp_ignore_insert('fm_inv', ['uid', 'item', 'n'], [$uid, $item, $n])) fm_db()->prepare('UPDATE fm_inv SET n=n+? WHERE uid=? AND item=?')->execute([$n, $uid, $item]);
}
function fm_inv_take(int $uid, string $item, int $n): bool {
    $st = fm_db()->prepare('UPDATE fm_inv SET n=n-? WHERE uid=? AND item=? AND n>=?'); $st->execute([$n, $uid, $item, $n]); return $st->rowCount() > 0;
}
function fm_plot(int $id): ?array {
    $q = fm_db()->prepare('SELECT id, uid, until FROM fm_plots WHERE id=?'); $q->execute([$id]); $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ? ['id' => (int)$r['id'], 'uid' => (int)$r['uid'], 'until' => (int)$r['until']] : null;
}
function fm_bed(int $plot, int $bed): ?array {
    $q = fm_db()->prepare('SELECT crop, planted, ready, units, stolen FROM fm_beds WHERE plot=? AND bed=?'); $q->execute([$plot, $bed]); $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ? ['crop' => $r['crop'], 'planted' => (int)$r['planted'], 'ready' => (int)$r['ready'], 'units' => (int)$r['units'], 'stolen' => (int)$r['stolen']] : null;
}
function fm_log(int $uid, string $kind, string $crop, int $n, string $who): void {
    fm_db()->prepare('INSERT INTO fm_log (uid, kind, crop, n, who, at) VALUES (?,?,?,?,?,?)')->execute([$uid, $kind, $crop, $n, mb_substr($who, 0, 60), time()]);
}
function fm_state(?array $u): array {
    $db = fm_db(); $now = time(); $day = gp_today();
    $plots = [];
    foreach ($db->query('SELECT p.id, p.uid, p.until, u.name FROM fm_plots p LEFT JOIN users u ON u.id=p.uid')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['until'] <= $now) continue;
        $plots[(int)$r['id']] = ['owner' => (string)($r['name'] ?? '?'), 'until' => (int)$r['until'], 'mine' => $u && (int)$r['uid'] === $u['id'], 'beds' => []];
    }
    foreach ($db->query('SELECT plot, bed, crop, planted, ready, units, stolen FROM fm_beds')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $p = (int)$r['plot']; if (!isset($plots[$p])) continue;
        $plots[$p]['beds'][(int)$r['bed']] = ['crop' => $r['crop'], 'planted' => (int)$r['planted'], 'ready' => (int)$r['ready'], 'left' => (int)$r['units'] - (int)$r['stolen'], 'stolen' => (int)$r['stolen'] > 0];
    }
    $crops = []; foreach (FM_CROPS as $id => $c) $crops[$id] = $c + ['today' => fm_price($id, $day), 'yday' => fm_price($id, gmdate('Y-m-d', $now - 86400))];
    $out = ['ok' => true, 'now' => $now, 'plots' => (object)$plots, 'crops' => $crops, 'nPlots' => FM_PLOTS, 'beds' => FM_BEDS, 'rent' => FM_RENT,
        'stealFee' => FM_STEAL_FEE, 'stealFees' => array_map(fn($c) => fm_steal_fee($c), array_combine(array_keys(FM_CROPS), array_keys(FM_CROPS))), 'stealTake' => FM_STEAL_TAKE, 'stealOdds' => FM_STEAL_ODDS, 'grace' => FM_STEAL_GRACE, 'priceDay' => $day];
    if ($u) {
        $w = gp_wallet($u['id']);
        $q = $db->prepare('SELECT kind, crop, n, who, at FROM fm_log WHERE uid=? ORDER BY id DESC LIMIT 12'); $q->execute([$u['id']]);
        $out += ['me' => true, 'coins' => $w['coins'], 'inv' => (object)fm_inv_get($u['id']), 'log' => $q->fetchAll(PDO::FETCH_ASSOC),
            'stealsLeft' => max(0, FM_STEALS_PER_DAY - gp_count_get($u['id'], 'fm_steal', $day))];
    }
    return $out;
}

// ---------------- requests ----------------
$u = gn_user();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') gn_json(fm_state($u));
$b = gn_require_post();
if (!$u) gn_json(['error' => 'signed_out'], 401);
$uid = $u['id']; $a = (string)($b['a'] ?? ''); $msg = null; $res = null; $now = time();
// every number from the browser must be a real integer in range; anything else is refused up front
function fm_in($v, int $min, int $max): ?int { if (is_string($v) && preg_match('/^-?\d{1,9}$/', $v)) $v = (int)$v; return (is_int($v) && $v >= $min && $v <= $max) ? $v : null; }
$plotId = array_key_exists('plot', $b) ? fm_in($b['plot'], 1, FM_PLOTS) : 0;
$bedId = array_key_exists('bed', $b) ? fm_in($b['bed'], 0, FM_BEDS - 1) : -1;
$nIn = array_key_exists('n', $b) ? fm_in($b['n'], 0, 1000000) : 0;
$crop = is_string($b['crop'] ?? null) ? $b['crop'] : '';
if ($plotId === null || $bedId === null || $nIn === null) gn_json(['error' => 'bad_input'], 400);
if (!gp_rate($uid, 'frq', 60)) gn_json(['error' => 'slow_down'], 429);
try {
    $db = fm_db(); gn_tx_begin(); gp_wallet_lock($uid);
    if ($a === 'claim' || $a === 'renew') {
        if ($plotId < 1) $msg = 'bad';
        else {
            $p = fm_plot($plotId); $mineActive = $p && $p['uid'] === $uid && $p['until'] > $now;
            if ($a === 'claim') {
                $q = $db->prepare('SELECT COUNT(*) FROM fm_plots WHERE uid=? AND until>?'); $q->execute([$uid, $now]);
                if ($p && $p['until'] > $now) $msg = $mineActive ? 'yours' : 'taken';
                elseif ((int)$q->fetchColumn() > 0) $msg = 'onlyone';
                elseif (!gp_spend($uid, FM_RENT, 'farm plot ' . $plotId)) $msg = 'coins';
                else {
                    $db->prepare('DELETE FROM fm_beds WHERE plot=?')->execute([$plotId]);
                    $db->prepare('DELETE FROM fm_plots WHERE id=?')->execute([$plotId]);
                    $db->prepare('INSERT INTO fm_plots (id, uid, until, since) VALUES (?,?,?,?)')->execute([$plotId, $uid, $now + FM_WEEK, $now]);
                    $res = 'claimed';
                }
            } else {
                if (!$mineActive) $msg = 'notyours';
                elseif ($p['until'] + FM_WEEK > $now + FM_MAX_AHEAD) $msg = 'ahead';
                elseif (!gp_spend($uid, FM_RENT, 'farm plot ' . $plotId . ' renewed')) $msg = 'coins';
                else { $db->prepare('UPDATE fm_plots SET until=until+? WHERE id=?')->execute([FM_WEEK, $plotId]); $res = 'renewed'; }
            }
        }
    } elseif ($a === 'seeds') {
        $n = $nIn >= 1 && $nIn <= 20 ? $nIn : 0;
        if (!isset(FM_CROPS[$crop]) || !$n) $msg = 'bad';
        elseif (!gp_spend($uid, FM_CROPS[$crop]['seed'] * $n, 'seeds: ' . $n . ' ' . $crop)) $msg = 'coins';
        else { fm_inv_add($uid, 'seed:' . $crop, $n); $res = 'bought'; }
    } elseif ($a === 'plant' || $a === 'harvest' || $a === 'steal') {
        $p = $plotId >= 1 ? fm_plot($plotId) : null;
        if (!$p || $p['until'] <= $now || $bedId < 0 || $bedId >= FM_BEDS) $msg = 'bad';
        elseif ($a === 'plant') {
            if ($p['uid'] !== $uid) $msg = 'notyours';
            elseif (!isset(FM_CROPS[$crop])) $msg = 'bad';
            elseif (fm_bed($plotId, $bedId)) $msg = 'busy';
            elseif (!fm_inv_take($uid, 'seed:' . $crop, 1)) $msg = 'noseed';
            else { $c = FM_CROPS[$crop]; $db->prepare('INSERT INTO fm_beds (plot, bed, crop, planted, ready, units, stolen) VALUES (?,?,?,?,?,?,0)')->execute([$plotId, $bedId, $crop, $now, $now + $c['h'] * 3600, $c['units']]); $res = 'planted'; }
        } elseif ($a === 'harvest') {
            $bd = fm_bed($plotId, $bedId);
            if ($p['uid'] !== $uid) $msg = 'notyours';
            elseif (!$bd) $msg = 'empty';
            elseif ($bd['ready'] > $now) $msg = 'notready';
            else { $n = max(0, $bd['units'] - $bd['stolen']); fm_inv_add($uid, 'crop:' . $bd['crop'], $n); $db->prepare('DELETE FROM fm_beds WHERE plot=? AND bed=?')->execute([$plotId, $bedId]); $res = ['harvested' => $n, 'crop' => $bd['crop']]; }
        } else {
            $bd = fm_bed($plotId, $bedId);
            if ($p['uid'] === $uid) $msg = 'yours';
            elseif (!$bd || $bd['ready'] > $now) $msg = 'notready';
            elseif ($bd['ready'] + FM_STEAL_GRACE > $now) $msg = 'grace';
            elseif ($bd['stolen'] > 0) $msg = 'already';
            elseif (gp_count_get($uid, 'fm_steal', gp_today()) >= FM_STEALS_PER_DAY) $msg = 'limit';
            elseif (gp_wallet($uid)['coins'] < fm_steal_fee($bd['crop'])) $msg = 'coins';
            elseif (!gp_ignore_insert('fm_tries', ['uid', 'plot', 'bed', 'planted'], [$uid, $plotId, $bedId, $bd['planted']])) $msg = 'tried';
            elseif (!gp_spend($uid, fm_steal_fee($bd['crop']), 'pinch attempt')) $msg = 'coins';
            else {
                gp_count_add($uid, 'fm_steal', gp_today());
                if (random_int(1, 100) <= FM_STEAL_ODDS) {
                    $n = max(1, (int)round($bd['units'] * FM_STEAL_TAKE / 100));
                    $db->prepare('UPDATE fm_beds SET stolen=? WHERE plot=? AND bed=?')->execute([$n, $plotId, $bedId]);
                    fm_inv_add($uid, 'crop:' . $bd['crop'], $n);
                    fm_log($p['uid'], 'stolen', $bd['crop'], $n, $u['name']);
                    $res = ['stole' => $n, 'crop' => $bd['crop']];
                } else { fm_log($p['uid'], 'caught', $bd['crop'], 0, $u['name']); $res = ['caught' => true, 'fee' => fm_steal_fee($bd['crop'])]; }
            }
        }
    } elseif ($a === 'sell') {
        $n = $nIn;
        if (!isset(FM_CROPS[$crop])) $msg = 'bad';
        else {
            $have = fm_inv_get($uid)['crop:' . $crop] ?? 0; if ($n <= 0 || $n > $have) $n = $have;
            if ($n <= 0) $msg = 'nothing';
            elseif (!fm_inv_take($uid, 'crop:' . $crop, $n)) $msg = 'nothing';
            else { $got = fm_price($crop) * $n; gp_add($uid, $got, 'souk: ' . $n . ' ' . $crop, false); $res = ['sold' => $n, 'crop' => $crop, 'got' => $got]; }
        }
    } else $msg = 'unknown';
    gn_tx_commit();
} catch (Throwable $e) {
    gn_tx_rollback();
    error_log('gn farm: ' . $e->getMessage()); gn_json(['error' => 'server'], 500);
}
if ($res && in_array($a, ['claim', 'renew', 'plant', 'harvest', 'steal'], true)) gn_notify_live(['farm']);
$out = fm_state($u); if ($res) $out['res'] = $res; if ($msg) $out['msg'] = $msg;
gn_json($out);
