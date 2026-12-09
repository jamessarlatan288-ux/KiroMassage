<?php
/**
 * ------------------------------------------------------------
 *  PRIVATE, NON-COMMITTED CONFIGURATION — TEMPLATE
 * ------------------------------------------------------------
 *  1. Copy this file to  config/db.local.php  (same folder).
 *  2. Fill in the real values from your InfinityFree control panel
 *     (MySQL Databases page and FTP Accounts page).
 *  3. Never commit or upload db.local.php anywhere public — it is
 *     git-ignored and config/.htaccess blocks web access to it.
 *
 *  Only define what you need to override. Anything left out keeps
 *  the default from config/db.php.
 * ------------------------------------------------------------
 */

// ---- Database (from InfinityFree → MySQL Databases) ----
define('DB_HOST', 'sqlXXX.infinityfree.com');   // e.g. sql104.infinityfree.com
define('DB_PORT', '3306');
define('DB_NAME', 'if0_XXXXXXXX_kiro');         // the name shown in your control panel
define('DB_USER', 'if0_XXXXXXXX');              // usually the same prefix as DB_NAME
define('DB_PASS', 'PASTE_YOUR_DATABASE_PASSWORD_HERE');

// ---- Timezone (keep Philippines time) ----
// Already set in config/db.php — no need to change.

// ---- OCR on a host with no Tesseract ----
// InfinityFree has no Tesseract and blocks shell functions, so switch
// the reader off cleanly. Manual GCash verification is unaffected.
define('TESSERACT_PATH', '');

// ---- Optional: hide PHP errors on the live server (recommended) ----
// KIRO_DEBUG is auto-detected: true on localhost, false on the live
// host. Uncomment the next line to force it off everywhere.
// define('KIRO_DEBUG', false);
