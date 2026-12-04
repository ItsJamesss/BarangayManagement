<?php
/**
 * DocuNest - Outgoing email (SMTP through PHPMailer)
 *
 * Settings come from environment variables, or from a .env file in the project
 * root (copy .env.example). Nothing is hard-coded here.
 *
 *   MAIL_MAILER        smtp (default) | log  (log = write emails to storage/logs/mail.log, send nothing)
 *   MAIL_HOST          e.g. smtp.gmail.com
 *   MAIL_PORT          587 with MAIL_ENCRYPTION=tls (STARTTLS), or 465 with MAIL_ENCRYPTION=ssl
 *   MAIL_ENCRYPTION    tls | ssl | none
 *   MAIL_USERNAME, MAIL_PASSWORD   (Gmail: the full address + a 16-character App Password)
 *   MAIL_FROM_ADDRESS, MAIL_FROM_NAME
 *   MAIL_TIMEOUT       seconds to wait for the SMTP server (default 10)
 *   MAIL_DEBUG         true = also log the SMTP conversation of successful sends
 *   APP_URL            public address used for links in emails (default: the address in use)
 *
 * Emails are sent straight away (there is no queue or worker). A failure never
 * throws: sendMail() returns false, gives the reason to the caller and writes it,
 * with the SMTP server's replies, to storage/logs/mail.log.
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception as MailerException;

require_once __DIR__ . '/lib/PHPMailer/Exception.php';
require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/lib/PHPMailer/SMTP.php';

define('MAIL_LOG_FILE', __DIR__ . '/../storage/logs/mail.log');

/** A setting from the real environment, else from the project's .env file. */
function appEnv(string $key, ?string $default = null): ?string {
    static $file = null;
    if ($file === null) {
        $file = [];
        $path = __DIR__ . '/../.env';
        if (is_readable($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
                $line = trim(preg_replace('/^\xEF\xBB\xBF/', '', $line));   // Notepad may add a BOM
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
                [$k, $v] = array_map('trim', explode('=', $line, 2));
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                    $v = substr($v, 1, -1);
                } else {
                    $v = trim(preg_replace('/\s+#.*$/', '', $v));          // trailing comment
                }
                $file[$k] = $v;
            }
        }
    }
    $val = getenv($key);
    if ($val !== false && $val !== '') return $val;
    return $file[$key] ?? $default;
}

