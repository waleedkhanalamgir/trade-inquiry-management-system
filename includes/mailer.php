<?php
/**
 * Mailer - uses PHP's built-in mail() function (the server's configured
 * sendmail/MTA), not a custom SMTP client. Configure the From address and
 * name in Settings > Email; they fall back to the SMTP_FROM* constants in
 * config/db.php until saved there.
 */
require_once __DIR__ . '/../config/db.php';

/**
 * $replyTo / $replyToName let a message look like it's personally handled by
 * a specific staff member (their replies go straight to that person's own
 * login email) while the From address stays the server's configured address.
 *
 * $fromOverride / $fromNameOverride instead replace the From address itself
 * (e.g. sending as the staff member's own login email). This is what was
 * asked for, but it comes with a real caveat worth knowing: most mail
 * providers (Gmail, Outlook, etc.) check that the server sending a message is
 * actually authorised for that From domain (SPF/DKIM). A company server
 * sending "From: someone@gmail.com" almost always fails that check and the
 * message gets rejected or dumped into spam. It's kept as an option because
 * that was explicitly requested, and it may work fine for suppliers whose
 * mail systems don't enforce this strictly - just don't rely on it for a
 * supplier who needs to reliably receive the RFQ.
 */
function send_smtp_email(string $to, string $subject, string $body, ?string $replyTo = null, ?string $replyToName = null, ?string $fromOverride = null, ?string $fromNameOverride = null): bool {
    global $smtpSettings;
    $from     = $fromOverride     ?: ($smtpSettings['from']      ?? SMTP_FROM);
    $fromName = $fromNameOverride ?: ($smtpSettings['from_name'] ?? SMTP_FROM_NAME);

    $GLOBALS['smtp_last_error'] = null;

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $GLOBALS['smtp_last_error'] = "Invalid recipient address: $to";
        error_log("mail(): " . $GLOBALS['smtp_last_error']);
        return false;
    }

    $headers = "From: $fromName <$from>\r\n";
    if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $headers .= "Reply-To: " . ($replyToName ? "$replyToName <$replyTo>" : $replyTo) . "\r\n";
    } else {
        $headers .= "Reply-To: $from\r\n";
    }
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

    $subject = str_replace(["\r", "\n"], '', $subject);

    $ok = @mail($to, $subject, $body, $headers);
    if (!$ok) {
        $last = error_get_last();
        $GLOBALS['smtp_last_error'] = 'PHP mail() failed to hand the message to the server\'s mail transport'
            . ($last && !empty($last['message']) ? ' (' . $last['message'] . ')' : '')
            . '. Check that sendmail/postfix is installed and configured on this server.';
        error_log("mail(): " . $GLOBALS['smtp_last_error']);
    }

    return $ok;
}
