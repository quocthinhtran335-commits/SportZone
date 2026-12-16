-- Một yêu cầu đã xử lý không nhất thiết có biến động kho (kiểm kê chỉ đồng bộ tồn).
-- Giữ event_key cũ trên sổ kho: không suy diễn số kiểm kê từ chênh lệch.
CREATE TABLE IF NOT EXISTS `Inventory_Requests` (
    `request_key` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    `actor_user_id` INT NOT NULL,
    `variant_id` INT NOT NULL,
    `mode` ENUM('receipt','count') NOT NULL,
    `quantity` INT NOT NULL,
    `note` VARCHAR(500),
    `result_stock` INT,
    `result_delta` INT,
    `result_synced` TINYINT(1),
    `processed_at` DATETIME,
    CONSTRAINT `fk_inventory_request_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `Users` (`user_id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_inventory_request_variant` FOREIGN KEY (`variant_id`) REFERENCES `Product_Variants` (`variant_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
