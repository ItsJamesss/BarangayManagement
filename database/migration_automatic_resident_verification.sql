-- ============================================================
-- Migration: Automatic Resident Account Registration and Verification
-- DocuNest Barangay Management System
-- ============================================================

USE `brngym_db`;

-- 1. Ensure `users` role can support 'resident' and status can support 'pending'
ALTER TABLE `users` 
  MODIFY `role` VARCHAR(30) NOT NULL DEFAULT 'staff',
  MODIFY `status` VARCHAR(20) NOT NULL DEFAULT 'active';

-- 2. Add user_id column to residents table to establish relationship: residents.user_id -> users.id
SET @dbname = DATABASE();
SET @tablename = 'residents';
SET @columnname = 'user_id';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `residents` ADD `user_id` INT UNSIGNED DEFAULT NULL AFTER `status`'
));
PREPARE alterResidentsTbl FROM @preparedStatement;
EXECUTE alterResidentsTbl;
DEALLOCATE PREPARE alterResidentsTbl;

-- Add index and foreign key if not already present
SET @fk_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() 
    AND TABLE_NAME = 'residents' 
    AND CONSTRAINT_NAME = 'fk_residents_user_id');

SET @stmt_fk = IF(@fk_exists = 0,
  'ALTER TABLE `residents` ADD CONSTRAINT `fk_residents_user_id` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL',
  'SELECT 1');
PREPARE alterFk FROM @stmt_fk;
EXECUTE alterFk;
DEALLOCATE PREPARE alterFk;

-- 3. Create table for administrator verification of ambiguous / incomplete registrations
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

-- 4. Update schema_version in settings table
INSERT INTO `settings` (`setting_key`, `setting_value`) 
VALUES ('schema_version', '7') 
ON DUPLICATE KEY UPDATE `setting_value` = '7';

