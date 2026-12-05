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

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Valid email is required']);
    exit;
}

if (!function_exists('imap_open')) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'PHP IMAP extension is not enabled on this hosting']);
    exit;
}

$projectId = 'shykh-otp';
$apiKey = 'AIzaSyDF7XlSjzLHGdYXgTClvYSGMqYnhbx3JcM';

$account = findAccount($projectId, $apiKey, $email);

if (!$account) {
    echo json_encode(['status' => 'not_found']);
    exit;
}

$result = fetchNetflixOtp($account['email'], $account['appPassword']);

if (is_array($result) && !empty($result['resetLink'])) {
    echo json_encode(['status' => 'reset_link', 'resetLink' => $result['resetLink'], 'receivedAt' => $result['receivedAt'] ?? null]);
    exit;
}

$otp = (is_array($result) && isset($result['otp'])) ? (string)$result['otp'] : null;

if ($otp === null) {
    if (is_array($result) && !empty($result['needsCodeRequest'])) {
        echo json_encode(['status' => 'needs_code_request']);
        exit;
    }
    echo json_encode(['status' => 'no_otp']);
    exit;
}

echo json_encode(['status' => 'success', 'otp' => $otp, 'receivedAt' => $result['receivedAt'] ?? null, 'codeType' => $result['codeType'] ?? 'other']);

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

    // Only the last 10 minutes: never return an old code or reset link.
    $windowSeconds = 600; // 10 minutes
    // IMAP SINCE is day-granular, so search today and enforce 10 min per message.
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
        // Strictly skip anything without a timestamp or older than 10 minutes.
        if (!$time || $time < time() - $windowSeconds) continue;

        $from = strtolower($header->from[0]->mailbox . '@' . $header->from[0]->host);
        if ($from !== 'info@account.netflix.com') continue;

        $subject = isset($header->subject) ? imap_utf8($header->subject) : '';
        $rawBody = getRawBody($imap, $uid);          // HTML: only for the reset link
        $body = getTextBody($imap, $uid, $rawBody);  // readable text: for codes
        $content = $subject . "\n" . $body;
        $resetLink = extractResetLink($rawBody);
        if ($resetLink) {
            imap_close($imap);
            return ['resetLink' => $resetLink, 'receivedAt' => $time];
        }
        $otp = extractOtp($content);
        if ($otp) {
            imap_close($imap);
            return ['otp' => $otp, 'receivedAt' => $time, 'codeType' => classifyNetflixCode($subject, $content)];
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

// Readable text of the mail, used to find the code. Prefer the text/plain part:
// Netflix's HTML hides entities like &#8199; (a blank space) whose digits were
// being read as a fake "8199" code for every email.
function getTextBody($imap, $uid, $rawHtml) {
    foreach (['1.1', '1'] as $part) {
        $body = @imap_fetchbody($imap, $uid, $part, FT_UID | FT_PEEK);
        if (!$body) continue;
        if (preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', trim($body))) {
            $decoded = base64_decode($body, true);
            if ($decoded !== false) $body = $decoded;
        } else {
            $body = quoted_printable_decode($body);
        }
        if (!preg_match('/<(html|body|div|table)\b/i', $body)) {
            return html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    // HTML only: drop hidden head/style blocks, tags, then decode entities.
    $html = preg_replace('#<(head|style|script)\b[^>]*>.*?</\1>#is', ' ', $rawHtml);
    $html = preg_replace('#<[^>]*class="[^"]*\bhide\b[^"]*"[^>]*>.*?</div>#is', ' ', $html);
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function getRawBody($imap, $uid) {
    // Prefer the HTML part so reset links stay intact; fall back to plain text.
    $parts = ['2', '1.2', '', '1', '1.1'];
    foreach ($parts as $part) {
        $body = @imap_fetchbody($imap, $uid, $part, FT_UID | FT_PEEK);
        if ($body && stripos($body, 'href') !== false) {
            return quoted_printable_decode($body);
        }
    }
    foreach ($parts as $part) {
        $body = @imap_fetchbody($imap, $uid, $part, FT_UID | FT_PEEK);
        if ($body) return quoted_printable_decode($body);
    }
    return '';
}

// Netflix's password-reset email (any language): its main button (lkid=URL_CTA)
// points at netflix.com/password. "New device" emails also link to /password,
// but with lkid=URL_ACCOUNT_PASSWORD_CHANGE, so they are never matched.
function extractResetLink($rawHtml) {
    if (!preg_match_all('/href\s*=\s*"([^"]+)"/i', $rawHtml, $matches)) return null;
    foreach ($matches[1] as $link) {
        $link = html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('#^https://(www\.)?netflix\.com/password\?#i', $link)
            && preg_match('/[?&]lkid=URL_CTA(&|$)/i', $link)) {
            return $link;
        }
    }
    return null;
}

// What kind of Netflix code this is, from the subject first, then the body.
// English and French wording (accounts here get both).
function classifyNetflixCode($subject, $content) {
    foreach ([$subject, $content] as $text) {
        if (preg_match('/temporary\s+access|acc\S{1,3}s\s+temporaire/iu', $text)) return 'temporary';
        if (preg_match('/household|foyer/iu', $text)) return 'household';
        if (preg_match('/sign[\s-]?in|log[\s-]?in|identification|identifier|connexion/iu', $text)) return 'signin';
    }
    return 'other';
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
