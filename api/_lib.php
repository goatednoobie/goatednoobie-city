<?php
// GoatedNoobie City: shared helpers for the sign-in service.
// Secrets live in gn-config.php, one folder ABOVE public_html, never in this repository.
declare(strict_types=1);

const GN_GAMES = ['race' => 'asc', 'tetris' => 'desc', 'racing' => 'desc', 'dish' => 'desc', 'snack' => 'desc'];

// Every API answers in JSON, even when something unexpected breaks (never a PHP error page).
set_exception_handler(function (Throwable $e) {
    error_log('gn api: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); }
    echo '{"error":"server"}';
});
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('gn api fatal: ' . $e['message']);
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
        echo '{"error":"server"}';
    }
});
ini_set('display_errors', '0');
// security headers on every API answer and page: no sniffing, never inside another site's frame, short referrers
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: frame-ancestors 'none'; object-src 'none'; base-uri 'none'");
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header_remove('X-Powered-By');
}

function gn_config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $paths = [dirname(__DIR__, 2) . '/gn-config.php', dirname(__DIR__) . '/../gn-config.php'];
    foreach ($paths as $p) { if (is_file($p)) { $cfg = require $p; if (is_array($cfg)) return $cfg; } }
    $cfg = [];
    return $cfg;
}

function gn_base_url(): string {
    $cfg = gn_config();
    if (!empty($cfg['base_url'])) return rtrim($cfg['base_url'], '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'goatednoobie.live');
}

function gn_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = str_starts_with(gn_base_url(), 'https://');
    session_name('gnsid');
    session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 90, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 90));
    ini_set('session.use_strict_mode', '1');      // refuse session ids the server did not create
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    // Keep sessions in our own folder. Ubuntu's PHP cleanup job deletes files in the default folder
    // after 24 minutes (it ignores our 90-day setting), which signed everyone out.
    $dir = gn_data_dir() . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) { session_save_path($dir); ini_set('session.gc_probability', '1'); ini_set('session.gc_divisor', '1000'); }
    session_start();
}

function gn_json($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Write requests must come from this site's own page (blocks other sites posting on a visitor's behalf).
function gn_require_post(): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') gn_json(['error' => 'method'], 405);
    if (($_SERVER['HTTP_X_GN'] ?? '') !== '1') gn_json(['error' => 'forbidden'], 403);
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && rtrim($origin, '/') !== gn_base_url()) gn_json(['error' => 'origin'], 403);
    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 20000) gn_json(['error' => 'too_large'], 413);
    $body = json_decode($raw, true);
    return is_array($body) ? $body : [];
}

