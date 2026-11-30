-- WISHLIST — bảng đã có trong 01_install_new.sql; file này dành cho database nâng cấp từ 02/03.
-- Chạy sau 04_email_verification_sessions.sql. An toàn khi chạy lại.

USE sports_shop_db;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `Wishlists` (
    `user_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`,`product_id`),
    CONSTRAINT `fk_wishlist_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_wishlist_product` FOREIGN KEY (`product_id`) REFERENCES `Products` (`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
