<?php
// "Rate the dish", scored by the server. The server picks the six dishes, keeps the crowd's scores
// (the page never gets them before you answer), times each answer and adds up the points.
// Guests can play too; only signed-in players earn GNCOINS and a place on the leaderboard.
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';

// the crowd's score for each dish, in the same order as DISHES in the page
const DISH_S = [9, 10, 8, 8, 9, 6, 9, 7, 10, 2];
const DISH_PER_GAME = 6, DISH_TIME = 7.0, DISH_GAP = 1.7;

$b = gn_require_post();
gn_session();
$u = gn_user();
$a = (string)($b['a'] ?? ''); $now = microtime(true);
if ($a === 'start') {
    $pool = range(0, count(DISH_S) - 1); shuffle($pool); $pool = array_slice($pool, 0, DISH_PER_GAME);
    $_SESSION['dish'] = ['pool' => $pool, 'i' => 0, 'score' => 0, 'streak' => 0, 'shown' => $now];
    gn_json(['ok' => true, 'pool' => $pool]);
}
if ($a !== 'answer') gn_json(['error' => 'unknown'], 400);
$G = $_SESSION['dish'] ?? null;
if (!is_array($G) || $G['i'] >= count($G['pool'])) gn_json(['error' => 'no_game'], 409);
$n = $b['n'] ?? null; $n = (is_int($n) && $n >= 1 && $n <= 10) ? $n : null;
$el = $now - (float)$G['shown'];
if ($el < .3) gn_json(['error' => 'too_fast'], 429);          // the dish was not even on screen yet
if ($el > DISH_TIME + .8) $n = null;                          // too late counts as no answer
$s = DISH_S[$G['pool'][$G['i']]]; $diff = $n === null ? 99 : abs($n - $s);
$mult = min(2, 1 + .25 * $G['streak']); $pts = (int)round(([100, 70, 40, 15][$diff] ?? 0) * $mult);
$G['streak'] = $diff <= 1 ? $G['streak'] + 1 : 0; $G['score'] += $pts; $G['i']++; $G['shown'] = $now + DISH_GAP;
$done = $G['i'] >= count($G['pool']); $_SESSION['dish'] = $G; $got = 0;
if ($u) {
    $uid = $u['id']; $E = gp_cat()['earn'];
    gn_tx_begin();
    try {
        gp_wallet_lock($uid);
        if ($diff <= 1) { if (gp_count_add($uid, 'dish', gp_today()) <= $E['dish']['perDay']) $got += gp_earn($uid, $E['dish']['coins'], 'rate the dish'); gp_mission_progress($uid, 'dish'); }
        if ($done) { gn_score_better($uid, 'dish', $G['score']); if ($G['score'] >= 750) gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [$uid, 'critic_ok', time()]); }
        gn_tx_commit();
    } catch (Throwable $e) { gn_tx_rollback(); throw $e; }
}
gn_json(['ok' => true, 's' => $s, 'pts' => $pts, 'score' => $G['score'], 'streak' => $G['streak'], 'i' => $G['i'], 'done' => $done, 'got' => $got]);
