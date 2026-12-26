<?php
// Shared code for otp-fetch.php and otp-outlook.php. Prints nothing by itself.

defined('OTP_FIRESTORE_BASE') || define('OTP_FIRESTORE_BASE', 'https://firestore.googleapis.com/v1');
defined('OTP_MS_LOGIN_BASE') || define('OTP_MS_LOGIN_BASE', 'https://login.microsoftonline.com/consumers/oauth2/v2.0');
defined('OTP_GRAPH_BASE') || define('OTP_GRAPH_BASE', 'https://graph.microsoft.com/v1.0');
// Sign-in tokens live one level above the website folder, so no URL can reach them.
defined('OTP_TOKEN_DIR') || define('OTP_TOKEN_DIR', dirname(__DIR__) . '/otp-private');

const OTP_PROJECT_ID = 'shykh-otp';
const OTP_API_KEY = 'AIzaSyDF7XlSjzLHGdYXgTClvYSGMqYnhbx3JcM';
const OTP_WINDOW_SECONDS = 600; // never return a code or link older than 10 minutes
const OTP_NETFLIX_SENDER = 'info@account.netflix.com';
const OTP_MS_SCOPE = 'offline_access https://graph.microsoft.com/User.Read https://graph.microsoft.com/Mail.Read';

function respond($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function failWith($message, $status = 500) {
    respond(['status' => 'error', 'message' => $message], $status);
}

// Common JSON POST handling: headers, method check, body, valid email.
function readPostRequest() {
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') failWith('POST only', 405);
    $body = json_decode(file_get_contents('php://input'), true);
    return is_array($body) ? $body : [];
}

function readEmail($body) {
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) failWith('Valid email is required', 400);
    return $email;
}

// Returns [HTTP status, body]. Status 0 means the server could not be reached.
function httpRequest($method, $url, $headers = [], $content = null) {
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $content ?? '',
        'timeout' => 15,
        'ignore_errors' => true
    ]]);
    $response = @file_get_contents($url, false, $context);
    if ($response === false) return [0, ''];
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $status = (int)$m[1];
    }
    return [$status, $response];
}

// ---------- Registered accounts ----------
// Kept in otp-private/accounts.json, which no URL can reach:
// {"user@gmail.com": {"appPassword": "...", "addedAt": unix}, ...}

function findAccount($email) {
    $account = withAccounts(fn(&$accounts) => $accounts[$email] ?? null);
    // Outlook/Hotmail uses Microsoft sign-in, so it has no app password.
    if (!$account || ($account['appPassword'] === '' && !isOutlookEmail($email))) return null;
    return ['email' => $email, 'appPassword' => $account['appPassword']];
}

