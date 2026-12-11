<?php
// Wall of Fame data for the board in the city: top chatters this week and the latest Chatter Champion. Public, cached 60 s.
declare(strict_types=1);
require __DIR__ . '/_kickbot.php';
header('Content-Type: application/json'); header('Cache-Control: public, max-age=60');
$c = kb_read('chatfame.json');
if (($c['t'] ?? 0) > time() - 60) { unset($c['t']); echo json_encode($c); exit; }
try {
    $champ = kb_award_champion();
    $out = ['week' => array_map(fn($r) => ['n' => (string)$r['name'], 'm' => (int)$r['mins']], kb_week_top(gp_week())),
            'champ' => $champ ? ['n' => (string)$champ['name'], 'w' => (string)$champ['week'], 'm' => (int)$champ['mins']] : null];
} catch (Throwable $t) { $out = ['week' => [], 'champ' => null]; }
kb_write('chatfame.json', $out + ['t' => time()]);
echo json_encode($out);
