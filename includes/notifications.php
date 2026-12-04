<?php
/**
 * DocuNest - Email notifications
 *
 * Each function returns true when the email was sent, false when sending failed
 * ($error says why; details are in storage/logs/mail.log) and null when there is
 * nobody to send to (no email address on file). They never throw, so a mail
 * problem cannot undo or block the action that triggered it.
 */
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/certificates.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/rbac.php';

/** Email address for a certificate request: the one typed on the form, else the resident account that filed it. */
function certificateRequestEmail(array $req): ?string {
    if (!empty($req['email'])) return $req['email'];
    try {
        $st = getDB()->prepare(
            "SELECT a.email FROM resident_account_requests r JOIN resident_accounts a ON a.id = r.account_id
             WHERE r.reference_no = ? AND a.email IS NOT NULL AND a.email <> '' LIMIT 1"
        );
        $st->execute([$req['reference_no']]);
        if ($e = $st->fetchColumn()) return $e;
    } catch (Exception $e) {}
    if (function_exists('isResidentLoggedIn') && isResidentLoggedIn()) {
        return (currentResidentAccount()['email'] ?? '') ?: null;
    }
    return null;
}

/**
 * Tell the requester about their certificate request.
 * $event: submitted | approved (fee to pay) | ready (paid / free, ready to claim) | rejected
 */
function notifyCertificateRequest(array|int $req, string $event, ?string &$error = null): ?bool {
    $error = null;
    try {
        if (is_int($req)) $req = getCertificateRequest($req);
        if (!$req) return null;
        $to = certificateRequestEmail($req);
        if (!$to) return null;

        $h     = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $type  = certificateType($req['cert_type'])['name'] ?? $req['cert_type'];
        $ref   = $req['reference_no'];
        $name  = trim($req['first_name'] . ' ' . ($req['middle_name'] ? mb_substr($req['middle_name'], 0, 1) . '. ' : '') . $req['last_name'] . ' ' . ($req['suffix'] ?? ''));
        $hall  = getSetting('barangay_name', 'the barangay hall');
        $track = appUrl('track-request.php?ref=' . urlencode($ref));
        $fee   = (float)($req['fee'] ?? 0);
        $online = function_exists('onlinePaymentEnabled') && onlinePaymentEnabled();
        $details = ['Reference no.' => $ref, 'Certificate' => $type, 'Requested for' => $name];
        $foot = 'To check your request, use your reference number and the contact number you gave when you applied.';

        switch ($event) {
            case 'submitted':
                $subject = "Request received: {$type} ({$ref})";
                $heading = 'We received your certificate request';
                $intro   = '<p>Hello ' . $h($req['first_name']) . ',</p><p>Your request for a <strong>' . $h($type) . '</strong> has been received. Barangay staff will review it and you will get another email once it is approved.</p>';
                $details += ['Purpose' => $req['purpose'] ?? '', 'Fee' => $fee > 0 ? formatCurrency($fee) . ' (payable once approved)' : 'Free', 'Status' => 'Pending review'];
                break;
            case 'approved':
                $subject = "Approved, payment needed: {$type} ({$ref})";
                $heading = 'Your request was approved';
                $intro   = '<p>Hello ' . $h($req['first_name']) . ',</p><p>Your request for a <strong>' . $h($type) . '</strong> was approved. Please pay the fee '
                         . ($online ? 'online from the tracking page, or at ' : 'at ') . $h($hall) . ' to receive your certificate.</p>';
                $details += ['Fee to pay' => formatCurrency($fee), 'Status' => 'Awaiting payment'];
                break;
            case 'ready':
                $subject = "Ready for release: {$type} ({$ref})";
                $heading = 'Your certificate is ready for release';
                $intro   = '<p>Hello ' . $h($req['first_name']) . ',</p><p>Your <strong>' . $h($type) . '</strong> is being prepared or is ready to claim at ' . $h($hall)
                         . '. Please bring a valid ID and your reference number.</p>';
                $details += ['Amount paid' => $fee > 0 ? formatCurrency((float)($req['amount_paid'] ?? $fee)) : 'Free', 'OR number' => $req['or_number'] ?? '', 'Status' => 'Ready for release'];
                break;
            case 'rejected':
                $subject = "Not approved: {$type} ({$ref})";
                $heading = 'Your request was not approved';
                $intro   = '<p>Hello ' . $h($req['first_name']) . ',</p><p>We are sorry, your request for a <strong>' . $h($type) . '</strong> was not approved.</p>';
                $details += ['Reason' => $req['remarks'] ?? '', 'Status' => 'Rejected'];
                $foot    = 'You may submit a new request after addressing the reason above, or visit ' . $h($hall) . ' for assistance.';
                break;
            case 'released':
                $subject = "Released: {$type} ({$ref})";
                $heading = 'Your certificate has been released';
                $intro   = '<p>Hello ' . $h($req['first_name']) . ',</p><p>Your <strong>' . $h($type) . '</strong> was released on '
                         . $h(formatDateTime($req['released_at'] ?: date('Y-m-d H:i:s'))) . '. Thank you for using ' . $h(APP_NAME) . '.</p>';
                $details += ['OR number' => $req['or_number'] ?? '', 'Status' => 'Released'];
                $foot    = 'If you did not receive this certificate yourself, please contact ' . $h($hall) . ' right away.';
                break;
            default:
                return null;
        }

        [$html, $text] = renderEmail($heading, $intro, $details, $track, 'Track your request', $foot);
        return sendMail($to, APP_NAME . ': ' . $subject, $html, $text, $error);
    } catch (Throwable $e) {
        $error = $e->getMessage();
        mailLog('ERROR', "Certificate notification ({$event}) failed before sending: {$error}");
        return false;
    }
}

