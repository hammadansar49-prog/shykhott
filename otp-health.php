<?php
header('Content-Type: application/json');
require __DIR__ . '/otp-lib.php';

echo json_encode([
    'php' => PHP_VERSION,
    'imap_enabled' => function_exists('imap_open'),
    'outlook_client_id_set' => trim((require __DIR__ . '/ms-config.php')['clientId'] ?? '') !== '',
    'private_folder_ok' => ensureTokenDir(),
    'accounts_moved_to_server' => is_file(OTP_TOKEN_DIR . '/accounts.json'),
    'fetch_method' => 'POST /otp-fetch.php'
]);
