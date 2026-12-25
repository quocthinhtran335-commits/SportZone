-- Hàng đợi gửi email bất đồng bộ (tùy chọn khi bật mail.async = true).
-- Chạy qua tools/migrate.php; an toàn khi chạy lại (idempotent).
CREATE TABLE IF NOT EXISTS `Mail_Outbox` (
    `mail_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `recipient_email` VARCHAR(254) NOT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `html_body` MEDIUMTEXT NOT NULL,
    `text_body` MEDIUMTEXT NOT NULL,
    `status` ENUM('PENDING','SENT','FAILED') NOT NULL DEFAULT 'PENDING',
    `attempts` INT NOT NULL DEFAULT 0,
    `last_error` VARCHAR(500) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `sent_at` DATETIME NULL,
    KEY `idx_mail_outbox_status_created` (`status`, `created_at`),
    KEY `idx_mail_outbox_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
