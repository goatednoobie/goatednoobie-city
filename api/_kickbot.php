<?php
// GoatedNoobie Kick chat bot: tokens, sending messages, event subscriptions and the chat commands.
// Included by kickhook.php (webhook from Kick), kickbot.php (setup page) and _callback.php (connecting the bot account).
declare(strict_types=1);
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_gp.php';

const KB_PREFIX = '!';
const KB_DAILY_BASE = 50, KB_DAILY_STEP = 10, KB_DAILY_MAX_STREAK = 7;    // day 1: 50, +10 per day in a row, up to 110
const KB_TIMER_MIN = 20, KB_TIMER_MSGS = 8;                               // promo line every 20 min if chat is active
const KB_SCOPES = 'user:read channel:read chat:write events:subscribe';
const KB_EVENTS = [['name' => 'chat.message.sent', 'version' => 1], ['name' => 'channel.followed', 'version' => 1]];

function kb_file(string $n): string { $d = gn_data_dir(); if (!is_dir($d)) @mkdir($d, 0770, true); return $d . '/' . $n; }
function kb_read(string $n): array { $f = kb_file($n); $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; return is_array($j) ? $j : []; }
function kb_write(string $n, array $v): void { $f = kb_file($n); @file_put_contents($f, json_encode($v), LOCK_EX); @chmod($f, 0600); }
// who may run the bot page: the broadcaster, admins, and the bot's own Kick account (gn-config 'kick_bot', default GoatednoobieBot)
function kb_bot_login(): string { return strtolower((string)(gn_config()['kick_bot'] ?? 'goatednoobiebot')); }
function kb_can_manage(?array $u): bool { return $u !== null && (gp_is_admin($u) || ($u['provider'] === 'kick' && strtolower((string)$u['name']) === kb_bot_login())); }
function kb_channel_slug(): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)(gn_config()['kick_channel'] ?? 'goatednoobie'))); }

function kb_tables(): void {
    static $done = false; if ($done) return; $done = true; $db = gp_db();
    $db->exec('CREATE TABLE IF NOT EXISTS kb_seen (id VARCHAR(64) PRIMARY KEY, at INT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS kb_daily (uid INT PRIMARY KEY, last VARCHAR(10) NOT NULL, streak INT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS kb_cmds (name VARCHAR(24) PRIMARY KEY, reply VARCHAR(400) NOT NULL, by_name VARCHAR(64) NOT NULL, at INT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS kb_cool (k VARCHAR(80) PRIMARY KEY, at INT NOT NULL)');
}