/** Public URL of a page, for links inside emails. */
function appUrl(string $path = ''): string {
    $base = appEnv('APP_URL') ?: BASE_URL;
    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

function mailConfig(): array {
    $enc = strtolower(trim((string)appEnv('MAIL_ENCRYPTION', 'tls')));
    return [
        'mailer'     => strtolower(trim((string)appEnv('MAIL_MAILER', 'smtp'))),
        'host'       => trim((string)appEnv('MAIL_HOST', '')),
        'port'       => (int)appEnv('MAIL_PORT', '587'),
        'encryption' => in_array($enc, ['', 'none', 'null', 'false'], true) ? '' : $enc,
        'username'   => trim((string)appEnv('MAIL_USERNAME', '')),
        'password'   => (string)appEnv('MAIL_PASSWORD', ''),
        'from'       => trim((string)appEnv('MAIL_FROM_ADDRESS', '')),
        'from_name'  => (string)(appEnv('MAIL_FROM_NAME') ?: APP_NAME),
        'timeout'    => max(5, (int)appEnv('MAIL_TIMEOUT', '10')),
        'debug'      => filter_var(appEnv('MAIL_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN),
    ];
}

function isGmailHost(string $host): bool {
    return in_array(strtolower($host), ['smtp.gmail.com', 'smtp.googlemail.com'], true);
}

/** Problems that would make every send fail. Empty when the configuration looks usable. */
function mailConfigErrors(?array $c = null): array {
    $c = $c ?? mailConfig();
    if ($c['mailer'] === 'log') return [];
    if ($c['mailer'] !== 'smtp') return ["MAIL_MAILER must be \"smtp\" or \"log\" (got \"{$c['mailer']}\")."];

    $e = [];
    if ($c['host'] === '')     $e[] = 'MAIL_HOST is empty.';
    if ($c['port'] <= 0)       $e[] = 'MAIL_PORT is empty or invalid.';
    if (!in_array($c['encryption'], ['', 'tls', 'ssl'], true)) $e[] = 'MAIL_ENCRYPTION must be tls, ssl or none.';
    if ($c['port'] === 465 && $c['encryption'] === 'tls') $e[] = 'Port 465 needs MAIL_ENCRYPTION=ssl (or use port 587 with tls).';
    if ($c['port'] === 587 && $c['encryption'] === 'ssl') $e[] = 'Port 587 needs MAIL_ENCRYPTION=tls (or use port 465 with ssl).';
    if ($c['encryption'] !== '' && !extension_loaded('openssl')) $e[] = 'The PHP openssl extension is not enabled (php.ini: extension=openssl).';
    if (!filter_var($c['from'], FILTER_VALIDATE_EMAIL)) $e[] = 'MAIL_FROM_ADDRESS is missing or not a valid email address.';
    if ($c['username'] !== '' && $c['password'] === '') $e[] = 'MAIL_PASSWORD is empty.';

    if (isGmailHost($c['host'])) {
        if ($c['username'] === '') $e[] = 'Gmail needs MAIL_USERNAME (your full Gmail address).';
        if ($c['password'] !== '' && strlen(str_replace(' ', '', $c['password'])) !== 16) {
            $e[] = 'Gmail needs a 16-character App Password in MAIL_PASSWORD, not your normal Gmail password '
                 . '(turn on 2-Step Verification, then create one at https://myaccount.google.com/apppasswords).';
        }
    }
    return $e;
}

/** Append one entry to storage/logs/mail.log (errors also go to PHP's error log). */
function mailLog(string $level, string $message): void {
    $dir = dirname(MAIL_LOG_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents(MAIL_LOG_FILE, '[' . date('Y-m-d H:i:s') . "] {$level}: {$message}\n", FILE_APPEND | LOCK_EX);
    if ($level === 'ERROR') error_log('DocuNest mail: ' . strtok($message, "\n"));
}

/** Add a hint for the usual causes to PHPMailer's error text. */
function mailErrorHint(string $error, array $c): string {
    $hint = '';
    if (stripos($error, 'authenticate') !== false) {
        $hint = isGmailHost($c['host'])
            ? 'Gmail rejected the login: MAIL_USERNAME must be the full Gmail address and MAIL_PASSWORD a 16-character App Password (2-Step Verification must be on).'
            : 'The SMTP server rejected the login. Check MAIL_USERNAME and MAIL_PASSWORD.';
    } elseif (stripos($error, 'certificate') !== false) {
        $hint = 'TLS certificate check failed. Make sure php.ini has openssl.cafile pointing to a CA bundle (XAMPP: C:\\xampp\\apache\\bin\\curl-ca-bundle.crt).';
    } elseif (stripos($error, 'connect') !== false) {
        $hint = "Could not reach {$c['host']}:{$c['port']}. Check MAIL_HOST, MAIL_PORT and MAIL_ENCRYPTION, the internet connection, and that the firewall or host allows outgoing port {$c['port']}.";
    } elseif (stripos($error, 'sender') !== false || stripos($error, 'from address') !== false) {
        $hint = 'The server refused the sender. MAIL_FROM_ADDRESS usually has to be the SMTP account itself or a verified sender.';
    }
    return $hint === '' ? $error : "{$error} {$hint}";
}

/**
 * A PHPMailer set up for the configured SMTP server. The SMTP conversation goes
 * into $transcript for the log; only command names are kept from our side, so
 * passwords (AUTH) and message bodies never reach the log file.
 */
function smtpMailer(array $c, array &$transcript): PHPMailer {
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host       = $c['host'];
    $mail->Port       = $c['port'];
    $mail->SMTPSecure = ['tls' => PHPMailer::ENCRYPTION_STARTTLS, 'ssl' => PHPMailer::ENCRYPTION_SMTPS][$c['encryption']] ?? '';
    $mail->SMTPAuth   = $c['username'] !== '';
    $mail->Username   = $c['username'];
    $mail->Password   = isGmailHost($c['host']) ? str_replace(' ', '', $c['password']) : $c['password'];
    $mail->Timeout    = $c['timeout'];
    $mail->CharSet    = PHPMailer::CHARSET_UTF8;
    $mail->SMTPDebug  = SMTP::DEBUG_SERVER;
    $mail->Debugoutput = function (string $line) use (&$transcript) {
        $line = trim($line);
        if (str_starts_with($line, 'CLIENT -> SERVER:')) {
            $cmd = strtoupper(strtok(trim(substr($line, 17)), ' ') ?: '');
            if (!in_array($cmd, ['EHLO', 'HELO', 'STARTTLS', 'AUTH', 'MAIL', 'RCPT', 'DATA', 'QUIT', 'RSET'], true)) return;
            $line = 'CLIENT -> SERVER: ' . $cmd;
        }
        if (count($transcript) < 80) $transcript[] = $line;
    };
    return $mail;
}

/**
 * Send one message to many people, as BCC batches over a single SMTP connection
 * (recipients never see each other's addresses). Returns the number of addresses
 * the server accepted; $error describes the first failure, if any.
 * Gmail accounts can send to about 500 recipients a day.
 */
function sendBulkMail(array $recipients, string $subject, string $html, string $text = '', ?string &$error = null, int $batchSize = 50): int {
    $error = null;
    $c = mailConfig();
    $recipients = array_values(array_unique(array_filter(array_map('strtolower', array_map('trim', $recipients)),
        fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    if (!$recipients) return 0;
    if ($text === '') $text = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/tr|\/h\d)>/i', "\n", $html)), ENT_QUOTES, 'UTF-8'));

    if ($c['mailer'] === 'log') {
        mailLog('INFO', "[log mailer, not sent] Bulk to " . count($recipients) . " recipients (" . implode(', ', $recipients) . ") | Subject: {$subject}\n{$text}\n");
        return count($recipients);
    }
    if ($problems = mailConfigErrors($c)) {
        $error = 'Email is not set up correctly. ' . implode(' ', $problems);
        mailLog('ERROR', "Not sent bulk \"{$subject}\" to " . count($recipients) . " recipients: {$error}");
        return 0;
    }

    $transcript = [];
    $mail = smtpMailer($c, $transcript);
    $mail->SMTPKeepAlive = true;
    $sent = 0;
    try {
        $mail->setFrom($c['from'], $c['from_name']);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $text;
        foreach (array_chunk($recipients, max(1, $batchSize)) as $batch) {
            $mail->clearAllRecipients();
            $mail->addAddress($c['from'], $c['from_name']);   // visible To; residents are in BCC
            foreach ($batch as $addr) $mail->addBCC($addr);
            try {
                $mail->send();
                $sent += count($batch);
            } catch (MailerException $e) {
                $raw = trim(str_replace('SMTP server error: QUIT command failed', '', $mail->ErrorInfo ?: $e->getMessage()));
                $error = $error ?? mailErrorHint($raw, $c);
                mailLog('ERROR', "Bulk \"{$subject}\": batch of " . count($batch) . " failed: {$raw}\n  " . implode("\n  ", $transcript));
                $mail->getSMTPInstance()->reset();
                if (stripos($raw, 'authenticate') !== false || stripos($raw, 'connect') !== false) break;   // later batches would fail the same way
            }
            $transcript = [];
        }
    } catch (Throwable $e) {
        $error = $error ?? mailErrorHint($e->getMessage(), $c);
        mailLog('ERROR', "Bulk \"{$subject}\" failed: " . $e->getMessage());
    }
    $mail->smtpClose();
    mailLog($sent === count($recipients) ? 'INFO' : 'ERROR', "Bulk \"{$subject}\": sent to {$sent} of " . count($recipients) . " recipients");
    return $sent;
}

/**
 * Send one email. Returns true once the SMTP server has accepted it. On failure
 * returns false, sets $error to a readable reason and logs the details.
 */
function sendMail(string $to, string $subject, string $html, string $text = '', ?string &$error = null): bool {
    $error = null;
    $c = mailConfig();

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $error = "Invalid recipient address \"{$to}\".";
        mailLog('ERROR', "Not sent \"{$subject}\": {$error}");
        return false;
    }
    if ($text === '') $text = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/tr|\/h\d)>/i', "\n", $html)), ENT_QUOTES, 'UTF-8'));

    if ($c['mailer'] === 'log') {
        mailLog('INFO', "[log mailer, not sent] To: {$to} | Subject: {$subject}\n{$text}\n");
        return true;
    }
    if ($problems = mailConfigErrors($c)) {
        $error = 'Email is not set up correctly. ' . implode(' ', $problems);
        mailLog('ERROR', "Not sent \"{$subject}\" to {$to}: {$error}");
        return false;
    }

    $transcript = [];
    $mail = smtpMailer($c, $transcript);
    try {
        $mail->setFrom($c['from'], $c['from_name']);
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $text;
        $mail->send();

        mailLog('INFO', "Sent \"{$subject}\" to {$to}" . ($c['debug'] ? "\n  " . implode("\n  ", $transcript) : ''));
        return true;
    } catch (MailerException $e) {
        $raw = $mail->ErrorInfo ?: $e->getMessage();
    } catch (Throwable $e) {
        $raw = get_class($e) . ': ' . $e->getMessage();
    }
    // PHPMailer tacks the (harmless) failed QUIT after an error onto the message
    $raw   = trim(str_replace('SMTP server error: QUIT command failed', '', $raw));
    $error = mailErrorHint($raw, $c);
    mailLog('ERROR', "Failed \"{$subject}\" to {$to} via {$c['host']}:{$c['port']} ({$c['encryption']}): {$error}"
        . ($transcript ? "\n  " . implode("\n  ", $transcript) : ''));
    return false;
}

/**
 * Branded email body. $details is label => value (plain text); $intro and
 * $footnote are HTML the caller has already escaped. Returns [html, text].
 */
function renderEmail(string $heading, string $intro, array $details = [], ?string $ctaUrl = null, string $ctaLabel = '', string $footnote = ''): array {
    $settings = function_exists('getSettings') ? getSettings() : [];
    $system   = $settings['system_name']   ?? APP_NAME;
    $barangay = $settings['barangay_name'] ?? '';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

    $rows = '';
    foreach ($details as $label => $value) {
        if ($value === null || $value === '') continue;
        $rows .= '<tr><td style="padding:8px 12px;color:#64748b;font-size:13px;white-space:nowrap;vertical-align:top;border-bottom:1px solid #eef2f7;">' . $h($label) . '</td>'
               . '<td style="padding:8px 12px;color:#0f172a;font-size:14px;font-weight:600;border-bottom:1px solid #eef2f7;">' . nl2br($h($value)) . '</td></tr>';
    }
    $table  = $rows ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e2e8f0;border-radius:8px;border-collapse:separate;margin:20px 0;">' . $rows . '</table>' : '';
    $button = $ctaUrl ? '<p style="margin:24px 0;"><a href="' . $h($ctaUrl) . '" style="display:inline-block;background:#1d4ed8;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 22px;border-radius:8px;">' . $h($ctaLabel ?: 'Open ' . $system) . '</a></p>'
                      . '<p style="margin:0 0 16px;color:#64748b;font-size:12px;">Button not working? Copy this link into your browser:<br><a href="' . $h($ctaUrl) . '" style="color:#1d4ed8;word-break:break-all;">' . $h($ctaUrl) . '</a></p>' : '';

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $h($heading) . '</title></head>'
          . '<body style="margin:0;padding:0;background:#f1f5f9;font-family:Segoe UI,Helvetica,Arial,sans-serif;">'
          . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 12px;"><tr><td align="center">'
          . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden;">'
          . '<tr><td style="background:#1e3a8a;padding:20px 28px;color:#ffffff;"><div style="font-size:20px;font-weight:700;">' . $h($system) . '</div>'
          . ($barangay ? '<div style="font-size:13px;opacity:.85;">' . $h($barangay) . '</div>' : '') . '</td></tr>'
          . '<tr><td style="padding:28px;color:#334155;font-size:15px;line-height:1.55;">'
          . '<h1 style="margin:0 0 12px;font-size:20px;color:#0f172a;">' . $h($heading) . '</h1>'
          . $intro . $table . $button
          . ($footnote ? '<p style="margin:16px 0 0;color:#64748b;font-size:13px;">' . $footnote . '</p>' : '')
          . '</td></tr>'
          . '<tr><td style="padding:16px 28px;background:#f8fafc;color:#94a3b8;font-size:12px;">This is an automated message from ' . $h($system)
          . ($barangay ? ', ' . $h($barangay) : '') . '. Please do not reply to this email.</td></tr>'
          . '</table></td></tr></table></body></html>';

    $plain = fn($s) => trim(html_entity_decode(strip_tags(preg_replace(['/<br\s*\/?>\n?/i', '/<\/p>\s*/i'], ["\n", "\n\n"], $s)), ENT_QUOTES, 'UTF-8'));
    $text  = $system . ($barangay ? " - {$barangay}" : '') . "\n\n" . $heading . "\n\n" . $plain($intro) . "\n";
    foreach ($details as $label => $value) {
        if ($value !== null && $value !== '') $text .= "\n{$label}: {$value}";
    }
    if ($ctaUrl)   $text .= "\n\n" . ($ctaLabel ?: 'Open') . ": {$ctaUrl}";
    if ($footnote) $text .= "\n\n" . $plain($footnote);
    $text .= "\n\n-- \nThis is an automated message from {$system}. Please do not reply.";

    return [$html, $text];
}
