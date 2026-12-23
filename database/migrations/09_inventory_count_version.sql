-- Phiếu kiểm kê đối chiếu cả tồn đã xem và movement_id gần nhất.
-- NULL giữ tương thích với phiếu nhập hoặc lần gửi lại đã xử lý trước nâng cấp.
SET @sz_statement = IF(
    EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Inventory_Requests' AND COLUMN_NAME='expected_stock_version'),
    'DO 0',
    'ALTER TABLE Inventory_Requests ADD COLUMN expected_stock_version VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER note'
);
PREPARE sz_stmt FROM @sz_statement;
EXECUTE sz_stmt;
DEALLOCATE PREPARE sz_stmt;
