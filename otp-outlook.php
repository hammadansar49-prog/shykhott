<?php
// Admin panel: connects an Outlook/Hotmail account with a Microsoft sign-in.
// Safe without a login of its own: it never returns tokens, and it only saves one
// after Microsoft confirms that the person signed in to that same mailbox.
require __DIR__ . '/otp-lib.php';

$body = readPostRequest();
$action = $body['action'] ?? '';
$email = readEmail($body);

if (!isOutlookEmail($email)) failWith('Not an Outlook/Hotmail address', 400);
if ($action === 'status') respond(['status' => 'ok', 'connected' => hasMicrosoftToken($email)]);
if (!findAccount($email)) failWith('Add this account in the admin panel first', 404);

if ($action === 'start') {
    if (!ensureTokenDir()) failWith('The server cannot create the folder otp-private above the website folder');
    [$status, $device] = microsoftPost('/devicecode', ['client_id' => microsoftClientId(), 'scope' => OTP_MS_SCOPE]);
    if (empty($device['device_code'])) {
        failWith('Microsoft did not start the sign-in: ' . ($device['error_description'] ?? "HTTP $status"));
    }
    respond([
        'status' => 'started',
        'deviceCode' => $device['device_code'],
        'userCode' => $device['user_code'],
        'link' => $device['verification_uri'],
        'interval' => (int)($device['interval'] ?? 5)
    ]);
}

if ($action === 'poll') {
    [$status, $token] = microsoftPost('/token', [
        'client_id' => microsoftClientId(),
        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        'device_code' => (string)($body['deviceCode'] ?? '')
    ]);
    if (empty($token['access_token'])) {
        $error = $token['error'] ?? '';
        if ($error === 'authorization_pending' || $error === 'slow_down') respond(['status' => 'pending']);
        if ($error === 'expired_token') failWith('The sign-in code expired. Click Connect again.', 400);
        if ($error === 'authorization_declined') failWith('The sign-in was declined.', 400);
        failWith('Microsoft sign-in failed: ' . ($token['error_description'] ?? "HTTP $status"));
    }

    [$status, $response] = httpRequest('GET', OTP_GRAPH_BASE . '/me?$select=mail,userPrincipalName',
        ['Authorization: Bearer ' . $token['access_token']]);
    $me = json_decode($response, true) ?: [];
    $signedIn = array_filter(array_map('strtolower', [$me['mail'] ?? '', $me['userPrincipalName'] ?? '']));
    if ($status !== 200 || !in_array($email, $signedIn, true)) {
        failWith('You signed in to ' . (reset($signedIn) ?: 'another account') . ", not $email. Click Connect again and use $email.", 400);
    }
    if (empty($token['refresh_token']) || !saveMicrosoftToken($email, $token)) failWith('The sign-in could not be saved on the server');
    respond(['status' => 'connected']);
}

failWith('Unknown action', 400);
