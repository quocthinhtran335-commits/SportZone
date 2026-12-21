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
    CONSTRAINT fk_qr_payment FOREIGN KEY (payment_id) REFERENCES Payments(payment_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