function gn_db(): PDO {
    static $db = null;
    if ($db) return $db;
    $cfg = gn_config();
    if (($cfg['db'] ?? 'sqlite') === 'mysql') {
        $db = new PDO($cfg['mysql_dsn'], $cfg['mysql_user'], $cfg['mysql_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, provider VARCHAR(16) NOT NULL, pid VARCHAR(128) NOT NULL, name VARCHAR(64) NOT NULL, avatar VARCHAR(600) NOT NULL DEFAULT "", created INT NOT NULL, last INT NOT NULL, UNIQUE KEY up (provider, pid)) CHARACTER SET utf8mb4');
        $db->exec('CREATE TABLE IF NOT EXISTS progress (uid INT PRIMARY KEY, data MEDIUMTEXT NOT NULL, updated INT NOT NULL) CHARACTER SET utf8mb4');
        $db->exec('CREATE TABLE IF NOT EXISTS scores (uid INT NOT NULL, game VARCHAR(16) NOT NULL, value INT NOT NULL, at INT NOT NULL, PRIMARY KEY (uid, game), KEY gv (game, value))');
    } else {
        $dir = gn_data_dir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $db = new PDO('sqlite:' . $dir . '/gn.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=4000;');
        $db->exec('CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, provider TEXT NOT NULL, pid TEXT NOT NULL, name TEXT NOT NULL, avatar TEXT NOT NULL DEFAULT "", created INTEGER NOT NULL, last INTEGER NOT NULL, UNIQUE(provider, pid))');
        $db->exec('CREATE TABLE IF NOT EXISTS progress (uid INTEGER PRIMARY KEY, data TEXT NOT NULL, updated INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS scores (uid INTEGER NOT NULL, game TEXT NOT NULL, value INTEGER NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (uid, game))');
        $db->exec('CREATE INDEX IF NOT EXISTS gv ON scores (game, value)');
    }
    return $db;
}

function gn_data_dir(): string { $cfg = gn_config(); return $cfg['data_dir'] ?? (dirname(__DIR__, 2) . '/gn-data'); }

// "Stay signed in": a long-lived random token in its own cookie. Only its hash is stored, so a
// database leak can't be used to sign in. If the PHP session is ever lost, the token signs the
// player back in and a fresh session id is issued.
const GN_REMEMBER_DAYS = 90;
function gn_remember_table(): void {
    $txt = gn_is_mysql() ? 'VARCHAR(64)' : 'TEXT';
    gn_db()->exec("CREATE TABLE IF NOT EXISTS remember (hash $txt PRIMARY KEY, uid INT NOT NULL, expires INT NOT NULL)");
}
function gn_remember_cookie(string $v, int $expires): void {
    setcookie('gnrm', $v, ['expires' => $expires, 'path' => '/', 'secure' => str_starts_with(gn_base_url(), 'https://'), 'httponly' => true, 'samesite' => 'Lax']);
}
function gn_remember_set(int $uid): void {
    gn_remember_table(); $tok = bin2hex(random_bytes(32)); $exp = time() + GN_REMEMBER_DAYS * 86400;
    gn_db()->prepare('INSERT INTO remember (hash, uid, expires) VALUES (?,?,?)')->execute([hash('sha256', $tok), $uid, $exp]);
    gn_db()->prepare('DELETE FROM remember WHERE expires < ?')->execute([time()]);
    gn_remember_cookie($tok, $exp);
}
function gn_remember_clear(?int $uid = null): void {
    $tok = (string)($_COOKIE['gnrm'] ?? '');
    try { gn_remember_table(); if ($uid) gn_db()->prepare('DELETE FROM remember WHERE uid=?')->execute([$uid]); elseif ($tok !== '') gn_db()->prepare('DELETE FROM remember WHERE hash=?')->execute([hash('sha256', $tok)]); } catch (Throwable $e) {}
    gn_remember_cookie('', time() - 3600);
}
function gn_remember_use(): int {
    $tok = (string)($_COOKIE['gnrm'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $tok)) return 0;
    gn_remember_table();
    $q = gn_db()->prepare('SELECT uid, expires FROM remember WHERE hash=?'); $q->execute([hash('sha256', $tok)]); $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r || (int)$r['expires'] < time()) return 0;
    // the token stays the same (the page sends several requests at once; swapping it could sign
    // the player out in a race). It ends at logout, account deletion or after 90 days.
    session_regenerate_id(true); $_SESSION['uid'] = (int)$r['uid'];
    return (int)$r['uid'];
}

function gn_is_mysql(): bool { return (gn_config()['db'] ?? 'sqlite') === 'mysql'; }

// One write transaction at a time for coin changes. SQLite: BEGIN IMMEDIATE takes the write lock
// before anything is read, so two parallel requests can never both spend the same coins.
// MySQL: a normal transaction, and gp_wallet_lock() reads the balance row with FOR UPDATE.
function gn_tx_begin(): void { $db = gn_db(); if (gn_is_mysql()) $db->beginTransaction(); else $db->exec('BEGIN IMMEDIATE'); $GLOBALS['gn_tx'] = true; }
function gn_tx_commit(): void { if (empty($GLOBALS['gn_tx'])) return; $db = gn_db(); if (gn_is_mysql()) $db->commit(); else $db->exec('COMMIT'); $GLOBALS['gn_tx'] = false; }
function gn_tx_rollback(): void { if (empty($GLOBALS['gn_tx'])) return; $db = gn_db(); try { if (gn_is_mysql()) $db->rollBack(); else $db->exec('ROLLBACK'); } catch (Throwable $e) {} $GLOBALS['gn_tx'] = false; }

