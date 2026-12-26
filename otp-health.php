<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require __DIR__ . '/otp-lib.php';

$projectId = 'shykh-otp';
$apiKey = 'AIzaSyDF7XlSjzLHGdYXgTClvYSGMqYnhbx3JcM';
$url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/databases/(default)/documents/accounts?pageSize=1&key=' . rawurlencode($apiKey);

$context = stream_context_create([
    'http' => [
        'method' => 'GET',
        'timeout' => 10
    ]
]);

$response = @file_get_contents($url, false, $context);

echo json_encode([
    'php' => PHP_VERSION,
    'imap_enabled' => function_exists('imap_open'),
    'firestore_reachable' => $response !== false,
    'outlook_client_id_set' => trim((require __DIR__ . '/ms-config.php')['clientId'] ?? '') !== '',
    'outlook_token_folder_ok' => ensureTokenDir(),
    'project_id' => $projectId,
    'fetch_method' => 'POST /otp-fetch.php'
]);
?>
