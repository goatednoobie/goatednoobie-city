<?php
// Who is signed in, and their saved progress.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
$cfg = gn_config();
$providers = array_values(array_filter(['kick', 'google', 'facebook'], fn($p) => gn_provider($p) !== null));
try { $u = gn_user(); } catch (Throwable $e) { error_log('gn me: ' . $e->getMessage()); gn_json(['ok' => true, 'user' => null, 'providers' => $providers, 'error' => 'db']); }
gn_json(['ok' => true, 'user' => $u, 'providers' => $providers, 'progress' => $u ? gn_load_progress($u['id']) : null]);
