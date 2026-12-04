-- ============================================================
--  KIRO MASSAGE & THERAPY — GCash receipt OCR upgrade
-- ============================================================
--  Adds the columns the receipt reader (free, local Tesseract 5)
--  needs to `bookings`, and switches the feature on.
--
--  You do NOT have to run this by hand. The website adds these
--  columns automatically the first time any page loads after the
--  upgrade (see ensure_schema() in shared/functions.php). Import
--  this file only if you would rather do the change yourself, or
--  when restoring a database on a new server.
--
--  Safe to re-run: every step checks before it changes anything.
--  It only ADDS columns and rules — no existing data is touched.
--
--  BEFORE YOU RUN — install Tesseract 5 (free, no paid API):
--    Windows : https://github.com/UB-Mannheim/tesseract/wiki
--              (installer default "C:\Program Files\Tesseract-OCR\tesseract.exe"
--               is already the default in config/db.php)
--    Debian  : sudo apt-get install tesseract-ocr
--    macOS   : brew install tesseract
--  Then make sure TESSERACT_PATH in config/db.php points at it.
-- ============================================================

CREATE DATABASE IF NOT EXISTS kiro_massage_db;
USE kiro_massage_db;

-- ------------------------------------------------------------
--  1. New columns on `bookings` — one guarded ALTER per column
--     (works on MySQL 5.7/8.0 and MariaDB alike)
-- ------------------------------------------------------------
SET @add := 'ALTER TABLE bookings ADD COLUMN ';
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_status');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_status VARCHAR(12) NULL'), 'DO 0');        PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_ref');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_ref VARCHAR(40) NULL'), 'DO 0');          PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_amount');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_amount DECIMAL(10,2) NULL'), 'DO 0');     PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_date');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_date VARCHAR(20) NULL'), 'DO 0');         PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_recipient');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_recipient VARCHAR(150) NULL'), 'DO 0');   PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_confidence');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_confidence TINYINT NULL'), 'DO 0');       PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_text');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_text TEXT NULL'), 'DO 0');                PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'ocr_checked_at');
SET @s := IF(@c = 0, CONCAT(@add, 'ocr_checked_at DATETIME NULL'), 'DO 0');      PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ------------------------------------------------------------
--  2. Turn the receipt reader on (admins can switch it off again
--     in Admin → Settings → Receipt reading)
-- ------------------------------------------------------------
INSERT INTO booking_rules (rule_key, rule_value) VALUES ('ocr_receipt_check', '1')
ON DUPLICATE KEY UPDATE rule_value = rule_value;

-- ------------------------------------------------------------
--  3. Record the new schema version so auto-upgrade skips
-- ------------------------------------------------------------
INSERT INTO booking_rules (rule_key, rule_value) VALUES ('schema_version', '4')
ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value);

-- Done. Open Admin → Settings → Receipt reading to confirm the
-- status shows "Tesseract is installed".
