# Kiro Massage & Therapy — InfinityFree Deployment Guide

Beginner-friendly, step-by-step. Everything here uses only free InfinityFree features.
Nothing in this guide has been uploaded yet — the project has only been **prepared and secured**.

---

## 0. What has been prepared for you

| Item | Where | What it is |
|---|---|---|
| Clean, deploy-ready copy | `_deploy/kiro-massage/` | 83 files, private files removed — this is what you upload |
| Database import (your real data) | `sql/backup_local_20261207.sql` | Backup **and** migration file (no `CREATE DATABASE`/`USE`, safe for phpMyAdmin) |
| Database import (fresh install) | `sql/import_infinityfree.sql` | Empty schema + sample services/therapists, for a clean start |
| Secure config template | `config/db.local.example.php` | Copy to `db.local.php` and fill in your InfinityFree credentials |
| Security files | `.htaccess` (root, `config/`, `sql/`, `uploads/`), `.user.ini` | Blocks directory listing, protects credentials/schema/receipts, hides PHP errors, security headers |
| Rebuild script | `tools/build_deploy.ps1` | Re-creates the clean copy any time you change code |

---

## 1. Information to collect first (from the InfinityFree control panel)

Write these down; you will paste them into `config/db.local.php` and FileZilla.

**A. From *Control Panel → MySQL Databases*** (create one if you haven't):
- MySQL **Hostname** — e.g. `sql104.infinityfree.com`
- Database **Name** — e.g. `if0_12345678_kiro`
- Database **Username** — e.g. `if0_12345678`
- Database **Password** — set on the same page

**B. From *Control Panel → FTP Accounts***:
- FTP **Host**, FTP **Username**, FTP **Password** (use the main account for the site)

**C. Your domain** — the free subdomain (e.g. `yoursite.infinityfreeapp.com`) or your own domain.

> ⚠️ Never send the database password through chat or commit it to Git. Put it only in `config/db.local.php`, which is git-ignored and web-blocked.

---

## 2. Phase 1 — Project preparation (already done ✅)

What the build script produced in `_deploy/kiro-massage/`:

- **Removed:** `.git/` history, `sql/` dumps, `tools/`, `README.md`, `.gitignore`, `config/db.local.php`.
- **Removed (private):** `uploads/payments/*.jpg` (real GCash receipts) and `client/id_photo*.jpeg` (ID photos).
- **Kept:** all client pages, admin pages, `shared/`, `config/db.php`, public images/fonts/CSS/JS, empty protected `uploads/payments/`.
- **Added:** the `.htaccess` security files and `.user.ini`.

To rebuild after any code change:

```powershell
powershell -ExecutionPolicy Bypass -File tools\build_deploy.ps1
```

---

## 3. Phase 2 — Database

### Step 2.1 Create the database
In the InfinityFree control panel open **MySQL Databases**, create a database, and note the four values from §1A. Open its **phpMyAdmin**.

### Step 2.2 Choose your import

- **To move your existing local records (bookings, clients, payments):** import `sql/backup_local_20261207.sql`.
- **To start empty (sample services/therapists only):** import `sql/import_infinityfree.sql`.

> Keep your own backup: `sql/backup_local_20261207.sql` *is* your backup. Copy it somewhere safe off the server before importing.

### Step 2.3 Import
1. In phpMyAdmin click the database name on the left.
2. Open the **Import** tab.
3. **Choose file** → pick the `.sql` file → **Go**.

`DROP TABLE IF EXISTS` warnings on a first import are normal. Do **not** re-import the data dump over a database that already has tables — it would erase the tables first.

### Step 2.4 Verify
You should see 19 tables, including `bookings`, `clients`, `services`, `therapists`, `admins`, `booking_rules`.
Open `booking_rules` and confirm `schema_version` = **7**.

> The app also self-migrates to v7 on first page load, so a partially-old database still catches up automatically.

### Notes about moved data
Old bookings keep their record, but their **receipt screenshots were intentionally not uploaded** (they are private). `View receipt` on those old bookings will show “File missing on server.” Re-upload only the receipts you actually need, or leave them.

---

## 4. Phase 3 — PHP configuration

### Step 3.1 PHP version & extensions
In the control panel, set PHP to **8.1 or newer**. Confirm these extensions are enabled: **pdo_mysql**, **gd**, **mbstring** (they normally are).

### Step 3.2 Create the credentials file
Inside `_deploy/kiro-massage/config/`, copy `db.local.example.php` to **`db.local.php`** and fill in:

```php
define('DB_HOST', 'sqlXXX.infinityfree.com');
define('DB_PORT', '3306');
define('DB_NAME', 'if0_XXXXXXXX_kiro');
define('DB_USER', 'if0_XXXXXXXX');
define('DB_PASS', 'your-password');
define('TESSERACT_PATH', '');   // OCR off on the live host
```

`config/db.php` loads this file automatically. `config/.htaccess` blocks anyone from reading it over the web.

### Step 3.3 Timezone, errors, uploads
Already handled for you:
- Timezone is `Asia/Manila` (`date_default_timezone_set` + `SET time_zone = '+08:00'`).
- PHP errors are hidden live and shown only on localhost (`KIRO_DEBUG` auto-detect) — no paths, SQL or credentials are shown to visitors.
- `.user.ini` sets `display_errors=0`, `log_errors=1`, `upload_max_filesize=6M`.

---

## 5. Phase 4 — Upload with FileZilla

1. Open FileZilla → **File → Site Manager → New site**.
2. Protocol **FTP**, Host = your FTP host, Log on type **Normal**, enter FTP username + password.
3. Connect. On the right, open the **`htdocs`** folder (this is the site root for InfinityFree).
4. On the left, open `_deploy/kiro-massage/` **and go inside it**.
5. Select **all contents inside** (not the folder itself) and upload them into `htdocs`.
   - Result: `htdocs/index.php`, `htdocs/client/`, `htdocs/admin/`, `htdocs/config/`, etc.
6. Make sure hidden files upload too (*Server → Force showing hidden files*, if needed).
7. Permissions: folders `755`, files `644`. The folders `uploads/payments/` and `client/assets/img/therapists/` must be **writable (755 or 775)** so uploads can be saved.
8. Visit `https://yourdomain/` — it should redirect to `/client/`.

---

## 6. Phase 5 — SSL / HTTPS

1. In the control panel open **SSL Certificates** and request the **free certificate** for your domain.
2. Wait until it shows **Active** (can take a while; DNS must point to InfinityFree).
3. Open `.htaccess` on the server (or edit locally and re-upload) and **uncomment** the “Force HTTPS” block by removing the two `#` marks on each line.
4. Test that `http://` now redirects to `https://`.

> Do this **only after** the certificate is active, or the site becomes unreachable.

---

## 7. Phase 6 — Live testing checklist

### Client website
- [ ] Homepage loads; services, prices and therapist photos show
- [ ] Client registration + login work
- [ ] **Automatic** scheduling suggests the next free slot
- [ ] **Manual** scheduling (calendar) works and greys out full days
- [ ] Booking submission + confirmation page work
- [ ] Booking history, reschedule, cancel work
- [ ] GCash QR displays; reference submission works
- [ ] Payment screenshot uploads and is stored

### Admin dashboard  (`/admin/`)
- [ ] Admin login works; staff login works
- [ ] Dashboard loads (today, next client, 7-day view)
- [ ] Bookings, therapists, services, scheduling management work
- [ ] Payment **approve** and **reject** work
- [ ] **Authorized** receipt viewing works (staff only)
- [ ] Reports load and export (CSV/PDF)
- [ ] Password change works
- [ ] ⚠️ **Change the default `admin` password immediately** (Admin → Settings → Change your password), then remove/rename unused accounts

### Security
- [ ] Logged-out visitor cannot open `/admin/` pages (redirected to login)
- [ ] `https://yourdomain/sql/backup_local_20261207.sql` → **403/404** (not the file)
- [ ] `https://yourdomain/config/db.php` → **403** (not source)
- [ ] `https://yourdomain/uploads/payments/` → **403** and no directory listing
- [ ] Viewing a receipt while logged out is impossible
- [ ] HTTPS padlock present; `http://` redirects to `https://`
- [ ] Error pages never show file paths or SQL

### Mobile
- [ ] Site opens on Android browser
- [ ] Booking form and payment upload usable on a phone
- [ ] Layout has no horizontal scroll

---

## 8. Database migration & backup guide

- **Backup (before any change):** phpMyAdmin → select database → **Export** → *Quick* → *SQL* → Go. Save the `.sql` file off-server.
- **Restore:** phpMyAdmin → **Import** → choose the backup → Go.
- **Move local → live:** this guide’s Phase 2.2/2.3, using `sql/backup_local_20261207.sql`.
- **Re-dump from XAMPP later:**
  ```powershell
  & "C:\xampp\mysql\bin\mysqldump.exe" -u root --single-transaction --skip-lock-tables --default-character-set=utf8mb4 --result-file="sql\backup_local_YYYYMMDD.sql" kiro_massage_db
  ```
  (No `--databases` flag = no `CREATE DATABASE`/`USE`, so it imports cleanly into InfinityFree.)
- **Size limit:** free databases have a small per-database cap; watch it as data grows.

---

## 9. OCR / Tesseract — what happens live

- InfinityFree has **no Tesseract** and **blocks shell functions** (`proc_open` etc.).
- The app detects this automatically and **switches OCR off** — it never errors and never blocks a booking or payment.
- **Manual GCash verification always remains mandatory**; OCR was never allowed to approve anything.
- If you later need automatic reading, host the OCR step elsewhere (e.g. a small server with Tesseract that the admin panel calls), or use a future host that allows shell access. No paid OCR API is introduced.

---

## 10. Troubleshooting common InfinityFree errors

| Symptom | Cause | Fix |
|---|---|---|
| “Database connection failed” page | Wrong credentials in `db.local.php` | Re-check host/name/user/pass; confirm DB exists |
| “Access denied for user …” | Username/DB prefix mismatch | Username must match the DB prefix shown in the panel |
| Site shows raw PHP or downloads a file | PHP not set / wrong `htdocs` | Ensure files are inside `htdocs` and PHP 8.1+ is selected |
| Blank white page | PHP fatal error hidden | Add `define('KIRO_DEBUG', true);` to `config/db.local.php`, reload to read the error, then remove the line |
| `403 Forbidden` on the whole site | Bad `.htaccess` (e.g. HTTPS block while SSL inactive) | Re-comment the Force-HTTPS block |
| `403` on `uploads/` (expected) | The private-folder rule is working | No action — this is correct |
| Receipt upload fails | Folder not writable or file > 5 MB | Set `uploads/payments/` to 755/775; keep images under 5 MB |
| Upload fails around 6–10 MB | Host request limit | Compress the image; limits are set in `.user.ini` |
| Appointment shows “set time zone” error | Server restricted `SET time_zone` | Contact host, or remove that line in `config/db.php` (dates still use Asia/Manila in PHP) |
| Site suspended | Free-plan daily CPU/hit limit | Reduce traffic or upgrade plan; check the control panel notice |
| CSS/JS looks outdated | Cache | Hard-refresh (Ctrl+F5) |

---

## 11. Files changed in this preparation

**Added**
- `.htaccess`, `.user.ini`, `.gitignore`
- `config/.htaccess`, `config/db.local.example.php`
- `sql/.htaccess`, `sql/import_infinityfree.sql`, `sql/backup_local_20261207.sql`
- `uploads/.htaccess`, `uploads/payments/.gitkeep`
- `tools/build_deploy.ps1`
- `docs/DEPLOYMENT_GUIDE.md` (this file)
- `_deploy/kiro-massage/` (the clean upload copy)

**Modified**
- `config/db.php` — loads private `db.local.php`, production error handling, keeps XAMPP defaults

**Not modified:** all client/admin pages, `shared/functions.php`, `shared/ocr.php`, `shared/qr.php`, database schema/app logic — **functionality is preserved.**

**Excluded from the upload copy (still on your PC):** `.git/`, `sql/`, `uploads/payments/*.jpg`, `client/id_photo*.jpeg`, `README.md`, `tools/`.

---

## 12. Unsupported hosting features (InfinityFree free plan)

- Server-side **Tesseract OCR** and shell execution → OCR disabled gracefully.
- **No SSH**, no Composer/Node/Python.
- Cannot **CREATE DATABASE** from SQL → use the panel + the sanitized import files.
- Small **per-database size cap** and daily CPU/hit limits.
- ~**10 MB** request/upload limit.
