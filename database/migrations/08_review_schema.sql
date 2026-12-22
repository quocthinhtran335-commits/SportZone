-- Idempotent on fresh installs and after individual DDL statements have completed.
SET @sz_statement = IF(
    EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Orders' AND COLUMN_NAME = 'checkout_request_fingerprint'),
    'DO 0',
    'ALTER TABLE Orders ADD COLUMN checkout_request_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER checkout_key'
);
PREPARE sz_stmt FROM @sz_statement;
EXECUTE sz_stmt;
DEALLOCATE PREPARE sz_stmt;

SET @sz_statement = IF(
    EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Refunds' AND INDEX_NAME = 'idx_refund_order'),
    'DO 0',
    'ALTER TABLE Refunds ADD KEY idx_refund_order (order_id, status)'
);
PREPARE sz_stmt FROM @sz_statement;
EXECUTE sz_stmt;
DEALLOCATE PREPARE sz_stmt;

SET @sz_statement = IF(
    EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'QR_Payments' AND INDEX_NAME = 'idx_qr_provider_expiry'),
    'DO 0',
    'ALTER TABLE QR_Payments ADD KEY idx_qr_provider_expiry (provider, expires_at)'
);
PREPARE sz_stmt FROM @sz_statement;
EXECUTE sz_stmt;
DEALLOCATE PREPARE sz_stmt;