// ---------- tokens ----------
function kb_app_token(): string {
    $t = kb_read('kickapp.json');
    if (($t['exp'] ?? 0) > time() + 60 && !empty($t['tok'])) return (string)$t['tok'];
    $c = gn_provider('kick'); if (!$c) return '';
    [$s, $r] = gn_http('POST', 'https://id.kick.com/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret']]);
    if ($s !== 200 || empty($r['access_token'])) return '';
    kb_write('kickapp.json', ['tok' => $r['access_token'], 'exp' => time() + (int)($r['expires_in'] ?? 3600)]);
    return (string)$r['access_token'];
}
// the bot account's own token (the account that posts in chat), refreshed when it is about to expire
function kb_bot_token(): string {
    $b = kb_read('kickbot.json'); if (empty($b['access'])) return '';
    if (($b['exp'] ?? 0) > time() + 120) return (string)$b['access'];
    $lock = fopen(kb_file('kickbot.lock'), 'c'); if ($lock) flock($lock, LOCK_EX);
    $b = kb_read('kickbot.json');
    if (($b['exp'] ?? 0) <= time() + 120 && !empty($b['refresh'])) {
        $c = gn_provider('kick');
        [$s, $r] = gn_http('POST', 'https://id.kick.com/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'refresh_token' => $b['refresh']]);
        if ($s === 200 && !empty($r['access_token'])) {
            $b['access'] = $r['access_token']; $b['refresh'] = $r['refresh_token'] ?? $b['refresh']; $b['exp'] = time() + (int)($r['expires_in'] ?? 3600); kb_write('kickbot.json', $b);
        } else { $b['err'] = 'refresh_failed ' . $s; kb_write('kickbot.json', $b); }
    }
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    return (string)($b['access'] ?? '');
}
function kb_api(string $method, string $path, ?array $json = null, string $tok = ''): array {
    $tok = $tok ?: kb_bot_token(); $ch = curl_init('https://api.kick.com/public/v1' . $path);
    $h = ['Accept: application/json', 'Authorization: Bearer ' . $tok];
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERAGENT => 'GoatedNoobieBot/1.0'];
    if ($json !== null) { $o[CURLOPT_POSTFIELDS] = json_encode($json); $h[] = 'Content-Type: application/json'; }
    $o[CURLOPT_HTTPHEADER] = $h; curl_setopt_array($ch, $o);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $d = is_string($body) ? json_decode($body, true) : null;
    return [$code, is_array($d) ? $d : ['raw' => is_string($body) ? substr($body, 0, 300) : '']];
}
// the broadcaster's Kick user id (the channel the bot works in)
function kb_channel_id(): int {
    $b = kb_read('kickbot.json'); if (!empty($b['channel_id'])) return (int)$b['channel_id'];
    [$s, $r] = kb_api('GET', '/channels?slug=' . rawurlencode(kb_channel_slug()), null, kb_app_token());
    $id = (int)($r['data'][0]['broadcaster_user_id'] ?? 0);
    if ($id) { $b['channel_id'] = $id; kb_write('kickbot.json', $b); }
    return $id;
}

// ---------- chat ----------
function kb_say(string $text, ?string $replyTo = null): bool {
    $text = trim(preg_replace('/\s+/', ' ', $text)); if ($text === '') return false;
    $cid = kb_channel_id(); if (!$cid) return false;
    $body = ['broadcaster_user_id' => $cid, 'content' => mb_substr($text, 0, 480), 'type' => 'user'];
    if ($replyTo) $body['reply_to_message_id'] = $replyTo;
    [$s, $r] = kb_api('POST', '/chat', $body);
    if ($s < 200 || $s >= 300) { $b = kb_read('kickbot.json'); $b['last_send_err'] = $s . ' ' . substr(json_encode($r), 0, 200); kb_write('kickbot.json', $b); }
    return $s >= 200 && $s < 300;
}
function kb_subscribe(): array {
    $cid = kb_channel_id(); $out = [];
    $body = ['events' => KB_EVENTS, 'method' => 'webhook'];
    if ($cid) $body['broadcaster_user_id'] = $cid;
    // the app token can subscribe on behalf of the channel; fall back to the bot account's token
    foreach ([kb_app_token(), kb_bot_token()] as $tok) {
        if ($tok === '') continue;
        [$s, $r] = kb_api('POST', '/events/subscriptions', $body, $tok);
        $out[] = ['status' => $s, 'resp' => $r['data'] ?? $r];
        if ($s < 300) { $ok = true; foreach (($r['data'] ?? []) as $e) if (!empty($e['error'])) $ok = false; if ($ok) break; }
    }
    $b = kb_read('kickbot.json'); $b['subscribed'] = $out; $b['subscribed_at'] = time(); kb_write('kickbot.json', $b);
    return $out;
}

