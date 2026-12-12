<?php
// Is the channel live on Kick right now? Public, cached for 45 s so every visitor polling it costs one Kick call per 45 s.
// Uses the site's own Kick app (client credentials) and the official API: GET https://api.kick.com/public/v1/channels?slug=...
declare(strict_types=1);
require __DIR__ . '/_lib.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

$cfg = gn_config();
$slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($cfg['kick_channel'] ?? 'goatednoobie')));
$dir = gn_data_dir();
if (!is_dir($dir)) @mkdir($dir, 0770, true);
$cacheF = $dir . '/kicklive.json';
$tokF = $dir . '/kickapp.json';

$cached = is_file($cacheF) ? json_decode((string)@file_get_contents($cacheF), true) : null;
if (is_array($cached) && time() - (int)($cached['t'] ?? 0) < 45) { unset($cached['t']); echo json_encode($cached); exit; }

$lock = fopen($dir . '/kicklive.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {   // someone else is refreshing: serve what we have
    $out = is_array($cached) ? $cached : ['live' => false];
    unset($out['t']); echo json_encode($out); exit;
}

function kl_token(string $tokF): string {
    $t = is_file($tokF) ? json_decode((string)@file_get_contents($tokF), true) : null;
    if (is_array($t) && ($t['exp'] ?? 0) > time() + 60 && !empty($t['tok'])) return (string)$t['tok'];
    $c = gn_provider('kick');
    if (!$c) return '';
    [$s, $r] = gn_http('POST', 'https://id.kick.com/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret']]);
    if ($s !== 200 || empty($r['access_token'])) return '';
    @file_put_contents($tokF, json_encode(['tok' => $r['access_token'], 'exp' => time() + (int)($r['expires_in'] ?? 3600)]), LOCK_EX);
    @chmod($tokF, 0600);
    return (string)$r['access_token'];
}

$out = is_array($cached) ? $cached : ['live' => false];
$tok = kl_token($tokF);
if ($tok !== '') {
    [$s, $r] = gn_http('GET', 'https://api.kick.com/public/v1/channels?slug=' . rawurlencode($slug), [], ['Authorization: Bearer ' . $tok]);
    if ($s === 401) @unlink($tokF);
    if ($s === 200 && isset($r['data'][0])) {
        $ch = $r['data'][0]; $st = is_array($ch['stream'] ?? null) ? $ch['stream'] : [];
        $out = ['live' => (bool)($st['is_live'] ?? false), 'viewers' => (int)($st['viewer_count'] ?? 0),
                'title' => (function_exists('mb_substr') ? mb_substr((string)($ch['stream_title'] ?? ''), 0, 120) : substr((string)($ch['stream_title'] ?? ''), 0, 120)), 'url' => 'https://kick.com/' . $slug];
    }
}
$out['t'] = time();
@file_put_contents($cacheF, json_encode($out), LOCK_EX);
flock($lock, LOCK_UN);
unset($out['t']);
echo json_encode($out);
// keep the chat bot's sign-in fresh even when nobody uses a command (at most once per 45 s, after the answer is sent)
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
try { require_once __DIR__ . '/_kickbot.php'; kb_bot_token(false, 900); kb_events_check(); kb_subtest_check(); gp_fix_once(); gp_fix_race_reset(); gp_fix_race_reset('20261212b'); gp_fix_owner_cars(); gp_fix_owner_cars_remove(); } catch (Throwable $t) { error_log('kickbot keepalive: ' . $t->getMessage()); }
