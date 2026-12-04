<?php
/**
 * DocuNest - Send a test email from the command line
 *
 *   php cron/test-email.php you@example.com
 *
 * Prints the mail settings as the app reads them (password hidden), any
 * configuration problems, and the exact error if the SMTP server refuses.
 * Details of every attempt are also in storage/logs/mail.log.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$_SERVER['HTTP_HOST'] = 'localhost';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mailer.php';

$to = $argv[1] ?? '';
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php cron/test-email.php you@example.com\n");
    exit(2);
}

$c = mailConfig();
echo "Mailer:      {$c['mailer']}\n";
echo "Server:      {$c['host']}:{$c['port']} (" . ($c['encryption'] ?: 'no encryption') . ")\n";
echo "Username:    " . ($c['username'] ?: '(none)') . "\n";
echo "Password:    " . ($c['password'] === '' ? '(not set)' : 'set, ' . strlen(str_replace(' ', '', $c['password'])) . ' characters') . "\n";
echo "From:        {$c['from_name']} <{$c['from']}>\n";
echo "Links go to: " . appUrl() . "\n\n";

foreach (mailConfigErrors($c) as $e) echo "PROBLEM: {$e}\n";

[$html, $text] = renderEmail(
    'Test email',
    '<p>This is a test message from ' . htmlspecialchars(APP_NAME) . '. If you can read it, email sending works.</p>',
    ['Sent at' => date('M d, Y h:i A'), 'SMTP server' => "{$c['host']}:{$c['port']}"],
    appUrl(), 'Open ' . APP_NAME
);

echo "Sending to {$to} ...\n";
if (sendMail($to, APP_NAME . ': Test email', $html, $text, $error)) {
    echo $c['mailer'] === 'log' ? "OK (log mailer: written to storage/logs/mail.log, not sent)\n" : "OK: the SMTP server accepted the message. Check the inbox and spam folder.\n";
    exit(0);
}
echo "FAILED: {$error}\nSee storage/logs/mail.log for the SMTP conversation.\n";
exit(1);
