# Kiro Massage & Therapy — booking website + staff panel

Plain **PHP + MySQL + HTML/CSS/JS**. No frameworks and no build step. It runs on XAMPP, WAMP or any PHP 8 host.

The project has **two separate apps** that share one database:

| | Who uses it | URL | Login |
|---|---|---|---|
| **Client site** | Customers | `/client/` | Optional customer account |
| **Staff panel** | You and your staff | `/admin/` | Staff accounts only |

The two apps are separate in every way:

- **Separate folders.** Each one has its own pages, includes, CSS and JS.
- **Separate logins and sessions.** The client site uses the cookie `KIRO_CLIENT` and the staff panel uses `KIRO_ADMIN`. Logging out of one doesn't log you out of the other. A customer account can't open the staff panel.
- **No admin link on the client site.** Staff go to `/admin/` directly. Bookmark it.

---

## Folder layout

```
kiro-massage/
├── index.php                 → sends visitors to /client/
├── config/
│   └── db.php                ★ the ONLY file you need to edit (DB login, business details)
├── shared/
│   └── functions.php         helpers both apps use (availability engine, formatting, CSRF…)
├── sql/
│   ├── schema.sql            fresh install
│   └── upgrade_from_old_version.sql   run once if you used the previous version
│
├── client/                   ── PUBLIC WEBSITE ──
│   ├── index.php             home: treatments, next openings, FAQ
│   ├── services.php          treatments & prices
│   ├── therapists.php        therapist cards with photos and star ratings
│   ├── therapist.php         one therapist's profile: photo, reviews, treatments
│   ├── book.php              5-step booking wizard
│   ├── process_booking.php   saves a booking (re-checks the slot first)
│   ├── confirm.php           "You're booked" + Booking ID + add to calendar
│   ├── my-bookings.php       logged-in list, or guest lookup by Booking ID + phone/email
│   ├── manage.php            move, cancel, pay with GCash, or rate a finished session
│   ├── account.php           log in / create account (one page, two tabs)
│   ├── logout.php, about.php, contact.php
│   ├── api/availability.php  free times, used by the wizard (JSON)
│   ├── includes/             bootstrap.php (client session), header.php, footer.php
│   └── assets/               css/site.css, js/, img/ (img/therapists = therapist photos), fonts/
│
└── admin/                    ── STAFF PANEL ──
    ├── login.php, logout.php, index.php
    ├── dashboard.php         Overview: today, who's in session, next client, next 7 days
    ├── bookings.php          Schedule: timeline of every therapist + walk-ins + status changes
    ├── booking.php           one booking: status, move/reassign, staff notes, client info
    ├── sessions.php          Start / End session (ending one completes the booking, marks cash as paid, logs inventory)
    ├── payments.php          check GCash payments (screenshot + reference) and approve or reject them
    ├── feedback.php          merged inbox: Contact messages, footer feedback (store/therapist) and session reviews
    ├── proof.php             shows a GCash screenshot to logged-in staff only
    ├── clients.php           searchable client list with booking history
    ├── reports.php           revenue by treatment and therapist, cancellations, inventory used
    ├── services.php          treatments: add, edit, show or hide
    ├── therapists.php        therapist list → therapist.php (hours, treatments, leave, profile)
    ├── settings.php          booking rules, staff accounts, change password
    ├── slots.php             free times for staff forms (JSON)
    ├── includes/             bootstrap.php (admin session + role checks), layout.php
    └── assets/               admin.css, admin.js, fonts/
```

---

## Setup (XAMPP example)

1. Copy the `kiro-massage` folder into `C:\xampp\htdocs\`.
2. Open **phpMyAdmin**, go to **Import** and choose `sql/schema.sql`.
   *Already ran the old schema?* Import `sql/upgrade_from_old_version.sql` instead. It only adds the new tables and rules.
3. Edit `config/db.php` with your MySQL username and password. Update the business name, address, phone and hours there too.
4. Visit:
   - Client site: `http://localhost/kiro-massage/client/`
   - Staff panel: `http://localhost/kiro-massage/admin/`

**First login:** `admin` / `ChangeMe123!`
Change the password right away in **Settings → Change your password**. The site owner account (`bjeunghan@gmail.com`) is kept with its existing password.

---

## Roles in the staff panel

| | Administrator | Front desk (staff) |
|---|---|---|
| Overview, Schedule, Sessions, Clients, Messages | ✅ | ✅ |
| Reports, Treatments, Therapists, Booking rules, Staff accounts | ✅ | — |
| Change own password | ✅ | ✅ |