// ---------- webhook signature ----------
function kb_public_key(bool $fresh = false): string {
    $k = kb_read('kickpub.json');
    if (!$fresh && !empty($k['pem']) && ($k['t'] ?? 0) > time() - 86400) return (string)$k['pem'];
    [$s, $r] = kb_api('GET', '/public-key', null, kb_app_token());
    $pem = (string)($r['data']['public_key'] ?? '');
    if ($pem !== '') kb_write('kickpub.json', ['pem' => $pem, 't' => time()]);
    return $pem ?: (string)($k['pem'] ?? '');
}
// Kick signs "message id + timestamp + body". Different docs describe RSA-SHA256 (with dots) or Ed25519 (plain concatenation),
// so every documented form is accepted, and only a real signature from Kick's public key passes.
function kb_verify(string $id, string $ts, string $body, string $sigB64): bool {
    $sig = base64_decode($sigB64, true); if ($sig === false || $id === '' || $ts === '') return false;
    $msgs = [$id . '.' . $ts . '.' . $body, $id . $ts . $body];
    foreach ([false, true] as $fresh) {
        $pem = kb_public_key($fresh); if ($pem === '') return false;
        $key = @openssl_pkey_get_public($pem);
        $det = $key ? openssl_pkey_get_details($key) : null;
        if ($det && ($det['type'] ?? -1) === OPENSSL_KEYTYPE_RSA) {
            foreach ($msgs as $m) if (openssl_verify($m, $sig, $key, OPENSSL_ALGO_SHA256) === 1) return true;
        } elseif (function_exists('sodium_crypto_sign_verify_detached') && strlen($sig) === 64) {
            $der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem)); $raw = substr((string)$der, -32);
            foreach ($msgs as $m) if (strlen($raw) === 32 && sodium_crypto_sign_verify_detached($sig, $m, $raw)) return true;
        }
    }
    return false;
}
function kb_seen(string $id): bool {
    kb_tables(); $db = gp_db();
    if (!gp_ignore_insert('kb_seen', ['id', 'at'], [substr($id, 0, 64), time()])) return true;
    if (random_int(1, 200) === 1) $db->prepare('DELETE FROM kb_seen WHERE at<?')->execute([time() - 86400]);
    return false;
}
function kb_cool(string $k, int $secs): bool {   // true when still cooling down
    kb_tables(); $db = gp_db(); $q = $db->prepare('SELECT at FROM kb_cool WHERE k=?'); $q->execute([$k]); $at = (int)$q->fetchColumn();
    if ($at > time() - $secs) return true;
    if (!gp_ignore_insert('kb_cool', ['k', 'at'], [$k, time()])) $db->prepare('UPDATE kb_cool SET at=? WHERE k=?')->execute([time(), $k]);
    return false;
}

// ---------- commands ----------
function kb_badges(array $who): array { $b = $who['identity']['badges'] ?? []; $out = []; foreach ((array)$b as $x) $out[] = strtolower(is_array($x) ? (string)($x['type'] ?? $x['text'] ?? '') : (string)$x); return $out; }
function kb_is_mod(array $who): bool { $b = kb_badges($who); return in_array('moderator', $b, true) || in_array('broadcaster', $b, true) || (int)($who['user_id'] ?? 0) === kb_channel_id(); }
function kb_fmt(int $n): string { return number_format($n, 0, '.', ','); }
function kb_user_for(array $who): int {   // the chatter's GoatedNoobie City account (same as signing in with Kick)
    return gn_upsert_user('kick', (string)$who['user_id'], (string)($who['username'] ?? 'Kick player'), (string)($who['profile_picture'] ?? ''));
}
const KB_HELP = 'GoatedNoobie bot 🐐 commands: !daily (free GNCOINS every day) · !coins · !top · !city · !socials · !commands';
const KB_TIMERS = [
    '🕌 Walk around GoatedNoobie City with chat: goatednoobie.live — sign in with Kick and your coins from !daily are already there',
    '🪙 Type !daily every day for free GNCOINS. Come back day after day to grow your streak!',
    '🏁 Think you can beat the Goated GP lap record? Race now at goatednoobie.live',
    '📲 Follow GoatedNoobie everywhere: type !socials',
];

