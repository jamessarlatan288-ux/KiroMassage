<?php
/**
 * Shared helpers used by BOTH the client site and the admin panel.
 * Nothing in here outputs a page — it's data + formatting only.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/ocr.php';
require_once __DIR__ . '/qr.php';

/* ============================================================
 *  Sessions — client and admin each get their OWN session cookie,
 *  so logging out of one never logs you out of the other.
 * ============================================================ */
function start_app_session(string $name): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name($name);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

/* ============================================================
 *  Output & formatting
 * ============================================================ */
function e($s): string {
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}
function money($amount): string {
    return '₱' . number_format((float)$amount, 0);
}
function fmt_time(?string $time): string {
    return $time ? date('g:i A', strtotime($time)) : '';
}
function fmt_date(?string $date, string $format = 'D, M j, Y'): string {
    return $date ? date($format, strtotime($date)) : '';
}
function status_label(string $status): string {
    return [
        'pending'          => 'Pending',
        'confirmed'        => 'Confirmed',
        'awaiting_payment' => 'Awaiting payment',
        'paid'             => 'Paid',
        'completed'        => 'Completed',
        'cancelled'        => 'Cancelled',
        'rejected'         => 'Rejected',
        'no_show'          => 'No-show',
    ][$status] ?? ucfirst($status);
}
/** How the client picked their slot: "Automatic" or "Manual". */
function scheduling_method_label(?string $method): string {
    return ['auto' => 'Automatic', 'manual' => 'Manual'][(string)$method] ?? '—';
}
function status_badge(string $status): string {
    return '<span class="badge badge-' . e($status) . '">' . e(status_label($status)) . '</span>';
}
function initials(string $name): string {
    $parts = preg_split('/\s+/', trim($name));
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) $out .= mb_strtoupper(mb_substr($p, 0, 1));
    return $out ?: '?';
}

/* ============================================================
 *  Redirects, flash messages, CSRF
 * ============================================================ */
