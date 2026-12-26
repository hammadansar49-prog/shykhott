<?php
// Admin panel API. Everything except "login" needs a logged-in session.
require __DIR__ . '/otp-lib.php';

const MAX_LOGIN_FAILURES = 10;
const LOGIN_BLOCK_SECONDS = 900;

$body = readPostRequest();
$action = $body['action'] ?? '';

if ($action === 'login') {
    if (!ensureTokenDir()) failWith('The server cannot use the folder otp-private above the website folder');
    $handle = fopen(OTP_TOKEN_DIR . '/login-failures.json', 'c+');
    if (!$handle || !flock($handle, LOCK_EX)) failWith('Please try again');
    $failures = json_decode(stream_get_contents($handle), true) ?: [];
    $failures = array_filter($failures, fn($entry) => $entry['since'] > time() - LOGIN_BLOCK_SECONDS);
    $ip = $_SERVER['REMOTE_ADDR'];
    if (($failures[$ip]['count'] ?? 0) >= MAX_LOGIN_FAILURES) failWith('Too many wrong passwords. Try again in 15 minutes.', 429);

    $correct = password_verify((string)($body['password'] ?? ''), adminPasswordHash());
    if ($correct) unset($failures[$ip]);
    else $failures[$ip] = ['count' => ($failures[$ip]['count'] ?? 0) + 1, 'since' => $failures[$ip]['since'] ?? time()];
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($failures));
    fclose($handle);
    if (!$correct) failWith('Incorrect password', 401);

    startAdminSession();
    session_regenerate_id(true);
    $_SESSION['admin'] = adminPasswordHash();
    respond(['status' => 'ok']);
}

if ($action === 'logout') {
    startAdminSession();
    $_SESSION = [];
    session_destroy();
    respond(['status' => 'ok']);
}

requireAdmin();

if ($action === 'list') {
    $accounts = withAccounts(fn(&$accounts) => $accounts);
    uasort($accounts, fn($a, $b) => $b['addedAt'] <=> $a['addedAt']);
    $list = [];
    foreach ($accounts as $email => $account) {
        $list[] = [
            'email' => $email,
            'outlook' => isOutlookEmail($email),
            'connected' => hasMicrosoftToken($email),
            'password' => $account['appPassword'] === '' ? '' : '********' . substr($account['appPassword'], -4),
            'addedAt' => $account['addedAt']
        ];
    }
    respond(['status' => 'ok', 'accounts' => $list, 'clientId' => savedClientId()]);
}

if ($action === 'add') {
    $email = readEmail($body);
    $appPassword = isOutlookEmail($email) ? '' : preg_replace('/\s+/', '', (string)($body['appPassword'] ?? ''));
    if ($appPassword === '' && !isOutlookEmail($email)) failWith('App password is required', 400);
    withAccounts(function (&$accounts) use ($email, $appPassword) {
        $accounts[$email] = ['appPassword' => $appPassword, 'addedAt' => time()];
    });
    respond(['status' => 'ok']);
}

if ($action === 'delete') {
    $email = readEmail($body);
    withAccounts(function (&$accounts) use ($email) {
        unset($accounts[$email]);
    });
    if (hasMicrosoftToken($email)) unlink(tokenFile($email));
    respond(['status' => 'ok']);
}

if ($action === 'client-id') {
    $clientId = strtolower(trim((string)($body['clientId'] ?? '')));
    if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $clientId)) {
        failWith('Ye client ID sahi nahi. Overview page se "Application (client) ID" copy karein.', 400);
    }
    // Ask Microsoft before saving, so a wrong ID is caught here and not at Connect.
    [$status, $device] = microsoftPost('/devicecode', ['client_id' => $clientId, 'scope' => OTP_MS_SCOPE]);
    if (empty($device['device_code'])) {
        failWith('Microsoft ne ye ID qabool nahi ki. Step 2 mein "personal Microsoft accounts" wala option check karein. Microsoft: '
            . strtok($device['error_description'] ?? "HTTP $status", "\r\n"), 400);
    }
    if (!writePrivateFile(OTP_TOKEN_DIR . '/ms-client-id', $clientId)) failWith('The client ID could not be saved');
    respond(['status' => 'ok']);
}

if ($action === 'password') {
    if (!password_verify((string)($body['current'] ?? ''), adminPasswordHash())) failWith('Current password is incorrect', 400);
    $new = (string)($body['new'] ?? '');
    if (strlen($new) < 8 || strlen($new) > 72) failWith('Use 8 to 72 characters for the new password', 400);
    $hash = password_hash($new, PASSWORD_BCRYPT);
    if (!writePrivateFile(OTP_TOKEN_DIR . '/admin-hash', $hash)) failWith('The new password could not be saved');
    startAdminSession();
    $_SESSION['admin'] = $hash;
    respond(['status' => 'ok']);
}

failWith('Unknown action', 400);