Create front-desk logins in **Settings → Staff accounts**.

---

## New in this version

### Therapist photos
- Every therapist profile shows a photo. If none is set, or the file goes missing, a neutral placeholder picture appears instead of a broken image.
- **Admin → Therapists → (name) → Photo:** upload a new photo, or pick one already uploaded. Large photos are resized automatically.
- Your three photos are in `client/assets/img/therapists/`. Open each therapist in the admin panel and pick the right one.

### Ratings and reviews
- After a session is marked **completed**, the client can give 1–5 stars and a comment. They do this from their booking page (**My bookings**, or the Booking ID lookup).
- Each booking can be rated once, so every rating comes from a real session.
- Stars show on therapist cards, profiles, the booking form and the home page. The home page shows real reviews, and the section stays hidden until there are some.
- **Admin → Reviews:** see every rating by therapist, and hide anything inappropriate. Hidden reviews don't count toward the average.

### GCash payments
- In the last step of booking, clients choose **Pay at the studio** or **Pay now with GCash**.
- With GCash, they see your number, name and QR code. They send the money in their GCash app, then enter the 13-digit reference number and can attach a screenshot.
- The booking is held as **pending** until staff check it in **Admin → Payments**. Clicking **Payment received** confirms the booking. Clicking **Can't find it** asks the client to re-enter it or pay at the studio.
- Clients who chose "pay at the studio" can still pay with GCash later from their booking page.
- A reference number can't be used twice. Screenshots are stored in `/uploads/payments`, which is private, and only logged-in staff can view them.
- Cash bookings are marked paid automatically when the session ends. You can also change any payment by hand on the booking page.
- **Set it up:** go to **Admin → Settings → GCash payments**. Enter your GCash name and number, and upload your QR code. In the GCash app, go to *Profile → My QR → Download*.
- Reports show revenue by payment method.

> This is a "manual check" GCash flow: no fees and no business account needed. To accept GCash payments that are confirmed automatically, you'd need a payment gateway such as PayMongo or Xendit, which requires a registered business account.

### Upgrading
No database import is needed. The first time any page loads, the site adds the new `reviews` table and payment columns to your existing database automatically. Copy the new files over your old folder, but keep your `config/db.php`.

## What changed from the previous version

**Structure**
- The client site and the admin panel are split into `/client` and `/admin`. Each has its own session, stylesheet and layout. Shared logic lives in `/shared`.
- The "Admin" button has been removed from the public navigation.

**Client site**
- New design: olive and candle tones taken from the treatment-room photo, plus a clearer layout.
- The home page shows **Next openings**, the next free times with a direct link to book.
- The booking wizard has a live **"Your booking" summary** and a 2-week date strip. Times are grouped into morning, afternoon and evening, shown in 12-hour format.
- If a booking fails, your choices and details are kept instead of being wiped.
- Logged-in customers get their details filled in automatically, and all their bookings are listed.
- **Manage booking** puts move and cancel on one page. Your phone number is no longer passed in the link.
- The Contact form now saves messages. Staff read them in **Messages**.

**Staff panel**
- **Schedule timeline:** all therapists side by side, with breaks and leave shaded and a "now" line.
- New pages: **booking detail**, **Clients**, **Messages** and **Settings** (booking rules, staff accounts, password change).
- **Therapist editor:** weekly hours per day, which treatments they offer, and leave.
- **Sessions** shows a live timer (minutes in and minutes left).
- **Reports** has date presets, revenue by therapist and cancellation and walk-in rates.

**Fixes & safety**
- CSRF protection on every form, and session IDs are regenerated on login.
- Walk-ins, reschedules and admin moves now run through the full availability check (hours, breaks, leave, buffer) instead of a simple overlap test.
- The `max_daily_sessions_per_therapist` rule is now enforced.
- "Completed this month" no longer mixes in the same month from other years.
- The admin `current_admin()` warning when not logged in is fixed.
- Time zone is set to Asia/Manila in both PHP and MySQL.
- Fonts are bundled locally, so the site no longer depends on Google Fonts.

---

## Things to finish before going live

- **Notifications:** to send SMS or email confirmations, add the code in `client/process_booking.php` (look for the `TODO`).
- **Inventory:** add rows to `service_inventory_map` (treatment → item → amount per session). Ending a session will then log usage. If your inventory app tracks stock, uncomment the deduction line in `admin/sessions.php`.
- **GCash:** enter your real GCash number and upload your QR code in Admin → Settings.
- **Uploads on a real host:** make sure the web server can write to `client/assets/img/therapists/` and `uploads/payments/`. On XAMPP this already works.
