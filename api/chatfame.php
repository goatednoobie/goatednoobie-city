<?php
// Wall of Fame data for the board in the city: top chatters this week (chat XP) and the latest Chatter Champion.
// Players also get it pushed instantly over the live connection whenever the ranking changes.
declare(strict_types=1);
require __DIR__ . '/_kickbot.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
$c = kb_read('chatfame.json');
if (($c['t'] ?? 0) > time() - 30) { unset($c['t']); echo json_encode($c); exit; }
try { $out = kb_fame_data(); } catch (Throwable $t) { $out = ['week' => [], 'champ' => null]; }
kb_write('chatfame.json', $out + ['t' => time()]);
echo json_encode($out);
