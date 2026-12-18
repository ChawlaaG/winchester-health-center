<?php
// ══════════════════════════════════════════════════════════════
// WINCHESTER HEALTH CENTRE - SYSTEM MAILER
// Robust, RFC-compliant email delivery helper with SPF/DMARC alignment,
// multipart/alternative MIME (plain-text + quoted-printable HTML),
// and authenticated SMTP delivery.
// ══════════════════════════════════════════════════════════════

if (!defined('FROM_EMAIL')) {
    require_once __DIR__ . '/db.php';
}

/**
 * Encodes a MIME header value only when non-ASCII characters are present.
 * Pure printable ASCII values are left unencoded to avoid spam heuristics.
 */
function encode_mime_header($value) {
    $clean = trim(str_replace(["\r", "\n", "\0"], '', (string)$value));
    if ($clean === '') {
        return '';
    }
    if (preg_match('/^[\x20-\x7E]*$/', $clean)) {
        return $clean;
    }
    return '=?UTF-8?B?' . base64_encode($clean) . '?=';
}

/**
 * Formats an RFC 5322 From header display name + address cleanly.
 */
function format_mime_address($email, $displayName = '') {
    $email = trim(str_replace(["\r", "\n", "\0"], '', (string)$email));
    $name = trim(str_replace(["\r", "\n", "\0"], '', (string)$displayName));
    if ($name === '') {
        return "<{$email}>";
    }
    if (preg_match('/^[\x20-\x7E]*$/', $name)) {
        if (preg_match('/[()<>@,;:\\\\".\[\]]/', $name)) {
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $name);
            return "\"{$escaped}\" <{$email}>";
        }
        return "{$name} <{$email}>";
    }
    return '=?UTF-8?B?' . base64_encode($name) . "?= <{$email}>";
}

/**
 * Converts HTML email content into a readable plain-text alternative, preserving helpful link URLs.
 */
