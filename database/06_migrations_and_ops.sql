-- MIGRATIONS & VẬN HÀNH: bảng lịch sử migration, nhật ký kiểm toán quản trị, chỉ mục chat.
-- Thuần DDL an toàn khi chạy lại trên MariaDB 10.4+ và MySQL 8+. Không cố định tên database bằng câu lệnh USE.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` VARCHAR(100) PRIMARY KEY,
    `checksum` CHAR(64) NOT NULL,
    `applied_at` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `Admin_Audit_Logs` (
    `audit_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `actor_user_id` INT NULL,
    `actor_role` VARCHAR(20) NOT NULL DEFAULT 'ADMIN',
    `action` VARCHAR(80) NOT NULL,
    `target_type` VARCHAR(50) NOT NULL,
    `target_id` VARCHAR(80) NOT NULL DEFAULT '',
    `summary` VARCHAR(500) NULL,
    `details` JSON NULL,
    `ip` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_audit_created` (`created_at`),
    KEY `idx_audit_target` (`target_type`, `target_id`),
    KEY `idx_audit_actor` (`actor_user_id`, `created_at`),
    CONSTRAINT `fk_audit_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `Users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @has_chat_updated_idx := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'Chat_Sessions'
      AND INDEX_NAME = 'idx_chat_session_updated'
);
SET @sql := IF(@has_chat_updated_idx = 0,
    'ALTER TABLE `Chat_Sessions` ADD INDEX `idx_chat_session_updated` (`status`, `updated_at`)',
    'SET @noop = 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
