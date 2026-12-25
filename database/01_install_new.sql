-- DATABASE WEBSITE BÁN HÀNG THỂ THAO — BẢN BỔ SUNG
-- Dành cho MySQL 8.0.16 trở lên; InnoDB; tiền tệ duy nhất: VND.
-- Đây là bản thiết kế thay thế để KHỞI TẠO MỚI, không phải migration ALTER
-- cho ecommerce_db đang có dữ liệu. Không chạy đè lên database đang vận hành.
-- Không DROP bảng, không tắt kiểm tra khóa ngoại. Chạy toàn bộ file một lần.
-- Nếu sports_shop_db đã tồn tại, dừng import; chọn tên database mới ở HAI dòng dưới.
-- Khi dùng mysql CLI không thêm --force (không tiếp tục sau lỗi).
CREATE DATABASE `sports_shop_db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `sports_shop_db`;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. TÀI KHOẢN, ĐỊA CHỈ, XÁC THỰC
CREATE TABLE `Users` (
    `user_id` INT AUTO_INCREMENT PRIMARY KEY,
    `email` VARCHAR(254) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `full_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(20),
    `role` ENUM('CUSTOMER','STAFF','ADMIN') NOT NULL DEFAULT 'CUSTOMER',
    `status` ENUM('ACTIVE','BANNED') NOT NULL DEFAULT 'ACTIVE',
    `email_verified_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE `User_Addresses` (
    `address_id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `recipient_name` VARCHAR(100) NOT NULL,
    `recipient_phone` VARCHAR(20) NOT NULL,
    `province_city` VARCHAR(100) NOT NULL,
    `ward_commune` VARCHAR(100) NOT NULL,
    `address_line` VARCHAR(255) NOT NULL,
    `is_default` BOOLEAN NOT NULL DEFAULT FALSE,
    -- Chỉ cho phép một địa chỉ mặc định mỗi người; nhiều NULL được phép.
    `default_user_id` INT GENERATED ALWAYS AS
        (CASE WHEN `is_default` = 1 THEN `user_id` ELSE NULL END) STORED,
    UNIQUE KEY `uq_default_address` (`default_user_id`),
    CONSTRAINT `chk_address_default` CHECK (`is_default` IN (0,1)),
    CONSTRAINT `fk_address_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Auth_Tokens` (
    `token_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `purpose` ENUM('VERIFY_EMAIL','RESET_PASSWORD','REFRESH_SESSION') NOT NULL,
    -- Chỉ lưu SHA-256 của token ngẫu nhiên đủ mạnh; không lưu token gốc.
    `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME,
    `revoked_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_token_expiry` (`expires_at`),
    KEY `idx_token_user_purpose` (`user_id`,`purpose`,`expires_at`),
    CONSTRAINT `fk_token_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Mỗi tài khoản chỉ có đúng một phiên đăng nhập (khoá chính là user_id).
CREATE TABLE `User_Sessions` (
    `user_id` INT PRIMARY KEY,
    `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `ip` VARCHAR(45),
    `user_agent` VARCHAR(255),
    `created_at` DATETIME NOT NULL,
    `last_seen_at` DATETIME NOT NULL,
    CONSTRAINT `fk_session_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. DANH MỤC, THƯƠNG HIỆU VÀ BIẾN THỂ SẢN PHẨM
CREATE TABLE `Categories` (
    `category_id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(150) NOT NULL UNIQUE,
    `parent_id` INT,
    `is_active` BOOLEAN NOT NULL DEFAULT TRUE,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_category_parent` FOREIGN KEY (`parent_id`) REFERENCES `Categories` (`category_id`) ON DELETE SET NULL
) ENGINE=InnoDB;
-- Backend ngăn danh mục làm cha của chính nó hoặc tạo chu trình tổ tiên.

CREATE TABLE `Brands` (
    `brand_id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `slug` VARCHAR(150) NOT NULL UNIQUE,
    `logo_url` VARCHAR(1000),
    `is_active` BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

CREATE TABLE `Products` (
    `product_id` INT AUTO_INCREMENT PRIMARY KEY,
    `category_id` INT,
    `brand_id` INT,
    `name` VARCHAR(255) NOT NULL,
    `slug` VARCHAR(255) NOT NULL UNIQUE,
    `description` TEXT,
    `material` VARCHAR(150),
    `sport_type` VARCHAR(100),
    `target_group` ENUM('MEN','WOMEN','UNISEX','KIDS') NOT NULL DEFAULT 'UNISEX',
    `specifications` JSON,
    `status` ENUM('ACTIVE','HIDDEN','DISCONTINUED') NOT NULL DEFAULT 'ACTIVE',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_product_category_status` (`category_id`,`status`),
    KEY `idx_product_brand_status` (`brand_id`,`status`),
    KEY `idx_product_sport_status` (`sport_type`,`status`),
    FULLTEXT KEY `ft_product_search` (`name`,`description`),
    CONSTRAINT `fk_product_category` FOREIGN KEY (`category_id`) REFERENCES `Categories` (`category_id`) ON DELETE SET NULL,
    CONSTRAINT `fk_product_brand` FOREIGN KEY (`brand_id`) REFERENCES `Brands` (`brand_id`) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE `Product_Variants` (
    `variant_id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `sku` VARCHAR(80) NOT NULL UNIQUE,
    `size` VARCHAR(30) NOT NULL DEFAULT 'ONE_SIZE',
    `color` VARCHAR(50) NOT NULL DEFAULT 'DEFAULT',
    -- Giá bán hiện tại ở cấp biến thể; không nhân đôi giá/tồn tại Products.
    `price` DECIMAL(15,2) NOT NULL,
    `compare_at_price` DECIMAL(15,2),
    -- Số lượng CÒN CÓ THỂ BÁN, trừ ngay khi tạo đơn thành công.
    `stock_quantity` INT NOT NULL DEFAULT 0,
    `weight_grams` INT NOT NULL DEFAULT 0,
    `is_active` BOOLEAN NOT NULL DEFAULT TRUE,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_variant_options` (`product_id`,`size`,`color`),
    UNIQUE KEY `uq_variant_product` (`variant_id`,`product_id`),
    KEY `idx_variant_price` (`price`),
    CONSTRAINT `chk_variant_values` CHECK (`price` >= 0 AND `stock_quantity` >= 0 AND `weight_grams` >= 0),
    CONSTRAINT `chk_compare_price` CHECK (`compare_at_price` IS NULL OR `compare_at_price` >= `price`),
    CONSTRAINT `fk_variant_product` FOREIGN KEY (`product_id`) REFERENCES `Products` (`product_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Product_Images` (
    `image_id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NOT NULL,
    `variant_id` INT,
    `image_url` VARCHAR(1000) NOT NULL,
    `alt_text` VARCHAR(255),
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_primary` BOOLEAN NOT NULL DEFAULT FALSE,
    `primary_product_id` INT GENERATED ALWAYS AS
        (CASE WHEN `is_primary` = 1 THEN `product_id` ELSE NULL END) STORED,
    UNIQUE KEY `uq_primary_image` (`primary_product_id`),
    KEY `idx_image_sort` (`product_id`,`sort_order`),
    CONSTRAINT `chk_image_primary` CHECK (`is_primary` IN (0,1)),
    CONSTRAINT `fk_image_product` FOREIGN KEY (`product_id`) REFERENCES `Products` (`product_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_image_variant` FOREIGN KEY (`variant_id`,`product_id`)
        REFERENCES `Product_Variants` (`variant_id`,`product_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 3. GIỎ HÀNG, YÊU THÍCH, KHUYẾN MÃI
-- Phạm vi bản này: đăng nhập trước khi đặt hàng. Giỏ khách có thể lưu trình duyệt
-- rồi hợp nhất vào Cart_Items khi đăng nhập; backend phải tính lại giá/tồn kho.
CREATE TABLE `Cart_Items` (
    `cart_item_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `variant_id` INT NOT NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_cart_variant` (`user_id`,`variant_id`),
    CONSTRAINT `chk_cart_quantity` CHECK (`quantity` > 0),
    CONSTRAINT `fk_cart_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cart_variant` FOREIGN KEY (`variant_id`) REFERENCES `Product_Variants` (`variant_id`) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `Wishlists` (
    `user_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`,`product_id`),
    CONSTRAINT `fk_wishlist_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_wishlist_product` FOREIGN KEY (`product_id`) REFERENCES `Products` (`product_id`) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `Coupons` (
    `coupon_id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `discount_type` ENUM('PERCENT','FIXED','FREE_SHIPPING') NOT NULL,
    `discount_value` DECIMAL(15,2) NOT NULL,
    `min_order_value` DECIMAL(15,2) NOT NULL DEFAULT 0,
    `max_discount_amount` DECIMAL(15,2),
    `usage_limit` INT,
    `per_user_limit` INT NOT NULL DEFAULT 1,
    `starts_at` DATETIME NOT NULL,
    `expiry_date` DATETIME NOT NULL,
    `is_active` BOOLEAN NOT NULL DEFAULT TRUE,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `chk_coupon_value` CHECK ((`discount_type` = 'FREE_SHIPPING' AND `discount_value` = 0) OR
        (`discount_type` IN ('PERCENT','FIXED') AND `discount_value` > 0 AND (`discount_type` <> 'PERCENT' OR `discount_value` <= 100))),
    CONSTRAINT `chk_coupon_amounts` CHECK (`min_order_value` >= 0 AND (`max_discount_amount` IS NULL OR `max_discount_amount` > 0)),
    CONSTRAINT `chk_coupon_limits` CHECK ((`usage_limit` IS NULL OR `usage_limit` > 0) AND `per_user_limit` > 0),
    CONSTRAINT `chk_coupon_dates` CHECK (`expiry_date` > `starts_at`)
) ENGINE=InnoDB;

-- 4. ĐƠN HÀNG VÀ DỮ LIỆU CHỤP LẠI TẠI LÚC MUA
CREATE TABLE `Orders` (
    `order_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `order_code` VARCHAR(40) NOT NULL UNIQUE,
    `checkout_key` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `checkout_request_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `user_id` INT NOT NULL,
    `coupon_id` INT,
    `coupon_code_snapshot` VARCHAR(50),
    `total_amount` DECIMAL(15,2) NOT NULL COMMENT 'Tổng tiền hàng trước giảm giá',
    `discount_amount` DECIMAL(15,2) NOT NULL DEFAULT 0,
    `shipping_fee` DECIMAL(15,2) NOT NULL DEFAULT 0,
    `final_amount` DECIMAL(15,2) GENERATED ALWAYS AS
        (`total_amount` - `discount_amount` + `shipping_fee`) STORED,
    `order_status` ENUM('PENDING','PROCESSING','SHIPPING','DELIVERED','CANCELLED','RETURNED') NOT NULL DEFAULT 'PENDING',
    `recipient_name` VARCHAR(100) NOT NULL,
    `recipient_phone` VARCHAR(20) NOT NULL,
    `shipping_address` TEXT NOT NULL,
    `customer_note` TEXT,
    `cancel_reason` VARCHAR(500),
    `payment_due_at` DATETIME,
    `delivered_at` DATETIME,
    `cancelled_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_order_user` (`order_id`,`user_id`),
    UNIQUE KEY `uq_order_coupon` (`order_id`,`coupon_id`),
    KEY `idx_order_user_created` (`user_id`,`created_at`),
    KEY `idx_order_status_created` (`order_status`,`created_at`),
    KEY `idx_order_created` (`created_at`),
    KEY `idx_order_payment_due` (`order_status`,`payment_due_at`),
    CONSTRAINT `chk_order_money` CHECK (`total_amount` >= 0 AND `shipping_fee` >= 0 AND `discount_amount` >= 0 AND `discount_amount` <= `total_amount`),
    CONSTRAINT `fk_order_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_order_coupon` FOREIGN KEY (`coupon_id`) REFERENCES `Coupons` (`coupon_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Order_Items` (
    `order_item_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `order_id` BIGINT NOT NULL,
    `variant_id` INT NOT NULL,
    `product_name_snapshot` VARCHAR(255) NOT NULL,
    `sku_snapshot` VARCHAR(80) NOT NULL,
    `size_snapshot` VARCHAR(30) NOT NULL,
    `color_snapshot` VARCHAR(50) NOT NULL,
    `quantity` INT NOT NULL,
    `unit_price` DECIMAL(15,2) NOT NULL,
    -- Phần giảm giá của đơn được backend phân bổ cho dòng này để tính hoàn tiền.
    `discount_amount` DECIMAL(15,2) NOT NULL DEFAULT 0,
    `line_total` DECIMAL(15,2) GENERATED ALWAYS AS
        (`quantity` * `unit_price` - `discount_amount`) STORED,
    UNIQUE KEY `uq_order_variant` (`order_id`,`variant_id`),
    UNIQUE KEY `uq_item_order` (`order_item_id`,`order_id`),
    UNIQUE KEY `uq_item_variant` (`order_item_id`,`variant_id`),
    CONSTRAINT `chk_item_money` CHECK (`quantity` > 0 AND `unit_price` >= 0 AND `discount_amount` >= 0 AND `discount_amount` <= `quantity` * `unit_price`),
    CONSTRAINT `fk_item_order` FOREIGN KEY (`order_id`) REFERENCES `Orders` (`order_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_item_variant` FOREIGN KEY (`variant_id`) REFERENCES `Product_Variants` (`variant_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Coupon_Usage` (
    `usage_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `coupon_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `order_id` BIGINT NOT NULL UNIQUE,
    `status` ENUM('RESERVED','USED','RELEASED') NOT NULL DEFAULT 'RESERVED',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_coupon_usage` (`coupon_id`,`status`,`user_id`),
    CONSTRAINT `fk_usage_coupon_order` FOREIGN KEY (`order_id`,`coupon_id`) REFERENCES `Orders` (`order_id`,`coupon_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_usage_user_order` FOREIGN KEY (`order_id`,`user_id`) REFERENCES `Orders` (`order_id`,`user_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;
-- Đếm RESERVED + USED khi kiểm tra hạn mức. Bỏ used_count tránh hai nguồn số liệu.

-- 5. THANH TOÁN: MỘT ĐƠN ĐƯỢC THỬ THANH TOÁN NHIỀU LẦN
CREATE TABLE `Payments` (
    `payment_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `order_id` BIGINT NOT NULL,
    `request_key` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `payment_method` ENUM('COD','VN_PAY','MOMO','BANK_TRANSFER') NOT NULL,
    `transaction_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin,
    `amount` DECIMAL(15,2) NOT NULL,
    `payment_status` ENUM('PENDING','SUCCESS','FAILED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    `failure_reason` VARCHAR(500),
    `paid_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- Phạm vi: mỗi đơn thu đủ tiền một lần, không chia nhỏ thanh toán.
    `successful_order_id` BIGINT GENERATED ALWAYS AS
        (CASE WHEN `payment_status` = 'SUCCESS' THEN `order_id` ELSE NULL END) STORED,
    UNIQUE KEY `uq_successful_payment` (`successful_order_id`),
    UNIQUE KEY `uq_provider_transaction` (`payment_method`,`transaction_id`),
    UNIQUE KEY `uq_payment_order` (`payment_id`,`order_id`),
    KEY `idx_payment_order_status` (`order_id`,`payment_status`),
    KEY `idx_payment_paid` (`payment_status`,`paid_at`),
    CONSTRAINT `chk_payment_amount` CHECK (`amount` >= 0),
    CONSTRAINT `chk_payment_paid_at` CHECK (`payment_status` <> 'SUCCESS' OR `paid_at` IS NOT NULL),
    CONSTRAINT `fk_payment_order` FOREIGN KEY (`order_id`) REFERENCES `Orders` (`order_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;
-- Hoàn tiền được ghi ở Refunds, giao dịch gốc vẫn SUCCESS để giữ lịch sử thu tiền.

-- Bổ sung, không sửa hoặc xóa đơn / thanh toán hiện có. Chạy trên database SportZone.
CREATE TABLE IF NOT EXISTS QR_Payments (
    payment_id BIGINT PRIMARY KEY,
    provider ENUM('VIETQR','PAYOS') NOT NULL,
    provider_order_code BIGINT UNIQUE,
    payment_link_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin UNIQUE,
    bank_id VARCHAR(20) NOT NULL,
    bank_name VARCHAR(100) NOT NULL,
    account_no VARCHAR(50) NOT NULL,
    account_name VARCHAR(100) NOT NULL,
    description VARCHAR(100) NOT NULL,
    qr_payload TEXT,
    checkout_url VARCHAR(1000),
    expires_at DATETIME,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_qr_provider_expiry (provider, expires_at),
    CONSTRAINT fk_qr_payment FOREIGN KEY (payment_id) REFERENCES Payments(payment_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE `Shipments` (
    `shipment_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    -- Bản cơ bản: một kiện giao hàng cho mỗi đơn; không chia kiện.
    `order_id` BIGINT NOT NULL UNIQUE,
    `carrier_name` VARCHAR(100) NOT NULL,
    `tracking_number` VARCHAR(100),
    `shipping_status` ENUM('PENDING','PICKED_UP','IN_TRANSIT','DELIVERED','FAILED','RETURNED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    `shipped_at` DATETIME,
    `estimated_delivery_at` DATETIME,
    `delivered_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_shipment_tracking` (`carrier_name`,`tracking_number`),
    CONSTRAINT `fk_shipment_order` FOREIGN KEY (`order_id`) REFERENCES `Orders` (`order_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Order_Tracking` (
    `tracking_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `order_id` BIGINT NOT NULL,
    `status_update` ENUM('PENDING','PROCESSING','SHIPPING','DELIVERED','CANCELLED','RETURNED') NOT NULL,
    `note` VARCHAR(500),
    `changed_by` INT,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_tracking_order_time` (`order_id`,`created_at`),
    CONSTRAINT `fk_tracking_order` FOREIGN KEY (`order_id`) REFERENCES `Orders` (`order_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_tracking_actor` FOREIGN KEY (`changed_by`) REFERENCES `Users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 6. ĐÁNH GIÁ CỦA NGƯỜI ĐÃ MUA
CREATE TABLE `Reviews` (
    `review_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    -- Qua Order_Items -> Orders xác định người mua; qua variant xác định sản phẩm.
    -- Tránh lưu lặp user_id/product_id có thể không khớp đơn hàng.
    `order_item_id` BIGINT NOT NULL UNIQUE,
    `rating` TINYINT NOT NULL,
    `comment` TEXT,
    `status` ENUM('PENDING','APPROVED','HIDDEN') NOT NULL DEFAULT 'PENDING',
    `admin_reply` TEXT,
    `replied_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `chk_review_rating` CHECK (`rating` BETWEEN 1 AND 5),
    CONSTRAINT `fk_review_item` FOREIGN KEY (`order_item_id`) REFERENCES `Order_Items` (`order_item_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;
-- Backend chỉ cho chủ đơn đánh giá sau khi giao hàng; UNIQUE chống đánh giá lặp dòng mua.

-- 7. TRẢ HÀNG, HOÀN TIỀN VÀ LỊCH SỬ KHO
CREATE TABLE `Returns` (
    `return_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `order_id` BIGINT NOT NULL,
    `reason` TEXT NOT NULL,
    `status` ENUM('REQUESTED','APPROVED','REJECTED','RECEIVED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'REQUESTED',
    `admin_note` TEXT,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_return_order` (`return_id`,`order_id`),
    CONSTRAINT `fk_return_order` FOREIGN KEY (`order_id`) REFERENCES `Orders` (`order_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Return_Items` (
    `return_item_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `return_id` BIGINT NOT NULL,
    `order_id` BIGINT NOT NULL,
    `order_item_id` BIGINT NOT NULL,
    `quantity` INT NOT NULL,
    `restock_quantity` INT NOT NULL DEFAULT 0,
    `refund_amount` DECIMAL(15,2) NOT NULL DEFAULT 0,
    UNIQUE KEY `uq_return_item` (`return_id`,`order_item_id`),
    CONSTRAINT `chk_return_item_values` CHECK (`quantity` > 0 AND `restock_quantity` BETWEEN 0 AND `quantity` AND `refund_amount` >= 0),
    CONSTRAINT `fk_return_item_request` FOREIGN KEY (`return_id`,`order_id`) REFERENCES `Returns` (`return_id`,`order_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_return_item_purchase` FOREIGN KEY (`order_item_id`,`order_id`) REFERENCES `Order_Items` (`order_item_id`,`order_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Refunds` (
    `refund_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `payment_id` BIGINT NOT NULL,
    `order_id` BIGINT NOT NULL,
    `return_id` BIGINT,
    `retry_of_refund_id` BIGINT,
    `request_key` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `provider_refund_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin,
    `refund_method` ENUM('ORIGINAL_PAYMENT','BANK_TRANSFER','CASH') NOT NULL,
    `amount` DECIMAL(15,2) NOT NULL,
    `reason` VARCHAR(500) NOT NULL,
    `status` ENUM('PENDING','SUCCESS','FAILED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    `refunded_at` DATETIME,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_payment_refund_reference` (`payment_id`,`provider_refund_id`),
    KEY `idx_refund_date` (`status`,`refunded_at`),
    KEY `idx_refund_order` (`order_id`,`status`),
    CONSTRAINT `chk_refund_money` CHECK (`amount` > 0),
    CONSTRAINT `chk_refund_time` CHECK (`status` <> 'SUCCESS' OR `refunded_at` IS NOT NULL),
    CONSTRAINT `fk_refund_payment` FOREIGN KEY (`payment_id`,`order_id`) REFERENCES `Payments` (`payment_id`,`order_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_refund_return` FOREIGN KEY (`return_id`,`order_id`) REFERENCES `Returns` (`return_id`,`order_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_refund_retry` FOREIGN KEY (`retry_of_refund_id`) REFERENCES `Refunds` (`refund_id`) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE `Inventory_Movements` (
    `movement_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `variant_id` INT NOT NULL,
    `order_item_id` BIGINT,
    `movement_type` ENUM('OPENING','RECEIPT','SALE','CANCEL','RETURN','ADJUSTMENT') NOT NULL,
    `quantity_change` INT NOT NULL COMMENT 'Dương: tăng số có thể bán; âm: giảm',
    `event_key` VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    `note` VARCHAR(500),
    `created_by` INT,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_inventory_variant_time` (`variant_id`,`created_at`),
    CONSTRAINT `chk_inventory_nonzero` CHECK (`quantity_change` <> 0),
    CONSTRAINT `chk_inventory_direction` CHECK (
        (`movement_type` IN ('OPENING','RECEIPT','CANCEL','RETURN') AND `quantity_change` > 0)
        OR (`movement_type` = 'SALE' AND `quantity_change` < 0)
        OR `movement_type` = 'ADJUSTMENT'
    ),
    CONSTRAINT `chk_inventory_sale_item` CHECK (`movement_type` NOT IN ('SALE','CANCEL','RETURN') OR `order_item_id` IS NOT NULL),
    CONSTRAINT `fk_inventory_variant` FOREIGN KEY (`variant_id`) REFERENCES `Product_Variants` (`variant_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_inventory_item` FOREIGN KEY (`order_item_id`,`variant_id`) REFERENCES `Order_Items` (`order_item_id`,`variant_id`),
    CONSTRAINT `fk_inventory_actor` FOREIGN KEY (`created_by`) REFERENCES `Users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Một yêu cầu đã xử lý không nhất thiết có biến động kho (kiểm kê chỉ đồng bộ tồn).
-- Giữ event_key cũ trên sổ kho: không suy diễn số kiểm kê từ chênh lệch.
CREATE TABLE IF NOT EXISTS `Inventory_Requests` (
    `request_key` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    `actor_user_id` INT NOT NULL,
    `variant_id` INT NOT NULL,
    `mode` ENUM('receipt','count') NOT NULL,
    `quantity` INT NOT NULL,
    `note` VARCHAR(500),
    `expected_stock_version` VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `result_stock` INT,
    `result_delta` INT,
    `result_synced` TINYINT(1),
    `processed_at` DATETIME,
    CONSTRAINT `fk_inventory_request_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_inventory_request_variant` FOREIGN KEY (`variant_id`) REFERENCES `Product_Variants` (`variant_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. CHATBOT — GIỮ CHỨC NĂNG CŨ, TÁCH TỪNG TIN NHẮN ĐỂ DỄ PHÂN TRANG
CREATE TABLE `Chat_Sessions` (
    `session_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT,
    `guest_token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin UNIQUE,
    `status` ENUM('OPEN','CLOSED') NOT NULL DEFAULT 'OPEN',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_chat_session_updated` (`status`, `updated_at`),
    CONSTRAINT `fk_chat_user` FOREIGN KEY (`user_id`) REFERENCES `Users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE `Chat_Messages` (
    `message_id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `session_id` BIGINT NOT NULL,
    `sender_type` ENUM('USER','AI','STAFF') NOT NULL,
    `message` TEXT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_chat_session_message` (`session_id`,`message_id`),
    CONSTRAINT `fk_message_session` FOREIGN KEY (`session_id`) REFERENCES `Chat_Sessions` (`session_id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 9. VIEW PHỤC VỤ HIỂN THỊ VÀ BÁO CÁO
-- Giá từ và tổng tồn được suy ra từ biến thể, tránh dữ liệu hai nơi không khớp.
CREATE VIEW `v_Product_Catalog` AS
SELECT p.product_id, p.name, p.slug, p.category_id, p.brand_id, p.status,
       MIN(v.price) AS min_price, MAX(v.price) AS max_price,
       COALESCE(SUM(v.stock_quantity),0) AS available_stock
FROM Products p
LEFT JOIN Product_Variants v ON v.product_id = p.product_id AND v.is_active = 1
GROUP BY p.product_id, p.name, p.slug, p.category_id, p.brand_id, p.status;

-- Dòng tiền thu ròng theo NGÀY UTC, không gọi tổng giá trị đơn là doanh thu.
-- COD chỉ SUCCESS khi xác nhận đã thu tiền. Khoản hoàn tính vào ngày hoàn.
-- Đây không phải báo cáo lợi nhuận hay ghi nhận doanh thu theo chuẩn kế toán.
CREATE VIEW `v_Daily_Cashflow` AS
SELECT movement_date, SUM(collected_amount) AS collected_amount,
       SUM(refunded_amount) AS refunded_amount,
       SUM(collected_amount) - SUM(refunded_amount) AS net_collected_amount
FROM (
    SELECT DATE(paid_at) AS movement_date, amount AS collected_amount,
           CAST(0 AS DECIMAL(15,2)) AS refunded_amount
    FROM Payments WHERE payment_status = 'SUCCESS'
    UNION ALL
    SELECT DATE(refunded_at), CAST(0 AS DECIMAL(15,2)), amount
    FROM Refunds WHERE status = 'SUCCESS'
) cash_movements
GROUP BY movement_date;

-- Bổ sung cho backend PHP; không thay thế 24 bảng gốc.
CREATE TABLE IF NOT EXISTS Contact_Messages (
 contact_id BIGINT AUTO_INCREMENT PRIMARY KEY,
 full_name VARCHAR(100) NOT NULL,
 email VARCHAR(254) NOT NULL,
 message TEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS Api_Rate_Limits (
 bucket_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 attempts INT NOT NULL DEFAULT 0,
 window_start DATETIME NOT NULL,
 KEY idx_rate_window (window_start)
) ENGINE=InnoDB;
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
START TRANSACTION;
INSERT INTO Categories (name,slug) VALUES ('Giày chạy bộ','running-shoes') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Categories (name,slug) VALUES ('Giày bóng rổ','basketball-shoes') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Categories (name,slug) VALUES ('Giày bóng đá','football-shoes') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Categories (name,slug) VALUES ('Giày bóng chuyền','volleyball-shoes') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Categories (name,slug) VALUES ('Cầu lông','badminton') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Categories (name,slug) VALUES ('Trang phục chạy bộ','running-clothing') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Categories (name,slug) VALUES ('Quần áo bóng chuyền','volleyball-clothing') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Categories (name,slug) VALUES ('Quần áo bóng đá','football-clothing') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Mizuno','mizuno') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('ASICS','asics') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Brooks','brooks') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Salomon','salomon') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('On','on') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Altra','altra') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Hoka','hoka') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('New Balance','new-balance') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Adidas','adidas') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Nike','nike') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Under Armour','under-armour') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('PUMA','puma') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Yonex','yonex') ON DUPLICATE KEY UPDATE name=VALUES(name);
INSERT INTO Brands (name,slug) VALUES ('Kamito','kamito') ON DUPLICATE KEY UPDATE name=VALUES(name);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Mizuno');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Mizuno Wave Ibuki 2','mizuno-wave-ibuki-2','Giày chạy địa hình Mizuno Wave Ibuki 2.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='mizuno-wave-ibuki-2');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-01.jpg','Mizuno Wave Ibuki 2',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-mizuno-wave-ibuki-2-1','38','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-mizuno-wave-ibuki-2-2','39','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-mizuno-wave-ibuki-2-3','40','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-mizuno-wave-ibuki-2-4','41','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-mizuno-wave-ibuki-2-5','42','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-mizuno-wave-ibuki-2-6','43','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-mizuno-wave-ibuki-2-7','44','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'ASICS Gel-Cumulus 22','asics-gel-cumulus-22','Mẫu giày chạy bộ ASICS Gel-Cumulus 22.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='asics-gel-cumulus-22');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-02.webp','ASICS Gel-Cumulus 22',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-cumulus-22-1','38','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-cumulus-22-2','39','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-cumulus-22-3','40','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-cumulus-22-4','41','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-cumulus-22-5','42','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-cumulus-22-6','43','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-cumulus-22-7','44','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Brooks');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Brooks Ghost 14 GTX','brooks-ghost-14-gtx','Mẫu Brooks Ghost 14 GTX với lớp Gore-Tex.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='brooks-ghost-14-gtx');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-03.png','Brooks Ghost 14 GTX',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-ghost-14-gtx-1','38','DEFAULT',1050000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-ghost-14-gtx-2','39','DEFAULT',1050000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-ghost-14-gtx-3','40','DEFAULT',1050000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-ghost-14-gtx-4','41','DEFAULT',1050000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-ghost-14-gtx-5','42','DEFAULT',1050000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-ghost-14-gtx-6','43','DEFAULT',1050000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-ghost-14-gtx-7','44','DEFAULT',1050000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Brooks');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Brooks Adrenaline GTS 18','brooks-adrenaline-gts-18','Mẫu giày chạy bộ Brooks Adrenaline GTS 18.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='brooks-adrenaline-gts-18');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-04.webp','Brooks Adrenaline GTS 18',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-adrenaline-gts-18-1','38','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-adrenaline-gts-18-2','39','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-adrenaline-gts-18-3','40','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-adrenaline-gts-18-4','41','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-adrenaline-gts-18-5','42','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-adrenaline-gts-18-6','43','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-brooks-adrenaline-gts-18-7','44','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Salomon');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Salomon Speedcross','salomon-speedcross','Dòng giày chạy địa hình Salomon Speedcross.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='salomon-speedcross');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-05.png','Salomon Speedcross',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-salomon-speedcross-1','38','DEFAULT',1450000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-salomon-speedcross-2','39','DEFAULT',1450000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-salomon-speedcross-3','40','DEFAULT',1450000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-salomon-speedcross-4','41','DEFAULT',1450000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-salomon-speedcross-5','42','DEFAULT',1450000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-salomon-speedcross-6','43','DEFAULT',1450000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-salomon-speedcross-7','44','DEFAULT',1450000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='On');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'On Cloudflow','on-cloudflow','Mẫu giày chạy bộ On Cloudflow.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='on-cloudflow');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-06.jpg','On Cloudflow',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloudflow-1','38','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloudflow-2','39','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloudflow-3','40','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloudflow-4','41','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloudflow-5','42','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloudflow-6','43','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloudflow-7','44','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Altra');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Altra Lone Peak','altra-lone-peak','Mẫu giày địa hình Altra Lone Peak.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='altra-lone-peak');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-07.png','Altra Lone Peak',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-lone-peak-1','38','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-lone-peak-2','39','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-lone-peak-3','40','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-lone-peak-4','41','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-lone-peak-5','42','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-lone-peak-6','43','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-lone-peak-7','44','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Hoka');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Hoka Running Shoe','hoka-running-shoe','Ảnh giày chạy bộ thương hiệu Hoka.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='hoka-running-shoe');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-08.jpg','Hoka Running Shoe',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-hoka-running-shoe-1','38','DEFAULT',1350000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-hoka-running-shoe-2','39','DEFAULT',1350000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-hoka-running-shoe-3','40','DEFAULT',1350000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-hoka-running-shoe-4','41','DEFAULT',1350000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-hoka-running-shoe-5','42','DEFAULT',1350000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-hoka-running-shoe-6','43','DEFAULT',1350000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-hoka-running-shoe-7','44','DEFAULT',1350000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='New Balance');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'New Balance 1225','new-balance-1225','Mẫu giày chạy bộ New Balance 1225.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='new-balance-1225');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-09.jpg','New Balance 1225',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-1225-1','38','DEFAULT',820000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-1225-2','39','DEFAULT',820000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-1225-3','40','DEFAULT',820000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-1225-4','41','DEFAULT',820000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-1225-5','42','DEFAULT',820000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-1225-6','43','DEFAULT',820000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-1225-7','44','DEFAULT',820000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'ASICS Gel Trail Lahar 5 GTX','asics-gel-trail-lahar-5-gtx','Mẫu giày địa hình ASICS Gel Trail Lahar 5 GTX.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='asics-gel-trail-lahar-5-gtx');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-10.jpg','ASICS Gel Trail Lahar 5 GTX',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-trail-lahar-5-gtx-1','38','DEFAULT',1080000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-trail-lahar-5-gtx-2','39','DEFAULT',1080000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-trail-lahar-5-gtx-3','40','DEFAULT',1080000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-trail-lahar-5-gtx-4','41','DEFAULT',1080000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-trail-lahar-5-gtx-5','42','DEFAULT',1080000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-trail-lahar-5-gtx-6','43','DEFAULT',1080000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-trail-lahar-5-gtx-7','44','DEFAULT',1080000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Altra');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Altra The One','altra-the-one','Mẫu giày chạy bộ Altra The One.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='altra-the-one');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-11.jpg','Altra The One',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-the-one-1','38','DEFAULT',1250000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-the-one-2','39','DEFAULT',1250000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-the-one-3','40','DEFAULT',1250000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-the-one-4','41','DEFAULT',1250000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-the-one-5','42','DEFAULT',1250000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-the-one-6','43','DEFAULT',1250000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-altra-the-one-7','44','DEFAULT',1250000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='On');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'On Cloud Running Shoes','on-cloud-running-shoes','Một mẫu giày chạy bộ của thương hiệu On.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='on-cloud-running-shoes');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-12.jpg','On Cloud Running Shoes',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloud-running-shoes-1','38','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloud-running-shoes-2','39','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloud-running-shoes-3','40','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloud-running-shoes-4','41','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloud-running-shoes-5','42','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloud-running-shoes-6','43','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-on-cloud-running-shoes-7','44','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'ASICS Blue & Orange','asics-blue-orange-running-shoes','Ảnh giày chạy bộ ASICS xanh và cam.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='asics-blue-orange-running-shoes');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-13.jpg','ASICS Blue & Orange',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-blue-orange-running-shoes-1','38','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-blue-orange-running-shoes-2','39','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-blue-orange-running-shoes-3','40','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-blue-orange-running-shoes-4','41','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-blue-orange-running-shoes-5','42','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-blue-orange-running-shoes-6','43','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-blue-orange-running-shoes-7','44','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='New Balance');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'New Balance Trail More','new-balance-trail-more','Mẫu giày chạy địa hình New Balance Trail More.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='new-balance-trail-more');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-14.jpg','New Balance Trail More',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-trail-more-1','38','DEFAULT',760000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-trail-more-2','39','DEFAULT',760000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-trail-more-3','40','DEFAULT',760000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-trail-more-4','41','DEFAULT',760000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-trail-more-5','42','DEFAULT',760000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-trail-more-6','43','DEFAULT',760000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-new-balance-trail-more-7','44','DEFAULT',760000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Adidas Adizero Boston 12','adidas-adizero-boston-12','Mẫu giày chạy bộ Adidas Adizero Boston 12.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-adizero-boston-12');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-15.jpg','Adidas Adizero Boston 12',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-adizero-boston-12-1','38','DEFAULT',1550000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-adizero-boston-12-2','39','DEFAULT',1550000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-adizero-boston-12-3','40','DEFAULT',1550000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-adizero-boston-12-4','41','DEFAULT',1550000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-adizero-boston-12-5','42','DEFAULT',1550000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-adizero-boston-12-6','43','DEFAULT',1550000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-adizero-boston-12-7','44','DEFAULT',1550000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'ASICS Gel-Hyperspeed','asics-gel-hyperspeed','Mẫu giày chạy bộ ASICS Gel-Hyperspeed.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='asics-gel-hyperspeed');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-white-16.jpg','ASICS Gel-Hyperspeed',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-hyperspeed-1','38','DEFAULT',850000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-hyperspeed-2','39','DEFAULT',850000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-hyperspeed-3','40','DEFAULT',850000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-hyperspeed-4','41','DEFAULT',850000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-hyperspeed-5','42','DEFAULT',850000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-hyperspeed-6','43','DEFAULT',850000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-asics-gel-hyperspeed-7','44','DEFAULT',850000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Ja 4 ''Heat Check'' EP','nike-ja9746-400','Nike · Blue · JA9746-400') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ja9746-400');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ja9746-400.png','Nike Ja 4 ''Heat Check'' EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9746-400-1','38','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9746-400-2','39','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9746-400-3','40','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9746-400-4','41','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9746-400-5','42','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9746-400-6','43','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9746-400-7','44','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Ja 4 ''Deep Water'' EP','nike-ja9741-400','Nike · Blue · JA9741-400') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ja9741-400');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ja9741-400.png','Nike Ja 4 ''Deep Water'' EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9741-400-1','38','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9741-400-2','39','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9741-400-3','40','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9741-400-4','41','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9741-400-5','42','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9741-400-6','43','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ja9741-400-7','44','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Ja 4 EP','nike-im4136-001','Nike · Black · IM4136-001') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-im4136-001');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-im4136-001.png','Nike Ja 4 EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4136-001-1','38','DEFAULT',3669000,3669000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4136-001-2','39','DEFAULT',3669000,3669000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4136-001-3','40','DEFAULT',3669000,3669000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4136-001-4','41','DEFAULT',3669000,3669000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4136-001-5','42','DEFAULT',3669000,3669000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4136-001-6','43','DEFAULT',3669000,3669000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4136-001-7','44','DEFAULT',3669000,3669000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Sabrina 4 EP','nike-ii0403-101','Nike · White · II0403-101') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ii0403-101');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ii0403-101.png','Nike Sabrina 4 EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ii0403-101-1','38','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ii0403-101-2','39','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ii0403-101-3','40','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ii0403-101-4','41','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ii0403-101-5','42','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ii0403-101-6','43','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ii0403-101-7','44','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Kobe III Low Protro','nike-iv7127-300','Nike · Green · IV7127-300') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-iv7127-300');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-iv7127-300.png','Nike Kobe III Low Protro',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iv7127-300-1','38','DEFAULT',5279000,5279000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iv7127-300-2','39','DEFAULT',5279000,5279000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iv7127-300-3','40','DEFAULT',5279000,5279000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iv7127-300-4','41','DEFAULT',5279000,5279000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iv7127-300-5','42','DEFAULT',5279000,5279000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iv7127-300-6','43','DEFAULT',5279000,5279000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iv7127-300-7','44','DEFAULT',5279000,5279000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike G.T. Future ''Unseen Hours'' EP','nike-ix5230-700','Nike · Brown · IX5230-700') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ix5230-700');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ix5230-700.png','Nike G.T. Future ''Unseen Hours'' EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5230-700-1','38','DEFAULT',5589000,5589000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5230-700-2','39','DEFAULT',5589000,5589000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5230-700-3','40','DEFAULT',5589000,5589000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5230-700-4','41','DEFAULT',5589000,5589000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5230-700-5','42','DEFAULT',5589000,5589000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5230-700-6','43','DEFAULT',5589000,5589000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5230-700-7','44','DEFAULT',5589000,5589000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Twelve Time EP','nike-im4162-600','Nike · Red · IM4162-600') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-im4162-600');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-im4162-600.png','Nike Twelve Time EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4162-600-1','38','DEFAULT',2499000,2499000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4162-600-2','39','DEFAULT',2499000,2499000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4162-600-3','40','DEFAULT',2499000,2499000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4162-600-4','41','DEFAULT',2499000,2499000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4162-600-5','42','DEFAULT',2499000,2499000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4162-600-6','43','DEFAULT',2499000,2499000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im4162-600-7','44','DEFAULT',2499000,2499000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Precision 8 Low','nike-ih1104-300','Nike · Green · IH1104-300') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ih1104-300');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ih1104-300.png','Nike Precision 8 Low',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ih1104-300-1','38','DEFAULT',2119000,2119000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ih1104-300-2','39','DEFAULT',2119000,2119000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ih1104-300-3','40','DEFAULT',2119000,2119000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ih1104-300-4','41','DEFAULT',2119000,2119000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ih1104-300-5','42','DEFAULT',2119000,2119000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ih1104-300-6','43','DEFAULT',2119000,2119000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ih1104-300-7','44','DEFAULT',2119000,2119000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike A''Two "Dawn Staley" EP','nike-ix1924-100','Nike · White · IX1924-100') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ix1924-100');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ix1924-100.png','Nike A''Two "Dawn Staley" EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix1924-100-1','38','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix1924-100-2','39','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix1924-100-3','40','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix1924-100-4','41','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix1924-100-5','42','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix1924-100-6','43','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix1924-100-7','44','DEFAULT',3829000,3829000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike S.T. Charge ''Halloween'' EP','nike-iz2607-200','Nike · Brown · IZ2607-200') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-iz2607-200');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-iz2607-200.png','Nike S.T. Charge ''Halloween'' EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iz2607-200-1','38','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iz2607-200-2','39','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iz2607-200-3','40','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iz2607-200-4','41','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iz2607-200-5','42','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iz2607-200-6','43','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-iz2607-200-7','44','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Ja 4 ''Zombie'' EP','nike-io7936-300','Nike · Green · IO7936-300') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-io7936-300');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-io7936-300.png','Nike Ja 4 ''Zombie'' EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-io7936-300-1','38','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-io7936-300-2','39','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-io7936-300-3','40','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-io7936-300-4','41','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-io7936-300-5','42','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-io7936-300-6','43','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-io7936-300-7','44','DEFAULT',3959000,3959000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Giannis Immortality 5 EP','nike-im5131-006','Nike · Grey · IM5131-006') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-im5131-006');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-im5131-006.png','Nike Giannis Immortality 5 EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im5131-006-1','38','DEFAULT',2449000,2449000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im5131-006-2','39','DEFAULT',2449000,2449000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im5131-006-3','40','DEFAULT',2449000,2449000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im5131-006-4','41','DEFAULT',2449000,2449000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im5131-006-5','42','DEFAULT',2449000,2449000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im5131-006-6','43','DEFAULT',2449000,2449000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-im5131-006-7','44','DEFAULT',2449000,2449000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike LeBron Witness X EP','nike-ix5287-001','Nike · Grey · IX5287-001') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ix5287-001');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ix5287-001.png','Nike LeBron Witness X EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5287-001-1','38','DEFAULT',3239000,3239000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5287-001-2','39','DEFAULT',3239000,3239000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5287-001-3','40','DEFAULT',3239000,3239000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5287-001-4','41','DEFAULT',3239000,3239000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5287-001-5','42','DEFAULT',3239000,3239000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5287-001-6','43','DEFAULT',3239000,3239000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix5287-001-7','44','DEFAULT',3239000,3239000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Sabrina 4 "Halloween" EP','nike-ix7057-001','Nike · Black · IX7057-001') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='nike-ix7057-001');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-nike-ix7057-001.png','Nike Sabrina 4 "Halloween" EP',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix7057-001-1','38','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix7057-001-2','39','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix7057-001-3','40','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix7057-001-4','41','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix7057-001-5','42','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix7057-001-6','43','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-nike-ix7057-001-7','44','DEFAULT',4109000,4109000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Under Armour');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Under Armour Lockdown 7 Mid Top','under-armour-3028512-001','Under Armour · ĐEN · 3028512-001') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='under-armour-3028512-001');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-ua-3028512-001.jpg','Under Armour Lockdown 7 Mid Top',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-1','US 7/8.5','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-2','US 7.5/9','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-3','US 8/9.5','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-4','US 8.5/10','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-5','US 9/10.5','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-6','US 9.5/11','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-7','US 11/12.5','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-8','US 11.5/13','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-9','US 10/11.5','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-3028512-001-10','US 10.5/12','DEFAULT',1000000,1999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='basketball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Under Armour');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Under Armour Curry 3Z 25','under-armour-6000749-100','Under Armour · TRẮNG · 6000749-100') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='under-armour-6000749-100');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/basketball-ua-6000749-100.jpg','Under Armour Curry 3Z 25',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-1','US 7/8.5','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-2','US 7.5/9','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-3','US 8/9.5','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-4','US 8.5/10','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-5','US 9/10.5','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-6','US 9.5/11','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-7','US 10/11.5','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-8','US 10.5/12','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-9','US 11/12.5','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-under-armour-6000749-100-10','US 11.5/13','DEFAULT',1500000,2999000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Mercurial Vapor 16 Academy','football-nike-mercurial-vapor-16','Giày bóng đá Nike Mercurial Vapor 16 Academy · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-nike-mercurial-vapor-16');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-nike-vapor-16.png','Nike Mercurial Vapor 16 Academy',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-vapor-16-1','39','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-vapor-16-2','40','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-vapor-16-3','41','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-vapor-16-4','42','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-vapor-16-5','43','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-vapor-16-6','44','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Mercurial Superfly 10 Academy','football-nike-mercurial-superfly-10','Giày bóng đá cổ cao Nike Mercurial Superfly 10 Academy · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-nike-mercurial-superfly-10');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-nike-mercurial-superfly-10-white.jpg','Nike Mercurial Superfly 10 Academy',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-superfly-10-1','39','DEFAULT',2590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-superfly-10-2','40','DEFAULT',2590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-superfly-10-3','41','DEFAULT',2590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-superfly-10-4','42','DEFAULT',2590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-superfly-10-5','43','DEFAULT',2590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-mercurial-superfly-10-6','44','DEFAULT',2590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Phantom GX 2 Academy','football-nike-phantom-gx-2','Giày bóng đá Nike Phantom GX 2 Academy · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-nike-phantom-gx-2');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-nike-phantom-gx-2-white.jpg','Nike Phantom GX 2 Academy',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-phantom-gx-2-1','39','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-phantom-gx-2-2','40','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-phantom-gx-2-3','41','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-phantom-gx-2-4','42','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-phantom-gx-2-5','43','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-phantom-gx-2-6','44','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Nike');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Nike Tiempo Legend 10 Academy','football-nike-tiempo-legend-10','Giày bóng đá Nike Tiempo Legend 10 Academy · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-nike-tiempo-legend-10');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-nike-tiempo-legend-10.jpg','Nike Tiempo Legend 10 Academy',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-tiempo-legend-10-1','39','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-tiempo-legend-10-2','40','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-tiempo-legend-10-3','41','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-tiempo-legend-10-4','42','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-tiempo-legend-10-5','43','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-nike-tiempo-legend-10-6','44','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas F50 League','football-adidas-f50-league','Giày bóng đá adidas F50 League · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-adidas-f50-league');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-adidas-f50-league.jpg','adidas F50 League',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-league-1','39','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-league-2','40','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-league-3','41','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-league-4','42','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-league-5','43','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-league-6','44','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas F50 Club','football-adidas-f50-club','Giày bóng đá adidas F50 Club · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-adidas-f50-club');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-adidas-f50-club-white.jpg','adidas F50 Club',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-club-1','39','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-club-2','40','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-club-3','41','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-club-4','42','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-club-5','43','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-f50-club-6','44','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Predator League','football-adidas-predator-league','Giày bóng đá adidas Predator League · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-adidas-predator-league');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-adidas-predator-league-white.jpg','adidas Predator League',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-predator-league-1','39','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-predator-league-2','40','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-predator-league-3','41','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-predator-league-4','42','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-predator-league-5','43','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-predator-league-6','44','DEFAULT',2290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Copa Pure 3 League','football-adidas-copa-pure-3','Giày bóng đá adidas Copa Pure 3 League · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-adidas-copa-pure-3');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-adidas-copa-pure-3.jpg','adidas Copa Pure 3 League',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-copa-pure-3-1','39','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-copa-pure-3-2','40','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-copa-pure-3-3','41','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-copa-pure-3-4','42','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-copa-pure-3-5','43','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-adidas-copa-pure-3-6','44','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='PUMA');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'PUMA Future 8 Play','football-puma-future-8-play','Giày bóng đá PUMA Future 8 Play · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-puma-future-8-play');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-puma-future-8-play-white.png','PUMA Future 8 Play',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-play-1','39','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-play-2','40','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-play-3','41','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-play-4','42','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-play-5','43','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-play-6','44','DEFAULT',1490000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='PUMA');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'PUMA Ultra 6 Match','football-puma-ultra-6-match','Giày bóng đá PUMA Ultra 6 Match · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-puma-ultra-6-match');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-puma-ultra-6-match.jpg','PUMA Ultra 6 Match',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-ultra-6-match-1','39','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-ultra-6-match-2','40','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-ultra-6-match-3','41','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-ultra-6-match-4','42','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-ultra-6-match-5','43','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-ultra-6-match-6','44','DEFAULT',1990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='PUMA');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'PUMA King 20 Play','football-puma-king-20-play','Giày bóng đá PUMA King 20 Play · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-puma-king-20-play');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-puma-king-20-play-white.jpg','PUMA King 20 Play',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-king-20-play-1','39','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-king-20-play-2','40','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-king-20-play-3','41','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-king-20-play-4','42','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-king-20-play-5','43','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-king-20-play-6','44','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='PUMA');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'PUMA Future 8 Match','football-puma-future-8-match','Giày bóng đá PUMA Future 8 Match · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-puma-future-8-match');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-puma-future-8-match-white.webp','PUMA Future 8 Match',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-match-1','39','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-match-2','40','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-match-3','41','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-match-4','42','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-match-5','43','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-puma-future-8-match-6','44','DEFAULT',2190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Mizuno');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Mizuno Monarcida Neo III Select','football-mizuno-monarcida-neo-3','Giày bóng đá Mizuno Monarcida Neo III Select · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-mizuno-monarcida-neo-3');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-mizuno-monarcida-neo-3-white.jpg','Mizuno Monarcida Neo III Select',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-1','39','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-2','40','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-3','41','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-4','42','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-5','43','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-6','44','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Mizuno');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Mizuno Morelia Neo IV Club','football-mizuno-morelia-neo-4','Giày bóng đá Mizuno Morelia Neo IV Club · Ảnh tham khảo dòng Morelia Neo IV.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-mizuno-morelia-neo-4');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-mizuno-morelia-neo-4-white.jpg','Mizuno Morelia Neo IV Club',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-morelia-neo-4-1','39','DEFAULT',1890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-morelia-neo-4-2','40','DEFAULT',1890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-morelia-neo-4-3','41','DEFAULT',1890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-morelia-neo-4-4','42','DEFAULT',1890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-morelia-neo-4-5','43','DEFAULT',1890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-morelia-neo-4-6','44','DEFAULT',1890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Mizuno');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Mizuno Alpha Club','football-mizuno-alpha-club','Giày bóng đá Mizuno Alpha Club · Ảnh sản phẩm tham khảo.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-mizuno-alpha-club');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-mizuno-alpha-club-white.jpg','Mizuno Alpha Club',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-alpha-club-1','39','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-alpha-club-2','40','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-alpha-club-3','41','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-alpha-club-4','42','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-alpha-club-5','43','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-alpha-club-6','44','DEFAULT',1590000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Mizuno');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Mizuno Monarcida Neo III Pro','football-mizuno-monarcida-neo-3-pro','Giày bóng đá Mizuno Monarcida Neo III Pro · Ảnh tham khảo dòng Monarcida Neo III.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='football-mizuno-monarcida-neo-3-pro');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-mizuno-monarcida-neo-3-pro-white.jpg','Mizuno Monarcida Neo III Pro',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-pro-1','39','DEFAULT',2390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-pro-2','40','DEFAULT',2390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-pro-3','41','DEFAULT',2390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-pro-4','42','DEFAULT',2390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-pro-5','43','DEFAULT',2390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-football-mizuno-monarcida-neo-3-pro-6','44','DEFAULT',2390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF MT 3 White/Nova Orange (cổ cao)','volleyball-asics-4661','Unisex · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4661');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-01.jpg','Asics Sky Elite FF MT 3 White/Nova Orange (cổ cao)',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4661-1','38','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4661-2','39','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4661-3','40','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4661-4','41','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4661-5','42','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4661-6','43','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4661-7','44','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF MT 3 White/Watershed Rose (cổ cao)','volleyball-asics-4833','Nữ · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4833');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-02.jpg','Asics Sky Elite FF MT 3 White/Watershed Rose (cổ cao)',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4833-1','38','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4833-2','39','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4833-3','40','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4833-4','41','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4833-5','42','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4833-6','43','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4833-7','44','DEFAULT',1150000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF 3 White','volleyball-asics-4443','Unisex · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4443');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-03.jpg','Asics Sky Elite FF 3 White',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4443-1','38','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4443-2','39','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4443-3','40','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4443-4','41','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4443-5','42','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4443-6','43','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4443-7','44','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF 3 White/ Mako Blue','volleyball-asics-1970','Unisex · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-1970');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-04.jpg','Asics Sky Elite FF 3 White/ Mako Blue',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1970-1','38','DEFAULT',1300000,1550000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1970-2','39','DEFAULT',1300000,1550000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1970-3','40','DEFAULT',1300000,1550000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1970-4','41','DEFAULT',1300000,1550000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1970-5','42','DEFAULT',1300000,1550000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1970-6','43','DEFAULT',1300000,1550000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1970-7','44','DEFAULT',1300000,1550000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF 3 Dolphin Grey','volleyball-asics-4440','Unisex · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4440');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-05.jpg','Asics Sky Elite FF 3 Dolphin Grey',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4440-1','38','DEFAULT',1500000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4440-2','39','DEFAULT',1500000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4440-3','40','DEFAULT',1500000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4440-4','41','DEFAULT',1500000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4440-5','42','DEFAULT',1500000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4440-6','43','DEFAULT',1500000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4440-7','44','DEFAULT',1500000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF 3 White/Nova Orange','volleyball-asics-4932','Nam · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4932');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-06.jpg','Asics Sky Elite FF 3 White/Nova Orange',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4932-1','38','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4932-2','39','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4932-3','40','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4932-4','41','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4932-5','42','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4932-6','43','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4932-7','44','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF MT 3 White (cổ cao)','volleyball-asics-4914','Unisex · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4914');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-07.jpg','Asics Sky Elite FF MT 3 White (cổ cao)',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4914-1','38','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4914-2','39','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4914-3','40','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4914-4','41','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4914-5','42','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4914-6','43','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4914-7','44','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Sky Elite FF MT 3 Dolphin Grey (cổ cao)','volleyball-asics-4793','Unisex · ASICS Sky Elite') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4793');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-08.jpg','Asics Sky Elite FF MT 3 Dolphin Grey (cổ cao)',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4793-1','38','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4793-2','39','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4793-3','40','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4793-4','41','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4793-5','42','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4793-6','43','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4793-7','44','DEFAULT',1550000,1900000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise 2 Pink Purple','volleyball-asics-1993','Nữ · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-1993');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-09.jpg','Asics Metarise 2 Pink Purple',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1993-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1993-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1993-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1993-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1993-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1993-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1993-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise 2 White/ Mako Blue Colorway','volleyball-asics-1992','Nam · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-1992');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-10.jpg','Asics Metarise 2 White/ Mako Blue Colorway',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1992-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1992-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1992-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1992-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1992-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1992-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1992-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise 2 Tokyo Blue White','volleyball-asics-4968','Nam · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4968');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-11.jpg','Asics Metarise 2 Tokyo Blue White',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4968-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4968-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4968-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4968-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4968-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4968-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4968-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise 2 Paris Black Yellow','volleyball-asics-4967','Nam · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4967');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-12.jpg','Asics Metarise 2 Paris Black Yellow',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4967-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4967-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4967-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4967-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4967-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4967-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4967-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise 2 Paris Safety Yellow','volleyball-asics-4649','Unisex · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4649');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-13.jpg','Asics Metarise 2 Paris Safety Yellow',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4649-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4649-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4649-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4649-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4649-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4649-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4649-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise 2 White Indigo Fog','volleyball-asics-4648','Unisex · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-4648');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-14.jpg','Asics Metarise 2 White Indigo Fog',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4648-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4648-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4648-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4648-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4648-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4648-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-4648-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise Blue Green Glow','volleyball-asics-3152','Nam · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-3152');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-15.jpg','Asics Metarise Blue Green Glow',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-3152-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-3152-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-3152-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-3152-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-3152-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-3152-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-3152-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-shoes');
SET @brand=(SELECT brand_id FROM Brands WHERE name='ASICS');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Asics Metarise White Deep Ocean','volleyball-asics-1829','Nam · ASICS Metarise') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='volleyball-asics-1829');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-white-16.jpg','Asics Metarise White Deep Ocean',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1829-1','38','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1829-2','39','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1829-3','40','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1829-4','41','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1829-5','42','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1829-6','43','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-volleyball-asics-1829-7','44','DEFAULT',1600000,2100000,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 99 PRO','badminton-racket-01','Vợt cầu lông Yonex ASTROX 99 PRO. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-01');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-01.png','Yonex ASTROX 99 PRO',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-01-1','4U / G5','DEFAULT',640000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-01-2','3U / G5','DEFAULT',640000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 99 TOUR','badminton-racket-02','Vợt cầu lông Yonex ASTROX 99 TOUR. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-02');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-02.png','Yonex ASTROX 99 TOUR',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-02-1','4U / G5','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-02-2','3U / G5','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 99 GAME','badminton-racket-03','Vợt cầu lông Yonex ASTROX 99 GAME. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-03');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-03.png','Yonex ASTROX 99 GAME',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-03-1','4U / G5','DEFAULT',940000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-03-2','3U / G5','DEFAULT',940000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 99 PLAY','badminton-racket-04','Vợt cầu lông Yonex ASTROX 99 PLAY. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-04');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-04.png','Yonex ASTROX 99 PLAY',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-04-1','4U / G5','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-04-2','3U / G5','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 100ZZ','badminton-racket-05','Vợt cầu lông Yonex ASTROX 100ZZ. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-05');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-05.png','Yonex ASTROX 100ZZ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-05-1','4U / G5','DEFAULT',1240000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-05-2','3U / G5','DEFAULT',1240000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 100 TOUR','badminton-racket-06','Vợt cầu lông Yonex ASTROX 100 TOUR. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-06');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-06.png','Yonex ASTROX 100 TOUR',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-06-1','4U / G5','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-06-2','3U / G5','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 100 GAME','badminton-racket-07','Vợt cầu lông Yonex ASTROX 100 GAME. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-07');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-07.png','Yonex ASTROX 100 GAME',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-07-1','4U / G5','DEFAULT',1540000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-07-2','3U / G5','DEFAULT',1540000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex ASTROX 100VA ZZ','badminton-racket-08','Vợt cầu lông Yonex ASTROX 100VA ZZ. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-racket-08');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-racket-08.png','Yonex ASTROX 100VA ZZ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-08-1','4U / G5','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-racket-08-2','3U / G5','DEFAULT',1690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex POWER CUSHION STRIDER RAY','badminton-shoe-01','Giày cầu lông Yonex POWER CUSHION STRIDER RAY. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-01');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-01.jpg','Yonex POWER CUSHION STRIDER RAY',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-01-1','39','DEFAULT',690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-01-2','40','DEFAULT',690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-01-3','41','DEFAULT',690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-01-4','42','DEFAULT',690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-01-5','43','DEFAULT',690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-01-6','44','DEFAULT',690000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex POWER CUSHION STRIDER RAY WIDE','badminton-shoe-02','Giày cầu lông Yonex POWER CUSHION STRIDER RAY WIDE. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-02');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-02.jpg','Yonex POWER CUSHION STRIDER RAY WIDE',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-02-1','39','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-02-2','40','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-02-3','41','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-02-4','42','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-02-5','43','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-02-6','44','DEFAULT',790000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex POWER CUSHION CASCADE DRIVE','badminton-shoe-03','Giày cầu lông Yonex POWER CUSHION CASCADE DRIVE. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-03');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-03.jpg','Yonex POWER CUSHION CASCADE DRIVE',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-03-1','39','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-03-2','40','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-03-3','41','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-03-4','42','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-03-5','43','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-03-6','44','DEFAULT',890000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex POWER CUSHION CASCADE ACCEL','badminton-shoe-04','Giày cầu lông Yonex POWER CUSHION CASCADE ACCEL. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-04');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-04.jpg','Yonex POWER CUSHION CASCADE ACCEL',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-04-1','39','DEFAULT',990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-04-2','40','DEFAULT',990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-04-3','41','DEFAULT',990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-04-4','42','DEFAULT',990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-04-5','43','DEFAULT',990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-04-6','44','DEFAULT',990000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex POWER CUSHION CASCADE ACCEL WIDE','badminton-shoe-05','Giày cầu lông Yonex POWER CUSHION CASCADE ACCEL WIDE. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-05');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-05.jpg','Yonex POWER CUSHION CASCADE ACCEL WIDE',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-05-1','39','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-05-2','40','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-05-3','41','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-05-4','42','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-05-5','43','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-05-6','44','DEFAULT',1090000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex SUBAXIA GT MEN','badminton-shoe-06','Giày cầu lông Yonex SUBAXIA GT MEN. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-06');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-06.jpg','Yonex SUBAXIA GT MEN',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-06-1','39','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-06-2','40','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-06-3','41','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-06-4','42','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-06-5','43','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-06-6','44','DEFAULT',1190000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex SUBAXIA GT WOMEN','badminton-shoe-07','Giày cầu lông Yonex SUBAXIA GT WOMEN. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-07');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-07.jpg','Yonex SUBAXIA GT WOMEN',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-07-1','39','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-07-2','40','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-07-3','41','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-07-4','42','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-07-5','43','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-07-6','44','DEFAULT',1290000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='badminton');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Yonex');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Yonex SUBAXIA GT WIDE','badminton-shoe-08','Giày cầu lông Yonex SUBAXIA GT WIDE. Giá tham khảo minh họa cho dự án.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='badminton-shoe-08');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/badminton-shoe-08.jpg','Yonex SUBAXIA GT WIDE',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-08-1','39','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-08-2','40','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-08-3','41','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-08-4','42','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-08-5','43','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-badminton-shoe-08-6','44','DEFAULT',1390000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Quần Short Adizero Pro Có Túi','adidas-kv7627','Nữ · Hồng · KV7627') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-kv7627');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-01.jpg','adidas Quần Short Adizero Pro Có Túi',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kv7627-1','XS','DEFAULT',1800000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kv7627-2','S','DEFAULT',1800000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kv7627-3','M','DEFAULT',1800000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kv7627-4','L','DEFAULT',1800000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kv7627-5','XL','DEFAULT',1800000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kv7627-6','2XL','DEFAULT',1800000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Thun adi365 Running Essentials','adidas-kb5959','Nam · Tech Indigo · KB5959') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-kb5959');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-02.jpg','adidas Áo Thun adi365 Running Essentials',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kb5959-1','XS','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kb5959-2','S','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kb5959-3','M','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kb5959-4','L','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kb5959-5','XL','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kb5959-6','2XL','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Quần Short adi365 FORMOTION','adidas-jz7706','Nam · Tech Indigo · JZ7706') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-jz7706');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-03.jpg','adidas Quần Short adi365 FORMOTION',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7706-1','XS','DEFAULT',1200000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7706-2','S','DEFAULT',1200000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7706-3','M','DEFAULT',1200000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7706-4','L','DEFAULT',1200000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7706-5','XL','DEFAULT',1200000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7706-6','2XL','DEFAULT',1200000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Quần Short Chạy Bộ adi365 Essentials','adidas-jz7767','Nam · Tech Indigo · JZ7767') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-jz7767');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-04.jpg','adidas Quần Short Chạy Bộ adi365 Essentials',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7767-1','XS','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7767-2','S','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7767-3','M','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7767-4','L','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7767-5','XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7767-6','2XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Thun adi365 Climacool','adidas-jz7692','Nam · Tech Indigo · JZ7692') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-jz7692');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-05.jpg','adidas Áo Thun adi365 Climacool',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7692-1','XS','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7692-2','S','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7692-3','M','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7692-4','L','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7692-5','XL','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7692-6','2XL','DEFAULT',950000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Thun adi365 Running Essentials','adidas-ka0226','Nữ · Trắng · KA0226') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-ka0226');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-06.jpg','adidas Áo Thun adi365 Running Essentials',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0226-1','XS','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0226-2','S','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0226-3','M','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0226-4','L','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0226-5','XL','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0226-6','2XL','DEFAULT',750000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Khoác adi365 Running Essentials','adidas-jz7782','Nam · Đen · JZ7782') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-jz7782');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-07.jpg','adidas Áo Khoác adi365 Running Essentials',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7782-1','XS','DEFAULT',1900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7782-2','S','DEFAULT',1900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7782-3','M','DEFAULT',1900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7782-4','L','DEFAULT',1900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7782-5','XL','DEFAULT',1900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7782-6','2XL','DEFAULT',1900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Khoác adi365 FORMOTION','adidas-ks3261','Nam · Onix / Reflective Silver · KS3261') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-ks3261');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-08.jpg','adidas Áo Khoác adi365 FORMOTION',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ks3261-1','XS','DEFAULT',2500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ks3261-2','S','DEFAULT',2500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ks3261-3','M','DEFAULT',2500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ks3261-4','L','DEFAULT',2500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ks3261-5','XL','DEFAULT',2500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ks3261-6','2XL','DEFAULT',2500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Tank Top Chạy Bộ adi365 CLIMACOOL','adidas-jz6544','Nam · Đen · JZ6544') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-jz6544');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-09.jpg','adidas Áo Tank Top Chạy Bộ adi365 CLIMACOOL',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz6544-1','XS','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz6544-2','S','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz6544-3','M','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz6544-4','L','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz6544-5','XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz6544-6','2XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Quần Legging Ngắn Adizero','adidas-ka0149','Nữ · Đen · KA0149') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-ka0149');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-10.jpg','adidas Quần Legging Ngắn Adizero',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0149-1','XS','DEFAULT',1600000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0149-2','S','DEFAULT',1600000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0149-3','M','DEFAULT',1600000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0149-4','L','DEFAULT',1600000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0149-5','XL','DEFAULT',1600000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ka0149-6','2XL','DEFAULT',1600000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Dài Tay adi365 Running Essentials','adidas-ke8420','Nam · Medium Grey Heather · KE8420') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-ke8420');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-11.jpg','adidas Áo Dài Tay adi365 Running Essentials',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ke8420-1','XS','DEFAULT',1000000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ke8420-2','S','DEFAULT',1000000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ke8420-3','M','DEFAULT',1000000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ke8420-4','L','DEFAULT',1000000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ke8420-5','XL','DEFAULT',1000000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-ke8420-6','2XL','DEFAULT',1000000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Quần Short adi365 Running Essentials 2trong1','adidas-jz7774','Nam · Tech Indigo · JZ7774') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-jz7774');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-12.jpg','adidas Quần Short adi365 Running Essentials 2trong1',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7774-1','XS','DEFAULT',1100000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7774-2','S','DEFAULT',1100000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7774-3','M','DEFAULT',1100000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7774-4','L','DEFAULT',1100000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7774-5','XL','DEFAULT',1100000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7774-6','2XL','DEFAULT',1100000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Thun adi365 Climacool','adidas-hz9568','Nam · Onix · HZ9568') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-hz9568');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-13.jpg','adidas Áo Thun adi365 Climacool',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-hz9568-1','XS','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-hz9568-2','S','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-hz9568-3','M','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-hz9568-4','L','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-hz9568-5','XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-hz9568-6','2XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Quần Short 2 Trong 1 adi365 FORMOTION','adidas-jz7711','Nam · Đen · JZ7711') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-jz7711');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-14.jpg','adidas Quần Short 2 Trong 1 adi365 FORMOTION',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7711-1','XS','DEFAULT',1400000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7711-2','S','DEFAULT',1400000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7711-3','M','DEFAULT',1400000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7711-4','L','DEFAULT',1400000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7711-5','XL','DEFAULT',1400000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-jz7711-6','2XL','DEFAULT',1400000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Áo Thun Terrex Xperior CLIMACOOL+','adidas-kd4848','Nam · Trắng · KD4848') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-kd4848');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-15.jpg','adidas Áo Thun Terrex Xperior CLIMACOOL+',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kd4848-1','XS','DEFAULT',1500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kd4848-2','S','DEFAULT',1500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kd4848-3','M','DEFAULT',1500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kd4848-4','L','DEFAULT',1500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kd4848-5','XL','DEFAULT',1500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kd4848-6','2XL','DEFAULT',1500000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='running-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Adidas');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'adidas Quần Short adi365 Running Essentials','adidas-kg3234','Nữ · Dual Magenta · KG3234') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='adidas-kg3234');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/running-apparel-white-16.jpg','adidas Quần Short adi365 Running Essentials',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kg3234-1','XS','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kg3234-2','S','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kg3234-3','M','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kg3234-4','L','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kg3234-5','XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-adidas-kg3234-6','2XL','DEFAULT',900000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ bóng chuyền Kamito Outside Nam - Đỏ','bo-bong-chuyen-kamito-outside-nam','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu đỏ. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-outside-nam');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-01.jpg','Bộ bóng chuyền Kamito Outside Nam - Đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-1','M','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-2','L','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-3','XL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-4','XXL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ bóng chuyền Kamito Outside nữ - Đen','bo-bong-chuyen-kamito-outside-nu','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu đen. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-outside-nu');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-02.jpg','Bộ bóng chuyền Kamito Outside nữ - Đen',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-1','S','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-2','M','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-3','L','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-4','XL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Chuyền Kamito Softon Libero V2 Nam - Xanh bích','bo-bong-chuyen-kamito-softon-libero-v2-nam','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu xanh bích. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-softon-libero-v2-nam');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-03.jpg','Bộ Bóng Chuyền Kamito Softon Libero V2 Nam - Xanh bích',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-1','M','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-2','L','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-3','XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-4','XXL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-5','3XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Chuyền Kamito Softon Libero V2 Nữ - Trắng','bo-bong-chuyen-kamito-softon-libero-v2-nu','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu trắng. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-softon-libero-v2-nu');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-04.jpg','Bộ Bóng Chuyền Kamito Softon Libero V2 Nữ - Trắng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-1','S','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-2','M','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-3','L','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-4','XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-5','XXL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ bóng chuyền Kamito Outside Nam - Đen','bo-bong-chuyen-kamito-outside-nam-den','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu đen. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-outside-nam-den');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-05.jpg','Bộ bóng chuyền Kamito Outside Nam - Đen',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-den-1','M','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-den-2','L','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-den-3','XL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-den-4','XXL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ bóng chuyền Kamito Outside Nam - Trắng','bo-bong-chuyen-kamito-outside-nam-trang','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu trắng. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-outside-nam-trang');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-06.jpg','Bộ bóng chuyền Kamito Outside Nam - Trắng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-trang-1','M','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-trang-2','L','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-trang-3','XL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nam-trang-4','XXL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ bóng chuyền Kamito Outside nữ - Đỏ','bo-bong-chuyen-kamito-outside-nu-do','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu đỏ. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-outside-nu-do');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-07.jpg','Bộ bóng chuyền Kamito Outside nữ - Đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-do-1','S','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-do-2','M','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-do-3','L','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-do-4','XL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ bóng chuyền Kamito Outside nữ - Trắng','bo-bong-chuyen-kamito-outside-nu-trang','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu trắng. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-outside-nu-trang');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-08.jpg','Bộ bóng chuyền Kamito Outside nữ - Trắng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-trang-1','S','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-trang-2','M','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-trang-3','L','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-outside-nu-trang-4','XL','DEFAULT',323100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Chuyền Kamito Softon Libero V2 Nam - Đỏ','bo-bong-chuyen-kamito-softon-libero-v2-nam-do','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu đỏ. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-softon-libero-v2-nam-do');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-09.jpg','Bộ Bóng Chuyền Kamito Softon Libero V2 Nam - Đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-do-1','M','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-do-2','L','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-do-3','XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-do-4','XXL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-do-5','3XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Chuyền Kamito Softon Libero V2 Nam - Trắng','bo-bong-chuyen-kamito-softon-libero-v2-nam-trang','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu trắng. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-softon-libero-v2-nam-trang');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-10.jpg','Bộ Bóng Chuyền Kamito Softon Libero V2 Nam - Trắng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-trang-1','M','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-trang-2','L','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-trang-3','XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-trang-4','XXL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nam-trang-5','3XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Chuyền Kamito Softon Libero V2 Nữ - Đỏ','bo-bong-chuyen-kamito-softon-libero-v2-nu-do','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu đỏ. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-softon-libero-v2-nu-do');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-11.jpg','Bộ Bóng Chuyền Kamito Softon Libero V2 Nữ - Đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-do-1','S','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-do-2','M','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-do-3','L','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-do-4','XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-do-5','XXL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Chuyền Kamito Softon Libero V2 Nữ - Xanh bích','bo-bong-chuyen-kamito-softon-libero-v2-nu-xanh-bich','Quần áo bóng chuyền Kamito. Bộ gồm áo và quần short, màu xanh bích. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-chuyen-kamito-softon-libero-v2-nu-xanh-bich');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-12.jpg','Bộ Bóng Chuyền Kamito Softon Libero V2 Nữ - Xanh bích',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-xanh-bich-1','S','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-xanh-bich-2','M','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-xanh-bich-3','L','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-xanh-bich-4','XL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-chuyen-kamito-softon-libero-v2-nu-xanh-bich-5','XXL','DEFAULT',169000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Quần Bóng Chuyền Nữ Kamito Setter - Đen đỏ','quan-bong-chuyen-kamito-setter-nu-den-do','Quần short bóng chuyền nữ Kamito Setter, màu đen đỏ. Phù hợp cho tập luyện và thi đấu bóng chuyền.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='quan-bong-chuyen-kamito-setter-nu-den-do');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-13.jpg','Quần Bóng Chuyền Nữ Kamito Setter - Đen đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-do-1','S','DEFAULT',161100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-do-2','M','DEFAULT',161100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-do-3','L','DEFAULT',161100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-do-4','XL','DEFAULT',161100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-do-5','XXL','DEFAULT',161100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Quần Bóng Chuyền Nữ Kamito Setter - Đen vàng','quan-bong-chuyen-kamito-setter-nu-den-vang','Quần short bóng chuyền nữ Kamito Setter, màu đen vàng. Phù hợp cho tập luyện và thi đấu bóng chuyền.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='quan-bong-chuyen-kamito-setter-nu-den-vang');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-14.jpg','Quần Bóng Chuyền Nữ Kamito Setter - Đen vàng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-vang-1','S','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-vang-2','M','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-vang-3','L','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-vang-4','XL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-den-vang-5','XXL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='volleyball-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Quần Bóng Chuyền Nữ Kamito Setter - Navy - hồng','quan-bong-chuyen-kamito-setter-nu-navy-hong','Quần short bóng chuyền nữ Kamito Setter, màu navy - hồng. Phù hợp cho tập luyện và thi đấu bóng chuyền.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='quan-bong-chuyen-kamito-setter-nu-navy-hong');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/volleyball-clothing-15.jpg','Quần Bóng Chuyền Nữ Kamito Setter - Navy - hồng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-navy-hong-1','S','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-navy-hong-2','M','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-navy-hong-3','L','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-navy-hong-4','XL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-quan-bong-chuyen-kamito-setter-nu-navy-hong-5','XXL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Striker 01 - Navy','bo-bong-da-kamito-striker-01','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu navy. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-striker-01');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-01.jpg','Bộ Bóng Đá Kamito Striker 01 - Navy',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-1','S','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-2','M','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-3','L','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-4','XL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-5','XXL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Festival 02 - Cam','bo-bong-da-kamito-festival-02','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu cam. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-festival-02');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-02.jpg','Bộ Bóng Đá Kamito Festival 02 - Cam',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-1','S','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-2','M','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-3','L','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-4','XL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-5','XXL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Goal 04 - Be','bo-bong-da-kamito-goal-04','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu be. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-goal-04');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-03.jpg','Bộ Bóng Đá Kamito Goal 04 - Be',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-1','S','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-2','M','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-3','L','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-4','XL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-5','XXL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Red Legend 01 - Đỏ','bo-bong-da-kamito-red-legend-01','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu đỏ. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-red-legend-01');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-04.jpg','Bộ Bóng Đá Kamito Red Legend 01 - Đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-red-legend-01-1','S','DEFAULT',279000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-red-legend-01-2','M','DEFAULT',279000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-red-legend-01-3','L','DEFAULT',279000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-red-legend-01-4','XL','DEFAULT',279000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-red-legend-01-5','XXL','DEFAULT',279000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Striker 01 - Đỏ','bo-bong-da-kamito-striker-01-do','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu đỏ. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-striker-01-do');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-05.jpg','Bộ Bóng Đá Kamito Striker 01 - Đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-do-1','S','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-do-2','M','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-do-3','L','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-do-4','XL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-do-5','XXL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Striker 01 - Xanh lá','bo-bong-da-kamito-striker-01-xanh-la','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu xanh lá. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-striker-01-xanh-la');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-06.jpg','Bộ Bóng Đá Kamito Striker 01 - Xanh lá',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-la-1','S','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-la-2','M','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-la-3','L','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-la-4','XL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-la-5','XXL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Striker 01 - Trắng','bo-bong-da-kamito-striker-01-trang','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu trắng. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-striker-01-trang');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-07.jpg','Bộ Bóng Đá Kamito Striker 01 - Trắng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-trang-1','S','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-trang-2','M','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-trang-3','L','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-trang-4','XL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-trang-5','XXL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Striker 01 - Xanh bích','bo-bong-da-kamito-striker-01-xanh-bich','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu xanh bích. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-striker-01-xanh-bich');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-08.jpg','Bộ Bóng Đá Kamito Striker 01 - Xanh bích',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-bich-1','S','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-bich-2','M','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-bich-3','L','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-bich-4','XL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-striker-01-xanh-bich-5','XXL','DEFAULT',233100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Festival 02 - Xanh ngọc','bo-bong-da-kamito-festival-02-xanh-ngoc','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu xanh ngọc. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-festival-02-xanh-ngoc');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-09.jpg','Bộ Bóng Đá Kamito Festival 02 - Xanh ngọc',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-ngoc-1','S','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-ngoc-2','M','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-ngoc-3','L','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-ngoc-4','XL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-ngoc-5','XXL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Festival 02 - Đen','bo-bong-da-kamito-festival-02-den','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu đen. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-festival-02-den');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-10.jpg','Bộ Bóng Đá Kamito Festival 02 - Đen',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-den-1','S','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-den-2','M','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-den-3','L','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-den-4','XL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-den-5','XXL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Festival 02 - Trắng','bo-bong-da-kamito-festival-02-trang','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu trắng. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-festival-02-trang');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-11.jpg','Bộ Bóng Đá Kamito Festival 02 - Trắng',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-trang-1','S','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-trang-2','M','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-trang-3','L','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-trang-4','XL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-trang-5','XXL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Festival 02 - Xanh đen','bo-bong-da-kamito-festival-02-xanh-den','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu xanh đen. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-festival-02-xanh-den');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-12.jpg','Bộ Bóng Đá Kamito Festival 02 - Xanh đen',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-den-1','S','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-den-2','M','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-den-3','L','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-den-4','XL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-festival-02-xanh-den-5','XXL','DEFAULT',179100,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Goal 04 - Đỏ','bo-bong-da-kamito-goal-04-do','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu đỏ. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-goal-04-do');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-13.jpg','Bộ Bóng Đá Kamito Goal 04 - Đỏ',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-do-1','S','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-do-2','M','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-do-3','L','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-do-4','XL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-do-5','XXL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Goal 04 - Cam','bo-bong-da-kamito-goal-04-cam','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu cam. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-goal-04-cam');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-14.jpg','Bộ Bóng Đá Kamito Goal 04 - Cam',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-cam-1','S','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-cam-2','M','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-cam-3','L','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-cam-4','XL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-cam-5','XXL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
SET @category=(SELECT category_id FROM Categories WHERE slug='football-clothing');
SET @brand=(SELECT brand_id FROM Brands WHERE name='Kamito');
INSERT INTO Products (category_id,brand_id,name,slug,description) VALUES (@category,@brand,'Bộ Bóng Đá Kamito Goal 04 - Xanh ngọc','bo-bong-da-kamito-goal-04-xanh-ngoc','Quần áo bóng đá Kamito. Bộ gồm áo và quần short, màu xanh ngọc. Phù hợp cho tập luyện và thi đấu cùng đồng đội.') ON DUPLICATE KEY UPDATE category_id=VALUES(category_id),brand_id=VALUES(brand_id),name=VALUES(name),description=VALUES(description);
SET @product=(SELECT product_id FROM Products WHERE slug='bo-bong-da-kamito-goal-04-xanh-ngoc');
INSERT INTO Product_Images (product_id,image_url,alt_text,is_primary) VALUES (@product,'images/football-clothing-15.jpg','Bộ Bóng Đá Kamito Goal 04 - Xanh ngọc',1) ON DUPLICATE KEY UPDATE image_url=VALUES(image_url),alt_text=VALUES(alt_text);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-xanh-ngoc-1','S','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-xanh-ngoc-2','M','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-xanh-ngoc-3','L','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-xanh-ngoc-4','XL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Product_Variants (product_id,sku,size,color,price,compare_at_price,stock_quantity) VALUES (@product,'WEB-bo-bong-da-kamito-goal-04-xanh-ngoc-5','XXL','DEFAULT',99000,NULL,20) ON DUPLICATE KEY UPDATE price=VALUES(price),compare_at_price=VALUES(compare_at_price);
INSERT INTO Inventory_Movements (variant_id,movement_type,quantity_change,event_key,note) SELECT v.variant_id,'OPENING',v.stock_quantity,CONCAT('web-opening-',v.variant_id),'Tồn ban đầu phục vụ bài tập: 20 mỗi biến thể' FROM Product_Variants v WHERE v.sku LIKE 'WEB-%' AND v.stock_quantity>0 AND NOT EXISTS (SELECT 1 FROM Inventory_Movements m WHERE m.variant_id=v.variant_id);
INSERT INTO Coupons (code,discount_type,discount_value,min_order_value,max_discount_amount,usage_limit,per_user_limit,starts_at,expiry_date) VALUES ('SPORT10','PERCENT',10,0,200000,NULL,1000,'2020-01-01','2099-12-31'),('FREESHIP','FREE_SHIPPING',0,0,NULL,NULL,1000,'2020-01-01','2099-12-31') ON DUPLICATE KEY UPDATE discount_type=VALUES(discount_type),discount_value=VALUES(discount_value),min_order_value=VALUES(min_order_value),max_discount_amount=VALUES(max_discount_amount);
COMMIT;
