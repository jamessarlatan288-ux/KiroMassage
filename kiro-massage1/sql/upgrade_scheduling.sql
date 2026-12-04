-- ============================================================
--  KIRO MASSAGE — upgrade to the dual-mode scheduling system
--  Schema version 5 → 6
-- ============================================================
--  You normally do NOT need to run this by hand: the website
--  upgrades itself the first time a page is loaded after the
--  update (see ensure_schema() in shared/functions.php).
--
--  Run it manually only if you prefer, or if the automatic
--  upgrade was blocked. It is safe to run more than once.
--
--  Adds:
--    • bookings.status          — PENDING / CONFIRMED / AWAITING PAYMENT /
--                                 PAID / COMPLETED / CANCELLED / REJECTED
--    • bookings.scheduling_method — how the client picked their slot
--    • business_hours           — salon opening hours per weekday
--    • blocked_dates            — holidays / days the salon is closed
--    • therapist_breaks         — extra breaks on top of the lunch break
--    • booking_activity_log     — appointment history (who changed what)
-- ============================================================

USE kiro_massage_db;

-- ------------------------------------------------------------
--  1. bookings: scheduling method + wider status list
-- ------------------------------------------------------------
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS scheduling_method ENUM('auto','manual') NULL AFTER source;

ALTER TABLE bookings
    MODIFY status ENUM('pending','confirmed','awaiting_payment','paid','completed','cancelled','rejected','no_show')
    NOT NULL DEFAULT 'confirmed';

-- ------------------------------------------------------------
--  2. Salon opening hours (0 = Sunday … 6 = Saturday)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS business_hours (
    day_of_week TINYINT PRIMARY KEY,
    is_open     TINYINT(1) NOT NULL DEFAULT 1,
    open_time   TIME NOT NULL DEFAULT '09:00:00',
    close_time  TIME NOT NULL DEFAULT '18:00:00'
) ENGINE=InnoDB;

INSERT IGNORE INTO business_hours (day_of_week, is_open, open_time, close_time) VALUES
    (0, 0, '09:00:00', '18:00:00'),   -- Sunday: closed
    (1, 1, '09:00:00', '18:00:00'),
    (2, 1, '09:00:00', '18:00:00'),
    (3, 1, '09:00:00', '18:00:00'),
    (4, 1, '09:00:00', '18:00:00'),
    (5, 1, '09:00:00', '18:00:00'),
    (6, 1, '09:00:00', '18:00:00');

-- ------------------------------------------------------------
--  3. Blocked dates / holidays
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS blocked_dates (
    blocked_id   INT AUTO_INCREMENT PRIMARY KEY,
    blocked_date DATE NOT NULL,
    reason       VARCHAR(255) NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_blocked_date (blocked_date)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
--  4. Extra therapist breaks (the lunch break lives in
--     therapist_schedules; these are additional blocked times)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS therapist_breaks (
    break_id     INT AUTO_INCREMENT PRIMARY KEY,
    therapist_id INT NOT NULL,
    day_of_week  TINYINT NOT NULL,
    start_time   TIME NOT NULL,
    end_time     TIME NOT NULL,
    label        VARCHAR(60) NULL,
    KEY idx_break_therapist (therapist_id, day_of_week),
    FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
--  5. Appointment activity log
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS booking_activity_log (
    log_id     INT AUTO_INCREMENT PRIMARY KEY,
    booking_id VARCHAR(20) NOT NULL,
    action     VARCHAR(40) NOT NULL,
    detail     VARCHAR(255) NULL,
    actor      VARCHAR(80) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_log_booking (booking_id, log_id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
--  6. Mark the schema version so the site skips its own upgrade
-- ------------------------------------------------------------
INSERT INTO booking_rules (rule_key, rule_value) VALUES ('schema_version', '6')
ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value);
