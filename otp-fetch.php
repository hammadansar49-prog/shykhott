<?php
// Returns the latest Netflix code (or reset / code-page link) for a registered account.
require __DIR__ . '/otp-lib.php';

$email = readEmail(readPostRequest());
$account = findAccount($email);
if (!$account) respond(['status' => 'not_found']);

$messages = isOutlookEmail($email)
    ? fetchOutlookMessages($email)
    : fetchGmailMessages($email, $account['appPassword']);
respond(resultFromMessages($messages));
