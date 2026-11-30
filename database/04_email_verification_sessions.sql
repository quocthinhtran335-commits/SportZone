-- XÁC THỰC EMAIL + MỘT PHIÊN ĐĂNG NHẬP CHO MỖI TÀI KHOẢN
-- Chạy SAU 01_install_new.sql (database mới) hoặc SAU 02_upgrade_existing.sql + 03_vietqr_payos.sql (database cũ).
-- Toàn bộ script an toàn khi chạy lại (idempotent). Backfill email cũ đã tách ra tools/backfill-legacy-emails.php.

USE sports_shop_db;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. Thêm Users.email_verified_at nếu database cũ chưa có.
SET @has_email_verified := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Users' AND COLUMN_NAME = 'email_verified_at'
);
SET @sql := IF(@has_email_verified = 0,
    'ALTER TABLE `Users` ADD COLUMN `email_verified_at` DATETIME NULL AFTER `status`',
    'SET @noop = 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Backfill xác thực email cho tài khoản cũ đã được chuyển sang tools/backfill-legacy-emails.php
--    để migration tự động không vô tình đánh dấu đã xác thực cho người dùng mới đăng ký.
--    Khi nâng cấp database cũ có sẵn user từ trước, chạy thủ công:
--      php tools/backfill-legacy-emails.php --confirm

-- 3. Token xác thực email (trùng DDL với 01_install_new.sql để hai đường cài đặt có cùng schema).
CREATE TABLE IF NOT EXISTS `Auth_Tokens` (
    `token_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `purpose` ENUM('VERIFY_EMAIL','RESET_PASSWORD','REFRESH_SESSION') NOT NULL,
    `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME,
    `revoked_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_token_expiry` (`expires_at`),
    KEY `idx_token_user_purpose` (`user_id`,`purpose`,`expires_at`),
    CONSTRAINT `fk_token_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Phiên đăng nhập: khoá chính user_id bảo đảm mỗi tài khoản chỉ có đúng một phiên.
CREATE TABLE IF NOT EXISTS `User_Sessions` (
    `user_id` INT PRIMARY KEY,
    `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `ip` VARCHAR(45),
    `user_agent` VARCHAR(255),
    `created_at` DATETIME NOT NULL,
    `last_seen_at` DATETIME NOT NULL,
    CONSTRAINT `fk_session_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
