<?php
// The graffiti wall above the farm. 12 spots (4 x 3). Signed-in players spray a piece (a 512x256 picture)
// on a free spot, on one of their own, or over a piece older than 2 hours; at most 2 pieces each on the wall.
// Mods (and the painter) can erase a piece. Erased and painted-over pieces are kept for the mods' log.
//   GET                -> the pieces on the wall now
//   GET ?img=<id>      -> the picture of one piece
//   POST {a:'put', slot, img}   POST {a:'del', id}
declare(strict_types=1);
require_once __DIR__ . '/_gp.php';
const GF_SLOTS = 12, GF_MINE = 2, GF_OLD = 7200, GF_COOL = 90, GF_MAX = 210000;

function gf_table(): void {
    static $done = false; if ($done) return; $done = true; $my = gn_is_mysql();
    gp_db()->exec('CREATE TABLE IF NOT EXISTS graffiti (id ' . ($my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT') .
        ', slot INT NOT NULL, uid INT NOT NULL, name ' . ($my ? 'VARCHAR(64)' : 'TEXT') . ' NOT NULL, mime ' . ($my ? 'VARCHAR(16)' : 'TEXT') .
        ' NOT NULL, data ' . ($my ? 'MEDIUMTEXT' : 'TEXT') . ' NOT NULL, at INT NOT NULL, del INT NOT NULL DEFAULT 0, del_by INT NOT NULL DEFAULT 0, del_at INT NOT NULL DEFAULT 0)');
}
function gf_wall(): array {
    $q = gp_db()->query('SELECT id, slot, uid, name, at FROM graffiti WHERE del=0 ORDER BY id');
    $w = []; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $w[(int)$r['slot']] = ['id' => (int)$r['id'], 'slot' => (int)$r['slot'], 'uid' => (int)$r['uid'], 'name' => (string)$r['name'], 'at' => (int)$r['at']];
    return array_values($w);
}
gf_table();
$u = gn_user();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if (isset($_GET['img'])) {
        $q = gp_db()->prepare('SELECT mime, data FROM graffiti WHERE id=?'); $q->execute([(int)$_GET['img']]); $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) { http_response_code(404); exit; }
        header('Content-Type: ' . $r['mime']); header('Cache-Control: public, max-age=31536000, immutable'); header('X-Content-Type-Options: nosniff');
        echo base64_decode((string)$r['data']); exit;
    }
    header('Cache-Control: no-store');
    gn_json(['ok' => true, 'wall' => gf_wall(), 'me' => $u ? (int)$u['id'] : 0, 'mod' => gp_is_mod($u)]);
}

// same checks as gn_require_post, with room for a picture
if (($_SERVER['HTTP_X_GN'] ?? '') !== '1') gn_json(['error' => 'forbidden'], 403);
$origin = $_SERVER['HTTP_ORIGIN'] ?? ''; if ($origin !== '' && rtrim($origin, '/') !== gn_base_url()) gn_json(['error' => 'origin'], 403);
$raw = file_get_contents('php://input') ?: ''; if (strlen($raw) > GF_MAX + 2000) gn_json(['error' => 'too_large'], 413);
$b = json_decode($raw, true); if (!is_array($b)) gn_json(['error' => 'bad'], 400);
if (!$u) gn_json(['error' => 'signed_out'], 401);
$uid = (int)$u['id']; $db = gp_db(); $a = (string)($b['a'] ?? '');

if ($a === 'del') {
    $id = (int)($b['id'] ?? 0); $q = $db->prepare('SELECT uid FROM graffiti WHERE id=? AND del=0'); $q->execute([$id]); $owner = $q->fetchColumn();
    if ($owner === false) gn_json(['ok' => true, 'wall' => gf_wall()]);
    $mod = gp_is_mod($u); if (!$mod && (int)$owner !== $uid) gn_json(['error' => 'not_allowed'], 403);
    $db->prepare('UPDATE graffiti SET del=?, del_by=?, del_at=? WHERE id=?')->execute([$mod && (int)$owner !== $uid ? 2 : 3, $uid, time(), $id]);
    gn_live('/_agf', ['x' => 1]);
    gn_json(['ok' => true, 'wall' => gf_wall()]);
}

if ($a === 'put') {
    if (!gp_rate($uid, 'gf', 3)) gn_json(['error' => 'slow_down'], 429);
    $slot = $b['slot'] ?? -1; if (!is_int($slot) || $slot < 0 || $slot >= GF_SLOTS) gn_json(['error' => 'slot'], 400);
    $img = (string)($b['img'] ?? '');
    if (!preg_match('~^data:(image/(?:webp|png));base64,([A-Za-z0-9+/=]+)$~', $img, $m)) gn_json(['error' => 'image'], 400);
    $bin = base64_decode($m[2], true); if ($bin === false || strlen($bin) > 150000) gn_json(['error' => 'too_large'], 413);
    $sz = @getimagesizefromstring($bin); if (!$sz || $sz[0] !== 512 || $sz[1] !== 256 || $sz['mime'] !== $m[1]) gn_json(['error' => 'image'], 400);
    $q = $db->prepare('SELECT MAX(at) FROM graffiti WHERE uid=?'); $q->execute([$uid]); $last = (int)$q->fetchColumn();
    if (!gp_is_mod($u) && time() - $last < GF_COOL) gn_json(['error' => 'cooldown', 'wait' => GF_COOL - (time() - $last)], 429);
    $wall = gf_wall(); $here = null; foreach ($wall as $w) if ($w['slot'] === $slot) $here = $w;
    if ($here && $here['uid'] !== $uid && time() - $here['at'] < GF_OLD && !gp_is_mod($u)) gn_json(['error' => 'taken', 'wait' => GF_OLD - (time() - $here['at'])], 409);
    gn_tx_begin();
    if ($here) $db->prepare('UPDATE graffiti SET del=1, del_by=?, del_at=? WHERE id=?')->execute([$uid, time(), $here['id']]);
    // at most 2 pieces each: the oldest of yours goes when you paint a third
    $mine = array_values(array_filter($wall, fn($w) => $w['uid'] === $uid && $w['slot'] !== $slot));
    usort($mine, fn($x, $y) => $x['at'] <=> $y['at']);
    while (count($mine) >= GF_MINE) { $o = array_shift($mine); $db->prepare('UPDATE graffiti SET del=1, del_by=?, del_at=? WHERE id=?')->execute([$uid, time(), $o['id']]); }
    $db->prepare('INSERT INTO graffiti (slot, uid, name, mime, data, at) VALUES (?,?,?,?,?,?)')->execute([$slot, $uid, mb_substr((string)$u['name'], 0, 64), $m[1], base64_encode($bin), time()]);
    gn_tx_commit();
    gn_live('/_agf', ['x' => 1]);
    gn_json(['ok' => true, 'wall' => gf_wall()]);
}
gn_json(['error' => 'bad'], 400);
