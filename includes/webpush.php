<?php
/**
 * Web Push: desktop/phone pop-up notifications that arrive even when the
 * IMS tab (or the whole browser window) is closed - like WhatsApp.
 *
 * How it works:
 *  1. The browser subscribes once ("Allow notifications") and gives us an
 *     endpoint URL at Google/Mozilla/Microsoft plus two keys (p256dh, auth).
 *  2. To notify, we encrypt the message with those keys (RFC 8291) and POST
 *     it to the endpoint, signed with our own server key (VAPID, RFC 8292).
 *  3. The browser's push service wakes our service worker (sw.js), which
 *     shows the pop-up.
 * Pure PHP + OpenSSL, no Composer library needed. Needs HTTPS.
 */

function push_b64u_enc(string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}
function push_b64u_dec(string $s): string {
    return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

/** Make sure the two tables exist (cheap; runs once per request at most). */
function push_tables(mysqli $mysqli): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $mysqli->query("CREATE TABLE IF NOT EXISTS push_vapid (
        id TINYINT PRIMARY KEY,
        public_key VARCHAR(120) NOT NULL,
        private_pem TEXT NOT NULL
    )");
    $mysqli->query("CREATE TABLE IF NOT EXISTS push_subscriptions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        endpoint TEXT NOT NULL,
        endpoint_hash CHAR(64) NOT NULL UNIQUE,
        p256dh VARCHAR(200) NOT NULL,
        auth VARCHAR(100) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX (user_id)
    )");
}

/** Raw 65-byte public point (0x04||X||Y) of an EC key. */
function push_public_point($key): string {
    $d = openssl_pkey_get_details($key);
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

function push_new_ec_key() {
    return openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
}

/** The server's VAPID key pair, created the first time it is needed. */
function push_vapid(mysqli $mysqli): ?array {
    push_tables($mysqli);
    $row = $mysqli->query("SELECT public_key, private_pem FROM push_vapid WHERE id = 1")->fetch_assoc();
    if ($row) return $row;
    $key = push_new_ec_key();
    if (!$key || !openssl_pkey_export($key, $pem)) return null;
    $pub = push_b64u_enc(push_public_point($key));
    $st = $mysqli->prepare("INSERT IGNORE INTO push_vapid (id, public_key, private_pem) VALUES (1, ?, ?)");
    $st->bind_param('ss', $pub, $pem);
    $st->execute();
    return $mysqli->query("SELECT public_key, private_pem FROM push_vapid WHERE id = 1")->fetch_assoc();
}

/** Wrap a raw P-256 point as a PEM public key so OpenSSL can use it. */
function push_point_to_pem(string $point): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** OpenSSL gives ECDSA signatures in DER; JWT (ES256) wants raw r||s. */
function push_der_to_raw(string $der): string {
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]);
        $int = ltrim(substr($der, $pos + 2, $len), "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}

/** Signed VAPID token proving the push comes from this server. */
function push_vapid_header(array $vapid, string $endpoint): string {
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $host = parse_url(APP_URL, PHP_URL_HOST) ?: 'localhost';
    $data = push_b64u_enc(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.'
          . push_b64u_enc(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:admin@' . $host]));
    openssl_sign($data, $sig, $vapid['private_pem'], OPENSSL_ALGO_SHA256);
    return 'vapid t=' . $data . '.' . push_b64u_enc(push_der_to_raw($sig)) . ', k=' . $vapid['public_key'];
}

/** Encrypt the message for one browser (RFC 8291, aes128gcm). */
function push_encrypt(string $payload, string $p256dhB64, string $authB64, $local = null, ?string $salt = null): ?string {
    $uaPublic = push_b64u_dec($p256dhB64);
    $authSecret = push_b64u_dec($authB64);
    if (strlen($uaPublic) !== 65 || strlen($authSecret) < 16) return null;

    $local = $local ?: push_new_ec_key();             // one-time key for this message
    $asPublic = push_public_point($local);
    $shared = openssl_pkey_derive(openssl_pkey_get_public(push_point_to_pem($uaPublic)), $local);
    if ($shared === false) return null;

    $ikm   = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
    $salt  = $salt ?? random_bytes(16);
    $cek   = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) return null;
    return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
}

/**
 * Send a pop-up to every browser the user enabled. Never throws: a failed
 * push must not break the page that triggered it.
 */
function push_to_user(mysqli $mysqli, int $userId, string $title, string $body, string $url = ''): array {
    $report = [];   // one line per PC, used by push/test.php
    try {
        if (!function_exists('openssl_pkey_derive')) return ['PHP is missing openssl_pkey_derive (needs PHP 7.3+ with OpenSSL).'];
        if (!function_exists('curl_init')) return ['PHP cURL extension is not installed.'];
        push_tables($mysqli);
        $st = $mysqli->prepare("SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?");
        $st->bind_param('i', $userId);
        $st->execute();
        $subs = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        if (!$subs) return ['No PC has alerts turned on for this user.'];
        $vapid = push_vapid($mysqli);
        if (!$vapid) return ['Could not create the server key (OpenSSL EC keys not available).'];

        $body = trim(preg_replace('/^Hello [^\n]*\n+/', '', $body));   // drop the email greeting
        if (mb_strlen($body) > 220) $body = mb_substr($body, 0, 220) . '...';
        $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $url ?: APP_URL . '/notifications.php']);

        foreach ($subs as $s) {
            $enc = push_encrypt($payload, $s['p256dh'], $s['auth']);
            if ($enc === null) { $report[] = 'Could not encrypt for subscription #' . $s['id']; continue; }
            $ch = curl_init($s['endpoint']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $enc,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/octet-stream',
                    'Content-Encoding: aes128gcm',
                    'TTL: 86400',
                    'Urgency: high',
                    'Authorization: ' . push_vapid_header($vapid, $s['endpoint']),
                ],
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $host = parse_url($s['endpoint'], PHP_URL_HOST);
            $report[] = "#{$s['id']} via $host: " . ($code === 0 ? 'no connection - ' . curl_error($ch) : "HTTP $code " . ($code < 300 ? '(sent OK)' : substr((string)$resp, 0, 200)));
            // 404/410: the browser unsubscribed or the subscription expired.
            if ($code === 404 || $code === 410) {
                $sid = (int)$s['id'];
                $mysqli->query("DELETE FROM push_subscriptions WHERE id = " . $sid);
            } elseif ($code >= 400) {
                error_log("Web push to user $userId failed: HTTP $code");
            }
        }
    } catch (Throwable $e) {
        error_log('Web push error: ' . $e->getMessage());
        $report[] = 'Error: ' . $e->getMessage();
    }
    return $report;
}

/** Title for an inquiry pop-up: "IMS - TND-500". */
function push_inquiry_title(mysqli $mysqli, ?int $inquiryId): string {
    if (!$inquiryId) return 'Trade IMS';
    $r = $mysqli->query("SELECT system_ref_no, tender_reference_no FROM inquiries WHERE id = " . (int)$inquiryId)->fetch_assoc();
    return $r ? 'IMS - ' . inquiry_ref($r) : 'Trade IMS';
}