function redirect(string $url): void {
    header('Location: ' . $url);
    exit;
}
function flash(string $message, string $type = 'success'): void {
    $_SESSION['_flash'][] = ['message' => $message, 'type' => $type];
}
function take_flashes(): array {
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}
function csrf_token(): string {
    if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['_csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}
/** Call at the top of every POST handler. */
function csrf_check(): void {
    if (!hash_equals($_SESSION['_csrf'] ?? '', $_POST['_csrf'] ?? '')) {
        http_response_code(400);
        die('Your form expired. Go back, refresh the page and try again.');
    }
}

function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function valid_date(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}
function valid_time(string $t): bool {
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t);
}

/** Mobile numbers must be exactly this many digits once anything else is stripped. */
const MOBILE_DIGITS = 11;
/** The one message shown everywhere a mobile number is rejected. */
const MOBILE_ERROR = 'Enter a mobile number with exactly 11 digits — numbers only.';

/** Keep just the digits of whatever the visitor typed (drops spaces, +, -, letters…). */
function mobile_digits(?string $phone): string {
    return preg_replace('/\D/', '', (string)$phone);
}
/** True when the number has exactly 11 digits after stripping every non-digit. */
function valid_mobile(?string $phone): bool {
    return strlen(mobile_digits($phone)) === MOBILE_DIGITS;
}

/* ============================================================
 *  Booking rules (admin-editable in Admin → Settings)
 * ============================================================ */
const RULE_DEFAULTS = [
    'min_advance_hours'                => ['2',  'Minimum notice for online bookings (hours)'],
    'cancellation_hours'               => ['3',  'Clients can cancel / reschedule up to (hours before)'],
    'break_between_sessions_minutes'   => ['15', 'Cleanup buffer between sessions (minutes)'],
    'max_daily_sessions_per_therapist' => ['8',  'Max sessions per therapist per day'],
    'booking_window_days'              => ['60', 'How far ahead clients can book (days)'],
];

function get_rules(bool $refresh = false): array {
    static $rules = null;
    if ($rules === null || $refresh) {
        $rules = array_map(fn($d) => $d[0], RULE_DEFAULTS);
        foreach (get_db()->query('SELECT rule_key, rule_value FROM booking_rules') as $r) {
            $rules[$r['rule_key']] = $r['rule_value'];
        }
    }
    return $rules;
}
function get_rule(string $key, $default = null) {
    return get_rules()[$key] ?? $default;
}

/* ============================================================
 *  Bookings
 * ============================================================ */
/**
 * Appointment statuses. Payment status is kept completely separate
 * (bookings.payment_status), so a booking is never marked paid just
 * because it was created.
 */
const ACTIVE_STATUSES = ['pending', 'confirmed', 'awaiting_payment', 'paid', 'completed'];
const ALL_STATUSES    = ['pending', 'confirmed', 'awaiting_payment', 'paid', 'completed', 'cancelled', 'rejected', 'no_show'];
/** Same list as ACTIVE_STATUSES, ready to drop into an SQL IN (…). */
const ACTIVE_STATUS_SQL = "'pending','confirmed','awaiting_payment','paid','completed'";

/** Next Booking ID, e.g. KM-2026-0001 */
function generate_booking_id(): string {
    $prefix = 'KM-' . date('Y') . '-';
    $stmt = get_db()->prepare('SELECT booking_id FROM bookings WHERE booking_id LIKE ? ORDER BY booking_id DESC LIMIT 1');
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $next = $last ? ((int)substr($last, -4)) + 1 : 1;
    return $prefix . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

/** One booking with client / service / therapist names joined in. */
function find_booking(string $bookingId): ?array {
    $stmt = get_db()->prepare("
        SELECT b.*, c.full_name AS client_name, c.phone AS client_phone, c.email AS client_email,
               s.name AS service_name, s.duration_minutes, s.price,
               t.full_name AS therapist_name
        FROM bookings b
        JOIN clients c    ON c.client_id = b.client_id
        JOIN services s   ON s.service_id = b.service_id
        JOIN therapists t ON t.therapist_id = b.therapist_id
        WHERE b.booking_id = ?
    ");
    $stmt->execute([$bookingId]);
    return $stmt->fetch() ?: null;
}

/** Can the client still change this booking themselves? */
function client_can_change(array $booking): bool {
    if (!in_array($booking['status'], ['pending', 'confirmed'], true)) return false;
    $appt = strtotime($booking['booking_date'] . ' ' . $booking['start_time']);
    return $appt - time() >= (int)get_rule('cancellation_hours', 3) * 3600;
}

/* ============================================================
 *  Scheduling — salon hours, blocked dates, therapist breaks
 * ============================================================ */

/** Salon opening hours by weekday (0 = Sunday … 6 = Saturday). */
function business_hours(bool $refresh = false): array {
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        try {
            foreach (get_db()->query('SELECT day_of_week, is_open, open_time, close_time FROM business_hours') as $r) {
                $cache[(int)$r['day_of_week']] = [
                    'is_open' => (int)$r['is_open'] === 1,
                    'open'    => substr((string)$r['open_time'], 0, 5),
                    'close'   => substr((string)$r['close_time'], 0, 5),
                ];
            }
        } catch (PDOException $e) { $cache = []; }
        if (!$cache) {   // not migrated yet — behave like a normal week (Sun closed)
            for ($d = 0; $d < 7; $d++) $cache[$d] = ['is_open' => $d !== 0, 'open' => '09:00', 'close' => '18:00'];
        }
    }
    return $cache;
}

/** The salon's own open/close time for a weekday, or null when closed. */
function business_hours_for(string $date): ?array {
    $h = business_hours()[(int)date('w', strtotime($date))] ?? null;
    return $h && $h['is_open'] ? $h : null;
}

/** Dates the salon is closed — holidays, deep-clean days, … */
function blocked_date_set(bool $refresh = false): array {
    static $set = null;
    if ($set === null || $refresh) {
        $set = [];
        try { foreach (get_db()->query('SELECT blocked_date FROM blocked_dates') as $r) $set[$r['blocked_date']] = true; }
        catch (PDOException $e) { $set = []; }
    }
    return $set;
}
function date_is_blocked(string $date): bool { return isset(blocked_date_set()[$date]); }

/** Extra breaks the therapist takes on a given weekday. */
function therapist_breaks(int $therapistId, int $dayOfWeek): array {
    try {
        $stmt = get_db()->prepare('SELECT start_time, end_time, label FROM therapist_breaks
                                   WHERE therapist_id = ? AND day_of_week = ? ORDER BY start_time');
        $stmt->execute([$therapistId, $dayOfWeek]);
        return $stmt->fetchAll();
    } catch (PDOException $e) { return []; }
}

/**
 * Available start times ('H:i') for a therapist on a date.
 * Honors: salon hours, the therapist's working hours, their breaks and time off,
 * existing appointments + buffer, minimum notice and the daily session cap.
 * Pass $excludeBookingId when rescheduling so a booking doesn't block itself.
 * $forStaff = true skips the "minimum notice" rule (walk-ins and staff edits).
 */
function get_available_slots(int $therapistId, string $date, int $durationMinutes,
                             ?string $excludeBookingId = null, bool $forStaff = false): array {
    if (!valid_date($date) || $durationMinutes <= 0) return [];
    $pdo = get_db();
    $dow = (int)date('w', strtotime($date));

    // 1. Closed for the day — a blocked date overrides everything.
    if (date_is_blocked($date)) return [];
    $bh = business_hours_for($date);
    if (!$bh) return [];

    // 2. On leave?
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM therapist_time_off WHERE therapist_id = ? AND ? BETWEEN date_from AND date_to');
    $stmt->execute([$therapistId, $date]);
    if ((int)$stmt->fetchColumn() > 0) return [];

    // 3. Working hours that weekday
    $stmt = $pdo->prepare('SELECT start_time, end_time, break_start, break_end FROM therapist_schedules WHERE therapist_id = ? AND day_of_week = ?');
    $stmt->execute([$therapistId, $dow]);
    $schedule = $stmt->fetch();
    if (!$schedule) return [];

    // 4. Appointments that already hold a slot
    $sql = 'SELECT start_time, end_time FROM bookings WHERE therapist_id = ? AND booking_date = ? AND status IN (' . ACTIVE_STATUS_SQL . ')';
    $params = [$therapistId, $date];
    if ($excludeBookingId) { $sql .= ' AND booking_id <> ?'; $params[] = $excludeBookingId; }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $existing = $stmt->fetchAll();

    if (count($existing) >= (int)get_rule('max_daily_sessions_per_therapist', 8)) return [];

    $buffer = (int)get_rule('break_between_sessions_minutes', 15) * 60;
    $busy = array_map(fn($r) => [
        strtotime("$date {$r['start_time']}") - $buffer,
        strtotime("$date {$r['end_time']}") + $buffer,
    ], $existing);

    // 5. Lunch break from the weekly schedule, plus any extra breaks added for
    //    that weekday in Admin → Scheduling.
    $breaks = [];
    if ($schedule['break_start'] && $schedule['break_end']) $breaks[] = [$schedule['break_start'], $schedule['break_end']];
    foreach (therapist_breaks($therapistId, $dow) as $b) $breaks[] = [$b['start_time'], $b['end_time']];

    // 6. Only between the therapist's own hours AND the salon's opening hours.
    $dayStart = strtotime("$date " . max($schedule['start_time'], $bh['open'] . ':00'));
    $dayEnd   = strtotime("$date " . min($schedule['end_time'],   $bh['close'] . ':00'));
    if ($dayEnd <= $dayStart) return [];

    $earliest = $forStaff ? 0 : time() + (int)get_rule('min_advance_hours', 2) * 3600;
    $len      = $durationMinutes * 60;

    $slots = [];
    for ($t = $dayStart; $t + $len <= $dayEnd; $t += 30 * 60) {
        $end = $t + $len;
        if ($t < $earliest) continue;
        foreach ($breaks as [$bs, $be]) {
            if ($t < strtotime("$date $be") && $end > strtotime("$date $bs")) continue 2;
        }
        foreach ($busy as [$bs, $be]) {
            if ($t < $be && $end > $bs) continue 2;
        }
        $slots[] = date('H:i', $t);
    }
    return $slots;
}

function slot_is_available(int $therapistId, string $date, string $time, int $duration,
                           ?string $excludeBookingId = null, bool $forStaff = false): bool {
    return in_array(substr($time, 0, 5), get_available_slots($therapistId, $date, $duration, $excludeBookingId, $forStaff), true);
}

/* ============================================================
 *  SESSION EXTENSIONS
 * ============================================================ */

/** Hard cap on a single extension request, in minutes (2 hours). */
const MAX_EXTENSION_MINUTES = 120;

/**
 * Is a therapist genuinely free for a contiguous window starting at $startTime
 * on $date that runs for $minutes?
 *
 * Where get_available_slots() offers fresh 30-minute start times, this checks
 * one exact window — the shape an in-progress session needs. It therefore
 * ignores the "minimum notice" rule (the client is already on the table) and
 * the daily-session cap (the session already exists), and lets $excludeBookingId
 * hide the booking being extended so it can't block itself.
 * Honors: salon opening hours, the therapist's own hours, lunch + extra breaks,
 * time off, blocked dates and every other active appointment (+ buffer).
 */
function therapist_free_for_window(int $therapistId, string $date, string $startTime,
                                   int $minutes, ?string $excludeBookingId = null): bool {
    if ($therapistId <= 0 || !valid_date($date) || $minutes <= 0) return false;
    $pdo = get_db();
    $dow = (int)date('w', strtotime($date));

    if (date_is_blocked($date)) return false;
    $bh = business_hours_for($date);
    if (!$bh) return false;

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM therapist_time_off WHERE therapist_id = ? AND ? BETWEEN date_from AND date_to');
    $stmt->execute([$therapistId, $date]);
    if ((int)$stmt->fetchColumn() > 0) return false;

    $stmt = $pdo->prepare('SELECT start_time, end_time, break_start, break_end FROM therapist_schedules WHERE therapist_id = ? AND day_of_week = ?');
    $stmt->execute([$therapistId, $dow]);
    $schedule = $stmt->fetch();
    if (!$schedule) return false;

    $start = strtotime("$date " . substr($startTime, 0, 5));
    if ($start === false) return false;
    $end = $start + $minutes * 60;

    // Inside BOTH the therapist's hours and the salon's opening hours.
    $dayStart = strtotime("$date " . max($schedule['start_time'], $bh['open'] . ':00'));
    $dayEnd   = strtotime("$date " . min($schedule['end_time'],   $bh['close'] . ':00'));
    if ($start < $dayStart || $end > $dayEnd) return false;

    // Lunch break from the weekly schedule, plus any extra breaks that weekday.
    $breaks = [];
    if ($schedule['break_start'] && $schedule['break_end']) $breaks[] = [$schedule['break_start'], $schedule['break_end']];
    foreach (therapist_breaks($therapistId, $dow) as $b) $breaks[] = [$b['start_time'], $b['end_time']];
    foreach ($breaks as [$bs, $be]) {
        if ($start < strtotime("$date $be") && $end > strtotime("$date $bs")) return false;
    }

    // Every other active appointment, plus the usual buffer between sessions.
    $buffer = (int)get_rule('break_between_sessions_minutes', 15) * 60;
    $sql = 'SELECT start_time, end_time FROM bookings WHERE therapist_id = ? AND booking_date = ? AND status IN (' . ACTIVE_STATUS_SQL . ')';
    $params = [$therapistId, $date];
    if ($excludeBookingId) { $sql .= ' AND booking_id <> ?'; $params[] = $excludeBookingId; }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) {
        $bs = strtotime("$date {$r['start_time']}") - $buffer;
        $be = strtotime("$date {$r['end_time']}") + $buffer;
        if ($start < $be && $end > $bs) return false;
    }
    return true;
}

/**
 * Curated alternatives: therapists who perform the booked treatment, are active,
 * are not the originally assigned therapist, and are free for the whole window.
 */
function extension_alternatives(int $serviceId, int $originalTherapistId, string $date,
                                string $startTime, int $minutes): array {
    $stmt = get_db()->prepare("SELECT t.therapist_id, t.full_name, t.specialization
                               FROM therapists t
                               JOIN therapist_services ts ON ts.therapist_id = t.therapist_id
                               WHERE ts.service_id = ? AND t.is_active = 1
                               ORDER BY t.full_name");
    $stmt->execute([$serviceId]);
    $out = [];
    foreach ($stmt->fetchAll() as $t) {
        $id = (int)$t['therapist_id'];
        if ($id === $originalTherapistId) continue;
        if (!therapist_free_for_window($id, $date, $startTime, $minutes)) continue;
        $out[] = ['id' => $id, 'name' => $t['full_name'], 'specialization' => $t['specialization']];
    }
    return $out;
}

/** Pro-rata price of extra minutes, based on the booking's own service rate. */
function extension_charge(array $booking, int $minutes): float {
    $duration = max(1, (int)($booking['duration_minutes'] ?? 60));
    $rate     = (float)($booking['amount'] ?? $booking['price'] ?? 0);
    return round($rate / $duration * $minutes, 2);
}

/** Extension rows for a booking, oldest first. Never throws. */
function session_extensions_for(string $bookingId): array {
    try {
        $stmt = get_db()->prepare('SELECT * FROM session_extensions WHERE booking_id = ? ORDER BY extension_id');
        $stmt->execute([$bookingId]);
        return $stmt->fetchAll();
    } catch (PDOException $e) { return []; }
}

/** Total approved extension minutes recorded for a booking. */
function session_extension_total(string $bookingId): int {
    $total = 0;
    foreach (session_extensions_for($bookingId) as $r) {
        if (($r['status'] ?? '') === 'approved') $total += (int)$r['requested_minutes'];
    }
    return $total;
}

/* ============================================================
 *  AUTOMATIC SCHEDULING
 * ============================================================ */

/**
 * The earliest bookable appointment for a service, searching day by day from
 * $fromDate for up to $windowDays. A therapist_id of 0 means "anyone who
 * offers this treatment".
 *
 * Every candidate comes straight from get_available_slots(), so the scheduler
 * can never invent a free slot, book outside salon hours, or double-book a
 * therapist.
 *
 * Returns:
 *   ['appointment'  => [date, time, end_time, therapist_id, therapist_name, duration] | null,
 *    'alternatives' => [ …same shape… ]]
 *
 * $exclude is a list of "date|H:i|therapist_id" keys already offered to the
 * client (used by "Find another time" to return the NEXT set, never a repeat).
 * Slots are also de-duplicated by date + time, so a candidate can never appear
 * twice with the same day and hour.
 */
function find_earliest_appointment(int $serviceId, int $therapistId, string $fromDate,
                                   int $windowDays = 0, int $maxAlternatives = 6, array $exclude = []): array {
    $result = ['appointment' => null, 'alternatives' => []];

    $excludeSet   = [];   // "date|H:i|therapist_id" already shown
    $excludeSlots = [];   // "date|H:i" already shown, by any therapist
    foreach ($exclude as $k) {
        $k = (string)$k;
        if ($k === '') continue;
        $excludeSet[$k] = true;
        $parts = explode('|', $k);
        if (count($parts) >= 2) $excludeSlots[$parts[0] . '|' . $parts[1]] = true;
    }
    $takenSlots = [];   // "date|H:i" already picked in THIS run

    $today = date('Y-m-d');
    if (!valid_date($fromDate) || $fromDate < $today) $fromDate = $today;
    $cap   = (int)get_rule('booking_window_days', 60);
    $last  = date('Y-m-d', strtotime("$today +" . max(0, $cap - 1) . ' day'));
    $days  = $windowDays > 0 ? min($windowDays, $cap) : $cap;

    // Which therapists can perform this treatment?
    $sql = "SELECT t.therapist_id, t.full_name FROM therapists t
            JOIN therapist_services ts ON ts.therapist_id = t.therapist_id
            WHERE ts.service_id = ? AND t.is_active = 1";
    $params = [$serviceId];
    if ($therapistId > 0) { $sql .= ' AND t.therapist_id = ?'; $params[] = $therapistId; }
    $sql .= ' ORDER BY t.full_name';
    $stmt = get_db()->prepare($sql);
    $stmt->execute($params);
    $therapists = $stmt->fetchAll();

    $stmt = get_db()->prepare('SELECT duration_minutes FROM services WHERE service_id = ? AND is_active = 1');
    $stmt->execute([$serviceId]);
    $duration = (int)$stmt->fetchColumn();
    if (!$therapists || $duration <= 0) return $result;

    for ($i = 0; $i < $days; $i++) {
        $date = date('Y-m-d', strtotime("$fromDate +$i day"));
        if ($date > $last) break;

        $day = [];
        foreach ($therapists as $t) {
            $slots = get_available_slots((int)$t['therapist_id'], $date, $duration);
            if (!$slots) continue;
            // Earliest slot this day for this therapist that the client has not
            // already been shown — so "Find another time" advances through the
            // day's free times instead of skipping the whole day.
            $time = null;
            foreach ($slots as $s) {
                if (isset($excludeSlots[$date . '|' . $s])) continue;                                  // same date+time already offered
                if (isset($excludeSet[$date . '|' . $s . '|' . (int)$t['therapist_id']])) continue;    // this therapist already offered
                $time = $s; break;
            }
            if ($time === null) continue;
            $slot = $date . '|' . $time;
            // Never offer the same date + time twice in one set.
            if (isset($takenSlots[$slot])) continue;
            $takenSlots[$slot] = true;
            $day[] = [
                'date'           => $date,
                'time'           => $time,
                'end_time'       => date('H:i', strtotime("$date $time") + $duration * 60),
                'therapist_id'   => (int)$t['therapist_id'],
                'therapist_name' => $t['full_name'],
                'duration'       => $duration,
            ];
        }
        usort($day, fn($a, $b) => [$a['time'], $a['therapist_name']] <=> [$b['time'], $b['therapist_name']]);

        foreach ($day as $candidate) {
            if ($result['appointment'] === null) $result['appointment'] = $candidate;
            elseif (count($result['alternatives']) < $maxAlternatives) $result['alternatives'][] = $candidate;
        }
        if ($result['appointment'] !== null && count($result['alternatives']) >= $maxAlternatives) break;
    }
    return $result;
}

/** Record what happened to a booking. Logging never breaks the action itself. */
function log_booking_activity(string $bookingId, string $action, string $detail = '', string $actor = ''): void {
    try {
        if ($actor === '') {
            $admin = function_exists('current_admin') ? current_admin() : null;
            $actor = $admin['username'] ?? 'system';
        }
        get_db()->prepare('INSERT INTO booking_activity_log (booking_id, action, detail, actor) VALUES (?, ?, ?, ?)')
            ->execute([$bookingId, $action, $detail ?: null, $actor ?: null]);
    } catch (Throwable $ex) { /* ignore — a log entry is never worth failing a booking for */ }
}

/** Recent activity for one booking, newest first. */
function booking_activity(string $bookingId, int $limit = 20): array {
    try {
        $stmt = get_db()->prepare('SELECT action, detail, actor, created_at FROM booking_activity_log
                                   WHERE booking_id = ? ORDER BY log_id DESC LIMIT ' . (int)$limit);
        $stmt->execute([$bookingId]);
        return $stmt->fetchAll();
    } catch (PDOException $ex) { return []; }
}

/* ============================================================
 *  Icons — small inline SVGs (no icon font / CDN needed)
 * ============================================================ */
function icon(string $name, int $size = 18): string {
    $p = [
        'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'pin'      => '<path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/>',
        'phone'    => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
        'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'users'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2 20a7 7 0 0 1 14 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M22 20a7 7 0 0 0-4-6.3"/>',
        'leaf'     => '<path d="M5 19c0-8 5-14 15-15-1 10-7 15-15 15z"/><path d="M5 19 14 10"/>',
        'check'    => '<path d="m5 12 5 5L20 7"/>',
        'x'        => '<path d="M6 6l12 12M18 6 6 18"/>',
        'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'back'     => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'chevl'    => '<path d="m15 6-6 6 6 6"/>',
        'chevr'    => '<path d="m9 6 6 6-6 6"/>',
        'home'     => '<path d="M3 11 12 4l9 7"/><path d="M5 10v10h14V10"/>',
        'list'     => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'play'     => '<path d="M7 5v14l11-7z"/>',
        'stop'     => '<rect x="6" y="6" width="12" height="12" rx="1"/>',
        'tag'      => '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1.5"/>',
        'chart'    => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'cog'      => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'logout'   => '<path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 17l5-5-5-5M15 12H3"/>',
        'inbox'    => '<path d="M3 13h5l1 3h6l1-3h5"/><path d="M5 5h14l2 8v6H3v-6z"/>',
        'plus'     => '<path d="M12 5v14M5 12h14"/>',
        'search'   => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'menu'     => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'external' => '<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
        'shield'   => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/>',
        'star'     => '<path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>',
        'wallet'   => '<path d="M3 7a2 2 0 0 1 2-2h12v4"/><path d="M3 7v11a2 2 0 0 0 2 2h15V9H5a2 2 0 0 1-2-2z"/><circle cx="16" cy="14.5" r="1.2"/>',
        'cash'     => '<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9.5v.01M18 14.5v.01"/>',
        'upload'   => '<path d="M12 16V4M7 9l5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
        'image'    => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 17-5-5-9 8"/>',
        'quote'    => '<path d="M9 7H5v6h4v-2c0 2-1 3-3 4M19 7h-4v6h4v-2c0 2-1 3-3 4"/>',
        'sparkle'  => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
        'eye'      => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off'  => '<path d="M3 3l18 18"/><path d="M10.6 6.2A9.9 9.9 0 0 1 12 6c6.4 0 10 6 10 6a17.4 17.4 0 0 1-3.2 3.7M6.7 6.7A17.3 17.3 0 0 0 2 12s3.6 6 10 6a9.8 9.8 0 0 0 4-.8"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
    ][$name] ?? '';
    return '<svg class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

/* ============================================================
 *  Automatic database upgrade
 *  Adds the tables/columns this version needs to an existing
 *  database, so you don't have to import anything by hand.
 *  Runs once (tracked by the "schema_version" rule).
 * ============================================================ */
const SCHEMA_VERSION = 8;

/**
 * Run the schema upgrade once, but never let it break a page. Shared hosts vary
 * in collation/engine support, so a failed step is logged and the site carries
 * on (the upgrade simply retries on the next request).
 */
function ensure_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        ensure_schema_upgrade();
    } catch (Throwable $e) {
        error_log('Kiro schema upgrade failed: ' . $e->getMessage());
    }
}

function ensure_schema_upgrade(): void {
    $pdo = get_db();
    try {
        $v = (int)$pdo->query("SELECT rule_value FROM booking_rules WHERE rule_key = 'schema_version'")->fetchColumn();
    } catch (PDOException $e) {
        return; // booking_rules missing → schema.sql hasn't been imported yet
    }
    if ($v >= SCHEMA_VERSION) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS contact_messages (
        message_id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, email VARCHAR(150) NOT NULL,
        phone VARCHAR(30) NULL, message TEXT NOT NULL, is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS reviews (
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
    ) ENGINE=InnoDB");

    // Feedback left in the client site's footer — about a therapist or the store.
    // Both kinds are read together in Admin → Feedback.
    $pdo->exec("CREATE TABLE IF NOT EXISTS feedback (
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
    ) ENGINE=InnoDB");

    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings'")->fetchAll(PDO::FETCH_COLUMN);
    $add = [
        'amount'         => "DECIMAL(10,2) NULL",
        'payment_method' => "VARCHAR(10) NOT NULL DEFAULT 'cash'",
        'payment_status' => "VARCHAR(12) NOT NULL DEFAULT 'unpaid'",
        'payment_ref'    => "VARCHAR(40) NULL",
        'payment_proof'  => "VARCHAR(120) NULL",
        'paid_at'        => "DATETIME NULL",
        'payment_submission_id' => "CHAR(32) NULL",
        'payment_submitted_at'  => "DATETIME NULL",
        // GCash receipt OCR (reading only — never proof of payment)
        'ocr_status'     => "VARCHAR(12) NULL",
        'ocr_ref'        => "VARCHAR(40) NULL",
        'ocr_amount'     => "DECIMAL(10,2) NULL",
        'ocr_date'       => "VARCHAR(20) NULL",
        'ocr_time'       => "VARCHAR(20) NULL",
        'ocr_recipient'  => "VARCHAR(150) NULL",
        'ocr_confidence' => "TINYINT NULL",
        'ocr_text'       => "TEXT NULL",
        'ocr_checked_at' => "DATETIME NULL",
    ];
    foreach ($add as $col => $def) {
        if (!in_array($col, $cols, true)) $pdo->exec("ALTER TABLE bookings ADD COLUMN $col $def");
    }
    $indexes = $pdo->query("SHOW INDEX FROM bookings")->fetchAll(PDO::FETCH_COLUMN, 2);
    if (!in_array('uq_payment_submission_id', $indexes, true)) {
        $pdo->exec("ALTER TABLE bookings ADD UNIQUE KEY uq_payment_submission_id (payment_submission_id)");
    }

    /* ---- v6: dual-mode scheduling -------------------------------- */

    // How the client chose their slot (NULL for old / walk-in bookings)
    if (!in_array('scheduling_method', $cols, true)) {
        $pdo->exec("ALTER TABLE bookings ADD COLUMN scheduling_method ENUM('auto','manual') NULL AFTER source");
    }
    // Widen the appointment status list. Payment status stays separate.
    $pdo->exec("ALTER TABLE bookings MODIFY status
                ENUM('pending','confirmed','awaiting_payment','paid','completed','cancelled','rejected','no_show')
                NOT NULL DEFAULT 'confirmed'");

    // Salon opening hours, one row per weekday (0 = Sunday)
    $pdo->exec("CREATE TABLE IF NOT EXISTS business_hours (
        day_of_week TINYINT PRIMARY KEY,
        is_open     TINYINT(1) NOT NULL DEFAULT 1,
        open_time   TIME NOT NULL DEFAULT '09:00:00',
        close_time  TIME NOT NULL DEFAULT '18:00:00'
    ) ENGINE=InnoDB");
    $pdo->exec("INSERT IGNORE INTO business_hours (day_of_week, is_open, open_time, close_time) VALUES
        (0, 0, '09:00:00', '18:00:00'),
        (1, 1, '09:00:00', '18:00:00'),
        (2, 1, '09:00:00', '18:00:00'),
        (3, 1, '09:00:00', '18:00:00'),
        (4, 1, '09:00:00', '18:00:00'),
        (5, 1, '09:00:00', '18:00:00'),
        (6, 1, '09:00:00', '18:00:00')");

    // Holidays / days the whole salon is closed
    $pdo->exec("CREATE TABLE IF NOT EXISTS blocked_dates (
        blocked_id   INT AUTO_INCREMENT PRIMARY KEY,
        blocked_date DATE NOT NULL,
        reason       VARCHAR(255) NULL,
        created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_blocked_date (blocked_date)
    ) ENGINE=InnoDB");

    // Extra breaks on top of the lunch break in therapist_schedules
    $pdo->exec("CREATE TABLE IF NOT EXISTS therapist_breaks (
        break_id     INT AUTO_INCREMENT PRIMARY KEY,
        therapist_id INT NOT NULL,
        day_of_week  TINYINT NOT NULL,
        start_time   TIME NOT NULL,
        end_time     TIME NOT NULL,
        label        VARCHAR(60) NULL,
        KEY idx_break_therapist (therapist_id, day_of_week),
        FOREIGN KEY (therapist_id) REFERENCES therapists(therapist_id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    // Appointment history — who changed what, and when
    $pdo->exec("CREATE TABLE IF NOT EXISTS booking_activity_log (
        log_id     INT AUTO_INCREMENT PRIMARY KEY,
        booking_id VARCHAR(20) NOT NULL,
        action     VARCHAR(40) NOT NULL,
        detail     VARCHAR(255) NULL,
        actor      VARCHAR(80) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_log_booking (booking_id, log_id)
    ) ENGINE=InnoDB");

    /* ---- v8: session extensions -------------------------------- */

    // Extra time added to a live session. One row per request, so the session
    // record keeps a full audit trail (who asked, how long, which therapist,
    // which alternatives were offered) for billing, reporting and compliance.
    $pdo->exec("CREATE TABLE IF NOT EXISTS session_extensions (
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
        KEY idx_ext_session (session_id)
    ) ENGINE=InnoDB");

    // Running total of approved extension minutes, kept on the session record.
    $scols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sessions'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('extension_minutes', $scols, true)) {
        $pdo->exec("ALTER TABLE sessions ADD COLUMN extension_minutes INT NOT NULL DEFAULT 0");
    }

    business_hours(true);
    blocked_date_set(true);

    // Past bookings: remember the price at the time, and treat completed ones as paid
    $pdo->exec("UPDATE bookings b JOIN services s ON s.service_id = b.service_id SET b.amount = s.price WHERE b.amount IS NULL");
    $pdo->exec("UPDATE bookings SET payment_status = 'paid' WHERE status = 'completed' AND payment_status = 'unpaid'");

    $ins = $pdo->prepare("INSERT INTO booking_rules (rule_key, rule_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE rule_value = rule_value");
    foreach (PAYMENT_DEFAULTS as $k => [$val]) $ins->execute([$k, $val]);
    $pdo->prepare("INSERT INTO booking_rules (rule_key, rule_value) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value)")
        ->execute([(string)SCHEMA_VERSION]);
    get_rules(true);
}

/* ============================================================
 *  Therapist photos
 * ============================================================ */
const THERAPIST_PHOTO_DIR = __DIR__ . '/../client/assets/img/therapists';
const DEFAULT_THERAPIST_PHOTO = 'assets/img/therapists/default.svg';

/**
 * Turn whatever is saved in therapists.photo_url into a path that works
 * from the /client pages. Falls back to the default picture if the file
 * is missing, so a profile never shows a broken image.
 * Admin pages prefix the result with "../client/".
 */
function therapist_photo(?string $stored): string {
    $p = trim(str_replace('\\', '/', (string)$stored));
    if ($p === '') return DEFAULT_THERAPIST_PHOTO;
    if (preg_match('#^https?://#i', $p)) return $p;           // full web address
    $p = preg_replace('#^.*?/client/#i', '', $p);             // "kiro-massage/client/…" or "C:/xampp/…/client/…"
    $p = ltrim(preg_replace('#^(\./|client/)#i', '', $p), '/');
    $clientDir = __DIR__ . '/../client/';
    foreach ([$p, 'assets/img/therapists/' . basename($p), 'assets/img/' . basename($p)] as $try) {
        if (is_file($clientDir . $try)) return $try;
    }
    return DEFAULT_THERAPIST_PHOTO;
}

/** Photos already in assets/img/therapists — offered as a picker in Admin. */
function therapist_photo_library(): array {
    $files = glob(THERAPIST_PHOTO_DIR . '/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}', GLOB_BRACE) ?: [];
    sort($files);
    return array_map(fn($f) => 'assets/img/therapists/' . basename($f), $files);
}

/**
 * Save an uploaded image. Returns the new file name, or throws with a
 * message that can be shown to the user. Resizes large photos when the
 * GD extension is available (it is on XAMPP).
 */
function save_uploaded_image(array $file, string $dir, string $prefix, int $maxW = 900, int $maxH = 1200): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose an image first.');
    if ($file['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('The upload failed. Try a smaller image (max 5 MB).');
    if ($file['size'] > 5 * 1024 * 1024) throw new RuntimeException('That image is over 5 MB. Use a smaller one.');
    $info = @getimagesize($file['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) throw new RuntimeException('Upload a JPG, PNG or WEBP image.');
    $ext = $types[$info[2]];
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new RuntimeException('Could not create the upload folder.');
    $name = $prefix . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
    $dest = rtrim($dir, '/') . '/' . $name;

    [$w, $h] = $info;
    $scale = min(1, $maxW / $w, $maxH / $h);
    if ($scale < 1 && function_exists('imagecreatetruecolor')) {
        $srcImg = match ($ext) { 'jpg' => @imagecreatefromjpeg($file['tmp_name']), 'png' => @imagecreatefrompng($file['tmp_name']), default => @imagecreatefromwebp($file['tmp_name']) };
        if ($srcImg) {
            $nw = (int)round($w * $scale); $nh = (int)round($h * $scale);
            $dst = imagecreatetruecolor($nw, $nh);
            if ($ext !== 'jpg') { imagealphablending($dst, false); imagesavealpha($dst, true); }
            imagecopyresampled($dst, $srcImg, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $ok = match ($ext) { 'jpg' => imagejpeg($dst, $dest, 85), 'png' => imagepng($dst, $dest, 6), default => imagewebp($dst, $dest, 85) };
            if ($ok) return $name;
        }
    }
    if (!move_uploaded_file($file['tmp_name'], $dest)) throw new RuntimeException('Could not save the image.');
    return $name;
}

/* ============================================================
 *  Ratings
 * ============================================================ */
/** [therapist_id => ['avg' => 4.7, 'count' => 12]] for visible reviews.
 *  Combines post-session reviews AND therapist-targeted feedback from the
 *  site footer, so the public rating updates in real time as feedback arrives. */
function therapist_ratings(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    foreach (get_db()->query("SELECT therapist_id, AVG(rating) AS avg, COUNT(*) AS n FROM (
        SELECT therapist_id, rating FROM reviews WHERE is_visible = 1
        UNION ALL
        SELECT therapist_id, rating FROM feedback WHERE target = 'therapist' AND is_visible = 1
    ) AS combined GROUP BY therapist_id") as $r) {
        $cache[(int)$r['therapist_id']] = ['avg' => round((float)$r['avg'], 1), 'count' => (int)$r['n']];
    }
    return $cache;
}

/** Five stars, filled to the rating (supports fractions). */
function stars(float $rating, string $size = ''): string {
    $label = number_format($rating, 1) . ' out of 5 stars';
    return '<span class="stars ' . e($size) . '" style="--rating:' . $rating . '" role="img" aria-label="' . $label . '">★★★★★</span>';
}

/** "★★★★★ 4.8 (12 ratings)" or "New therapist" when there are no ratings. */
function rating_line(int $therapistId, bool $short = false): string {
    $r = therapist_ratings()[$therapistId] ?? null;
    if (!$r) return '<span class="rating rating-new">' . ($short ? 'New' : 'No ratings yet') . '</span>';
    return '<span class="rating">' . stars($r['avg']) . ' <strong>' . number_format($r['avg'], 1) . '</strong>'
         . ' <span class="rating-n">(' . $r['count'] . ($short ? '' : ' rating' . ($r['count'] === 1 ? '' : 's')) . ')</span></span>';
}

/* ============================================================
 *  Payments
 * ============================================================ */
const PAYMENT_DEFAULTS = [
    'gcash_enabled'     => ['1',            'Accept GCash'],
    'gcash_name'        => ['Kiro Massage', 'GCash account name'],
    'gcash_number'      => ['0917 000 0000', 'GCash number'],
    'gcash_sim_enabled' => ['1',            'Generated GCash QR and payment slip (test)'],
    'gcash_public_url'  => ['',             'Phone address for the generated slip'],
    'ocr_receipt_check' => ['1',            'Read uploaded GCash receipts with OCR (Tesseract)'],
];
const PAYMENT_PROOF_DIR = __DIR__ . '/../uploads/payments';

function gcash_enabled(): bool { return get_rule('gcash_enabled', '1') === '1'; }

/** Path of the GCash QR image (relative to /client), or null if none uploaded. */
function gcash_qr(): ?string {
    foreach (['png', 'jpg', 'jpeg', 'webp'] as $ext) {
        if (is_file(__DIR__ . "/../client/assets/img/gcash-qr.$ext")) return "assets/img/gcash-qr.$ext";
    }
    return null;
}

/** Legacy text QR helper; deliberately not used as a GCash payment QR. */
function gcash_qr_svg(): ?string {
    $number = trim((string) get_rule('gcash_number', ''));
    if ($number === '') return null;
    $name = trim((string) get_rule('gcash_name', ''));
    try {
        return qr_svg($name !== '' ? $number . "\n" . $name : $number);
    } catch (Throwable $ex) {
        return null;   // too much text to fit a QR — the number is still shown next to it
    }
}

/* ------------------------------------------------------------
 *  Generated QR + payment slip (test flow)
 *  The QR below is produced on this server and simply opens the
 *  slip page on a phone. It is NOT a GCash payment code, and the
 *  slip is clearly marked as simulated. Nothing here is proof of
 *  payment — staff still approve by hand in Admin → Payments.
 * ------------------------------------------------------------ */

/** Is the generated QR + slip generator switched on in Admin → Settings? */
function gcash_sim_enabled(): bool { return get_rule('gcash_sim_enabled', '1') === '1'; }

/** This app's path under the web root, e.g. "/kiro-massage1" ("" when at the root). */
function app_base_path(): string {
    static $base = null;
    if ($base !== null) return $base;
    $root = realpath(__DIR__ . '/..');
    $doc  = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($root && $doc) {
        $root = str_replace('\\', '/', $root);
        $doc  = rtrim(str_replace('\\', '/', $doc), '/');
        if (str_starts_with($root, $doc)) return $base = rtrim(substr($root, strlen($doc)), '/');
    }
    return $base = '';
}

/**
 * This computer's address on the local network, so a phone can reach the site.
 * Returns null when it can't be worked out.
 */
function detected_lan_ip(): ?string {
    $candidates = [];
    $name = gethostname();
    if ($name) {
        $one = gethostbyname($name);
        if ($one) $candidates[] = $one;
        $many = gethostbynamel($name);
        if (is_array($many)) $candidates = array_merge($candidates, $many);
    }
    $fallback = null;
    foreach (array_unique($candidates) as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) continue;
        if ($ip === '127.0.0.1' || str_starts_with($ip, '169.254.')) continue;  // loopback / link-local
        if (preg_match('#^(192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.)#', $ip)) return $ip;  // real LAN address
        if ($fallback === null) $fallback = $ip;
    }
    return $fallback;
}

/**
 * The address a phone should use to reach this site. The owner can set it
 * (Admin → Settings); otherwise we use the current request. Because "localhost"
 * means the phone itself, we swap in this computer's LAN address when the site
 * was opened that way.
 */
function gcash_public_url(): string {
    $set = trim((string) get_rule('gcash_public_url', ''));
    if ($set !== '') {
        if (!preg_match('#^https?://#i', $set)) $set = 'http://' . $set;
        return rtrim($set, '/');
    }
    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
    $host   = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $bare   = strtolower(preg_replace('#:\d+$#', '', $host));
    if (in_array($bare, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
        $lan = detected_lan_ip();
        if ($lan) {
            $port = (preg_match('#:(\d+)$#', $host, $m) && $m[1] !== '80') ? ':' . $m[1] : '';
            $host = $lan . $port;
        }
    }
    return $scheme . '://' . $host . app_base_path();
}

/** Absolute URL of the generated payment slip, optionally for a fixed amount. */
function gcash_slip_url(float $amount = 0.0): string {
    $url = gcash_public_url() . '/client/gcash_slip.php';
    return $amount > 0 ? $url . '?amt=' . rawurlencode(number_format($amount, 2, '.', '')) : $url;
}

/** A 13-digit reference for a generated slip (same shape as a GCash reference). */
function gcash_slip_reference(): string {
    return (string) random_int(1000000000000, 9999999999999);
}

function payment_method_label(string $m): string {
    return ['cash' => 'Cash at the studio', 'gcash' => 'GCash'][$m] ?? ucfirst($m);
}
function payment_status_label(string $s): string {
    return ['unpaid' => 'Not paid yet', 'pending' => 'Checking payment', 'paid' => 'Paid',
            'rejected' => 'Payment not verified', 'refunded' => 'Refunded'][$s] ?? ucfirst($s);
}
function payment_submission_status_label(string $s): string {
    return [
        'pending'  => 'Pending staff verification',
        'paid'     => 'Approved — paid',
        'rejected' => 'Rejected — not verified',
        'refunded' => 'Refunded',
        'unpaid'   => 'Not submitted',
    ][$s] ?? ucfirst($s);
}
function booking_payment_reference(array $booking): string {
    return trim((string)($booking['payment_ref'] ?? ''))
        ?: trim((string)($booking['ocr_ref'] ?? ''));
}
function payment_badge(string $s): string {
    $cls = ['unpaid' => 'no_show', 'pending' => 'pending', 'paid' => 'confirmed', 'rejected' => 'cancelled', 'refunded' => 'completed'][$s] ?? 'no_show';
    return '<span class="badge badge-' . $cls . '">' . e(payment_status_label($s)) . '</span>';
}
/** GCash reference numbers are 13 digits; accept spaces/dashes. */
function clean_gcash_ref(string $ref): string {
    return preg_replace('/\D/', '', $ref);
}