/** Tell a registrant whether their account verification was approved or rejected. */
function notifyAccountVerification(int $verificationId, bool $approved, ?string &$error = null): ?bool {
    $error = null;
    try {
        $st = getDB()->prepare("SELECT * FROM resident_account_verifications WHERE id = ?");
        $st->execute([$verificationId]);
        $v = $st->fetch();
        if (!$v || empty($v['email'])) return null;

        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $details = ['Name' => trim($v['first_name'] . ' ' . $v['last_name']), 'Username' => $v['username']];
        if ($approved) {
            [$html, $text] = renderEmail(
                'Your account has been approved',
                '<p>Hello ' . $h($v['first_name']) . ',</p><p>Barangay staff have verified your details. Your ' . $h(APP_NAME) . ' account is now active and you can sign in.</p>',
                $details + ['Status' => 'Approved'],
                appUrl('login.php'), 'Sign in'
            );
            $subject = 'Your account has been approved';
        } else {
            [$html, $text] = renderEmail(
                'Your account could not be verified',
                '<p>Hello ' . $h($v['first_name']) . ',</p><p>We could not match your registration to a barangay resident record, so the account was not approved.</p>',
                $details + ['Reason' => $v['admin_notes'] ?? '', 'Status' => 'Rejected'],
                null, '',
                'Please visit the barangay hall with a valid ID to have your record checked, then register again.'
            );
            $subject = 'Your account could not be verified';
        }
        return sendMail($v['email'], APP_NAME . ': ' . $subject, $html, $text, $error);
    } catch (Throwable $e) {
        $error = $e->getMessage();
        mailLog('ERROR', "Verification notification failed before sending: {$error}");
        return false;
    }
}

/**
 * Confirm a finished signup form to the email the registrant typed (optional field).
 * $active: true when the account was created and can sign in now, false when it waits for staff review.
 */