// Runs $callback(&$accounts) under a lock and saves the list if it changed.
function withAccounts($callback) {
    if (!ensureTokenDir()) failWith('The server cannot use the folder otp-private above the website folder');
    $lock = fopen(OTP_TOKEN_DIR . '/accounts.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) failWith('The account list is busy. Please try again.');

    $file = OTP_TOKEN_DIR . '/accounts.json';
    $before = is_file($file) ? json_decode(file_get_contents($file), true) : null;
    if (is_file($file) && !is_array($before)) failWith('The account list on the server is damaged');
    $accounts = $before ?? importFirestoreAccounts();
    $result = $callback($accounts);
    if ($accounts !== $before && !writePrivateFile($file, json_encode((object)$accounts))) {
        failWith('The account list could not be saved');
    }
    fclose($lock);
    return $result;
}

// First run only: copies the accounts from the old Firestore database.
function importFirestoreAccounts() {
    $accounts = [];
    $pageToken = '';
    do {
        [$status, $response] = httpRequest('GET', OTP_FIRESTORE_BASE . '/projects/' . OTP_PROJECT_ID
            . '/databases/(default)/documents/accounts?pageSize=300&key=' . OTP_API_KEY
            . ($pageToken !== '' ? '&pageToken=' . rawurlencode($pageToken) : ''));
        $page = json_decode($response, true);
        if ($status !== 200 || !is_array($page)) failWith('Could not copy the accounts from the old database. Please try again.');
        foreach ($page['documents'] ?? [] as $document) {
            $fields = $document['fields'] ?? [];
            $email = strtolower(trim($fields['email']['stringValue'] ?? ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
            $addedAt = (int)strtotime($fields['addedAt']['timestampValue'] ?? $document['createTime'] ?? 'now');
            // Added twice: the newest entry wins.
            if (isset($accounts[$email]) && $accounts[$email]['addedAt'] >= $addedAt) continue;
            $accounts[$email] = [
                'appPassword' => preg_replace('/\s+/', '', $fields['appPassword']['stringValue'] ?? ''),
                'addedAt' => $addedAt
            ];
        }
        $pageToken = $page['nextPageToken'] ?? '';
    } while ($pageToken !== '');
    return $accounts;
}

// ---------- Admin login ----------

function adminPasswordHash() {
    $file = OTP_TOKEN_DIR . '/admin-hash';
    return is_file($file) ? trim(file_get_contents($file)) : (require __DIR__ . '/admin-config.php')['passwordHash'];
}

function startAdminSession() {
    session_name('otp_admin');
    session_start([
        'cookie_httponly' => true,
        'cookie_secure' => !in_array($_SERVER['SERVER_NAME'], ['localhost', '127.0.0.1'], true),
        'cookie_samesite' => 'Strict',
        'use_strict_mode' => true
    ]);
}

// The session holds the hash it was opened with, so a password change ends all others.
function isAdmin() {
    return hash_equals(adminPasswordHash(), (string)($_SESSION['admin'] ?? ''));
}

function requireAdmin() {
    startAdminSession();
    if (!isAdmin()) failWith('Please log in again', 401);
    session_write_close();
}

function isOutlookEmail($email) {
    return (bool)preg_match('/@(outlook|hotmail|live|msn)\./i', $email);
}

// ---------- Reading the inbox ----------
// Both return recent Netflix mails, newest first: [['time' => unix, 'raw' => MIME source], ...]

function fetchGmailMessages($email, $appPassword) {
    if (!function_exists('imap_open')) failWith('PHP IMAP extension is not enabled on this hosting');
    $imap = @imap_open('{imap.gmail.com:993/imap/ssl/novalidate-cert}INBOX', $email, $appPassword, 0, 1);
    if (!$imap) {
        error_log('otp-fetch: Gmail IMAP: ' . imap_last_error());
        failWith('Could not connect to Gmail IMAP');
    }

    // SINCE only knows days, in the mail server's time zone, so ask for a day more
    // and enforce the 10 minutes per message.
    $ids = @imap_search($imap, 'FROM "' . OTP_NETFLIX_SENDER . '" SINCE "' . date('d-M-Y', time() - 86400) . '"', SE_UID) ?: [];
    rsort($ids, SORT_NUMERIC);
    $messages = [];
    foreach (array_slice($ids, 0, 15) as $uid) {
        $header = imap_headerinfo($imap, imap_msgno($imap, $uid));
        $time = (int)($header->udate ?? 0);
        if ($time < time() - OTP_WINDOW_SECONDS) continue;
        $from = strtolower(($header->from[0]->mailbox ?? '') . '@' . ($header->from[0]->host ?? ''));
        if ($from !== OTP_NETFLIX_SENDER) continue;
        $messages[] = [
            'time' => $time,
            'raw' => imap_fetchheader($imap, $uid, FT_UID) . imap_body($imap, $uid, FT_UID | FT_PEEK)
        ];
    }
    imap_close($imap);
    return $messages;
}

function fetchOutlookMessages($email) {
    $auth = ['Authorization: Bearer ' . getMicrosoftAccessToken($email)];
    // /me/messages covers every folder, so mails sorted into Junk are found too.
    $query = http_build_query([
        '$select' => 'id,from,receivedDateTime',
        '$filter' => 'receivedDateTime ge ' . gmdate('Y-m-d\TH:i:s\Z', time() - OTP_WINDOW_SECONDS),
        '$orderby' => 'receivedDateTime desc',
        '$top' => 25
    ], '', '&', PHP_QUERY_RFC3986);
    [$status, $response] = httpRequest('GET', OTP_GRAPH_BASE . '/me/messages?' . $query, $auth);
    $list = json_decode($response, true)['value'] ?? null;
    if ($status !== 200 || !is_array($list)) {
        error_log("otp-fetch: Graph list failed, HTTP $status");
        failWith('Could not read the Outlook/Hotmail inbox. Please try again.');
    }

    $messages = [];
    foreach ($list as $item) {
        if (strtolower($item['from']['emailAddress']['address'] ?? '') !== OTP_NETFLIX_SENDER) continue;
        [$status, $raw] = httpRequest('GET', OTP_GRAPH_BASE . '/me/messages/' . rawurlencode($item['id']) . '/$value', $auth);
        if ($status !== 200) {
            error_log("otp-fetch: Graph message failed, HTTP $status");
            failWith('Could not read the Outlook/Hotmail inbox. Please try again.');
        }
        $messages[] = ['time' => strtotime($item['receivedDateTime']), 'raw' => $raw];
    }
    return $messages;
}

// ---------- Microsoft sign-in ----------
// Outlook/Hotmail no longer accepts passwords or app passwords over IMAP. The admin
// signs in once (device code); after that the saved refresh token is used.

// Saved from the admin panel; ms-config.php is the fallback. Empty when not set up.
function savedClientId() {
    $file = OTP_TOKEN_DIR . '/ms-client-id';
    return trim(is_file($file) ? file_get_contents($file) : ((require __DIR__ . '/ms-config.php')['clientId'] ?? ''));
}

function microsoftClientId() {
    $clientId = savedClientId();
    if ($clientId === '') failWith('Outlook/Hotmail is not set up yet: the admin must add the Microsoft client ID in the admin panel');
    return $clientId;
}

function microsoftPost($path, $fields) {
    [$status, $response] = httpRequest('POST', OTP_MS_LOGIN_BASE . $path,
        ['Content-Type: application/x-www-form-urlencoded'], http_build_query($fields));
    $data = json_decode($response, true);
    return [$status, is_array($data) ? $data : []];
}

function tokenFile($email) {
    return OTP_TOKEN_DIR . '/' . hash('sha256', $email) . '.json';
}

function hasMicrosoftToken($email) {
    return is_file(tokenFile($email));
}

function ensureTokenDir() {
    if (!is_dir(OTP_TOKEN_DIR)) @mkdir(OTP_TOKEN_DIR, 0700, true);
    return is_dir(OTP_TOKEN_DIR) && is_writable(OTP_TOKEN_DIR);
}

function saveMicrosoftToken($email, $token, $oldRefreshToken = '') {
    $data = json_encode([
        'refreshToken' => $token['refresh_token'] ?? $oldRefreshToken,
        'accessToken' => $token['access_token'],
        'expiresAt' => time() + (int)($token['expires_in'] ?? 0)
    ]);
    return writePrivateFile(tokenFile($email), $data);
}

// Write then rename, so a reader never sees a half-written file.
function writePrivateFile($file, $data) {
    $temp = @tempnam(OTP_TOKEN_DIR, 'tmp');
    if ($temp === false) return false;
    if (file_put_contents($temp, $data) === strlen($data) && rename($temp, $file)) return true;
    @unlink($temp);
    return false;
}

function getMicrosoftAccessToken($email) {
    $saved = hasMicrosoftToken($email) ? json_decode(file_get_contents(tokenFile($email)), true) : null;
    if (empty($saved['refreshToken'])) {
        failWith('This Outlook/Hotmail account is not connected yet. Ask the admin to connect it.');
    }
    if ($saved['expiresAt'] > time() + 60) return $saved['accessToken'];

    [$status, $token] = microsoftPost('/token', [
        'client_id' => microsoftClientId(),
        'grant_type' => 'refresh_token',
        'refresh_token' => $saved['refreshToken'],
        'scope' => OTP_MS_SCOPE
    ]);
    if (empty($token['access_token'])) {
        error_log("otp-fetch: Microsoft refresh failed, HTTP $status " . ($token['error'] ?? ''));
        if (($token['error'] ?? '') === 'invalid_grant') {
            failWith('This Outlook/Hotmail account was signed out. Ask the admin to connect it again.');
        }
        failWith('Could not connect to Microsoft. Please try again.');
    }
    if (!saveMicrosoftToken($email, $token, $saved['refreshToken'])) error_log('otp-fetch: could not save Microsoft token');
    return $token['access_token'];
}

// ---------- Understanding a Netflix mail ----------

// Newest usable mail wins. Returns the API answer for the portal.
function resultFromMessages($messages) {
    foreach ($messages as $message) {
        $mail = parseMail($message['raw']);
        $links = extractLinks($mail);

        if ($link = findResetLink($links)) {
            return ['status' => 'reset_link', 'resetLink' => $link, 'receivedAt' => $message['time']];
        }
        if ($code = extractCode($mail)) {
            return ['status' => 'success', 'otp' => $code['otp'], 'receivedAt' => $message['time'], 'codeType' => $code['type']];
        }
        // Household "Get code" mail: no code inside, its button opens the page that shows it.
        if ($link = findCodePageLink($links)) {
            return ['status' => 'code_link', 'codeLink' => $link, 'receivedAt' => $message['time']];
        }
        if (needsCodeRequest($mail['subject'] . "\n" . ($mail['plain'] ?: $mail['htmlText']))) {
            return ['status' => 'needs_code_request'];
        }
        error_log('otp-fetch: no code found in Netflix mail: ' . $mail['subject']);
    }
    return ['status' => 'no_otp'];
}

function parseMail($raw) {
    $mail = ['subject' => '', 'plain' => '', 'html' => ''];
    collectParts($raw, $mail);
    [$head] = splitHead($raw);
    $mail['subject'] = (string)@iconv_mime_decode(headerValue($head, 'Subject'), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    $mail['htmlText'] = htmlToText($mail['html']);
    $mail['plain'] = html_entity_decode($mail['plain'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return $mail;
}

function splitHead($raw) {
    $parts = preg_split('/\r?\n\r?\n/', ltrim($raw, "\r\n"), 2);
    return [preg_replace('/\r?\n[ \t]+/', ' ', $parts[0]), $parts[1] ?? ''];
}

function headerValue($head, $name) {
    return preg_match('/^' . $name . ':[ \t]*(.*)$/im', $head, $m) ? trim($m[1]) : '';
}

function collectParts($raw, &$mail, $depth = 0) {
    [$head, $body] = splitHead($raw);
    $type = headerValue($head, 'Content-Type') ?: 'text/plain';

    if (stripos($type, 'multipart/') === 0) {
        if ($depth > 5 || !preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^\s;]+))/i', $type, $m)) return;
        $boundary = preg_quote($m[1] !== '' ? $m[1] : $m[2], '/');
        $parts = preg_split('/^--' . $boundary . '(?:--)?[ \t]*\r?$\n?/m', $body);
        foreach (array_slice($parts, 1) as $part) {
            if (trim($part) !== '') collectParts($part, $mail, $depth + 1);
        }
        return;
    }

    $key = stripos($type, 'text/html') === 0 ? 'html' : (stripos($type, 'text/plain') === 0 ? 'plain' : null);
    if (!$key || $mail[$key] !== '') return;
    $encoding = strtolower(headerValue($head, 'Content-Transfer-Encoding'));
    if ($encoding === 'base64') $body = base64_decode($body);
    if ($encoding === 'quoted-printable') $body = quoted_printable_decode($body);
    $charset = preg_match('/charset\s*=\s*"?([^\s";]+)/i', $type, $m) ? $m[1] : 'UTF-8';
    $mail[$key] = (string)@iconv($charset, 'UTF-8//IGNORE', $body);
}

function htmlToText($html) {
    // Drop hidden blocks, keep line breaks between blocks, then decode entities.
    $html = preg_replace('#<(head|style|script)\b[^>]*>.*?</\1>#is', ' ', $html);
    $html = preg_replace('#<[^>]*class="[^"]*\bhide\b[^"]*"[^>]*>.*?</div>#is', ' ', $html);
    $html = preg_replace('#<(?:br|/?(?:p|div|td|tr|table|h[1-6]|li))\b[^>]*>#i', "\n", $html);
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function extractLinks($mail) {
    preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $mail['html'], $html);
    preg_match_all('#https://[^\s<>"\')\]]+#i', $mail['plain'], $plain);
    $links = array_map(fn($link) => html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $html[1]);
    return array_merge($links, $plain[0]);
}

// Netflix's password-reset email (any language): its main button (lkid=URL_CTA)
// points at netflix.com/password. "New device" emails also link to /password,
// but with lkid=URL_ACCOUNT_PASSWORD_CHANGE, so they are never matched.
function findResetLink($links) {
    foreach ($links as $link) {
        if (preg_match('#^https://(www\.)?netflix\.com/password\?#i', $link)
            && preg_match('/[?&]lkid=URL_CTA(&|$)/i', $link)) {
            return $link;
        }
    }
    return null;
}

// "Get code" button of the temporary access mail.
function findCodePageLink($links) {
    foreach ($links as $link) {
        if (preg_match('#^https://(www\.)?netflix\.com/account/travel/verify\?#i', $link)) return $link;
    }
    return null;
}

// Returns ['otp' => digits, 'type' => signin|household|temporary|other] or null.
function extractCode($mail) {
    if (isBlockedNetflixAccountAction($mail['subject'])) return null;
    foreach ([$mail['plain'], $mail['htmlText']] as $text) {
        if (trim($text) === '') continue;
        $text = cleanText($text);
        $found = findCodeDigits($text);
        if (!$found) continue;
        [$otp, $before] = $found;

        $type = classifyNetflixCode($mail['subject']);
        if ($type === 'other') {
            $nearby = classifyNetflixCode(mb_substr($before, -300));
            if ($nearby === 'household' || $nearby === 'temporary') $type = $nearby;
        }
        // Codes that change the account's email, password or phone stay hidden. In login
        // and household mails only the text before the code says what it is for; the
        // "wasn't you? change your password" advice below it must not hide the code.
        if (isBlockedNetflixAccountAction($type === 'other' ? $text : $before)) return null;
        return ['otp' => $otp, 'type' => $type === 'other' ? classifyNetflixCode($text) : $type];
    }
    return null;
}

function cleanText($text) {
    $text = preg_replace('#https?://\S+#i', ' ', $text); // links are full of digits
    $text = preg_replace('/[\x{00A0}\x{00AD}\x{034F}\x{2000}-\x{200F}\x{202F}\x{2060}\x{FEFF}]/u', ' ', $text);
    return preg_replace('/\r\n?/', "\n", $text);
}

// Finds a 4-6 digit code. Returns [digits, text before it] or null.
function findCodeDigits($text) {
    $word = '(?:code|c\x{00F3}digo|codice|kode|otp|passcode)';
    $hasWord = preg_match('/\b' . $word . '\b/iu', $text);
    $patterns = [
        // On a line of its own, also when written "123 456" or "1 2 3 4 5 6".
        '/^[^\S\n]*(\d(?:[^\S\n]?-?[^\S\n]?\d){3,5})[^\S\n]*$/mu',
        // One digit per box.
        '/(?<![\d.,])(?<!\d\s)(\d(?:\s+\d){5}|\d(?:\s+\d){3})(?!\s*\d)/u',
        // In a sentence near the word "code"; six digits first.
        '/\b' . $word . '\b\D{0,90}(\d{6})\b/iu',
        '/\b(\d{6})\b\D{0,90}\b' . $word . '\b/iu',
        '/\b' . $word . '\b\D{0,90}(\d{4,5})\b/iu',
        '/\b(\d{4,5})\b\D{0,90}\b' . $word . '\b/iu'
    ];
    if (!$hasWord) return null;
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
            return [preg_replace('/\D/', '', $m[1][0]), substr($text, 0, $m[1][1])];
        }
    }
    return null;
}

// What kind of Netflix code this text is about.
// English and French wording (accounts here get both).
function classifyNetflixCode($text) {
    if (preg_match('/temporary\s+access|acc\S{1,3}s\s+temporaire/iu', $text)) return 'temporary';
    if (preg_match('/household|foyer/iu', $text)) return 'household';
    if (preg_match('/sign[\s-]?in|log[\s-]?in|identification|identifier|connexion/iu', $text)) return 'signin';
    return 'other';
}

function needsCodeRequest($text) {
    $clean = preg_replace('/\s+/', ' ', strip_tags($text));
    return preg_match('/netflix/i', $clean)
        && !isBlockedNetflixAccountAction($clean)
        && preg_match('/\b(get|request|send)\s+(a\s+)?(code|verification code|sign-in code)\b/i', $clean);
}

function isBlockedNetflixAccountAction($text) {
    return preg_match('/\b(change|changing|changed|update|updating|updated|verify|confirm|confirmation)\s+(your\s+)?(email|e-mail|mail|password|phone|payment|billing)\b/i', $text)
        || preg_match('/\b(email|e-mail|mail|password|phone|payment|billing)\s+(change|update|verification|confirmation|reset)\b/i', $text)
        || preg_match('/\b(reset password|password reset|security code|account recovery|recover your account|protect your account)\b/i', $text)
        || preg_match('/\b(changer|modifier|confirmer|v.rifier|r.initialiser|mettre\s+.\s+jour)\s+(votre|ton|l.|le)\s*(adresse\s+)?(e-?mail|mot\s+de\s+passe|num.ro|t.l.phone)/iu', $text);
}
