<?php
// Webhook for Kick events (chat messages, follows). Set this URL in the Kick developer app:
//   https://goatednoobie.live/api/kickhook.php
// Every request must carry a valid Kick signature; anything else is refused.
declare(strict_types=1);
require __DIR__ . '/_kickbot.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{"ok":false}'; exit; }
$body = (string)file_get_contents('php://input');
if (strlen($body) > 65536) { http_response_code(413); echo '{"ok":false}'; exit; }
$h = fn(string $k) => (string)($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $k))] ?? '');
$id = $h('Kick-Event-Message-Id'); $ts = $h('Kick-Event-Message-Timestamp');
$sig = $h('Kick-Event-Signature') ?: $h('Kick-Event-Message-Signature');
$type = $h('Kick-Event-Type') ?: $h('Kick-Event-Subscription-Type');
if (!kb_verify($id, $ts, $body, $sig)) { http_response_code(401); echo '{"ok":false,"error":"signature"}'; exit; }
if (ctype_digit($ts) && abs(time() - (int)$ts) > 600 && abs(time() * 1000 - (int)$ts) > 600000) { http_response_code(200); echo '{"ok":true,"stale":true}'; exit; }
if (kb_seen($id)) { echo '{"ok":true,"dup":true}'; exit; }
// answer Kick straight away, then do the work
echo '{"ok":true}';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
$e = json_decode($body, true); if (!is_array($e)) exit;
kb_update('kickbot.json', function ($o) use ($type) { $o['last_event'] = ['type' => $type, 'at' => time()]; return $o; });
try {
    if ($type === 'chat.message.sent') kb_handle_chat($e);
    // follows: no chat message (turned off)
    elseif (in_array($type, ['channel.subscription.new', 'channel.subscription.renewal', 'channel.subscription.gifts'], true)) kb_handle_sub($type, $e);
} catch (Throwable $t) { error_log('kickbot: ' . $t->getMessage()); }
