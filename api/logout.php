<?php
declare(strict_types=1);
require __DIR__ . '/_lib.php';
gn_require_post();
gn_session();
gn_remember_clear((int)($_SESSION['uid'] ?? 0) ?: null);
$_SESSION = [];
session_destroy();
setcookie('gnsid', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => str_starts_with(gn_base_url(), 'https://')]);
gn_json(['ok' => true]);
