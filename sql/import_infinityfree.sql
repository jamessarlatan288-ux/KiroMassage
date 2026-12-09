-- ============================================================
--  KIRO MASSAGE & THERAPY — InfinityFree import (fresh install)
-- ============================================================
--  HOW TO USE
--   1. In InfinityFree, create a MySQL database (e.g. if0_12345678_kiro).
--   2. Open its phpMyAdmin, click the database on the left.
--   3. Import tab → choose this file → Go.
--
--  WHY THIS FILE EXISTS
--   InfinityFree assigns the database name and does NOT allow
--   CREATE DATABASE or USE, so those two lines from sql/schema.sql
--   are removed here. Everything else is identical and safe to
--   re-run (IF NOT EXISTS / INSERT IGNORE / ON DUPLICATE KEY).
--
--  Tables: catalogue, client, admin and inventory groups.
-- ============================================================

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

CREATE TABLE IF NOT EXISTS therapist_services (
    therapist_id INT NOT NULL,
    service_id   INT NOT NULL,
    PRIMARY KEY (therapist_id, service_id),
    FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id) ON DELETE CASCADE,
    FOREIGN KEY (service_id)   REFERENCES services(service_id)     ON DELETE CASCADE
) ENGINE=InnoDB;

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

CREATE TABLE IF NOT EXISTS therapist_time_off (
    time_off_id  INT AUTO_INCREMENT PRIMARY KEY,
    therapist_id INT NOT NULL,
    date_from    DATE NOT NULL,
    date_to      DATE NOT NULL,
    reason       VARCHAR(255),
    FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id) ON DELETE CASCADE
) ENGINE=InnoDB;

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

CREATE TABLE IF NOT EXISTS business_hours (
    day_of_week TINYINT PRIMARY KEY,
    is_open     TINYINT(1) NOT NULL DEFAULT 1,
    open_time   TIME NOT NULL DEFAULT '09:00:00',
    close_time  TIME NOT NULL DEFAULT '18:00:00'
) ENGINE=InnoDB;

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
    password_hash VARCHAR(255) NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_client_email (email),
    KEY idx_client_phone (phone)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bookings (
    booking_id   VARCHAR(20) PRIMARY KEY,
    client_id    INT NOT NULL,
    service_id   INT NOT NULL,
    therapist_id INT NOT NULL,
    booking_date DATE NOT NULL,
    start_time   TIME NOT NULL,
    end_time     TIME NOT NULL,
    status       ENUM('pending','confirmed','awaiting_payment','paid','completed','cancelled','rejected','no_show') NOT NULL DEFAULT 'confirmed',
    source       ENUM('online','walk_in') NOT NULL DEFAULT 'online',
    scheduling_method ENUM('auto','manual') NULL,
    notes        TEXT,
    amount         DECIMAL(10,2) NULL,
    payment_method VARCHAR(10) NOT NULL DEFAULT 'cash',
    payment_status VARCHAR(12) NOT NULL DEFAULT 'unpaid',
    payment_ref    VARCHAR(40) NULL,
    payment_proof  VARCHAR(120) NULL,
    paid_at        DATETIME NULL,
    payment_submission_id CHAR(32) NULL,
    payment_submitted_at  DATETIME NULL,
    ocr_status     VARCHAR(12) NULL,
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

CREATE TABLE IF NOT EXISTS contact_messages (
    message_id INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(150) NOT NULL,
    email      VARCHAR(150) NOT NULL,
    phone      VARCHAR(30) NULL,
    message    TEXT NOT NULL,
    is_read    TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reviews (
    review_id    INT AUTO_INCREMENT PRIMARY KEY,
    booking_id   VARCHAR(20) NOT NULL,
    therapist_id INT NOT NULL,
    client_id    INT NOT NULL,
    rating       TINYINT NOT NULL,
    comment      TEXT NULL,
    is_visible   TINYINT(1) NOT NULL DEFAULT 1,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_review_booking (booking_id),
    KEY idx_review_therapist (therapist_id, is_visible)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS feedback (
    feedback_id  INT AUTO_INCREMENT PRIMARY KEY,
    client_id    INT NULL,
    name         VARCHAR(150) NOT NULL,
    email        VARCHAR(150) NULL,
    target       ENUM('therapist','store') NOT NULL,
    therapist_id INT NULL,
    rating       TINYINT NOT NULL,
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
    role          ENUM('admin','staff') NOT NULL DEFAULT 'staff',
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sessions (
    session_id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id VARCHAR(20) NOT NULL UNIQUE,
    started_at DATETIME NULL,
    ended_at   DATETIME NULL,
    status     ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started',
    FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS booking_rules (
    rule_key   VARCHAR(60) PRIMARY KEY,
    rule_value VARCHAR(60) NOT NULL
) ENGINE=InnoDB;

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
    ('schema_version', '7')
ON DUPLICATE KEY UPDATE rule_value = rule_value;

INSERT IGNORE INTO business_hours (day_of_week, is_open, open_time, close_time) VALUES
    (0, 0, '09:00:00', '18:00:00'),
    (1, 1, '09:00:00', '18:00:00'),
    (2, 1, '09:00:00', '18:00:00'),
    (3, 1, '09:00:00', '18:00:00'),
    (4, 1, '09:00:00', '18:00:00'),
    (5, 1, '09:00:00', '18:00:00'),
    (6, 1, '09:00:00', '18:00:00');

-- ------------------------------------------------------------
--  INVENTORY LINK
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
--  ADMIN ACCOUNT
--  Default login: admin / ChangeMe123!  — CHANGE IT RIGHT AWAY.
--  (The e-mail owner account from the local schema is intentionally
--   NOT created here, so no known password exists on the live site.
--   Create staff logins later in Admin → Settings → Staff accounts.)
-- ------------------------------------------------------------
INSERT INTO admins (username, password_hash, role)
VALUES ('admin', '$2y$10$hwg5n0W.BFm6Ph19wMbL7um697XqSkOssN6nGEEF3OG/ffBjdTbXG', 'admin')
ON DUPLICATE KEY UPDATE username = username;

-- ------------------------------------------------------------
--  SAMPLE DATA (safe to delete after you add your real ones)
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

INSERT IGNORE INTO therapist_schedules (therapist_id, day_of_week, start_time, end_time, break_start, break_end)
SELECT t.therapist_id, d.dow, '09:00:00', '18:00:00', '12:00:00', '13:00:00'
FROM therapists t
CROSS JOIN (SELECT 1 AS dow UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6) d;