function html_to_plain_text($html) {
    $text = (string)$html;
    $text = preg_replace('/<(head|style|script)\b[^>]*>.*?<\/\1>/is', '', $text);
    $text = preg_replace('/<!--.*?-->/s', '', $text);
    $text = preg_replace_callback(
        '/<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is',
        function ($m) {
            $url = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $label = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
            if (preg_match('/^https?:\/\//i', $url)) {
                if ($label === '' || stripos($label, $url) !== false) {
                    return $url;
                }
                return "{$label} ({$url})";
            }
            if (stripos($url, 'tel:') === 0) {
                $phone = substr($url, 4);
                return ($label !== '') ? $label : $phone;
            }
            return $label !== '' ? $label : $url;
        },
        $text
    );
    $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
    $text = preg_replace('/<\/(p|div|h[1-6]|tr|table|section|article)>/i', "\n", $text);
    $text = preg_replace('/<li\b[^>]*>/i', "\n- ", $text);
    $text = preg_replace('/<\/(li|td|th)>/i', "  ", $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    $cleanedLines = [];
    foreach ($lines as $line) {
        $line = preg_replace('/[ \t]+/', ' ', trim($line));
        $cleanedLines[] = $line;
    }
    $plain = implode("\n", $cleanedLines);
    $plain = preg_replace("/\n{3,}/", "\n\n", trim($plain));
    return str_replace("\n", "\r\n", $plain);
}

/**
 * Builds RFC 5322 / 2046 multipart/alternative headers and body.
 */
function build_mime_email_payload($fromEmail, $fromName, $to, $replyEmail, $subject, $htmlBody, $plainText = null, $includeToAndSubject = true) {
    $domain = 'winchestertravelcentre.co.uk';
    if (strpos($fromEmail, '@') !== false) {
        $parts = explode('@', $fromEmail);
        $domain = end($parts);
    }

    $msgId = sprintf("<%s.%s@%s>", time(), bin2hex(random_bytes(8)), $domain);
    $dateRfc = date('r');
    $boundary = '=_WinchesterAlt_' . bin2hex(random_bytes(12));

    $normalizedHtml = str_replace(["\r\n", "\r"], "\n", (string)$htmlBody);
    $normalizedHtml = str_replace("\n", "\r\n", $normalizedHtml);

    $plainSource = ($plainText !== null && trim((string)$plainText) !== '')
        ? str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", trim((string)$plainText)))
        : html_to_plain_text($normalizedHtml);

    $encodedPlain = quoted_printable_encode($plainSource);
    $encodedHtml = quoted_printable_encode($normalizedHtml);

    $headers = [
        "MIME-Version: 1.0",
        "Date: {$dateRfc}",
        "Message-ID: {$msgId}",
        "From: " . format_mime_address($fromEmail, $fromName),
    ];

    if ($includeToAndSubject) {
        $headers[] = "To: <{$to}>";
    }

    $headers[] = "Reply-To: <{$replyEmail}>";

    if ($includeToAndSubject) {
        $headers[] = "Subject: " . encode_mime_header($subject);
    } else {
        $headers[] = "Return-Path: <{$fromEmail}>";
    }

    $headers[] = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"";

    $mimeBody = "This is a multi-part message in MIME format.\r\n\r\n"
        . "--{$boundary}\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . $encodedPlain . "\r\n\r\n"
        . "--{$boundary}\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . $encodedHtml . "\r\n\r\n"
        . "--{$boundary}--\r\n";

    return [
        'msgId'     => $msgId,
        'domain'    => $domain,
        'headerStr' => implode("\r\n", $headers),
        'mimeBody'  => $mimeBody,
    ];
}

/**
 * Sends a system or notification email.
 *
 * @param string $to Recipient email address
 * @param string $subject Email subject line
 * @param string $htmlBody HTML content of the email
 * @param string|null $replyTo Optional reply-to address (defaults to REPLY_TO_EMAIL or FROM_EMAIL)
 * @param string|null $plainText Optional plain-text alternative
 * @return array ['success' => bool, 'method' => string, 'error' => string|null]
 */
function send_system_mail($to, $subject, $htmlBody, $replyTo = null, $plainText = null) {
    $to = trim((string)$to);
    if (empty($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $msg = "Invalid recipient email address: '{$to}'";
        error_log("[Mailer Error] {$msg}");
        return ['success' => false, 'method' => 'none', 'error' => $msg];
    }

    $fromEmail = (defined('FROM_EMAIL') && filter_var(FROM_EMAIL, FILTER_VALIDATE_EMAIL))
        ? trim(FROM_EMAIL)
        : 'info@winchestertravelcentre.co.uk';
    $fromName = defined('FROM_NAME') ? FROM_NAME : 'Winchester Travel & Health Centre';

    // Keep Reply-To domain-aligned by default; allow explicit Reply-To when passed (e.g. owner alert replying to patient)
    $explicitReply = $replyTo !== null ? trim((string)$replyTo) : '';
    if ($explicitReply !== '' && filter_var($explicitReply, FILTER_VALIDATE_EMAIL)) {
        $replyEmail = $explicitReply;
    } else {
        $defaultReply = defined('REPLY_TO_EMAIL') ? trim((string)REPLY_TO_EMAIL) : $fromEmail;
        if ($defaultReply === '' || !filter_var($defaultReply, FILTER_VALIDATE_EMAIL) || preg_match('/@(gmail|googlemail)\.com$/i', $defaultReply)) {
            $replyEmail = $fromEmail;
        } else {
            $replyEmail = $defaultReply;
        }
    }

    // If SMTP_HOST is set, attempt socket-based SMTP first
    if (defined('SMTP_HOST') && !empty(SMTP_HOST)) {
        $smtpResult = send_mail_via_smtp($to, $subject, $htmlBody, $fromEmail, $fromName, $replyEmail, $plainText);
        if ($smtpResult['success']) {
            return $smtpResult;
        }
        error_log("[Mailer Warning] SMTP delivery failed: {$smtpResult['error']}. Falling back to PHP mail().");
    }

    // Fallback: Send via optimized native PHP mail() with strict RFC headers & envelope sender
    return send_mail_via_php_mail($to, $subject, $htmlBody, $fromEmail, $fromName, $replyEmail, $plainText);
}

/**
 * Native PHP mail() with domain alignment, envelope sender, and multipart/alternative MIME
 */
function send_mail_via_php_mail($to, $subject, $htmlBody, $fromEmail, $fromName, $replyEmail, $plainText = null) {
    $fromEmail = trim((string)$fromEmail);
    if (empty($fromEmail) || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        $fromEmail = 'info@winchestertravelcentre.co.uk';
    }

    $payload = build_mime_email_payload($fromEmail, $fromName, $to, $replyEmail, $subject, $htmlBody, $plainText, false);
    $encodedSubject = encode_mime_header($subject);
    $extraParam = filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ? "-f" . $fromEmail : "";

    $prevTrackErrors = ini_get('track_errors');
    ini_set('track_errors', '1');
    $php_errormsg = null;

    $sent = @mail($to, $encodedSubject, $payload['mimeBody'], $payload['headerStr'], $extraParam);

    if ($prevTrackErrors !== false) {
        ini_set('track_errors', $prevTrackErrors);
    }

    if ($sent) {
        error_log("[Mailer Info] Mail successfully queued to {$to} via mail() [MsgID: {$payload['msgId']}]");
        return ['success' => true, 'method' => 'php_mail', 'error' => null];
    } else {
        $lastErr = error_get_last();
        $errMsg = $lastErr ? $lastErr['message'] : ($php_errormsg ?: 'Unknown PHP mail() error');
        error_log("[Mailer Error] Failed sending to {$to} via mail(): {$errMsg}");
        return ['success' => false, 'method' => 'php_mail', 'error' => $errMsg];
    }
}

/**
 * Direct socket SMTP client (RFC 5321) with 1 transient reconnect retry on EOF/timeout
 */
function send_mail_via_smtp($to, $subject, $htmlBody, $fromEmail, $fromName, $replyEmail, $plainText = null) {
    $attempt = send_mail_via_smtp_attempt($to, $subject, $htmlBody, $fromEmail, $fromName, $replyEmail, $plainText);
    if ($attempt['success'] || empty($attempt['transient'])) {
        unset($attempt['transient']);
        return $attempt;
    }

    error_log("[Mailer Notice] Transient SMTP error ({$attempt['error']}); retrying once...");
    usleep(250000);
    $retry = send_mail_via_smtp_attempt($to, $subject, $htmlBody, $fromEmail, $fromName, $replyEmail, $plainText);
    unset($retry['transient']);
    return $retry;
}

/**
 * Single SMTP socket attempt with strict status checking and EOF/timeout detection
 */
function send_mail_via_smtp_attempt($to, $subject, $htmlBody, $fromEmail, $fromName, $replyEmail, $plainText = null) {
    $host = SMTP_HOST;
    $port = defined('SMTP_PORT') ? intval(SMTP_PORT) : 587;
    $user = defined('SMTP_USER') ? SMTP_USER : '';
    $pass = defined('SMTP_PASS') ? SMTP_PASS : '';
    $secure = defined('SMTP_SECURE') ? strtolower(SMTP_SECURE) : 'tls';
    $timeout = 15;

    $socketPrefix = ($secure === 'ssl' || $port === 465) ? 'ssl://' : '';
    $socket = @stream_socket_client($socketPrefix . $host . ':' . $port, $errno, $errstr, $timeout);

    if (!$socket) {
        return ['success' => false, 'method' => 'smtp', 'transient' => true, 'error' => "Connection failed to {$host}:{$port} - {$errstr} ({$errno})"];
    }

    stream_set_timeout($socket, $timeout);

    $readError = null;
    $readResponse = function() use ($socket, &$readError) {
        $readError = null;
        $data = '';
        while (!feof($socket)) {
            $line = @fgets($socket, 515);
            $meta = stream_get_meta_data($socket);
            if (!empty($meta['timed_out'])) {
                $readError = 'SMTP read timeout';
                return '';
            }
            if ($line === false) {
                if ($data === '') {
                    $readError = feof($socket) ? 'SMTP connection closed prematurely (EOF)' : 'SMTP socket read error';
                }
                break;
            }
            $data .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
            if (strlen($line) < 4 && strpos($line, "\n") !== false) {
                break;
            }
        }
        if ($data === '' && $readError === null) {
            $meta = stream_get_meta_data($socket);
            if (!empty($meta['timed_out'])) {
                $readError = 'SMTP read timeout';
            } elseif (feof($socket)) {
                $readError = 'SMTP connection closed prematurely (EOF)';
            } else {
                $readError = 'Empty SMTP response';
            }
        }
        return $data;
    };

    $sendCommand = function($cmd) use ($socket, $readResponse, &$readError) {
        if (feof($socket)) {
            $readError = 'SMTP connection closed before write (EOF)';
            return '';
        }
        $written = @fputs($socket, $cmd . "\r\n");
        if ($written === false) {
            $readError = 'SMTP socket write error';
            return '';
        }
        return $readResponse();
    };

    $fail = function($step, $res, $transient = false) use ($socket, &$readError) {
        @fclose($socket);
        $detail = $readError ? $readError : trim((string)$res);
        $isTransient = $transient || ($readError !== null) || ($detail === '');
        return ['success' => false, 'method' => 'smtp', 'transient' => $isTransient, 'error' => "{$step}: {$detail}"];
    };

    // Initial greeting
    $res = $readResponse();
    if (substr($res, 0, 3) !== '220') {
        return $fail('Invalid greeting', $res, true);
    }

    $payload = build_mime_email_payload($fromEmail, $fromName, $to, $replyEmail, $subject, $htmlBody, $plainText, true);
    $clientDomain = $payload['domain'] ?: 'winchestertravelcentre.co.uk';

    $res = $sendCommand("EHLO {$clientDomain}");
    if (substr($res, 0, 3) !== '250') {
        return $fail('EHLO failed', $res);
    }

    // STARTTLS if port 587 or tls specified
    if ($secure === 'tls' && $port !== 465) {
        $res = $sendCommand("STARTTLS");
        if (substr($res, 0, 3) !== '220') {
            return $fail('STARTTLS failed', $res);
        }
        $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if (!$crypto) {
            return $fail('TLS negotiation failed', '', true);
        }
        $res = $sendCommand("EHLO {$clientDomain}");
        if (substr($res, 0, 3) !== '250') {
            return $fail('Post-TLS EHLO failed', $res);
        }
    }

    // Authenticate strictly when credentials are provided
    if (!empty($user) && !empty($pass)) {
        $res = $sendCommand("AUTH LOGIN");
        if (substr($res, 0, 3) !== '334') {
            return $fail('AUTH LOGIN rejected', $res);
        }
        $res = $sendCommand(base64_encode($user));
        if (substr($res, 0, 3) !== '334') {
            return $fail('SMTP rejected username', $res);
        }
        $res = $sendCommand(base64_encode($pass));
        if (substr($res, 0, 3) !== '235') {
            return $fail('SMTP authentication failed', $res);
        }
    }

    // MAIL FROM
    $res = $sendCommand("MAIL FROM:<{$fromEmail}>");
    if (substr($res, 0, 3) !== '250') {
        return $fail('MAIL FROM rejected', $res);
    }

    // RCPT TO
    $res = $sendCommand("RCPT TO:<{$to}>");
    if (substr($res, 0, 3) !== '250' && substr($res, 0, 3) !== '251') {
        return $fail('RCPT TO rejected', $res);
    }

    // DATA
    $res = $sendCommand("DATA");
    if (substr($res, 0, 3) !== '354') {
        return $fail('DATA rejected', $res);
    }

    $fullMessage = $payload['headerStr'] . "\r\n\r\n" . $payload['mimeBody'];
    // Dot-stuffing per RFC 5321 Section 4.5.2
    $fullMessage = preg_replace('/^\./m', '..', $fullMessage);

    @fputs($socket, $fullMessage . "\r\n.\r\n");
    $res = $readResponse();
    @$sendCommand("QUIT");
    @fclose($socket);

    if (substr($res, 0, 3) === '250') {
        error_log("[Mailer Info] Mail successfully delivered to {$to} via SMTP [MsgID: {$payload['msgId']}]");
        return ['success' => true, 'method' => 'smtp', 'transient' => false, 'error' => null];
    }

    return ['success' => false, 'method' => 'smtp', 'transient' => ($readError !== null || trim((string)$res) === ''), 'error' => "SMTP final send failed: " . ($readError ?: trim((string)$res))];
}
