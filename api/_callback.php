<?php
// Finishes a sign-in: checks the answer from the provider, reads the profile, logs the player in.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
gn_session();
$P = $GN_PROVIDER ?? '';
$o = $_SESSION['oauth'] ?? null;
unset($_SESSION['oauth']);
$popup = is_array($o) && !empty($o['popup']);

function gn_finish(bool $ok, bool $popup, string $msg = ''): never {
    header('Cache-Control: no-store');
    if (!$popup) { $nx = (string)($GLOBALS['o']['next'] ?? ''); header('Location: ' . ($ok && $nx === '/api/kickbot.php' ? $nx : '/' . ($ok ? '?joined=1' : '?join_error=1')), true, 302); exit; }
    header('Content-Type: text/html; charset=utf-8');
    $payload = json_encode(['gnLogin' => $ok, 'err' => $msg]);
    echo '<!DOCTYPE html><meta charset="utf-8"><title>GoatedNoobie City</title><body style="background:#140a26;color:#fff;font:600 16px system-ui;display:grid;place-items:center;height:100vh;margin:0">'
       . '<p>' . ($ok ? 'Signed in. You can close this window.' : 'Sign-in did not work. You can close this window and try again.') . '</p>'
       . '<script>try{window.opener&&window.opener.postMessage(' . $payload . ',location.origin)}catch(e){}setTimeout(function(){window.close();setTimeout(function(){location.href="/"},400)},300)</script>';
    exit;
}

$c = gn_provider($P);
if (!$c || !is_array($o) || ($o['p'] ?? '') !== $P || time() - (int)($o['t'] ?? 0) > 900) gn_finish(false, $popup, 'expired');
if (!hash_equals((string)$o['state'], (string)($_GET['state'] ?? ''))) gn_finish(false, $popup, 'state');
$code = (string)($_GET['code'] ?? '');
if ($code === '') gn_finish(false, $popup, 'cancelled');

try {
    if ($P === 'kick') {
        [$s, $tok] = gn_http('POST', 'https://id.kick.com/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
            'redirect_uri' => $c['redirect'], 'code_verifier' => $o['verifier'], 'code' => $code], ['Content-Type: application/x-www-form-urlencoded']);
        if ($s !== 200 || empty($tok['access_token'])) gn_finish(false, $popup, 'token');
        [$s, $me] = gn_http('GET', 'https://api.kick.com/public/v1/users', [], ['Authorization: Bearer ' . $tok['access_token']]);
        $u = $me['data'][0] ?? null;
        if ($s !== 200 || !$u || empty($u['user_id'])) gn_finish(false, $popup, 'profile');
        if (!empty($o['bot'])) {   // connecting the chat bot account: keep its tokens, do not sign in as it
            require_once __DIR__ . '/_kickbot.php';
            require_once __DIR__ . '/_gp.php';
            if (!kb_can_manage(gn_user())) gn_finish(false, false, 'not_allowed');
            $nt = ['access' => $tok['access_token'], 'refresh' => $tok['refresh_token'] ?? '', 'exp' => time() + (int)($tok['expires_in'] ?? 3600),
                'bot_user_id' => (int)$u['user_id'], 'bot_name' => (string)($u['name'] ?? ''), 'connected_at' => time()];
            kb_update(KB_TOK, fn($o) => $nt);
            kb_update('kickbot.json', function ($o) { unset($o['err'], $o['last_send_err'], $o['access'], $o['refresh'], $o['exp']); return $o; });
            kb_subscribe();
            header('Cache-Control: no-store'); header('Location: /api/kickbot.php?connected=1', true, 302); exit;
        }
        $uid = gn_upsert_user('kick', (string)$u['user_id'], (string)($u['name'] ?? 'Kick player'), (string)($u['profile_picture'] ?? ''));
    } elseif ($P === 'google') {
        [$s, $tok] = gn_http('POST', 'https://oauth2.googleapis.com/token', ['grant_type' => 'authorization_code', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
            'redirect_uri' => $c['redirect'], 'code_verifier' => $o['verifier'], 'code' => $code], ['Content-Type: application/x-www-form-urlencoded']);
        if ($s !== 200 || empty($tok['access_token'])) gn_finish(false, $popup, 'token');
        [$s, $u] = gn_http('GET', 'https://openidconnect.googleapis.com/v1/userinfo', [], ['Authorization: Bearer ' . $tok['access_token']]);
        if ($s !== 200 || empty($u['sub'])) gn_finish(false, $popup, 'profile');
        $uid = gn_upsert_user('google', (string)$u['sub'], (string)($u['given_name'] ?? $u['name'] ?? 'Player'), (string)($u['picture'] ?? ''));
    } else {
        [$s, $tok] = gn_http('GET', 'https://graph.facebook.com/v23.0/oauth/access_token?' . http_build_query(['client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
            'redirect_uri' => $c['redirect'], 'code' => $code]));
        if ($s !== 200 || empty($tok['access_token'])) gn_finish(false, $popup, 'token');
        [$s, $u] = gn_http('GET', 'https://graph.facebook.com/v23.0/me?' . http_build_query(['fields' => 'id,first_name,name,picture.width(200).height(200)', 'access_token' => $tok['access_token']]));
        if ($s !== 200 || empty($u['id'])) gn_finish(false, $popup, 'profile');
        $uid = gn_upsert_user('facebook', (string)$u['id'], (string)($u['first_name'] ?? $u['name'] ?? 'Player'), (string)($u['picture']['data']['url'] ?? ''));
    }
} catch (Throwable $e) {
    error_log('gn login: ' . $e->getMessage());
    gn_finish(false, $popup, 'server');
}
session_regenerate_id(true);
$_SESSION['uid'] = $uid;
gn_remember_set($uid);
gn_finish(true, $popup);
