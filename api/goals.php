<?php
// Football scorers leaderboard (the board next to the pitches).
// GET: top scorers this week (Monday, Morocco time) and of all time. Each call also collects the new
// goals the live server counted (signed-in scorers only; it already drops lone-pitch and own goals).
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_gp.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function fb_goals_table(): void {
    static $d = false; if ($d) return; $d = true;
    $auto = gn_is_mysql() ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    gp_db()->exec("CREATE TABLE IF NOT EXISTS fb_goals (id $auto, uid INT NOT NULL, pitch VARCHAR(8) NOT NULL, at INT NOT NULL)");
    try { gp_db()->exec('CREATE INDEX fb_goals_at ON fb_goals (at)'); } catch (Throwable $t) {}
}

$dir = gn_data_dir(); if (!is_dir($dir)) @mkdir($dir, 0775, true);
$cache = $dir . '/goals-board2.json';   // arena-only board

// collect new goals from the live server at most every 4 s (one request does it, the others wait or skip)
$lk = @fopen($dir . '/goals.lock', 'c');
if ($lk && flock($lk, LOCK_EX | LOCK_NB)) {
    $stamp = $dir . '/goals.pulled';
    if (!is_file($stamp) || time() - (int)@filemtime($stamp) >= 4) {
        @touch($stamp);
        $r = gn_live('/_agoals');
        if ($r && !empty($r['g']) && is_array($r['g'])) {
            fb_goals_table(); $db = gp_db(); $q = $db->prepare('INSERT INTO fb_goals (uid, pitch, at) VALUES (?, ?, ?)');
            $now = time();
            foreach (array_slice($r['g'], 0, 3000) as $g) {
                $uid = (int)($g['uid'] ?? 0); $k = ($g['k'] ?? '') === 'pro' ? 'pro' : 'derb'; $at = (int)($g['at'] ?? $now);
                if ($uid > 0) $q->execute([$uid, $k, ($at > $now - 86400 && $at <= $now + 60) ? $at : $now]);
            }
            @unlink($cache);
        }
    }
    flock($lk, LOCK_UN);
}
if ($lk) fclose($lk);

// the board itself, cached for 10 s
$c = is_file($cache) ? json_decode((string)@file_get_contents($cache), true) : null;
if (is_array($c) && time() - (int)($c['at'] ?? 0) < 10) { echo json_encode($c); exit; }

fb_goals_table();
$tz = new DateTimeZone('Africa/Casablanca');
$wk = (new DateTimeImmutable('monday this week', $tz))->setTime(0, 0)->getTimestamp();
$top = function (int $from): array {
    $q = gp_db()->prepare('SELECT g.uid, COUNT(*) AS n, MAX(u.name) AS name FROM fb_goals g LEFT JOIN users u ON u.id=g.uid WHERE g.at>=? AND g.pitch=\'pro\' GROUP BY g.uid ORDER BY n DESC, MAX(g.at) ASC LIMIT 10');
    $q->execute([$from]); $o = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o[] = [mb_substr((string)($r['name'] ?: 'Player'), 0, 20), (int)$r['n']];
    return $o;
};
$out = ['week' => $top($wk), 'all' => $top(0), 'at' => time()];
@file_put_contents($cache, json_encode($out), LOCK_EX);
echo json_encode($out);
