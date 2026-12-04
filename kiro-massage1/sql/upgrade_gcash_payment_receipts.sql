-- ============================================================
-- KIRO MASSAGE — GCash payment submission receipt upgrade
-- ============================================================
-- Safe to run repeatedly. Adds only the OCR transaction time and
-- Kiro payment-submission receipt fields; existing bookings remain intact.
-- The application also applies these changes automatically (schema v5).

USE kiro_massage_db;

SET @c := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_time'
);
SET @s := IF(@c = 0, 'ALTER TABLE bookings ADD COLUMN ocr_time VARCHAR(20) NULL AFTER ocr_date', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'payment_submission_id'
);
SET @s := IF(@c = 0, 'ALTER TABLE bookings ADD COLUMN payment_submission_id CHAR(32) NULL AFTER paid_at', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'payment_submitted_at'
);
SET @s := IF(@c = 0, 'ALTER TABLE bookings ADD COLUMN payment_submitted_at DATETIME NULL AFTER payment_submission_id', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND INDEX_NAME = 'uq_payment_submission_id'
);
SET @s := IF(@c = 0, 'ALTER TABLE bookings ADD UNIQUE KEY uq_payment_submission_id (payment_submission_id)', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO booking_rules (rule_key, rule_value) VALUES ('schema_version', '5')
ON DUPLICATE KEY UPDATE rule_value = GREATEST(CAST(rule_value AS UNSIGNED), 5);
