<?php
// Top 20 for one game, with names and photos.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
$g = (string)($_GET['g'] ?? 'race');
if (!isset(GN_GAMES[$g])) gn_json(['error' => 'game'], 400);
$dir = GN_GAMES[$g] === 'asc' ? 'ASC' : 'DESC';
try {
    $q = gn_db()->prepare("SELECT u.id, u.name, u.avatar, u.provider, s.value FROM scores s JOIN users u ON u.id = s.uid WHERE s.game = ? ORDER BY s.value $dir, s.at ASC LIMIT 20");
    $q->execute([$g]);
    $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'avatar' => $r['avatar'], 'provider' => $r['provider'], 'value' => (int)$r['value']], $q->fetchAll(PDO::FETCH_ASSOC));
} catch (Throwable $e) { error_log('gn board: ' . $e->getMessage()); gn_json(['ok' => false, 'rows' => []], 500); }
header('Cache-Control: max-age=10');
gn_json(['ok' => true, 'game' => $g, 'rows' => $rows]);