function notifySignupReceived(array $input, bool $active, array $extra = [], ?string &$error = null): ?bool {
    $error = null;
    $to = trim($input['email'] ?? '');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return null;
    try {
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $name = trim(($input['first_name'] ?? '') . ' ' . ($input['last_name'] ?? ''));
        $details = ['Name' => $name, 'Username' => $input['username'] ?? '', 'Submitted' => formatDateTime(date('Y-m-d H:i:s'))] + $extra;
        if ($active) {
            $subject = 'Your account is ready';
            [$html, $text] = renderEmail(
                'Welcome! Your account is ready',
                '<p>Hello ' . $h($input['first_name'] ?? '') . ',</p><p>Thank you for signing up. Your ' . $h(APP_NAME) . ' resident account was created and you can sign in now.</p>',
                $details + ['Status' => 'Active'],
                appUrl('login.php'), 'Sign in',
                'If you did not create this account, please contact the barangay office right away.'
            );
        } else {
            $subject = 'We received your registration';
            [$html, $text] = renderEmail(
                'We received your registration',
                '<p>Hello ' . $h($input['first_name'] ?? '') . ',</p><p>Thank you for signing up for ' . $h(APP_NAME) . '. Barangay staff will review your details and you will get another email once your account is approved.</p>',
                $details + ['Status' => 'Pending review'],
                null, '',
                'If you did not submit this registration, you can ignore this email or contact the barangay office.'
            );
        }
        return sendMail($to, APP_NAME . ': ' . $subject, $html, $text, $error);
    } catch (Throwable $e) {
        $error = $e->getMessage();
        mailLog('ERROR', "Signup confirmation failed before sending: {$error}");
        return false;
    }
}

/** Email a password reset link. */
function sendPasswordResetEmail(array $user, string $link, int $minutes, ?string &$error = null): bool {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    [$html, $text] = renderEmail(
        'Reset your password',
        '<p>Hello ' . $h($user['name']) . ',</p><p>Someone asked to reset the password for your ' . $h(APP_NAME) . ' account. Click the button below to choose a new password.</p>',
        ['Account' => $user['email'], 'Link expires' => "in {$minutes} minutes"],
        $link, 'Reset password',
        'If you did not ask for this, you can ignore this email. Your password will not change.'
    );
    return sendMail($user['email'], APP_NAME . ': Reset your password', $html, $text, $error);
}

/** Confirm to the account owner that their password was just changed through a reset link. */
function sendPasswordChangedEmail(array $user, ?string &$error = null): bool {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    [$html, $text] = renderEmail(
        'Your password was changed',
        '<p>Hello ' . $h($user['name']) . ',</p><p>The password for your ' . $h(APP_NAME) . ' account was just changed using a password reset link. You can now sign in with your new password.</p>',
        ['Account' => $user['email'], 'Changed on' => formatDateTime(date('Y-m-d H:i:s'))],
        appUrl('login.php'), 'Sign in',
        'If you did not change your password, request a new reset link right away at ' . $h(appUrl('forgot-password.php')) . ' and contact the barangay office.'
    );
    return sendMail($user['email'], APP_NAME . ': Your password was changed', $html, $text, $error);
}

/* ── Announcements ─────────────────────────────────────── */

/** Tracks who each announcement is emailed to and when (kept out of the synced announcements table). */
function ensureAnnouncementEmailSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS `announcement_emails` (
        `announcement_id` INT UNSIGNED NOT NULL PRIMARY KEY,
        `audience`        VARCHAR(30)  NOT NULL DEFAULT 'all',
        `recipients`      INT UNSIGNED NOT NULL DEFAULT 0,
        `sent_at`         DATETIME     DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!columnExists($db, 'announcement_emails', 'audience')) {   // table from the first version
        $db->exec("ALTER TABLE `announcement_emails` ADD `audience` VARCHAR(30) NOT NULL DEFAULT 'all' AFTER `announcement_id`,
                   MODIFY `sent_at` DATETIME DEFAULT NULL");
    }
}

/** Email audiences for the announcement form: value => label. 'purok:<id>' is one purok. */
function announcementAudiences(): array {
    $list = ['all' => 'All residents', 'none' => "Don't email"];
    try {
        foreach (getDB()->query("SELECT id, name FROM puroks ORDER BY name") as $p) {
            $list['purok:' . $p['id']] = 'Residents of ' . html_entity_decode($p['name'], ENT_QUOTES, 'UTF-8');
        }
    } catch (Exception $e) {}
    return $list;
}

/**
 * Email addresses for an audience. Residents are reached through their resident
 * record, their resident account, or a resident login in the users table.
 */
