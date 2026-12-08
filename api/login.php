<?php
// Starts a sign-in: sends the visitor to Kick, Google or Facebook.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
gn_session();
$p = (string)($_GET['p'] ?? '');
$c = gn_provider($p);
if (!$c) { http_response_code(503); header('Content-Type: text/plain; charset=utf-8'); echo 'This sign-in option is not set up yet.'; exit; }
$state = gn_b64url(random_bytes(24));
$verifier = gn_b64url(random_bytes(48));
$_SESSION['oauth'] = ['p' => $p, 'state' => $state, 'verifier' => $verifier, 'popup' => !empty($_GET['popup']), 't' => time()];
$challenge = gn_b64url(hash('sha256', $verifier, true));
if ($p === 'kick') {
    $url = 'https://id.kick.com/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => $c['client_id'], 'redirect_uri' => $c['redirect'],
        'scope' => 'user:read', 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']);
} elseif ($p === 'google') {
    $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['response_type' => 'code', 'client_id' => $c['client_id'], 'redirect_uri' => $c['redirect'],
        'scope' => 'openid profile', 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'prompt' => 'select_account']);
} else {
    $url = 'https://www.facebook.com/v23.0/dialog/oauth?' . http_build_query(['response_type' => 'code', 'client_id' => $c['client_id'], 'redirect_uri' => $c['redirect'],
        'scope' => 'public_profile', 'state' => $state]);
}
header('Cache-Control: no-store');
header('Location: ' . $url, true, 302);
