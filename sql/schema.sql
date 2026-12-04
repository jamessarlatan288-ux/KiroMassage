-- ============================================================
--  KIRO MASSAGE & THERAPY — database schema
--  Database: mobile_inventory_db (shared with the inventory app)
-- ============================================================
--  Safe to re-run: every table uses IF NOT EXISTS and every seed
--  row uses ON DUPLICATE KEY / INSERT IGNORE.
--
--  Tables are grouped by who uses them:
--    CLIENT SIDE  : clients, bookings, contact_messages, reviews
--    CATALOGUE    : services, therapists, therapist_services,
--                   therapist_schedules, therapist_time_off
--    ADMIN SIDE   : admins, booking_rules, sessions
--    INVENTORY    : service_inventory_map, inventory_usage
-- ============================================================

CREATE DATABASE IF NOT EXISTS kiro_massage_db;
USE kiro_massage_db;

-- ------------------------------------------------------------
--  CATALOGUE
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS services (
    service_id       INT AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(120) NOT NULL,
    description      TEXT,
    duration_minutes INT NOT NULL DEFAULT 60,
    price            DECIMAL(10,2) NOT NULL DEFAULT 0,
    is_active        TINYINT(1) NOT NULL DEFAULT 1,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_service_name (name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS therapists (
    therapist_id   INT AUTO_INCREMENT PRIMARY KEY,
    full_name      VARCHAR(150) NOT NULL,
    specialization VARCHAR(150),
    bio            TEXT,
    photo_url      VARCHAR(255),
    is_active      TINYINT(1) NOT NULL DEFAULT 1,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_therapist_name (full_name)
) ENGINE=InnoDB;

-- Which services each therapist can perform
CREATE TABLE IF NOT EXISTS therapist_services (
    therapist_id INT NOT NULL,
    service_id   INT NOT NULL,
    PRIMARY KEY (therapist_id, service_id),
    FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id) ON DELETE CASCADE,
    FOREIGN KEY (service_id)   REFERENCES services(service_id)     ON DELETE CASCADE
) ENGINE=InnoDB;

-- Weekly working hours (one row per working weekday; 0 = Sunday … 6 = Saturday)
CREATE TABLE IF NOT EXISTS therapist_schedules (
    schedule_id  INT AUTO_INCREMENT PRIMARY KEY,
    therapist_id INT NOT NULL,
    day_of_week  TINYINT NOT NULL,
    start_time   TIME NOT NULL,
    end_time     TIME NOT NULL,
    break_start  TIME NULL,
    break_end    TIME NULL,
    UNIQUE KEY uq_therapist_day (therapist_id, day_of_week),
    FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Leave / days off (blocks every slot in the range)
CREATE TABLE IF NOT EXISTS therapist_time_off (
    time_off_id  INT AUTO_INCREMENT PRIMARY KEY,
    therapist_id INT NOT NULL,
    date_from    DATE NOT NULL,
    date_to      DATE NOT NULL,
    reason       VARCHAR(255),
    FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Extra breaks on a weekday, on top of the lunch break in therapist_schedules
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

-- Salon opening hours (0 = Sunday) — the scheduler never books outside these
CREATE TABLE IF NOT EXISTS business_hours (
    day_of_week TINYINT PRIMARY KEY,
    is_open     TINYINT(1) NOT NULL DEFAULT 1,
    open_time   TIME NOT NULL DEFAULT '09:00:00',
    close_time  TIME NOT NULL DEFAULT '18:00:00'
) ENGINE=InnoDB;

-- Holidays / days the whole salon is closed
CREATE TABLE IF NOT EXISTS blocked_dates (
    blocked_id   INT AUTO_INCREMENT PRIMARY KEY,
    blocked_date DATE NOT NULL,
    reason       VARCHAR(255) NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_blocked_date (blocked_date)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
--  CLIENT SIDE
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clients (
    client_id     INT AUTO_INCREMENT PRIMARY KEY,
    full_name     VARCHAR(150) NOT NULL,
    phone         VARCHAR(30) NOT NULL,
    email         VARCHAR(150) NULL,
    password_hash VARCHAR(255) NULL,          -- NULL = guest (booked without an account)
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_client_email (email),
    KEY idx_client_phone (phone)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bookings (
    booking_id   VARCHAR(20) PRIMARY KEY,     -- e.g. KM-2026-0001
    client_id    INT NOT NULL,
    service_id   INT NOT NULL,
    therapist_id INT NOT NULL,
    booking_date DATE NOT NULL,
    start_time   TIME NOT NULL,
    end_time     TIME NOT NULL,
    status       ENUM('pending','confirmed','awaiting_payment','paid','completed','cancelled','rejected','no_show') NOT NULL DEFAULT 'confirmed',
    source       ENUM('online','walk_in') NOT NULL DEFAULT 'online',
    scheduling_method ENUM('auto','manual') NULL,            -- how the client picked the slot
    notes        TEXT,
    amount         DECIMAL(10,2) NULL,                       -- price at the time of booking
    payment_method VARCHAR(10) NOT NULL DEFAULT 'cash',      -- cash | gcash
    payment_status VARCHAR(12) NOT NULL DEFAULT 'unpaid',    -- unpaid | pending | paid | rejected | refunded
    payment_ref    VARCHAR(40) NULL,                         -- GCash reference number
    payment_proof  VARCHAR(120) NULL,                        -- screenshot file in /uploads/payments
    paid_at        DATETIME NULL,
    payment_submission_id CHAR(32) NULL,
    payment_submitted_at  DATETIME NULL,
    -- GCash receipt OCR (reading only; never proof of payment)
    ocr_status     VARCHAR(12) NULL,                         -- ok | partial | failed
    ocr_ref        VARCHAR(40) NULL,
    ocr_amount     DECIMAL(10,2) NULL,
    ocr_date       VARCHAR(20) NULL,
    ocr_time       VARCHAR(20) NULL,
    ocr_recipient  VARCHAR(150) NULL,
    ocr_confidence TINYINT NULL,
    ocr_text       TEXT NULL,
    ocr_checked_at DATETIME NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (client_id)    REFERENCES clients(client_id),
    FOREIGN KEY (service_id)   REFERENCES services(service_id),
    FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id),
    KEY idx_therapist_date (therapist_id, booking_date, status),
    KEY idx_booking_date (booking_date),
    UNIQUE KEY uq_payment_submission_id (payment_submission_id)
) ENGINE=InnoDB;

-- Messages sent from the client "Contact" page — read them in Admin → Feedback
CREATE TABLE IF NOT EXISTS contact_messages (
    message_id INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(150) NOT NULL,
    email      VARCHAR(150) NOT NULL,
    phone      VARCHAR(30) NULL,
    message    TEXT NOT NULL,
    is_read    TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Client ratings (one per completed booking) — moderate in Admin → Feedback
CREATE TABLE IF NOT EXISTS reviews (
    review_id    INT AUTO_INCREMENT PRIMARY KEY,
    booking_id   VARCHAR(20) NOT NULL,
    therapist_id INT NOT NULL,
    client_id    INT NOT NULL,
    rating       TINYINT NOT NULL,                 -- 1 to 5 stars
    comment      TEXT NULL,
    is_visible   TINYINT(1) NOT NULL DEFAULT 1,    -- staff can hide a review
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_review_booking (booking_id),
    KEY idx_review_therapist (therapist_id, is_visible)
) ENGINE=InnoDB;

-- Feedback left in the client site's footer out of the blue (no booking needed).
-- target = 'therapist' or 'store'; both are read in Admin → Feedback.
CREATE TABLE IF NOT EXISTS feedback (
    feedback_id  INT AUTO_INCREMENT PRIMARY KEY,
    client_id    INT NULL,                         -- set when a logged-in client submits
    name         VARCHAR(150) NOT NULL,
    email        VARCHAR(150) NULL,
    target       ENUM('therapist','store') NOT NULL,
    therapist_id INT NULL,                         -- set when target = 'therapist'
    rating       TINYINT NOT NULL,                 -- 1 to 5 stars
    message      TEXT NULL,
    is_visible   TINYINT(1) NOT NULL DEFAULT 1,
    is_read      TINYINT(1) NOT NULL DEFAULT 0,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_feedback_target (target, created_at),
    KEY idx_feedback_therapist (therapist_id),
    KEY idx_feedback_read (is_read)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
--  ADMIN SIDE
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admins (
    admin_id      INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(60) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin','staff') NOT NULL DEFAULT 'staff',  -- admin = full access, staff = front desk
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Created when the therapist presses "Start session"
CREATE TABLE IF NOT EXISTS sessions (
    session_id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id VARCHAR(20) NOT NULL UNIQUE,
    started_at DATETIME NULL,
    ended_at   DATETIME NULL,
    status     ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started',
    FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Booking rules — edit them in Admin → Settings
CREATE TABLE IF NOT EXISTS booking_rules (
    rule_key   VARCHAR(60) PRIMARY KEY,
    rule_value VARCHAR(60) NOT NULL
) ENGINE=InnoDB;

-- Appointment history: who created, approved, rescheduled or cancelled what
CREATE TABLE IF NOT EXISTS booking_activity_log (
    log_id     INT AUTO_INCREMENT PRIMARY KEY,
    booking_id VARCHAR(20) NOT NULL,
    action     VARCHAR(40) NOT NULL,
    detail     VARCHAR(255) NULL,
    actor      VARCHAR(80) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_log_booking (booking_id, log_id)
) ENGINE=InnoDB;

INSERT INTO booking_rules (rule_key, rule_value) VALUES
    ('min_advance_hours', '2'),
    ('cancellation_hours', '3'),
    ('break_between_sessions_minutes', '15'),
    ('max_daily_sessions_per_therapist', '8'),
    ('booking_window_days', '60'),
    ('gcash_enabled', '1'),
    ('gcash_name', 'Kiro Massage'),
    ('gcash_number', '0917 000 0000'),
    ('ocr_receipt_check', '1'),
    ('schema_version', '6')
ON DUPLICATE KEY UPDATE rule_value = rule_value;

-- Salon opening hours: closed on Sunday, 9 AM – 6 PM the rest of the week
INSERT IGNORE INTO business_hours (day_of_week, is_open, open_time, close_time) VALUES
    (0, 0, '09:00:00', '18:00:00'),
    (1, 1, '09:00:00', '18:00:00'),
    (2, 1, '09:00:00', '18:00:00'),
    (3, 1, '09:00:00', '18:00:00'),
    (4, 1, '09:00:00', '18:00:00'),
    (5, 1, '09:00:00', '18:00:00'),
    (6, 1, '09:00:00', '18:00:00');

-- ------------------------------------------------------------
--  INVENTORY LINK (to the inventory app's items table)
--  If your inventory table is not `inventory_items(item_id)`,
--  item_id below simply stores the matching ID without a FK.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS service_inventory_map (
    service_id           INT NOT NULL,
    item_id              INT NOT NULL,
    quantity_per_session DECIMAL(10,2) NOT NULL DEFAULT 1,
    PRIMARY KEY (service_id, item_id),
    FOREIGN KEY (service_id) REFERENCES services(service_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inventory_usage (
    usage_id      INT AUTO_INCREMENT PRIMARY KEY,
    session_id    INT NOT NULL,
    item_id       INT NOT NULL,
    quantity_used DECIMAL(10,2) NOT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (session_id) REFERENCES sessions(session_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
--  ADMIN ACCOUNTS
--  Default login: admin / ChangeMe123!
--  Change it right after your first login: Admin → Settings → Change password.
-- ------------------------------------------------------------
INSERT INTO admins (username, password_hash, role)
VALUES ('admin', '$2y$10$hwg5n0W.BFm6Ph19wMbL7um697XqSkOssN6nGEEF3OG/ffBjdTbXG', 'admin')
ON DUPLICATE KEY UPDATE username = username;

-- Site owner account (keeps the password you already set; not stored here in plain text)
INSERT INTO admins (username, password_hash, role)
VALUES ('bjeunghan@gmail.com', '$2y$10$Eb5s407OFbgsLxoK0inCWu.ny8VqOPFr/11d7QgHGq3bf.SID6uJe', 'admin')
ON DUPLICATE KEY UPDATE role = 'admin';

-- ------------------------------------------------------------
--  SAMPLE DATA (safe to delete)
-- ------------------------------------------------------------
INSERT INTO services (name, description, duration_minutes, price) VALUES
('Swedish Massage',     'Long, flowing strokes that ease everyday tension and help you unwind.', 60, 500),
('Deep Tissue Massage', 'Slow, firm pressure that works into deeper muscle for chronic tightness.', 60, 650),
('Relaxation Massage',  'Gentle full-body massage focused purely on calming the mind.', 60, 450),
('Therapeutic Massage', 'Targeted work on a specific muscle or joint concern, with a short assessment first.', 90, 800),
('Foot Massage',        'Reflexology-based massage for the feet and lower legs.', 30, 300)
ON DUPLICATE KEY UPDATE name = name;

INSERT INTO therapists (full_name, specialization, bio) VALUES
('Maria Santos', 'Relaxation & therapeutic massage', 'Eight years of helping clients slow down and recover. Known for a calm, steady touch.'),
('Jonas Reyes',  'Deep tissue & sports massage',     'Works with runners, gym-goers and desk workers on stubborn tension and recovery.')
ON DUPLICATE KEY UPDATE full_name = full_name;

INSERT IGNORE INTO therapist_services (therapist_id, service_id)
SELECT t.therapist_id, s.service_id FROM therapists t, services s
WHERE (t.full_name = 'Maria Santos' AND s.name IN ('Swedish Massage','Relaxation Massage','Therapeutic Massage','Foot Massage'))
   OR (t.full_name = 'Jonas Reyes'  AND s.name IN ('Deep Tissue Massage','Therapeutic Massage','Foot Massage'));

-- Mon–Sat, 9 AM – 6 PM with a 12–1 PM lunch break
INSERT IGNORE INTO therapist_schedules (therapist_id, day_of_week, start_time, end_time, break_start, break_end)
SELECT t.therapist_id, d.dow, '09:00:00', '18:00:00', '12:00:00', '13:00:00'
FROM therapists t
CROSS JOIN (SELECT 1 AS dow UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6) d;
