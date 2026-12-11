<?php
// Chat bot control page for the broadcaster and admins: connect the bot account, (re)subscribe to chat, send a test line.
declare(strict_types=1);
require __DIR__ . '/_kickbot.php';
gn_session();
$u = gn_user();
header('Cache-Control: no-store');
if (!kb_can_manage($u)) {
    http_response_code($u ? 403 : 401); header('Content-Type: text/html; charset=utf-8');
    $who = $u ? 'You are signed in as <b>' . htmlspecialchars((string)($u['name'] ?? '?'), ENT_QUOTES) . '</b>, which is not the broadcaster, an admin or the bot account.' : 'Sign in with your <b>goatednoobie</b> Kick account to set up the chat bot.';
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GoatedNoobie Kick bot</title><body style="margin:0;background:#140a26;color:#fff;font:16px/1.5 system-ui;display:grid;place-items:center;min-height:100vh"><div style="max-width:460px;padding:24px;text-align:center">'
       . '<h1 style="margin:0 0 10px">🐐 Kick chat bot</h1><p>' . $who . '</p>'
       . ($u ? '<p><a href="#" onclick="fetch(\'/api/logout.php\',{method:\'POST\',headers:{\'X-GN\':\'1\',\'Content-Type\':\'application/json\'},body:\'{}\'}).then(function(){location.reload()});return false" style="color:#ffd23f">Sign out</a> first, then sign in with your goatednoobie account.</p>' : '')
       . '<a href="/api/login.php?p=kick&amp;next=kickbot" style="display:inline-block;margin-top:10px;background:#53fc18;color:#0b1a05;font-weight:800;padding:12px 20px;border-radius:12px;text-decoration:none">Sign in with Kick</a></div>';
    exit;
}
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)($_SESSION['kbcsrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Bad request'); }
    $a = (string)($_POST['a'] ?? '');
    if ($a === 'sub') { $r = kb_subscribe(); $msg = 'Subscribe: ' . json_encode($r); }
    elseif ($a === 'subfx') { kb_sub_push(['kind' => 'gift', 'name' => 'GoatedNoobie', 'count' => 5]); $msg = 'Sub celebration sent to everyone in the city.'; }
    elseif ($a === 'test') { $msg = kb_say('🐐 GoatedNoobie bot is online! Type !daily for free GNCOINS · !commands for the list') ? 'Test message sent.' : 'Sending failed (see "Last send error").'; }
    elseif ($a === 'list') { [$s, $r] = kb_api('GET', '/events/subscriptions', null, kb_app_token()); $msg = 'Subscriptions (' . $s . '): ' . json_encode($r['data'] ?? $r); }
    elseif ($a === 'off') { kb_update(KB_TOK, fn($o) => []); kb_update('kickbot.json', function ($o) { unset($o['access'], $o['refresh'], $o['exp']); return $o; }); $msg = 'Bot account disconnected.'; }
}
$_SESSION['kbcsrf'] = $_SESSION['kbcsrf'] ?? gn_b64url(random_bytes(18));
$cid = kb_channel_id(); $tk = kb_tok_read(); $b = kb_read('kickbot.json');
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
$row = fn($k, $v) => '<tr><th>' . $e($k) . '</th><td>' . $v . '</td></tr>';
$ago = fn($t) => $t ? $e(gmdate('Y-m-d H:i', (int)$t) . ' UTC') : '—';
header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GoatedNoobie Kick bot</title>
<style>body{margin:0;background:#140a26;color:#fff;font:15px/1.5 system-ui,sans-serif}main{max-width:760px;margin:30px auto;padding:0 18px}h1{margin:0 0 4px}p.s{color:#ffffffa0;margin:0 0 20px}
table{width:100%;border-collapse:collapse;background:#ffffff0d;border-radius:14px;overflow:hidden}th,td{text-align:left;padding:10px 14px;border-bottom:1px solid #ffffff12;vertical-align:top}th{width:200px;color:#ffd23f;font-weight:700}
.btns{display:flex;flex-wrap:wrap;gap:10px;margin:18px 0}button,a.b{border:0;border-radius:12px;padding:11px 16px;font:700 14px system-ui;cursor:pointer;background:#53fc18;color:#0b1a05;text-decoration:none}button.g{background:#ffffff1a;color:#fff}
.msg{background:#ffffff14;border-radius:12px;padding:12px;word-break:break-all;margin:14px 0}.ok{color:#53fc18}.bad{color:#ff6b6b}ol li{margin:6px 0}code{background:#0006;padding:2px 6px;border-radius:6px}</style></head><body><main>
<h1>🐐 Kick chat bot</h1><p class="s">Commands: <code>!daily</code> <code>!coins</code> <code>!top</code> <code>!city</code> <code>!socials</code> <code>!commands</code> · mods: <code>!addcmd name text</code> <code>!delcmd name</code></p>
<?php if (!empty($_GET['connected'])) echo '<div class="msg ok">Bot account connected and chat events subscribed.</div>'; if ($msg) echo '<div class="msg">' . $e($msg) . '</div>'; ?>
<table>
<?= $row('Channel', $e(kb_channel_slug()) . ' (id ' . $e($cid ?: '?') . ')') ?>
<?= $row('Bot account', !empty($tk['access']) ? '<span class="ok">' . $e($tk['bot_name'] ?? '?') . '</span> · connected ' . $ago($tk['connected_at'] ?? 0) . (!empty($tk['refreshed_at']) ? ' · renewed ' . $ago($tk['refreshed_at']) : '') : '<span class="bad">not connected</span>') ?>
<?= $row('Last Kick event', !empty($b['last_event']) ? $e($b['last_event']['type'] ?? '') . ' · ' . $ago($b['last_event']['at'] ?? 0) : '<span class="bad">none received yet</span>') ?>
<?= $row('Subscribed', !empty($b['subscribed_at']) ? $ago($b['subscribed_at']) . '<br><small>' . $e(json_encode($b['subscribed'] ?? [])) . '</small>' : '—') ?>
<?= $row('Last send error', $e($tk['err'] ?? $b['last_send_err'] ?? '—')) ?>
<?= $row('Webhook URL', '<code>' . $e(gn_base_url() . '/api/kickhook.php') . '</code>') ?>
</table>
<div class="btns">
<a class="b" href="/api/login.php?p=kick&amp;bot=1">🔗 Connect bot account</a>
<?php foreach (['sub' => '🔔 Subscribe to chat', 'list' => '📋 List subscriptions', 'test' => '💬 Send test message', 'subfx' => '🎉 Test sub celebration', 'off' => '⏏ Disconnect'] as $k => $l): ?>
<form method="post" style="margin:0"><input type="hidden" name="csrf" value="<?= $e($_SESSION['kbcsrf']) ?>"><input type="hidden" name="a" value="<?= $k ?>"><button class="<?= $k === 'sub' ? '' : 'g' ?>"><?= $l ?></button></form>
<?php endforeach; ?>
</div>
<h3>Setup (once)</h3><ol>
<li>In your Kick developer app (kick.com/settings/developer): turn <b>Enable webhooks</b> on and set the webhook URL to <code><?= $e(gn_base_url() . '/api/kickhook.php') ?></code>.</li>
<li>Make sure the app has the scopes <code>chat:write</code> and <code>events:subscribe</code> ticked.</li>
<li>Press <b>Connect bot account</b> and sign in to Kick with the account the bot should post as (a separate bot account looks best — make it a moderator in your channel; your own account works too).</li>
<li>Press <b>Send test message</b>, then type <code>!daily</code> in your chat.</li></ol>
</main></body></html>
