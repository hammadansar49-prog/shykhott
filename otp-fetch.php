<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'POST only']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
$email = strtolower(trim($body['email'] ?? ''));
$linkToken = trim($body['linkToken'] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Valid email is required']);
    exit;
}

if ($linkToken === '') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Customer code is required']);
    exit;
}

if (!function_exists('imap_open')) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'PHP IMAP extension is not enabled on this hosting']);
    exit;
}

$projectId = 'shykh-otp';
$apiKey = 'AIzaSyDF7XlSjzLHGdYXgTClvYSGMqYnhbx3JcM';

$link = getOtpLink($projectId, $apiKey, $email, $linkToken);
if (!$link) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Customer code invalid or expired']);
    exit;
}

$maxUses   = $link['maxUses'];   // how many NEW codes this customer may receive
$usedCount = $link['usedCount']; // how many NEW codes already delivered
$lastCode  = $link['lastCode'];  // last code we delivered (current valid code)

$account = findAccount($projectId, $apiKey, $email);

if (!$account) {
    echo json_encode(['status' => 'not_found']);
    exit;
}

$result = fetchNetflixOtp($account['email'], $account['appPassword']);
$otp = (is_array($result) && isset($result['otp'])) ? (string)$result['otp'] : null;

// No fresh Netflix code in the inbox window.
if ($otp === null) {
    if (is_array($result) && !empty($result['needsCodeRequest'])) {
        echo json_encode(['status' => 'needs_code_request']);
        exit;
    }
    // Keep serving the last delivered code (it has not been replaced yet).
    if ($lastCode !== '') {
        echo json_encode(['status' => 'success', 'otp' => $lastCode, 'reused' => true]);
        exit;
    }
    echo json_encode(['status' => 'no_otp']);
    exit;
}

// Same code as before = a re-check. Does NOT consume a use, never expires until replaced.
if ($otp === $lastCode) {
    echo json_encode(['status' => 'success', 'otp' => $otp, 'reused' => true]);
    exit;
}

// A brand new Netflix code arrived (old one is now gone).
if ($usedCount >= $maxUses) {
    echo json_encode(['status' => 'expired']);
    exit;
}

$usedCount++;
updateOtpLinkUsage($projectId, $apiKey, $link['name'], $usedCount, $otp);
storeNetflixCode($projectId, $apiKey, $email, $otp);
echo json_encode(['status' => 'success', 'otp' => $otp, 'remaining' => max(0, $maxUses - $usedCount)]);

function storeNetflixCode($projectId, $apiKey, $email, $otp) {
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/databases/(default)/documents/netflixCodes?key=' . rawurlencode($apiKey);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $expires = gmdate('Y-m-d\TH:i:s\Z', time() + 600);
    $payload = [
        'fields' => [
            'email' => ['stringValue' => $email],
            'code' => ['stringValue' => (string)$otp],
            'type' => ['stringValue' => 'netflix'],
            'createdAt' => ['timestampValue' => $now],
            'expiresAt' => ['timestampValue' => $expires]
        ]
    ];

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode($payload),
            'timeout' => 10
        ]
    ]);
    @file_get_contents($url, false, $context);
}

function getOtpLink($projectId, $apiKey, $email, $token) {
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/databases/(default)/documents:runQuery?key=' . rawurlencode($apiKey);
    $payload = [
        'structuredQuery' => [
            'from' => [['collectionId' => 'otpLinks']],
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'token'],
                    'op' => 'EQUAL',
                    'value' => ['stringValue' => $token]
                ]
            ]
        ]
    ];

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode($payload),
            'timeout' => 15
        ]
    ]);

    $response = @file_get_contents($url, false, $context);
    if ($response === false) return null;
    $rows = json_decode($response, true);
    if (!is_array($rows)) return null;

    foreach ($rows as $row) {
        if (!isset($row['document']['fields'])) continue;
        $fields = $row['document']['fields'];
        $linkedEmail = strtolower($fields['email']['stringValue'] ?? '');
        $expiresAt = strtotime($fields['expiresAt']['timestampValue'] ?? '');
        if ($linkedEmail !== $email || $expiresAt <= time()) continue;

        // maxUses missing (older links) = unlimited so they keep working.
        $maxUses = isset($fields['maxUses']['integerValue'])
            ? (int)$fields['maxUses']['integerValue']
            : 9999;
        $usedCount = isset($fields['usedCount']['integerValue'])
            ? (int)$fields['usedCount']['integerValue']
            : 0;
        $lastCode = isset($fields['lastCode']['stringValue'])
            ? (string)$fields['lastCode']['stringValue']
            : '';

        return [
            'name' => $row['document']['name'],
            'maxUses' => $maxUses,
            'usedCount' => $usedCount,
            'lastCode' => $lastCode
        ];
    }
    return null;
}

function updateOtpLinkUsage($projectId, $apiKey, $docName, $usedCount, $lastCode) {
    // $docName is the full Firestore document path returned by runQuery.
    $url = 'https://firestore.googleapis.com/v1/' . $docName
        . '?key=' . rawurlencode($apiKey)
        . '&updateMask.fieldPaths=usedCount'
        . '&updateMask.fieldPaths=lastCode'
        . '&updateMask.fieldPaths=lastCodeAt';
    $payload = [
        'fields' => [
            'usedCount' => ['integerValue' => (string)$usedCount],
            'lastCode' => ['stringValue' => (string)$lastCode],
            'lastCodeAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')]
        ]
    ];

    $context = stream_context_create([
        'http' => [
            'method' => 'PATCH',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode($payload),
            'timeout' => 12
        ]
    ]);
    @file_get_contents($url, false, $context);
}

