<?php
/**
 * DocuNest - Schema migrations
 * Brings existing installations up to date automatically. Each step is
 * idempotent and recorded in settings.schema_version.
 */

require_once __DIR__ . '/functions.php';

const SCHEMA_VERSION = 13;

/** Tables replicated to the cloud copy (all use `id` as primary key, except settings). */
function syncedTables(): array {
    return ['puroks', 'residents', 'households', 'household_members', 'benefit_programs', 'resident_benefits',
            'announcements', 'certificate_requests', 'blotter_records', 'aid_events', 'aid_claims',
            'users', 'resident_account_verifications', 'audit_logs', 'settings'];
}

function columnExists(PDO $db, string $table, string $column): bool {
    $st = $db->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->execute([$table, $column]);
    return (bool)$st->fetchColumn();
}

function tableExists(PDO $db, string $table): bool {
    $st = $db->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $st->execute([$table]);
    return (bool)$st->fetchColumn();
}

function indexExists(PDO $db, string $table, string $index): bool {
    $st = $db->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
    $st->execute([$table, $index]);
    return (bool)$st->fetchColumn();
}

function ensureSchema(): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    $db = getDB();
    $current = (int)$db->query("SELECT setting_value FROM settings WHERE setting_key = 'schema_version'")->fetchColumn();
    if ($current >= SCHEMA_VERSION) return;

    require_once __DIR__ . '/certificates.php';
    ensureCertificateSchema();

    // v1: roles, map coordinates, solo parent flag
    if ($current < 1) {
        $db->exec("ALTER TABLE users MODIFY role VARCHAR(30) NOT NULL DEFAULT 'staff'");
        foreach (['puroks', 'households'] as $t) {
            if (!columnExists($db, $t, 'lat')) $db->exec("ALTER TABLE `$t` ADD `lat` DECIMAL(10,7) NULL, ADD `lng` DECIMAL(10,7) NULL");
        }
        if (!columnExists($db, 'residents', 'is_solo_parent')) {
            $db->exec("ALTER TABLE residents ADD `is_solo_parent` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_4ps`");
        }
    }

    // v2: confidential blotter records
    if ($current < 2) {
        $db->exec("CREATE TABLE IF NOT EXISTS `blotter_records` (
            `id`              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `case_no`         VARCHAR(20)  NOT NULL UNIQUE,
            `incident_type`   VARCHAR(50)  NOT NULL,
            `incident_date`   DATETIME     NOT NULL,
            `purok_id`        INT UNSIGNED DEFAULT NULL,
            `location`        VARCHAR(255) DEFAULT NULL,
            `lat`             DECIMAL(10,7) DEFAULT NULL,
            `lng`             DECIMAL(10,7) DEFAULT NULL,
            `complainant`     VARCHAR(150) NOT NULL,
            `complainant_contact` VARCHAR(50) DEFAULT NULL,
            `respondent`      VARCHAR(150) DEFAULT NULL,
            `narrative`       TEXT         NOT NULL,
            `status`          VARCHAR(20)  NOT NULL DEFAULT 'filed',
            `action_taken`    TEXT         DEFAULT NULL,
            `hearing_date`    DATETIME     DEFAULT NULL,
            `created_by`      INT UNSIGNED DEFAULT NULL,
            `updated_by`      INT UNSIGNED DEFAULT NULL,
            `created_at`      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            `updated_at`      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (`status`), INDEX (`purok_id`), INDEX (`incident_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // v3: aid distribution / check-in events with de-duplication
    if ($current < 3) {
        $db->exec("CREATE TABLE IF NOT EXISTS `aid_events` (
            `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `name`        VARCHAR(150) NOT NULL,
            `category`    VARCHAR(40)  NOT NULL DEFAULT 'relief',
            `mode`        VARCHAR(20)  NOT NULL DEFAULT 'household',
            `target`      VARCHAR(20)  NOT NULL DEFAULT 'all',
            `purok_ids`   VARCHAR(255) DEFAULT NULL,
            `item_desc`   VARCHAR(255) DEFAULT NULL,
            `event_date`  DATE         NOT NULL,
            `status`      VARCHAR(20)  NOT NULL DEFAULT 'open',
            `notes`       TEXT         DEFAULT NULL,
            `created_by`  INT UNSIGNED DEFAULT NULL,
            `created_at`  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            `updated_at`  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // dedupe_key = 'H<household id>' or 'R<resident id>'; the UNIQUE key makes duplicate
        // claims impossible even when several LAN stations scan at the same time.
        $db->exec("CREATE TABLE IF NOT EXISTS `aid_claims` (
            `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `event_id`      INT UNSIGNED NOT NULL,
            `dedupe_key`    VARCHAR(20)  NOT NULL,
            `resident_id`   INT UNSIGNED DEFAULT NULL,
            `household_id`  INT UNSIGNED DEFAULT NULL,
            `purok_id`      INT UNSIGNED DEFAULT NULL,
            `method`        VARCHAR(10)  NOT NULL DEFAULT 'search',
            `override_reason` VARCHAR(255) DEFAULT NULL,
            `released_by`   INT UNSIGNED DEFAULT NULL,
            `station`       VARCHAR(60)  DEFAULT NULL,
            `created_at`    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            `updated_at`    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_claim` (`event_id`, `dedupe_key`),
            INDEX (`event_id`), INDEX (`purok_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Blocked duplicate attempts are kept as evidence (not unique)
        $db->exec("CREATE TABLE IF NOT EXISTS `aid_duplicate_attempts` (
            `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `event_id`    INT UNSIGNED NOT NULL,
            `dedupe_key`  VARCHAR(20)  NOT NULL,
            `resident_id` INT UNSIGNED DEFAULT NULL,
            `claim_id`    INT UNSIGNED DEFAULT NULL,
            `attempted_by` INT UNSIGNED DEFAULT NULL,
            `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`event_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // v4: offline-first sync (outbox + log + cloud inbox) and change-tracking triggers
    if ($current < 4) {
        $db->exec("CREATE TABLE IF NOT EXISTS `sync_outbox` (
            `id`         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `tbl`        VARCHAR(64) NOT NULL,
            `pk`         VARCHAR(64) NOT NULL,
            `op`         CHAR(1)     NOT NULL,
            `created_at` TIMESTAMP   DEFAULT CURRENT_TIMESTAMP,
            INDEX (`tbl`, `pk`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS `sync_log` (
            `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `kind`       VARCHAR(20) NOT NULL,
            `status`     VARCHAR(20) NOT NULL,
            `items`      INT NOT NULL DEFAULT 0,
            `message`    VARCHAR(500) DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // On the cloud copy: public certificate requests waiting to be pulled by the hall
        $db->exec("CREATE TABLE IF NOT EXISTS `cloud_inbox` (
            `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `reference_no` VARCHAR(20) NOT NULL UNIQUE,
            `payload`      MEDIUMTEXT  NOT NULL,
            `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `pulled_at`    DATETIME DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Audit entries written on the cloud copy (kept apart so replicated IDs never collide)
        $db->exec("CREATE TABLE IF NOT EXISTS `audit_logs_cloud` LIKE `audit_logs`");
        installSyncTriggers($db);
    }

    // v5: cloud inbox holds both certificate requests and resident registrations
    if ($current < 5) {
        if (!columnExists($db, 'cloud_inbox', 'kind')) {
            $db->exec("ALTER TABLE cloud_inbox ADD `kind` VARCHAR(20) NOT NULL DEFAULT 'certificate' AFTER `reference_no`");
        }
    }

    // v6: proof of identity (valid ID) on resident registrations. Files live in storage/ids/.
    if ($current < 6) {
        if (!columnExists($db, 'residents', 'id_type')) {
            $db->exec("ALTER TABLE residents
                ADD `id_type`        VARCHAR(80) NULL AFTER `is_solo_parent`,
                ADD `id_number`      VARCHAR(60) NULL AFTER `id_type`,
                ADD `id_file`        VARCHAR(80) NULL AFTER `id_number`,
                ADD `id_file_back`   VARCHAR(80) NULL AFTER `id_file`,
                ADD `id_uploaded_at` DATETIME    NULL AFTER `id_file_back`");
        }
    }

    // v7: Automatic Resident Verification and user linking
    if ($current < 7) {
        // Ensure users role and status can accommodate resident accounts
        try {
            $db->exec("ALTER TABLE users MODIFY `role` VARCHAR(30) NOT NULL DEFAULT 'staff'");
            $db->exec("ALTER TABLE users MODIFY `status` VARCHAR(20) NOT NULL DEFAULT 'active'");
        } catch (Exception $e) {}

        // Add user_id column to residents table if not present
        if (!columnExists($db, 'residents', 'user_id')) {
            $db->exec("ALTER TABLE residents ADD `user_id` INT UNSIGNED DEFAULT NULL AFTER `status`");
            try {
                $db->exec("ALTER TABLE residents ADD CONSTRAINT `fk_residents_user_id` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL");
            } catch (Exception $e) {}
            try {
                $db->exec("CREATE INDEX `idx_residents_user_id` ON residents (`user_id`)");
            } catch (Exception $e) {}
        }

        // Create resident_account_verifications table for ambiguous or incomplete records
        $db->exec("CREATE TABLE IF NOT EXISTS `resident_account_verifications` (
            `id`                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `user_id`             INT UNSIGNED DEFAULT NULL,
            `matched_resident_id` INT UNSIGNED DEFAULT NULL,
            `first_name`          VARCHAR(80)  NOT NULL,
            `middle_name`         VARCHAR(80)  DEFAULT NULL,
            `last_name`           VARCHAR(80)  NOT NULL,
            `suffix`              VARCHAR(20)  DEFAULT NULL,
            `date_of_birth`       DATE         DEFAULT NULL,
            `gender`              VARCHAR(20)  NOT NULL,
            `username`            VARCHAR(80)  NOT NULL,
            `email`               VARCHAR(150) DEFAULT NULL,
            `password_hash`       VARCHAR(255) NOT NULL,
            `status`              ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
            `verification_reason` TEXT         NOT NULL,
            `admin_notes`         TEXT         DEFAULT NULL,
            `reviewed_by`         INT UNSIGNED DEFAULT NULL,
            `reviewed_at`         DATETIME     DEFAULT NULL,
            `created_at`          TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            `updated_at`          TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_status` (`status`),
            INDEX `idx_matched_resident` (`matched_resident_id`),
            FOREIGN KEY (`matched_resident_id`) REFERENCES `residents`(`id`) ON DELETE SET NULL,
            FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
            FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // v8: household QR invitations
    if ($current < 8) {
        if (!columnExists($db, 'households', 'qr_token_hash')) {
            $db->exec("ALTER TABLE households
                ADD `qr_token_hash`       CHAR(64)    DEFAULT NULL,
                ADD `qr_token_expires`    DATETIME    DEFAULT NULL,
                ADD `qr_token_status`     VARCHAR(20) DEFAULT NULL,
                ADD `qr_token_created_at` DATETIME    DEFAULT NULL");
        }
        $db->exec("CREATE TABLE IF NOT EXISTS `household_invitations` (
            `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `household_id` INT UNSIGNED NOT NULL,
            `token`        CHAR(64)     DEFAULT NULL,
            `token_hash`   CHAR(64)     NOT NULL,
            `status`       VARCHAR(20)  NOT NULL DEFAULT 'active',
            `expires_at`   DATETIME     NOT NULL,
            `created_by`   INT UNSIGNED DEFAULT NULL,
            `created_at`   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_token_hash` (`token_hash`),
            INDEX `idx_household_status` (`household_id`, `status`),
            FOREIGN KEY (`household_id`) REFERENCES `households`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // v9: online certificate payments (Maya)
    if ($current < 9) {
        if (!columnExists($db, 'certificate_requests', 'payment_method')) {
            $db->exec("ALTER TABLE certificate_requests
                ADD `payment_method`      VARCHAR(20) DEFAULT NULL AFTER `or_number`,
                ADD `payment_checkout_id` VARCHAR(64) DEFAULT NULL AFTER `payment_method`,
                ADD `payment_txn_ref`     VARCHAR(64) DEFAULT NULL AFTER `payment_checkout_id`");
        }
    }

    // v10: login security monitor (attempts, lockout, active sessions)
    if ($current < 10) {
        $db->exec("CREATE TABLE IF NOT EXISTS `login_attempts` (
            `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `username`   VARCHAR(150) NOT NULL,
            `ip`         VARCHAR(45)  NOT NULL,
            `user_agent` VARCHAR(255) DEFAULT NULL,
            `success`    TINYINT(1)   NOT NULL DEFAULT 0,
            `cleared`    TINYINT(1)   NOT NULL DEFAULT 0,
            `kind`       VARCHAR(10)  DEFAULT NULL,
            `created_at` TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_user_time` (`username`, `created_at`),
            INDEX `idx_ip_time` (`ip`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS `user_sessions` (
            `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `token`        CHAR(64)     NOT NULL UNIQUE,
            `kind`         VARCHAR(10)  NOT NULL,
            `account_id`   INT UNSIGNED NOT NULL,
            `username`     VARCHAR(150) NOT NULL,
            `display_name` VARCHAR(150) DEFAULT NULL,
            `role`         VARCHAR(30)  DEFAULT NULL,
            `ip`           VARCHAR(45)  NOT NULL,
            `user_agent`   VARCHAR(255) DEFAULT NULL,
            `created_at`   DATETIME     NOT NULL,
            `last_seen`    DATETIME     NOT NULL,
            `ended_at`     DATETIME     DEFAULT NULL,
            `revoked_at`   DATETIME     DEFAULT NULL,
            `revoked_by`   INT UNSIGNED DEFAULT NULL,
            INDEX `idx_open` (`ended_at`, `revoked_at`, `last_seen`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    // v11: "My Family" (household head manages minors, and adults who consented at the hall)
    if ($current < 11) {
        if (!columnExists($db, 'residents', 'family_managed')) {
            $db->exec("ALTER TABLE residents
                ADD `family_managed`    TINYINT(1)   NOT NULL DEFAULT 0,
                ADD `family_managed_at` DATETIME     DEFAULT NULL,
                ADD `family_managed_by` INT UNSIGNED DEFAULT NULL");
        }
    }

    // v12: indexes for the busiest lookups (lists sorted by date, status counts polled by every
    // open tab, duplicate-registration checks on the public sign-up forms)
    if ($current < 12) {
        $indexes = [
            ['residents',    'idx_created',    '`created_at`'],
            ['residents',    'idx_dob',        '`date_of_birth`'],
            ['residents',    'idx_id_doc',     '`id_type`, `id_number`'],
            ['households',   'idx_status',     '`status`'],
            ['households',   'idx_created',    '`created_at`'],
            ['aid_events',   'idx_status',     '`status`'],
            ['aid_claims',   'idx_event_id',   '`event_id`, `id`'],
            ['login_attempts', 'idx_fail_time', '`success`, `cleared`, `created_at`'],
        ];
        foreach ($indexes as [$t, $name, $cols]) {
            if (tableExists($db, $t) && !indexExists($db, $t, $name)) {
                try { $db->exec("ALTER TABLE `$t` ADD INDEX `$name` ($cols)"); } catch (PDOException $e) { error_log("Index $t.$name: " . $e->getMessage()); }
            }
        }
    }

    // v13: composite indexes for the server-paged lists (filter + newest first) and the
    // audit report, so they stay fast with tens of thousands of records
    if ($current < 13) {
        $indexes = [
            ['residents',            'idx_status_created', '`status`, `created_at`'],
            ['certificate_requests', 'idx_status_created', '`status`, `created_at`'],
            ['blotter_records',      'idx_status_incident', '`status`, `incident_date`'],
            ['audit_logs',           'idx_created_module', '`created_at`, `module`'],
        ];
        foreach ($indexes as [$t, $name, $cols]) {
            if (tableExists($db, $t) && !indexExists($db, $t, $name)) {
                try { $db->exec("ALTER TABLE `$t` ADD INDEX `$name` ($cols)"); } catch (PDOException $e) { error_log("Index $t.$name: " . $e->getMessage()); }
            }
        }
    }

    $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
       ->execute([(string)SCHEMA_VERSION]);
}

/**
 * Change capture: every insert/update/delete on a synced table is queued in
 * sync_outbox. Writes applied by the sync engine itself set @sync_applying
 * so they are not echoed back.
 */
function installSyncTriggers(PDO $db): bool {
    // Some shared web hosts do not allow triggers. They are only needed to queue
    // changes for cloud sync, so the rest of the system keeps working without them.
    try {
        foreach (syncedTables() as $t) {
            if (!tableExists($db, $t)) continue;
            foreach (['INSERT' => ['I', 'NEW'], 'UPDATE' => ['U', 'NEW'], 'DELETE' => ['D', 'OLD']] as $ev => [$op, $row]) {
                $name = "trg_sync_{$t}_" . strtolower($ev);
                $db->exec("DROP TRIGGER IF EXISTS `$name`");
                $db->exec("CREATE TRIGGER `$name` AFTER $ev ON `$t` FOR EACH ROW
                    BEGIN
                      IF @sync_applying IS NULL THEN
                        INSERT INTO sync_outbox (tbl, pk, op) VALUES ('$t', {$row}.id, '$op');
                      END IF;
                    END");
            }
        }
        return true;
    } catch (PDOException $e) {
        error_log('Sync triggers not installed: ' . $e->getMessage());
        return false;
    }
}
