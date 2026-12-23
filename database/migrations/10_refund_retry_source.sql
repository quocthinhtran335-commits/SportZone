-- Lưu nguồn khoản hoàn thử lại; bản ghi cũ và hoàn độc lập giữ NULL.
SET @sz_statement = IF(
    EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='Refunds' AND COLUMN_NAME='retry_of_refund_id'),
    'DO 0',
    'ALTER TABLE Refunds ADD COLUMN retry_of_refund_id BIGINT NULL AFTER return_id'
);
PREPARE sz_stmt FROM @sz_statement;
EXECUTE sz_stmt;
DEALLOCATE PREPARE sz_stmt;
SET @sz_statement = IF(
    EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='Refunds' AND CONSTRAINT_NAME='fk_refund_retry'),
    'DO 0',
    'ALTER TABLE Refunds ADD CONSTRAINT fk_refund_retry FOREIGN KEY (retry_of_refund_id) REFERENCES Refunds (refund_id) ON DELETE RESTRICT'
);
PREPARE sz_stmt FROM @sz_statement;
EXECUTE sz_stmt;
DEALLOCATE PREPARE sz_stmt;
