-- ============================================================
--  KIRO MASSAGE — upgrade for session extensions
--  Schema version 7 → 8
-- ============================================================
--  You normally do NOT need to run this by hand: the website
--  upgrades itself the first time a page is loaded after the
--  update (see ensure_schema() in shared/functions.php).
--
--  Run it manually only if you prefer, or if the automatic
--  upgrade was blocked. It is safe to run more than once.
--
--  Adds:
--    • session_extensions — audit trail for extra time added to a
--      live session (who asked, how long, which therapist took it,
--      the alternatives offered, and the amount charged)
--    • sessions.extension_minutes — running total of approved
--      extension minutes on the session record
-- ============================================================

USE kiro_massage_db;

-- ------------------------------------------------------------
--  1. Session extensions (one row per request)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS session_extensions (
    extension_id          INT AUTO_INCREMENT PRIMARY KEY,
    booking_id            VARCHAR(20) NOT NULL,
    session_id            INT NULL,
    requested_minutes     INT NOT NULL,
    original_therapist_id INT NOT NULL,
    assigned_therapist_id INT NOT NULL,
    assigned_therapist_name VARCHAR(150) NULL,
    requester             VARCHAR(120) NULL,
    requester_role        ENUM('staff','client') NOT NULL DEFAULT 'staff',
    alternatives          TEXT NULL,
    charged_amount        DECIMAL(10,2) NULL,
    status                ENUM('approved','rejected') NOT NULL DEFAULT 'approved',
    note                  VARCHAR(255) NULL,
    created_at            TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ext_booking (booking_id),
    KEY idx_ext_session (session_id),
    FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
--  2. Running total on the session record
-- ------------------------------------------------------------
ALTER TABLE sessions
    ADD COLUMN IF NOT EXISTS extension_minutes INT NOT NULL DEFAULT 0;

-- ------------------------------------------------------------
--  3. Mark the schema version so the site skips its own upgrade
-- ------------------------------------------------------------
INSERT INTO booking_rules (rule_key, rule_value) VALUES ('schema_version', '8')
ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value);
