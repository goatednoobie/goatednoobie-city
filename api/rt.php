<?php
// Public connection details for the live-visitors feature (Supabase Realtime).
// Only the project URL and the PUBLIC anon/publishable key are sent: both are meant to be public.
// Never put the service_role / secret key in gn-config.php for this.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
$s = gn_config()['supabase'] ?? [];
$url = trim((string)($s['url'] ?? ''));
$key = trim((string)($s['anon_key'] ?? ''));
if (!preg_match('~^https://[a-z0-9-]+\.supabase\.co$~', $url) || $key === '' || str_starts_with($key, 'sb_secret_')) {
    gn_json(['ok' => true, 'url' => '', 'key' => '']);
}
gn_json(['ok' => true, 'url' => $url, 'key' => $key]);
