<?php
/**
 * lib/mailer.php — outbound email, configured from the control panel.
 *
 * Requested directly: the site owner sets the Brevo SMTP relay in the
 * control panel, not in .env. Settings live in the `settings` table; the
 * SMTP key is encrypted at rest (AES-256-GCM) with a key derived from
 * INSTALL_KEY, which .env already holds — so a database dump alone does not
 * reveal it, and nobody has to edit .env to configure mail.
 *
 * Transport: raw SMTP over a stream, the same approach as the owner's other
 * sites (CentralDesk's Mailer.php) — no Composer, no PHPMailer. Port 587
 * with STARTTLS, or 465 with implicit TLS. Credentials are NEVER sent over
 * an unencrypted connection to a remote host; plaintext is permitted only
 * to a loopback address, for local testing.
 *
 * Outbound only. Meridian reads no one's inbox.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

function setting_get($name, $default = null)
{
    try {
        $st = db()->prepare('SELECT value FROM settings WHERE name = ?');
        $st->execute(array((string)$name));
        $v = $st->fetchColumn();
        return $v === false ? $default : $v;
    } catch (Throwable $e) { return $default; }
}

function setting_set($name, $value)
{
    db()->prepare('INSERT INTO settings (name, value, updated_at) VALUES (?, ?, NOW())
                   ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()')
        ->execute(array((string)$name, $value === null ? null : (string)$value));
}

function mail_secret_key()
{
    $k = env('INSTALL_KEY');
    if (!$k) return null;
    return hash('sha256', 'meridian-mail-v1:' . $k, true);
}

function mail_encrypt($plain)
{
    $key = mail_secret_key();
    if ($key === null || !function_exists('openssl_encrypt')) throw new RuntimeException('Cannot encrypt: INSTALL_KEY or OpenSSL missing.');
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt((string)$plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

function mail_decrypt($blob)
{
    if (!is_string($blob) || strpos($blob, 'v1:') !== 0) return null;
    $key = mail_secret_key(); if ($key === null) return null;
    $raw = base64_decode(substr($blob, 3), true); if ($raw === false || strlen($raw) < 29) return null;
    $iv = substr($raw, 0, 12); $tag = substr($raw, 12, 16); $ct = substr($raw, 28);
    $p = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $p === false ? null : $p;
}

/** The mail configuration, secret decrypted. 'configured' says whether sending can be attempted. */
function mail_config()
{
    $c = array(
        'host'      => (string)setting_get('mail_host', 'smtp-relay.brevo.com'),
        'port'      => (int)setting_get('mail_port', '587'),
        'username'  => (string)setting_get('mail_username', ''),
        'password'  => mail_decrypt(setting_get('mail_password_enc')),
        'from'      => (string)setting_get('mail_from_address', 'relay@simulaicra.com'),
        'from_name' => (string)setting_get('mail_from_name', 'Meridian'),
    );
    $c['configured'] = ($c['host'] !== '' && $c['port'] > 0 && $c['username'] !== '' && $c['password'] !== null && $c['from'] !== '');
    return $c;
}

function mail_is_loopback($host)
{
    return in_array(strtolower($host), array('localhost', '127.0.0.1', '::1'), true);
}

/**
 * Send one message. Returns array('ok' => bool, 'error' => string|null).
 * Never throws. $html is optional; a plain-text part is always sent.
 */
function mail_send($toEmail, $subject, $text, $html = null, $extraHeaders = array())
{
    $c = mail_config();
    if (!$c['configured']) return array('ok' => false, 'error' => 'Mail is not configured.');
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return array('ok' => false, 'error' => 'Not a valid address.');
    $fp = null;
    try {
        $implicit = ($c['port'] === 465);
        $target = ($implicit ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
        $ctx = stream_context_create(array('ssl' => array('verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true)));
        $fp = @stream_socket_client($target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) return array('ok' => false, 'error' => 'Could not connect to ' . $c['host'] . ':' . $c['port'] . ' — ' . $errstr);
        stream_set_timeout($fp, 15);

        $read = function () use ($fp) {
            $out = '';
            while (($line = fgets($fp, 1024)) !== false) { $out .= $line; if (strlen($line) < 4 || $line[3] === ' ') break; }
            return $out;
        };
        $cmd = function ($line, $expect) use ($fp, $read) {
            if ($line !== null) fwrite($fp, $line . "\r\n");
            $r = $read();
            if ((int)substr($r, 0, 3) !== $expect) throw new RuntimeException(trim(preg_replace('/\s+/', ' ', $r)) ?: 'no reply');
            return $r;
        };
        $ehloName = parse_url((string)env('APP_URL', 'https://simulaicra.com'), PHP_URL_HOST) ?: 'simulaicra.com';

        $cmd(null, 220);
        $caps = $cmd('EHLO ' . $ehloName, 250);
        $secure = $implicit;
        if (!$implicit && stripos($caps, 'STARTTLS') !== false) {
            $cmd('STARTTLS', 220);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('TLS negotiation failed.');
            }
            $secure = true;
            $cmd('EHLO ' . $ehloName, 250);
        }
        if (!$secure && !mail_is_loopback($c['host'])) {
            throw new RuntimeException('The server did not offer encryption; refusing to send the SMTP key in the clear.');
        }
        $cmd('AUTH LOGIN', 334);
        $cmd(base64_encode($c['username']), 334);
        $cmd(base64_encode($c['password']), 235);
        $cmd('MAIL FROM:<' . $c['from'] . '>', 250);
        $cmd('RCPT TO:<' . $toEmail . '>', 250);
        $cmd('DATA', 354);

        $boundary = 'mrd' . bin2hex(random_bytes(8));
        $enc = function ($s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; };
        $headers = array(
            'From: ' . $enc($c['from_name']) . ' <' . $c['from'] . '>',
            'To: <' . $toEmail . '>',
            'Subject: ' . $enc($subject),
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (substr(strrchr($c['from'], '@'), 1) ?: 'simulaicra.com') . '>',
            'MIME-Version: 1.0',
        );
        foreach ($extraHeaders as $h) $headers[] = $h;
        $norm = function ($s) { return preg_replace("/\r?\n/", "\r\n", (string)$s); };
        if ($html !== null) {
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                  . chunk_split(base64_encode($norm($text)))
                  . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                  . chunk_split(base64_encode($norm($html))) . "--$boundary--\r\n";
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $body = chunk_split(base64_encode($norm($text)));
        }
        $msg = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        $msg = preg_replace('/^\./m', '..', $msg);             /* dot-stuffing */
        fwrite($fp, $msg . "\r\n.\r\n");
        $r = $read();
        if ((int)substr($r, 0, 3) !== 250) throw new RuntimeException(trim($r) ?: 'message not accepted');
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return array('ok' => true, 'error' => null);
    } catch (Throwable $e) {
        if ($fp) @fclose($fp);
        return array('ok' => false, 'error' => $e->getMessage());
    }
}
