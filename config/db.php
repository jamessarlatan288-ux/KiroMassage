<?php
/**
 * ------------------------------------------------------------
 *  KIRO MASSAGE & THERAPY — configuration
 * ------------------------------------------------------------
 *  This is the ONLY file you normally need to edit.
 *  Both the client website (/client) and the admin panel (/admin)
 *  read their settings from here.
 * ------------------------------------------------------------
 */

// ---- 1. Database (shared with the mobile inventory app) ----
define('DB_HOST', getenv('KIRO_DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('KIRO_DB_PORT') ?: '3306');
define('DB_NAME', getenv('KIRO_DB_NAME') ?: 'kiro_massage_db');
define('DB_USER', getenv('KIRO_DB_USER') ?: 'root');
define('DB_PASS', getenv('KIRO_DB_PASS') !== false ? getenv('KIRO_DB_PASS') : '');

// ---- 2. Business details (shown on the client site) ----
define('BUSINESS_NAME',    'Kiro Massage & Therapy');
define('BUSINESS_ADDRESS', 'Brgy 8 Tuburan, Cebu');
define('BUSINESS_PHONE',   '0917-000-0000');
define('BUSINESS_EMAIL',   'hello@kiromassage.example');
define('BUSINESS_HOURS',   'Mon–Sat, 9:00 AM – 6:00 PM · Closed Sundays');

// ---- 3. Time zone — every slot and "today" is calculated in this zone ----
date_default_timezone_set('Asia/Manila');

// ---- 4. GCash receipt OCR (free, local Tesseract 5) ----
// Reads the reference number, amount, date and recipient from an uploaded
// receipt screenshot. OCR only READS the receipt — it is never proof that
// money was received. Staff still approve every payment by hand.
//
// Full path to tesseract.exe. On Linux/macOS just use 'tesseract' (from PATH).
define('TESSERACT_PATH', getenv('KIRO_TESSERACT') ?: 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe');
// Language data. GCash receipts are English; add 'fil' for Filipino names: 'eng+fil'.
define('OCR_LANG',    getenv('KIRO_OCR_LANG')    ?: 'eng');
// Page segmentation mode — 6 (uniform block of text) suits receipts best.
define('OCR_PSM',     (int)(getenv('KIRO_OCR_PSM') ?: 6));
// Give up on one receipt after this many seconds.
define('OCR_TIMEOUT', (int)(getenv('KIRO_OCR_TIMEOUT') ?: 20));

/** Shared PDO connection. */
function get_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            http_response_code(500);
            die('Database connection failed. Check the settings in config/db.php.');
        }
    }
    return $pdo;
}
