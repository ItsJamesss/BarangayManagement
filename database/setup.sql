-- ============================================================
-- DocuNest: Barangay E-Record Management System
-- Database Setup Script
-- Barangay Mahayahay, Municipality of Lingig, Surigao del Sur
-- ============================================================

CREATE DATABASE IF NOT EXISTS `brngym_db`
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `brngym_db`;

-- ============================================================
-- TABLE: settings
-- ============================================================
CREATE TABLE IF NOT EXISTS `settings` (
  `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `setting_key`   VARCHAR(100) NOT NULL UNIQUE,
  `setting_value` TEXT,
  `updated_at`    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: users
-- ============================================================
CREATE TABLE IF NOT EXISTS `users` (
  `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name`           VARCHAR(150) NOT NULL,
  `email`          VARCHAR(150) NOT NULL UNIQUE,
  `username`       VARCHAR(80)  NOT NULL UNIQUE,
  `password`       VARCHAR(255) NOT NULL,
  `role`           VARCHAR(30)  NOT NULL DEFAULT 'staff',
  `status`         VARCHAR(20)  NOT NULL DEFAULT 'active',
  `profile_photo`  VARCHAR(255) DEFAULT NULL,
  `last_login`     DATETIME DEFAULT NULL,
  `reset_token`    VARCHAR(100) DEFAULT NULL,
  `reset_expires`  DATETIME DEFAULT NULL,
  `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: puroks
-- ============================================================
CREATE TABLE IF NOT EXISTS `puroks` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name`        VARCHAR(100) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `created_by`  INT UNSIGNED DEFAULT NULL,
  `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: residents
-- ============================================================
CREATE TABLE IF NOT EXISTS `residents` (
  `id`                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `resident_no`           VARCHAR(20)  NOT NULL UNIQUE,
  `first_name`            VARCHAR(80)  NOT NULL,
  `middle_name`           VARCHAR(80)  DEFAULT NULL,
  `last_name`             VARCHAR(80)  NOT NULL,
  `suffix`                VARCHAR(20)  DEFAULT NULL,
  `date_of_birth`         DATE         DEFAULT NULL,
  `place_of_birth`        VARCHAR(150) DEFAULT NULL,
  `gender`                ENUM('Male','Female','Other') NOT NULL DEFAULT 'Male',
  `civil_status`          ENUM('Single','Married','Widowed','Separated','Divorced') NOT NULL DEFAULT 'Single',
  `nationality`           VARCHAR(80)  NOT NULL DEFAULT 'Filipino',
  `religion`              VARCHAR(100) DEFAULT NULL,
  `contact_number`        VARCHAR(20)  DEFAULT NULL,
  `email`                 VARCHAR(150) DEFAULT NULL,
  `address`               VARCHAR(255) DEFAULT NULL,
  `purok_id`              INT UNSIGNED DEFAULT NULL,
  `employment_status`     ENUM('Employed','Self-employed','Unemployed','Student','Retired') DEFAULT 'Unemployed',
  `occupation`            VARCHAR(100) DEFAULT NULL,
  `monthly_income`        DECIMAL(12,2) DEFAULT 0.00,
  `educational_attainment` VARCHAR(100) DEFAULT NULL,
  `voter_status`          ENUM('Registered','Not Registered') DEFAULT 'Not Registered',
  `is_pwd`                TINYINT(1)   NOT NULL DEFAULT 0,
  `is_senior`             TINYINT(1)   NOT NULL DEFAULT 0,
  `is_4ps`                TINYINT(1)   NOT NULL DEFAULT 0,
  `profile_photo`         VARCHAR(255) DEFAULT NULL,
  `status`                ENUM('pending','active','inactive') NOT NULL DEFAULT 'pending',
  `user_id`               INT UNSIGNED DEFAULT NULL,
  `approved_by`           INT UNSIGNED DEFAULT NULL,
  `approved_at`           DATETIME     DEFAULT NULL,
  `created_at`            TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`purok_id`)    REFERENCES `puroks`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`approved_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`user_id`)     REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_status`       (`status`),
  INDEX `idx_purok`        (`purok_id`),
  INDEX `idx_last_name`    (`last_name`),
  INDEX `idx_user_id`      (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: households
-- ============================================================
CREATE TABLE IF NOT EXISTS `households` (
  `id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `household_no`     VARCHAR(20)  NOT NULL UNIQUE,
  `address`          VARCHAR(255) NOT NULL,
  `purok_id`         INT UNSIGNED DEFAULT NULL,
  `head_resident_id` INT UNSIGNED DEFAULT NULL,
  `total_income`     DECIMAL(12,2) DEFAULT 0.00,
  `house_type`       VARCHAR(100) DEFAULT NULL,
  `notes`            TEXT DEFAULT NULL,
  `status`           ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_by`       INT UNSIGNED DEFAULT NULL,
  `created_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`purok_id`)         REFERENCES `puroks`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`head_resident_id`) REFERENCES `residents`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`)       REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: household_members
-- ============================================================
CREATE TABLE IF NOT EXISTS `household_members` (
  `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `household_id` INT UNSIGNED NOT NULL,
  `resident_id`  INT UNSIGNED NOT NULL,
  `relationship` VARCHAR(80) DEFAULT NULL,
  `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_household_resident` (`household_id`, `resident_id`),
  FOREIGN KEY (`household_id`) REFERENCES `households`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`resident_id`)  REFERENCES `residents`(`id`)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: benefit_programs
-- ============================================================
CREATE TABLE IF NOT EXISTS `benefit_programs` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name`        VARCHAR(150) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `type`        ENUM('Cash','Package','Service','Other') NOT NULL DEFAULT 'Cash',
  `amount`      DECIMAL(12,2) DEFAULT 0.00,
  `eligibility` TEXT DEFAULT NULL,
  `status`      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_by`  INT UNSIGNED DEFAULT NULL,
  `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: resident_benefits
-- ============================================================
CREATE TABLE IF NOT EXISTS `resident_benefits` (
  `id`                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `resident_id`        INT UNSIGNED NOT NULL,
  `benefit_program_id` INT UNSIGNED NOT NULL,
  `status`             ENUM('applied','approved','receiving','completed','terminated') NOT NULL DEFAULT 'applied',
  `amount_received`    DECIMAL(12,2) DEFAULT 0.00,
  `start_date`         DATE DEFAULT NULL,
  `end_date`           DATE DEFAULT NULL,
  `notes`              TEXT DEFAULT NULL,
  `processed_by`       INT UNSIGNED DEFAULT NULL,
  `created_at`         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`resident_id`)        REFERENCES `residents`(`id`)        ON DELETE CASCADE,
  FOREIGN KEY (`benefit_program_id`) REFERENCES `benefit_programs`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`processed_by`)       REFERENCES `users`(`id`)            ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: announcements
-- ============================================================
CREATE TABLE IF NOT EXISTS `announcements` (
  `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `title`        VARCHAR(255) NOT NULL,
  `content`      TEXT NOT NULL,
  `category`     VARCHAR(80)  DEFAULT 'General',
  `image`        VARCHAR(255) DEFAULT NULL,
  `is_pinned`    TINYINT(1)   NOT NULL DEFAULT 0,
  `status`       ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  `published_at` DATETIME     DEFAULT NULL,
  `created_by`   INT UNSIGNED DEFAULT NULL,
  `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_status`     (`status`),
  INDEX `idx_published`  (`published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: audit_logs
-- ============================================================
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id`     INT UNSIGNED DEFAULT NULL,
  `user_name`   VARCHAR(150) DEFAULT NULL,
  `action`      VARCHAR(50)  NOT NULL,
  `module`      VARCHAR(80)  NOT NULL,
  `description` TEXT DEFAULT NULL,
  `record_id`   INT UNSIGNED DEFAULT NULL,
  `ip_address`  VARCHAR(45)  DEFAULT NULL,
  `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  INDEX `idx_module`  (`module`),
  INDEX `idx_action`  (`action`),
  INDEX `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: password_resets
-- ============================================================
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `email`      VARCHAR(150) NOT NULL,
  `token`      VARCHAR(100) NOT NULL,
  `expires_at` DATETIME     NOT NULL,
  `used`       TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_email` (`email`),
  INDEX `idx_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- DEFAULT SETTINGS
-- ============================================================
-- ============================================================
-- TABLE: certificate_requests
-- ============================================================
CREATE TABLE IF NOT EXISTS `certificate_requests` (
  `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `reference_no`   VARCHAR(20)  NOT NULL UNIQUE,
  `cert_type`      VARCHAR(30)  NOT NULL,
  `first_name`     VARCHAR(80)  NOT NULL,
  `middle_name`    VARCHAR(80)  DEFAULT NULL,
  `last_name`      VARCHAR(80)  NOT NULL,
  `suffix`         VARCHAR(20)  DEFAULT NULL,
  `sex`            VARCHAR(10)  DEFAULT NULL,
  `date_of_birth`  DATE         DEFAULT NULL,
  `civil_status`   VARCHAR(20)  DEFAULT NULL,
  `purok_id`       INT UNSIGNED DEFAULT NULL,
  `sitio`          VARCHAR(120) DEFAULT NULL,
  `contact_number` VARCHAR(20)  NOT NULL,
  `email`          VARCHAR(150) DEFAULT NULL,
  `purpose`        VARCHAR(255) DEFAULT NULL,
  `details`        TEXT         DEFAULT NULL,
  `status`         VARCHAR(20)  NOT NULL DEFAULT 'pending',
  `fee`            DECIMAL(10,2) NOT NULL DEFAULT 0,
  `amount_paid`    DECIMAL(10,2) DEFAULT NULL,
  `or_number`      VARCHAR(50)  DEFAULT NULL,
  `issue_date`     DATE         DEFAULT NULL,
  `remarks`        TEXT         DEFAULT NULL,
  `processed_by`   INT UNSIGNED DEFAULT NULL,
  `approved_at`    DATETIME     DEFAULT NULL,
  `paid_at`        DATETIME     DEFAULT NULL,
  `printed_at`     DATETIME     DEFAULT NULL,
  `released_at`    DATETIME     DEFAULT NULL,
  `created_at`     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_status` (`status`),
  INDEX `idx_type`   (`cert_type`),
  INDEX `idx_created`(`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- TABLE: resident_account_verifications
-- ============================================================
CREATE TABLE IF NOT EXISTS `resident_account_verifications` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
  ('barangay_name',      'Barangay Mahayahay'),
  ('municipality',       'Municipality of Lingig'),
  ('province',           'Surigao del Sur'),
  ('contact_number',     '09XX-XXX-XXXX'),
  ('email',              'brgy.mahayahay@example.gov.ph'),
  ('captain_name',       'Hon. Juan Dela Cruz'),
  ('barangay_logo',      ''),
  ('municipality_logo',  ''),
  ('system_name',        'DocuNest'),
  ('session_timeout',    '20')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- ============================================================
-- DEFAULT ADMIN USER
-- NOTE: Run setup.php to generate admin with hashed password
-- The password is Admin@123 (hashed via PASSWORD_BCRYPT)
-- ============================================================
-- Admin insert is handled by setup.php

-- ============================================================
-- SAMPLE PUROKS
-- ============================================================
INSERT INTO `puroks` (`name`, `description`) VALUES
  ('Purok 1', 'Zone 1 - Lower Mahayahay'),
  ('Purok 2', 'Zone 2 - Central Mahayahay'),
  ('Purok 3', 'Zone 3 - Upper Mahayahay'),
  ('Purok 4', 'Zone 4 - Riverside Area'),
  ('Purok 5', 'Zone 5 - Highland Area'),
  ('Purok 6', 'Zone 6 - Mahayahay'),
  ('Purok 7', 'Zone 7 - Mahayahay'),
  ('Purok 8', 'Zone 8 - Mahayahay'),
  ('Purok 9', 'Zone 9 - Mahayahay')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);