// Ask the live server (same machine) what it saw. Returns null when it cannot be reached.
function gn_live(string $path, ?array $body = null): ?array {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init('http://127.0.0.1:8787' . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 400, CURLOPT_TIMEOUT_MS => 1200];
    if ($body !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json']];
    curl_setopt_array($ch, $o); $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($r === false || $code !== 200) return null;
    $j = json_decode((string)$r, true); return is_array($j) ? $j : null;
}

// Leaderboards only move when the server verified a result, and only ever to a better value.
function gn_score_better(int $uid, string $game, int $value): bool {
    if (!isset(GN_GAMES[$game]) || $value <= 0) return false;
    $db = gn_db(); $asc = GN_GAMES[$game] === 'asc';
    $q = $db->prepare('SELECT value FROM scores WHERE uid=? AND game=?'); $q->execute([$uid, $game]); $old = $q->fetchColumn();
    if ($old !== false && ($asc ? $value >= (int)$old : $value <= (int)$old)) return false;
    $up = gn_is_mysql() ? 'INSERT INTO scores (uid, game, value, at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value), at=VALUES(at)'
                        : 'INSERT INTO scores (uid, game, value, at) VALUES (?,?,?,?) ON CONFLICT(uid, game) DO UPDATE SET value=excluded.value, at=excluded.at';
    $db->prepare($up)->execute([$uid, $game, $value, time()]);
    gn_notify_live([$game]);
    return true;
}

function gn_clean_name(string $n): string {
    $n = preg_replace('/[\x00-\x1f\x7f<>]/u', '', $n) ?? '';
    $n = trim($n);
    if (function_exists('mb_substr')) $n = mb_substr($n, 0, 24); else $n = substr($n, 0, 24);
    return $n !== '' ? $n : 'Player';
}

function gn_clean_url(string $u): string {
    return (str_starts_with($u, 'https://') && strlen($u) < 600) ? $u : '';
}

function gn_upsert_user(string $provider, string $pid, string $name, string $avatar): int {
    $db = gn_db(); $now = time(); $name = gn_clean_name($name); $avatar = gn_clean_url($avatar);
    if (gn_is_mysql()) {
        $st = $db->prepare('INSERT INTO users (provider, pid, name, avatar, created, last) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name), avatar=VALUES(avatar), last=VALUES(last)');
    } else {
        $st = $db->prepare('INSERT INTO users (provider, pid, name, avatar, created, last) VALUES (?,?,?,?,?,?) ON CONFLICT(provider, pid) DO UPDATE SET name=excluded.name, avatar=excluded.avatar, last=excluded.last');
    }
    $st->execute([$provider, $pid, $name, $avatar, $now, $now]);
    $q = $db->prepare('SELECT id FROM users WHERE provider=? AND pid=?');
    $q->execute([$provider, $pid]);
    return (int)$q->fetchColumn();
}

function gn_user(): ?array {
    gn_session();
    $uid = (int)($_SESSION['uid'] ?? 0);
    if (!$uid) $uid = gn_remember_use();
    if (!$uid) return null;
    $q = gn_db()->prepare('SELECT id, provider, name, avatar FROM users WHERE id=?');
    $q->execute([$uid]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    if (!$u) { unset($_SESSION['uid']); gn_remember_clear(); return null; }
    return ['id' => (int)$u['id'], 'provider' => $u['provider'], 'name' => $u['name'], 'avatar' => $u['avatar']];
}

// ---- progress: merged so nothing a player earned is ever lost ----
function gn_int($v, int $min, int $max): int { $v = (int)$v; return ($v < $min || $v > $max) ? 0 : $v; }

function gn_clean_progress($p): array {
    $p = is_array($p) ? $p : [];
    $ach = [];
    $known = gn_achievement_ids();
    foreach ((array)($p['ach'] ?? []) as $k => $v) { if (is_string($k) && in_array($k, $known, true) && $v) $ach[$k] = 1; }
    $eggs = [];
    foreach ((array)($p['eggs'] ?? []) as $e) { $e = (int)$e; if ($e >= 0 && $e < 10) $eggs[$e] = $e; }
    $brick = (array)($p['brick'] ?? []);
    $sn = is_array($p['snack'] ?? null) ? $p['snack'] : [];
    $ups = [];
    foreach ((array)($sn['ups'] ?? []) as $k => $v) { if (is_string($k) && preg_match('/^[a-z0-9_]{1,24}$/i', $k)) $ups[$k] = gn_int($v, 0, 99); if (count($ups) > 40) break; }
    return [
        'ach' => (object)$ach,
        'eggs' => array_values($eggs),
        'lap' => gn_int($p['lap'] ?? 0, 7000, 3600000),
        'dish' => gn_int($p['dish'] ?? 0, 0, 1000000),
        'brick' => [gn_int($brick[0] ?? 0, 0, 9999999), gn_int($brick[1] ?? 0, 0, 9999999)],
        'snack' => ['day' => gn_int($sn['day'] ?? 1, 1, 100000) ?: 1, 'money' => gn_int($sn['money'] ?? 0, 0, 100000000), 'xp' => gn_int($sn['xp'] ?? 0, 0, 100000000), 'ups' => (object)$ups],
    ];
}

function gn_achievement_ids(): array {
    static $ids = null;
    if ($ids === null) { $c = json_decode((string)@file_get_contents(dirname(__DIR__) . '/gnpass.json'), true); $ids = is_array($c['achievements'] ?? null) ? $c['achievements'] : []; }
    return $ids;
}

function gn_merge_progress(array $a, array $b): array {
    $ach = array_merge((array)$a['ach'], (array)$b['ach']);
    $eggs = array_values(array_unique(array_merge($a['eggs'], $b['eggs'])));
    $lap = ($a['lap'] && $b['lap']) ? min($a['lap'], $b['lap']) : max($a['lap'], $b['lap']);
    $sa = $a['snack']; $sb = $b['snack'];
    $snack = (($sb['day'] <=> $sa['day']) ?: ($sb['xp'] <=> $sa['xp'])) > 0 ? $sb : $sa;
    return ['ach' => (object)$ach, 'eggs' => $eggs, 'lap' => $lap, 'dish' => max($a['dish'], $b['dish']),
        'brick' => [max($a['brick'][0], $b['brick'][0]), max($a['brick'][1], $b['brick'][1])], 'snack' => $snack];
}

function gn_load_progress(int $uid): array {
    $q = gn_db()->prepare('SELECT data FROM progress WHERE uid=?');
    $q->execute([$uid]);
    $d = $q->fetchColumn();
    return gn_clean_progress($d ? json_decode((string)$d, true) : []);
}

function gn_save_progress(int $uid, array $p): void {
    $db = gn_db(); $now = time(); $json = json_encode($p, JSON_UNESCAPED_UNICODE);
    $sql = gn_is_mysql() ? 'INSERT INTO progress (uid, data, updated) VALUES (?,?,?) ON DUPLICATE KEY UPDATE data=VALUES(data), updated=VALUES(updated)'
                         : 'INSERT INTO progress (uid, data, updated) VALUES (?,?,?) ON CONFLICT(uid) DO UPDATE SET data=excluded.data, updated=excluded.updated';
    $db->prepare($sql)->execute([$uid, $json, $now]);
    // Leaderboard scores are NOT taken from here any more: see gn_score_better(), called only
    // with results the server verified (race laps, brick games, the dish game, snack days).
}

// Tell the live server (same machine) that some leaderboards changed, so every open page refreshes them.
function gn_notify_live(array $games): void {
    if (!function_exists('curl_init')) return;
    $ch = curl_init('http://127.0.0.1:8787/_notify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['g' => array_values($games)]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 200, CURLOPT_TIMEOUT_MS => 400]);
    @curl_exec($ch);
}

// ---- outgoing HTTPS calls to Kick, Google and Facebook ----
function gn_http(string $method, string $url, array $form = [], array $headers = []): array {
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $headers);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $h, CURLOPT_USERAGENT => 'GoatedNoobieCity/1.0']);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form)); }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = is_string($body) ? json_decode($body, true) : null;
    return [$code, is_array($data) ? $data : []];
}

function gn_provider(string $p): ?array {
    $cfg = gn_config();
    if (!in_array($p, ['kick', 'google', 'facebook'], true)) return null;
    $c = $cfg[$p] ?? null;
    if (!is_array($c) || empty($c['client_id']) || empty($c['client_secret'])) return null;
    $c['redirect'] = gn_base_url() . '/api/cb-' . $p . '.php';
    return $c;
}

function gn_b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