function kb_handle_chat(array $e): void {
    kb_tables();
    $who = $e['sender'] ?? []; $text = trim((string)($e['content'] ?? '')); $mid = (string)($e['message_id'] ?? '');
    if (empty($who['user_id'])) return;
    $b = kb_read('kickbot.json');
    if (!empty($b['bot_user_id']) && (int)$who['user_id'] === (int)$b['bot_user_id'] && !kb_is_mod($who)) return;   // ignore the bot itself
    // timed promo line, only while chat is active
    $b['msgs'] = (int)($b['msgs'] ?? 0) + 1;
    if ($b['msgs'] >= KB_TIMER_MSGS && time() - (int)($b['timer_at'] ?? 0) > KB_TIMER_MIN * 60) {
        $i = (int)($b['timer_i'] ?? 0); $b['timer_i'] = ($i + 1) % count(KB_TIMERS); $b['timer_at'] = time(); $b['msgs'] = 0; kb_write('kickbot.json', $b);
        kb_say(KB_TIMERS[$i]);
    } else kb_write('kickbot.json', $b);
    if ($text === '' || $text[0] !== KB_PREFIX) return;
    $parts = preg_split('/\s+/', substr($text, 1)); $cmd = strtolower((string)array_shift($parts)); $cmd = preg_replace('/[^a-z0-9_]/', '', $cmd);
    if ($cmd === '') return;
    $name = (string)($who['username'] ?? 'friend'); $at = '@' . $name;
    if (kb_cool('u:' . $who['user_id'], 3)) return;   // per-chatter flood guard
    switch ($cmd) {
        case 'daily': case 'claim': kb_daily($who, $at, $mid); return;
        case 'coins': case 'balance': case 'wallet': {
            $uid = kb_user_for($who); $w = gp_wallet($uid); $per = 150; $tier = min(30, intdiv($w['xp'], $per));
            kb_say("$at you have 🪙 " . kb_fmt($w['coins']) . " GNCOINS · GNPASS tier $tier/30", $mid); return; }
        case 'top': case 'leaderboard': {
            if (kb_cool('g:top', 30)) return;
            $q = gp_db()->query('SELECT u.name, w.coins FROM gp_wallet w JOIN users u ON u.id=w.uid ORDER BY w.coins DESC LIMIT 5'); $rows = $q ? $q->fetchAll(PDO::FETCH_ASSOC) : [];
            if (!$rows) { kb_say('No one has coins yet. Be the first: !daily', $mid); return; }
            $medal = ['🥇', '🥈', '🥉', '4.', '5.']; $l = [];
            foreach ($rows as $i => $r) $l[] = $medal[$i] . ' ' . $r['name'] . ' ' . kb_fmt((int)$r['coins']);
            kb_say('Richest in GoatedNoobie City: ' . implode(' · ', $l), $mid); return; }
        case 'city': case 'game': case 'play':
            if (kb_cool('g:city', 20)) return; kb_say('🕌 GoatedNoobie City: goatednoobie.live — sign in with Kick to keep your coins, outfits and laps', $mid); return;
        case 'socials': case 'links':
            if (kb_cool('g:socials', 20)) return; kb_say('📲 Kick: kick.com/goatednoobie · Instagram: @goatednoobie · TikTok: @goated.noobie · YouTube: @GOATEDNOOBIE', $mid); return;
        case 'commands': case 'help': case 'cmds':
            if (kb_cool('g:help', 20)) return;
            $q = gp_db()->query('SELECT name FROM kb_cmds ORDER BY name'); $extra = $q ? $q->fetchAll(PDO::FETCH_COLUMN) : [];
            kb_say(KB_HELP . ($extra ? ' · ' . implode(' ', array_map(fn($x) => '!' . $x, $extra)) : ''), $mid); return;
        case 'addcmd': case 'editcmd': {
            if (!kb_is_mod($who)) return;
            $n = strtolower(preg_replace('/[^a-z0-9_]/i', '', ltrim((string)array_shift($parts), KB_PREFIX))); $reply = trim(implode(' ', $parts));
            if ($n === '' || $reply === '' || strlen($n) > 24 || in_array($n, ['daily', 'claim', 'coins', 'balance', 'wallet', 'top', 'leaderboard', 'city', 'game', 'play', 'socials', 'links', 'commands', 'help', 'cmds', 'addcmd', 'editcmd', 'delcmd'], true)) { kb_say("$at usage: !addcmd name reply text", $mid); return; }
            $db = gp_db();
            if (!gp_ignore_insert('kb_cmds', ['name', 'reply', 'by_name', 'at'], [$n, mb_substr($reply, 0, 400), $name, time()])) $db->prepare('UPDATE kb_cmds SET reply=?, by_name=?, at=? WHERE name=?')->execute([mb_substr($reply, 0, 400), $name, time(), $n]);
            kb_say("✅ !$n saved", $mid); return; }
        case 'delcmd': {
            if (!kb_is_mod($who)) return;
            $n = strtolower(preg_replace('/[^a-z0-9_]/i', '', ltrim((string)array_shift($parts), KB_PREFIX)));
            $st = gp_db()->prepare('DELETE FROM kb_cmds WHERE name=?'); $st->execute([$n]);
            kb_say($st->rowCount() ? "🗑️ !$n removed" : "$at there is no !$n", $mid); return; }
        default: {
            $q = gp_db()->prepare('SELECT reply FROM kb_cmds WHERE name=?'); $q->execute([$cmd]); $r = $q->fetchColumn();
            if ($r !== false && !kb_cool('c:' . $cmd, 10)) kb_say(str_replace(['{user}', '{channel}'], [$at, kb_channel_slug()], (string)$r), $mid);
        }
    }
}
function kb_daily(array $who, string $at, string $mid): void {
    $uid = kb_user_for($who); $db = gp_db(); $today = gp_today(); $yday = gmdate('Y-m-d', time() - 86400);
    gn_tx_begin();
    try {
        $q = $db->prepare('SELECT last, streak FROM kb_daily WHERE uid=?'); $q->execute([$uid]); $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['last'] === $today) {
            gn_tx_rollback(); $left = 86400 - (time() % 86400);
            kb_say("$at you already claimed today ✅ next !daily in " . intdiv($left, 3600) . 'h ' . intdiv($left % 3600, 60) . 'm (streak: ' . (int)$row['streak'] . ' 🔥)', $mid); return;
        }
        $streak = ($row && $row['last'] === $yday) ? (int)$row['streak'] + 1 : 1;
        $coins = KB_DAILY_BASE + KB_DAILY_STEP * (min($streak, KB_DAILY_MAX_STREAK) - 1);
        if ($row) $db->prepare('UPDATE kb_daily SET last=?, streak=? WHERE uid=?')->execute([$today, $streak, $uid]);
        else gp_ignore_insert('kb_daily', ['uid', 'last', 'streak'], [$uid, $today, $streak]);
        gp_add($uid, $coins, 'kick !daily (day ' . $streak . ')');
        gn_tx_commit();
        $w = gp_wallet($uid);
        $next = $streak < KB_DAILY_MAX_STREAK ? ' Come back tomorrow for +' . ($coins + KB_DAILY_STEP) . '!' : ' Max streak bonus 👑';
        kb_say("$at +$coins GNCOINS 🪙 (streak $streak 🔥) · balance " . kb_fmt($w['coins']) . '.' . $next, $mid);
    } catch (Throwable $t) { gn_tx_rollback(); kb_say("$at something went wrong, try again in a minute", $mid); }
}
function kb_handle_follow(array $e): void {
    $f = $e['follower'] ?? []; if (empty($f['username'])) return;
    if (kb_cool('follow:' . ($f['user_id'] ?? $f['username']), 86400 * 30)) return;   // thank each follower once
    kb_say('💚 Welcome to the family @' . $f['username'] . '! Type !daily for free GNCOINS and visit goatednoobie.live');
}
