<?php
/**
 * ------------------------------------------------------------
 *  KIRO MASSAGE & THERAPY — configuration
 * ------------------------------------------------------------
 *  This is the ONLY file you normally need to edit.
 *  Both the client website (/client) and the admin panel (/admin)
 *  read their settings from here.
 *
 *  CREDENTIALS ON A LIVE HOST
 *  --------------------------
 *  Do NOT hardcode the live database password here. Instead create
 *  the file  config/db.local.php  (it is git-ignored and blocked by
 *  config/.htaccess) and set the real values there, for example:
 *
 *      <?php
 *      define('DB_HOST', 'sqlXXX.infinityfree.com');
 *      define('DB_PORT', '3306');
 *      define('DB_NAME', 'if0_12345678_kiro');
 *      define('DB_USER', 'if0_12345678');
 *      define('DB_PASS', 'your-password');
 *      define('TESSERACT_PATH', '');   // OCR off on the live host
 *
 *  Copy of the template: config/db.local.example.php
 * ------------------------------------------------------------
 */

// ---- 0. Load private overrides first (kept out of source control) ----------
$__kiro_local = __DIR__ . '/db.local.php';
if (is_file($__kiro_local)) {
    require $__kiro_local;
}

// ---- 0b. Error handling -----------------------------------------------------
//  Keep errors visible on a local dev machine, hidden on a live host so
//  visitors never see paths, SQL or credentials.
if (!defined('KIRO_DEBUG')) {
    $__host = strtolower(preg_replace('#:\d+$#', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    define('KIRO_DEBUG', in_array($__host, ['', 'localhost', '127.0.0.1', '::1', '[::1]'], true));
}
error_reporting(E_ALL);
if (KIRO_DEBUG) {
    @ini_set('display_errors', '1');
} else {
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
}

// ---- 1. Database ------------------------------------------------------------
if (!defined('DB_HOST')) define('DB_HOST', getenv('KIRO_DB_HOST') ?: 'localhost');
if (!defined('DB_PORT')) define('DB_PORT', getenv('KIRO_DB_PORT') ?: '3306');
if (!defined('DB_NAME')) define('DB_NAME', getenv('KIRO_DB_NAME') ?: 'kiro_massage_db');
if (!defined('DB_USER')) define('DB_USER', getenv('KIRO_DB_USER') ?: 'root');
if (!defined('DB_PASS')) define('DB_PASS', getenv('KIRO_DB_PASS') !== false ? getenv('KIRO_DB_PASS') : '');

// ---- 2. Business details (shown on the client site) ----
if (!defined('BUSINESS_NAME'))    define('BUSINESS_NAME',    'Kiro Massage & Therapy');
if (!defined('BUSINESS_ADDRESS')) define('BUSINESS_ADDRESS', 'Brgy 8 Tuburan, Cebu');
if (!defined('BUSINESS_PHONE'))   define('BUSINESS_PHONE',   '0917-000-0000');
if (!defined('BUSINESS_EMAIL'))   define('BUSINESS_EMAIL',   'hello@kiromassage.example');
if (!defined('BUSINESS_HOURS'))   define('BUSINESS_HOURS',   'Mon–Sat, 9:00 AM – 6:00 PM · Closed Sundays');

// ---- 3. Time zone — every slot and "today" is calculated in this zone ----
date_default_timezone_set('Asia/Manila');

// ---- 4. GCash receipt OCR (free, local Tesseract 5) ----
// Reads the reference number, amount, date and recipient from an uploaded
// receipt screenshot. OCR only READS the receipt — it is never proof that
// money was received. Staff still approve every payment by hand.
//
// Full path to tesseract.exe. On Linux/macOS just use 'tesseract' (from PATH).
// On InfinityFree there is no Tesseract and shell functions are disabled, so
// leave the Windows path below (it simply reports "unavailable") or set
// TESSERACT_PATH to '' in config/db.local.php. Either way OCR switches off and
// the normal manual GCash verification keeps working.
if (!defined('TESSERACT_PATH')) define('TESSERACT_PATH', getenv('KIRO_TESSERACT') ?: 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe');
// Language data. GCash receipts are English; add 'fil' for Filipino names: 'eng+fil'.
if (!defined('OCR_LANG'))    define('OCR_LANG',    getenv('KIRO_OCR_LANG')    ?: 'eng');
// Page segmentation mode — 6 (uniform block of text) suits receipts best.
if (!defined('OCR_PSM'))     define('OCR_PSM',     (int)(getenv('KIRO_OCR_PSM') ?: 6));
// Give up on one receipt after this many seconds.
if (!defined('OCR_TIMEOUT')) define('OCR_TIMEOUT', (int)(getenv('KIRO_OCR_TIMEOUT') ?: 20));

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
            error_log('Kiro DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            if (($_GET['kirodbg'] ?? '') === 'show') {
                die('DB DEBUG: host=' . DB_HOST . ' name=' . DB_NAME . ' user=' . DB_USER
                    . ' passlen=' . strlen((string) DB_PASS)
                    . ' | ' . $e->getMessage());
            }
            die('Database connection failed. Check the settings in config/db.php.');
        }
    }
    return $pdo;
}
