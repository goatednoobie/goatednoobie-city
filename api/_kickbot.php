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
const KB_EVENTS = [['name' => 'chat.message.sent', 'version' => 1], ['name' => 'channel.followed', 'version' => 1],
    ['name' => 'channel.subscription.new', 'version' => 1], ['name' => 'channel.subscription.renewal', 'version' => 1], ['name' => 'channel.subscription.gifts', 'version' => 1]];
const KB_EVENTS_V = 2;   // bump when KB_EVENTS changes: the bot re-subscribes by itself

function kb_file(string $n): string { $d = gn_data_dir(); if (!is_dir($d)) @mkdir($d, 0770, true); return $d . '/' . $n; }
function kb_read(string $n): array { $f = kb_file($n); $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; return is_array($j) ? $j : []; }
function kb_write(string $n, array $v): void { $f = kb_file($n); $tmp = $f . '.' . getmypid() . '.tmp'; if (@file_put_contents($tmp, json_encode($v)) !== false) { @chmod($tmp, 0600); @rename($tmp, $f); } }
// read-modify-write under a lock, so two requests at the same time never overwrite each other's changes
function kb_update(string $n, callable $fn): array {
    $lock = fopen(kb_file($n . '.lock'), 'c'); if ($lock) flock($lock, LOCK_EX);
    try { $v = $fn(kb_read($n)); if (is_array($v)) kb_write($n, $v); else $v = kb_read($n); }
    finally { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } }
    return $v;
}
// the bot account's sign-in lives in its own file; only connecting, refreshing and disconnecting write it
const KB_TOK = 'kickbot_tok.json';
function kb_tok_read(): array {
    $t = kb_read(KB_TOK); if ($t) return $t;
    $b = kb_read('kickbot.json');   // one-time move from the old shared file
    if (!empty($b['access'])) { $t = array_intersect_key($b, array_flip(['access', 'refresh', 'exp', 'bot_user_id', 'bot_name', 'connected_at'])); kb_update(KB_TOK, fn($o) => $o ?: $t); return kb_read(KB_TOK); }
    return [];
}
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
    // chat activity for the Wall of Fame: active minutes per chatter per ISO week (no coins)
    $db->exec('CREATE TABLE IF NOT EXISTS kb_chatw (uid INT NOT NULL, week VARCHAR(10) NOT NULL, mins INT NOT NULL, last INT NOT NULL, lastmsg VARCHAR(32) NOT NULL, PRIMARY KEY (uid, week))');
    $db->exec('CREATE TABLE IF NOT EXISTS kb_champs (week VARCHAR(10) PRIMARY KEY, uid INT NOT NULL, mins INT NOT NULL, at INT NOT NULL)');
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
function kb_bot_token(bool $force = false, int $ahead = 120): string {
    $b = kb_tok_read(); if (empty($b['access'])) return '';
    if (!$force && ($b['exp'] ?? 0) > time() + $ahead) return (string)$b['access'];
    $lock = fopen(kb_file(KB_TOK . '.lock'), 'c'); if ($lock) flock($lock, LOCK_EX);
    $old = (string)$b['access']; $b = kb_read(KB_TOK);
    if (($force && ($b['access'] ?? '') === $old || ($b['exp'] ?? 0) <= time() + $ahead) && !empty($b['refresh'])) {
        $c = gn_provider('kick'); if (!$c) { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } return (string)($b['access'] ?? ''); }
        [$s, $r] = gn_http('POST', 'https://id.kick.com/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'refresh_token' => $b['refresh']]);
        if ($s === 200 && !empty($r['access_token'])) {
            $b['access'] = $r['access_token']; $b['refresh'] = $r['refresh_token'] ?? $b['refresh']; $b['exp'] = time() + (int)($r['expires_in'] ?? 3600); $b['refreshed_at'] = time(); unset($b['err']); kb_write(KB_TOK, $b);
        } else { $b['err'] = 'refresh_failed ' . $s . ' ' . substr(json_encode($r), 0, 150); kb_write(KB_TOK, $b); }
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
    if ($id) kb_update('kickbot.json', function ($o) use ($id) { $o['channel_id'] = $id; return $o; });
    return $id;
}

// ---------- chat ----------
function kb_say(string $text, ?string $replyTo = null): bool {
    $text = trim(preg_replace('/\s+/', ' ', $text)); if ($text === '') return false;
    $cid = kb_channel_id(); if (!$cid) return false;
    $body = ['broadcaster_user_id' => $cid, 'content' => mb_substr($text, 0, 480), 'type' => 'user'];
    if ($replyTo) $body['reply_to_message_id'] = $replyTo;
    [$s, $r] = kb_api('POST', '/chat', $body);
    if ($s === 401 && ($t = kb_bot_token(true)) !== '') [$s, $r] = kb_api('POST', '/chat', $body, $t);   // token rejected: refresh once and retry
    $err = ($s < 200 || $s >= 300) ? $s . ' ' . substr(json_encode($r), 0, 200) . ' · ' . gmdate('Y-m-d H:i') . ' UTC' : null;
    $prev = kb_read('kickbot.json')['last_send_err'] ?? null;
    if ($err !== null || $prev !== null) kb_update('kickbot.json', function ($o) use ($err) { if ($err === null) unset($o['last_send_err']); else $o['last_send_err'] = $err; return $o; });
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
    kb_update('kickbot.json', function ($o) use ($out) { $o['subscribed'] = $out; $o['subscribed_at'] = time(); return $o; });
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
const KB_HELP = 'GoatedNoobie bot 🐐 commands: !daily (free GNCOINS every day) · !coins · !top · !fame (top chatters this week) · !city · !socials · !commands';
const KB_TIMERS = [
    '🕌 Walk around GoatedNoobie City with chat: goatednoobie.live — sign in with Kick and your coins from !daily are already there',
    '🪙 Type !daily every day for free GNCOINS. Come back day after day to grow your streak!',
    '🏁 Think you can beat the Goated GP lap record? Race now at goatednoobie.live',
    '📲 Follow GoatedNoobie everywhere: type !socials',
    '👑 The most active chatter of the week gets the Chatter Champion skin (it can\'t be bought) and a spot on the Wall of Fame. Check !fame',
];

function kb_handle_chat(array $e): void {
    kb_tables();
    $who = $e['sender'] ?? []; $text = trim((string)($e['content'] ?? '')); $mid = (string)($e['message_id'] ?? '');
    if (empty($who['user_id'])) return;
    // the live chat wall in the Kick building (only people inside it get it); emotes become their name
    try { $shown = trim(preg_replace('~\[emote:\d+:([A-Za-z0-9_]+)\]~', ':$1:', $text) ?? $text);
        $col = (string)($who['identity']['username_color'] ?? '');
        if ($shown !== '') gn_live('/_achat', ['n' => (string)($who['username'] ?? ''), 'c' => preg_match('~^#[0-9a-fA-F]{6}$~', $col) ? $col : '', 'm' => mb_substr($shown, 0, 300)]);
    } catch (Throwable $t) {}
    $bt = kb_tok_read();
    if (!empty($bt['bot_user_id']) && (int)$who['user_id'] === (int)$bt['bot_user_id'] && !kb_is_mod($who)) return;   // ignore the bot itself
    try { kb_chat_activity($who, $text); kb_award_champion(); } catch (Throwable $t) { error_log('kickbot fame: ' . $t->getMessage()); }
    // timed promo line, only while chat is active
    $promo = null;
    kb_update('kickbot.json', function ($o) use (&$promo) {
        $o['msgs'] = (int)($o['msgs'] ?? 0) + 1;
        if ($o['msgs'] >= KB_TIMER_MSGS && time() - (int)($o['timer_at'] ?? 0) > KB_TIMER_MIN * 60) { $i = (int)($o['timer_i'] ?? 0); $promo = KB_TIMERS[$i % count(KB_TIMERS)]; $o['timer_i'] = ($i + 1) % count(KB_TIMERS); $o['timer_at'] = time(); $o['msgs'] = 0; }
        return $o; });
    if ($promo !== null) kb_say($promo);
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
        case 'fame': case 'chatters': case 'wall': {
            if (kb_cool('g:fame', 30)) return;
            $rows = kb_week_top(gp_week());
            if (!$rows) { kb_say('💬 Wall of Fame is empty this week. Chat while the stream is live to get on it — #1 on Sunday night wins the Chatter Champion skin 👑', $mid); return; }
            $medal = ['🥇', '🥈', '🥉', '4.', '5.']; $l = []; foreach ($rows as $i => $r) $l[] = $medal[$i] . ' ' . $r['name'] . ' ' . kb_fmt((int)$r['mins'] * KB_XP) . ' XP';
            kb_say('💬 Wall of Fame this week: ' . implode(' · ', $l) . ' — #1 wins the Chatter Champion skin 👑', $mid); return; }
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
            if ($n === '' || $reply === '' || strlen($n) > 24 || in_array($n, ['daily', 'claim', 'coins', 'balance', 'wallet', 'top', 'leaderboard', 'city', 'game', 'play', 'socials', 'links', 'commands', 'help', 'cmds', 'addcmd', 'editcmd', 'delcmd', 'fame', 'chatters', 'wall'], true)) { kb_say("$at usage: !addcmd name reply text", $mid); return; }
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
// ---------- Wall of Fame & Chatter Champion ----------
const KB_CHAMP_ITEM = 'skin_champion', KB_CHAMP_MIN = 10, KB_XP = 10;   // #1 of the week needs at least 10 active minutes; 1 active minute = 10 chat XP
function kb_is_live(): bool {   // official API, cached 60 s
    $c = kb_read('kicklivebot.json'); if (($c['t'] ?? 0) > time() - 60) return !empty($c['live']);
    [$s, $r] = kb_api('GET', '/channels?slug=' . rawurlencode(kb_channel_slug()), null, kb_app_token());
    $live = $s === 200 ? (bool)($r['data'][0]['stream']['is_live'] ?? false) : !empty($c['live']);
    kb_write('kicklivebot.json', ['live' => $live, 't' => time()]); return $live;
}
// one real message per minute counts as an active minute, only while live; commands, very short messages and repeats do not count
// chat bots never count on the Wall of Fame (Kick's own KickBot, BotRix, our bot, …)
const KB_BOTS = ['kickbot', 'botrix', 'goatednoobiebot', 'streamelements', 'nightbot', 'fossabot', 'moobot', 'wizebot', 'streamlabs', 'sery_bot', 'kicklet'];
function kb_is_botname(string $n): bool { $n = strtolower(trim($n)); return $n === '' || in_array($n, KB_BOTS, true) || $n === kb_bot_login(); }
function kb_chat_activity(array $who, string $text): void {
    if ($text === '' || $text[0] === KB_PREFIX || kb_is_botname((string)($who['username'] ?? ''))) return;
    $clean = mb_strtolower(trim(preg_replace('/\s+/', ' ', $text)));
    if (mb_strlen($clean) < 4 || !kb_is_live()) return;
    $b = kb_tok_read(); if (!empty($b['bot_user_id']) && (int)$who['user_id'] === (int)$b['bot_user_id']) return;
    $uid = kb_user_for($who); $db = gp_db(); $wk = gp_week(); $h = substr(md5($clean), 0, 16);
    $q = $db->prepare('SELECT last, lastmsg FROM kb_chatw WHERE uid=? AND week=?'); $q->execute([$uid, $wk]); $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) { gp_ignore_insert('kb_chatw', ['uid', 'week', 'mins', 'last', 'lastmsg'], [$uid, $wk, 0, 0, '']); $r = ['last' => 0, 'lastmsg' => '']; }
    if (time() - (int)$r['last'] < 60 || $r['lastmsg'] === $h) return;
    $db->prepare('UPDATE kb_chatw SET mins=mins+1, last=?, lastmsg=? WHERE uid=? AND week=?')->execute([time(), $h, $uid, $wk]);
    kb_fame_push();
}
// the board data: top 5 chatters this week (chat XP) + the latest Chatter Champion
function kb_fame_data(): array {
    $champ = kb_award_champion();
    return ['week' => array_map(fn($r) => ['n' => (string)$r['name'], 'x' => (int)$r['mins'] * KB_XP], kb_week_top(gp_week(), 7)),
            'champ' => $champ ? ['n' => (string)$champ['name'], 'w' => (string)$champ['week'], 'x' => (int)$champ['mins'] * KB_XP] : null];
}
// send the new ranking straight to everyone in the city (the boards update instantly)
// ---------- subs: a celebration at the spawn of the city ----------
function kb_sub_push(array $sub): void {
    kb_update('kickbot.json', function ($o) use ($sub) { $o['last_sub'] = $sub + ['at' => time()]; return $o; });
    if (!function_exists('curl_init')) return;
    $ch = curl_init('http://127.0.0.1:8787/_notify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['g' => ['sub'], 'sub' => $sub]), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 200, CURLOPT_TIMEOUT_MS => 400]);
    @curl_exec($ch);
}
function kb_handle_sub(string $type, array $e): void {
    $nm = fn($u) => (is_array($u) && empty($u['is_anonymous']) && !empty($u['username'])) ? (string)$u['username'] : 'Anonymous';
    if ($type === 'channel.subscription.gifts') {
        $g = is_array($e['giftees'] ?? null) ? $e['giftees'] : [];
        foreach ($g as $u) if (!empty($u['user_id'])) kb_cool('giftee:' . (int)$u['user_id'], 300);   // their own "new sub" event right after is part of this gift
        kb_sub_push(['kind' => 'gift', 'name' => $nm($e['gifter'] ?? null), 'count' => max(1, count($g))]);
        return;
    }
    $s = $e['subscriber'] ?? []; $uid = (int)($s['user_id'] ?? 0);
    if ($uid && kb_cool('giftee:' . $uid, 300)) return;
    $kind = $type === 'channel.subscription.renewal' ? 'renew' : 'new';
    kb_sub_push(['kind' => $kind, 'name' => $nm($s), 'count' => 1, 'months' => max(1, (int)($e['duration'] ?? 1))]);
}
// re-subscribe once when new event types were added (Kick keeps existing subscriptions, so this is safe to repeat)
function kb_events_check(): void {
    if ((int)(kb_read('kickbot.json')['events_v'] ?? 0) >= KB_EVENTS_V) return;
    kb_update('kickbot.json', function ($o) { $o['events_v'] = KB_EVENTS_V; return $o; });
    kb_subscribe();
}
// one-time test celebrations sent from the repo: api/subtest.json {"id","at","kind","name","count"} plays once, at or after "at"
function kb_subtest_check(): void {
    $f = __DIR__ . '/subtest.json'; if (!is_file($f)) return;
    $j = json_decode((string)@file_get_contents($f), true); if (!is_array($j) || empty($j['id']) || time() < (int)($j['at'] ?? 0) || time() > (int)($j['at'] ?? 0) + 900) return;
    $go = false; kb_update('kickbot.json', function ($o) use ($j, &$go) { if (($o['subtest_id'] ?? '') === $j['id']) return $o; $o['subtest_id'] = $j['id']; $go = true; return $o; });
    if ($go) kb_sub_push(['kind' => (string)($j['kind'] ?? 'gift'), 'name' => (string)($j['name'] ?? 'GoatedNoobie'), 'count' => (int)($j['count'] ?? 5), 'months' => (int)($j['months'] ?? 1)]);
}
function kb_fame_push(): void {
    $d = kb_fame_data(); kb_write('chatfame.json', $d + ['t' => time()]);
    if (!function_exists('curl_init')) return;
    $ch = curl_init('http://127.0.0.1:8787/_notify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['g' => ['fame'], 'fame' => $d]), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 200, CURLOPT_TIMEOUT_MS => 400]);
    @curl_exec($ch);
}
function kb_week_top(string $wk, int $n = 5): array {
    kb_tables(); $q = gp_db()->prepare('SELECT u.id, u.name, c.mins FROM kb_chatw c JOIN users u ON u.id=c.uid WHERE c.week=? ORDER BY c.mins DESC, c.last ASC LIMIT ' . ((int)$n + 12));
    $q->execute([$wk]); return array_slice(array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC), fn($r) => !kb_is_botname((string)$r['name']))), 0, (int)$n);   // bots already counted are left out
}
// once a new week starts: last week's #1 becomes Chatter Champion and gets the skin that cannot be bought
function kb_award_champion(): ?array {
    kb_tables(); $prev = gmdate('o-\WW', time() - 7 * 86400); $db = gp_db();
    if (gp_ignore_insert('gp_once', ['uid', 'k', 'at'], [0, 'champ:' . $prev, time()])) {
        $top = kb_week_top($prev, 1);
        if ($top && (int)$top[0]['mins'] >= KB_CHAMP_MIN) {
            $uid = (int)$top[0]['id'];
            gp_ignore_insert('kb_champs', ['week', 'uid', 'mins', 'at'], [$prev, $uid, (int)$top[0]['mins'], time()]);
            gp_ignore_insert('gp_owned', ['uid', 'item', 'at'], [$uid, KB_CHAMP_ITEM, time()]);
            try { kb_say('🏆 Chatter Champion of last week: @' . $top[0]['name'] . ' with ' . kb_fmt((int)$top[0]['mins'] * KB_XP) . ' chat XP! The Champion skin is theirs and their name is on the Wall of Fame in GoatedNoobie City 👑'); } catch (Throwable $t) {}
        }
    }
    $q = $db->query('SELECT k.week, k.mins, u.name FROM kb_champs k JOIN users u ON u.id=k.uid ORDER BY k.week DESC LIMIT 1'); $r = $q ? $q->fetch(PDO::FETCH_ASSOC) : null;
    return $r ?: null;
}
function kb_handle_follow(array $e): void {
    $f = $e['follower'] ?? []; if (empty($f['username'])) return;
    if (kb_cool('follow:' . ($f['user_id'] ?? $f['username']), 86400 * 30)) return;   // thank each follower once
    kb_say('💚 Welcome to the family @' . $f['username'] . '! Type !daily for free GNCOINS and visit goatednoobie.live');
}