function findAccount($projectId, $apiKey, $email) {
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/databases/(default)/documents:runQuery?key=' . rawurlencode($apiKey);
    $payload = [
        'structuredQuery' => [
            'from' => [['collectionId' => 'accounts']],
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'email'],
                    'op' => 'EQUAL',
                    'value' => ['stringValue' => $email]
                ]
            ],
            'limit' => 1
        ]
    ];

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode($payload),
            'timeout' => 15
        ]
    ]);

    $response = @file_get_contents($url, false, $context);
    if ($response === false) return null;

    $rows = json_decode($response, true);
    if (!is_array($rows)) return null;

    foreach ($rows as $row) {
        if (!isset($row['document']['fields'])) continue;
        $fields = $row['document']['fields'];
        $storedEmail = strtolower($fields['email']['stringValue'] ?? '');
        $appPassword = preg_replace('/\s+/', '', $fields['appPassword']['stringValue'] ?? '');
        if ($storedEmail === $email && $appPassword !== '') {
            return ['email' => $storedEmail, 'appPassword' => $appPassword];
        }
    }

    return null;
}

function fetchNetflixOtp($email, $appPassword) {
    $settings = getProviderSettings($email);
    $mailbox = '{' . $settings['host'] . ':993/imap/ssl/novalidate-cert}INBOX';
    $imap = @imap_open($mailbox, $email, $appPassword, 0, 1);
    if (!$imap) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Could not connect to ' . $settings['label'] . ' IMAP']);
        exit;
    }

    // Wide window: the latest code stays valid until Netflix sends a newer one,
    // so re-checks after 10 minutes still return the current code.
    $windowSeconds = 86400; // 1 day
    $sinceText = date('d-M-Y', time() - $windowSeconds);
    $ids = @imap_search($imap, 'FROM "info@account.netflix.com" SINCE "' . $sinceText . '"', SE_UID);
    if (!$ids) {
        imap_close($imap);
        return null;
    }

    rsort($ids, SORT_NUMERIC);
    $checked = 0;
    foreach ($ids as $uid) {
        if ($checked++ >= 15) break;
        $msgNo = imap_msgno($imap, $uid);
        $header = imap_headerinfo($imap, $msgNo);
        $time = isset($header->udate) ? (int)$header->udate : 0;
        if ($time && $time < time() - $windowSeconds) continue;

        $from = strtolower($header->from[0]->mailbox . '@' . $header->from[0]->host);
        if ($from !== 'info@account.netflix.com') continue;

        $subject = isset($header->subject) ? imap_utf8($header->subject) : '';
        $body = getMessageBody($imap, $uid);
        $content = $subject . "\n" . $body;
        $otp = extractOtp($content);
        if ($otp) {
            imap_close($imap);
            return ['otp' => $otp];
        }
        if (needsCodeRequest($content)) {
            imap_close($imap);
            return ['needsCodeRequest' => true];
        }
    }

    imap_close($imap);
    return null;
}

function detectProvider($email) {
    if (preg_match('/@(outlook|hotmail|live|msn)\./i', $email)) return 'outlook';
    return 'gmail';
}

function getProviderSettings($email) {
    if (detectProvider($email) === 'outlook') {
        return ['host' => 'outlook.office365.com', 'label' => 'Outlook/Hotmail'];
    }
    return ['host' => 'imap.gmail.com', 'label' => 'Gmail'];
}

function needsCodeRequest($text) {
    $clean = preg_replace('/\s+/', ' ', strip_tags($text));
    return preg_match('/netflix/i', $clean)
        && !isBlockedNetflixAccountAction($clean)
        && preg_match('/\b(get|request|send)\s+(a\s+)?(code|verification code|sign-in code)\b/i', $clean);
}

function getMessageBody($imap, $uid) {
    $parts = ['1.1', '1', '2', ''];
    foreach ($parts as $part) {
        $body = @imap_fetchbody($imap, $uid, $part, FT_UID | FT_PEEK);
        if ($body) {
            $decoded = quoted_printable_decode($body);
            return strip_tags($decoded);
        }
    }
    return '';
}

function extractOtp($text) {
    $clean = preg_replace('/\s+/', ' ', strip_tags($text));

    if (!preg_match('/netflix/i', $clean)) {
        return null;
    }

    if (isBlockedNetflixAccountAction($clean)) {
        return null;
    }

    if (preg_match('/\b(?:netflix\s+)?(?:code|otp|passcode|verification code|sign-in code|login code|household code|household verification code|temporary access code|tv code)\D{0,90}(\d{4,6})\b/i', $clean, $match)) {
        return $match[1];
    }

    if (preg_match('/\b(\d{4,6})\D{0,90}(?:netflix|code|otp|passcode|verification|sign-in|login|household|temporary access|tv)\b/i', $clean, $match)) {
        return $match[1];
    }

    return null;
}

function isBlockedNetflixAccountAction($text) {
    return preg_match('/\b(change|changing|changed|update|updating|updated|verify|confirm|confirmation)\s+(your\s+)?(email|e-mail|mail|password|phone|payment|billing)\b/i', $text)
        || preg_match('/\b(email|e-mail|mail|password|phone|payment|billing)\s+(change|update|verification|confirmation|reset)\b/i', $text)
        || preg_match('/\b(reset password|password reset|security code|account recovery|recover your account|protect your account)\b/i', $text);
}
?>