function announcementRecipients(string $audience = 'all'): array {
    if ($audience === 'none') return [];
    $purok = str_starts_with($audience, 'purok:') ? (int)substr($audience, 6) : 0;
    $queries = $purok > 0 ? [
        "SELECT r.email FROM residents r WHERE r.purok_id = :p AND r.status = 'active' AND r.email <> ''",
        "SELECT a.email FROM resident_accounts a JOIN residents r ON r.id = a.resident_id WHERE r.purok_id = :p AND a.status = 'active' AND a.email <> ''",
        "SELECT u.email FROM users u JOIN residents r ON r.user_id = u.id WHERE r.purok_id = :p AND u.role = 'resident' AND u.status = 'active' AND u.email <> ''",
    ] : [
        "SELECT email FROM residents WHERE status = 'active' AND email <> ''",
        "SELECT email FROM resident_accounts WHERE status = 'active' AND email <> ''",
        "SELECT email FROM users WHERE role = 'resident' AND status = 'active' AND email <> ''",
    ];
    $list = [];
    foreach ($queries as $sql) {
        try {
            $st = getDB()->prepare($sql);
            $st->execute($purok > 0 ? [':p' => $purok] : []);
            $list = array_merge($list, $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (Exception $e) {}
    }
    return array_values(array_unique(array_filter(array_map('strtolower', array_map('trim', $list)),
        fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
}

/** Email status of an announcement: ['audience', 'recipients', 'sent_at'], or null if none chosen yet. */
function announcementEmailStatus(int $id): ?array {
    ensureAnnouncementEmailSchema();
    $st = getDB()->prepare("SELECT audience, recipients, sent_at FROM announcement_emails WHERE announcement_id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Remember who an announcement should be emailed to. Ignored once it has been emailed. */
function setAnnouncementAudience(int $id, string $audience): void {
    if (!array_key_exists($audience, announcementAudiences())) $audience = 'all';
    ensureAnnouncementEmailSchema();
    getDB()->prepare("INSERT INTO announcement_emails (announcement_id, audience) VALUES (?, ?)
                      ON DUPLICATE KEY UPDATE audience = IF(sent_at IS NULL, VALUES(audience), audience)")
           ->execute([$id, $audience]);
}

/**
 * Email a published announcement to its chosen audience (all residents by
 * default), once. Returns ['sent' => n, 'total' => m], or null when it was
 * already emailed, is not published, is set to "Don't email", or nobody in the
 * audience has an email address. On failure 'sent' < 'total' and $error says why.
 */
function notifyAnnouncement(int $id, ?string &$error = null): ?array {
    $error = null;
    try {
        $db = getDB();
        $status = announcementEmailStatus($id);
        if ($status && $status['sent_at']) return null;
        $audience = $status['audience'] ?? 'all';

        $st = $db->prepare("SELECT * FROM announcements WHERE id = ? AND status = 'published'");
        $st->execute([$id]);
        $a = $st->fetch();
        if (!$a) return null;
        $to = announcementRecipients($audience);
        if (!$to) return null;

        // Title and content are stored HTML-escaped (sanitize()); decode, then escape once for the email
        $title   = html_entity_decode($a['title'], ENT_QUOTES, 'UTF-8');
        $content = html_entity_decode($a['content'], ENT_QUOTES, 'UTF-8');
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        [$html, $text] = renderEmail(
            $title,
            '<p>' . nl2br($h($content)) . '</p>',
            ['Category' => html_entity_decode((string)$a['category'], ENT_QUOTES, 'UTF-8'),
             'For'      => announcementAudiences()[$audience] ?? 'All residents',
             'Posted'   => formatDateTime($a['published_at'] ?: date('Y-m-d H:i:s'))],
            appUrl('#announcements'), 'View announcements',
            'You are receiving this because you are a registered resident of ' . $h(getSetting('barangay_name', 'the barangay')) . '.'
        );

        $sent = sendBulkMail($to, APP_NAME . ' Announcement: ' . $title, $html, $text, $error);
        if ($sent > 0) {
            $db->prepare("INSERT INTO announcement_emails (announcement_id, audience, recipients, sent_at) VALUES (?, ?, ?, NOW())
                          ON DUPLICATE KEY UPDATE recipients = VALUES(recipients), sent_at = VALUES(sent_at)")
               ->execute([$id, $audience, $sent]);
        }
        return ['sent' => $sent, 'total' => count($to)];
    } catch (Throwable $e) {
        $error = $e->getMessage();
        mailLog('ERROR', "Announcement #{$id} email failed before sending: {$error}");
        return ['sent' => 0, 'total' => 0];
    }
}

/* ── Staff alerts ──────────────────────────────────────── */

/**
 * Active staff whose role has $permission and who have a deliverable email.
 * Set MAIL_STAFF_ALERTS=false to turn staff alerts off.
 */
function staffAlertRecipients(string $permission): array {
    if (!filter_var(appEnv('MAIL_STAFF_ALERTS', 'true'), FILTER_VALIDATE_BOOLEAN)) return [];
    $roles = array_values(rbacMatrix()[$permission] ?? []);
    if (!$roles) return [];
    try {
        $st = getDB()->prepare("SELECT email FROM users WHERE status = 'active' AND email <> '' AND role IN ("
                             . implode(',', array_fill(0, count($roles), '?')) . ")");
        $st->execute($roles);
        $emails = $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return [];
    }
    // Placeholder addresses such as admin@docunest.local can never be delivered
    return array_values(array_filter($emails, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)
        && !preg_match('/(\.(local|localhost|test|invalid|example|lan)|@example\.(com|net|org))$/i', $e)));
}

/** Alert staff who process certificates about a new request. Returns how many were emailed, or null if nobody to alert. */
function notifyStaffNewCertificate(array|int $req): ?int {
    try {
        if (is_int($req)) $req = getCertificateRequest($req);
        if (!$req) return null;
        $to = staffAlertRecipients('certificates.process');
        if (!$to) return null;
        $type = certificateType($req['cert_type'])['name'] ?? $req['cert_type'];
        [$html, $text] = renderEmail(
            'New certificate request',
            '<p>A new request for a <strong>' . htmlspecialchars($type) . '</strong> is waiting for review.</p>',
            ['Reference no.' => $req['reference_no'], 'Certificate' => $type,
             'Requested for' => trim($req['first_name'] . ' ' . $req['last_name']),
             'Purpose' => $req['purpose'] ?? '', 'Submitted' => formatDateTime($req['created_at'] ?? date('Y-m-d H:i:s'))],
            appUrl(!empty($req['id']) ? 'admin/certificates.php?action=view&id=' . $req['id'] : 'admin/certificates.php'), 'Review request',
            'You get this because your role processes certificate requests.'
        );
        return sendBulkMail($to, APP_NAME . ": New certificate request {$req['reference_no']} ({$type})", $html, $text);
    } catch (Throwable $e) {
        mailLog('ERROR', 'Staff alert (new certificate) failed before sending: ' . $e->getMessage());
        return 0;
    }
}

/** Alert staff who review accounts about a new verification request. Returns how many were emailed, or null if nobody to alert. */
function notifyStaffNewVerification(int $verificationId): ?int {
    try {
        $st = getDB()->prepare("SELECT * FROM resident_account_verifications WHERE id = ?");
        $st->execute([$verificationId]);
        $v = $st->fetch();
        if (!$v) return null;
        $to = staffAlertRecipients('verifications.manage');
        if (!$to) return null;
        $name = trim($v['first_name'] . ' ' . $v['last_name']);
        [$html, $text] = renderEmail(
            'New account waiting for verification',
            '<p>A resident registered for an account that needs staff review before it can be used.</p>',
            ['Name' => $name, 'Username' => $v['username'], 'Reason for review' => $v['verification_reason'],
             'Submitted' => formatDateTime($v['created_at'] ?? date('Y-m-d H:i:s'))],
            appUrl('admin/verifications.php?action=view&id=' . $verificationId), 'Review account',
            'You get this because your role reviews resident accounts.'
        );
        return sendBulkMail($to, APP_NAME . ": New account to verify ({$name})", $html, $text);
    } catch (Throwable $e) {
        mailLog('ERROR', 'Staff alert (new verification) failed before sending: ' . $e->getMessage());
        return 0;
    }
}
