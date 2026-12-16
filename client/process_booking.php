<?php
/** Receives the booking wizard (book.php) and creates the booking. */
require __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('book.php');
csrf_check();

$in = [
    'service_id'   => (int)($_POST['service_id'] ?? 0),
    'therapist_id' => (int)($_POST['therapist_id'] ?? 0),
    'booking_date' => trim($_POST['booking_date'] ?? ''),
    'start_time'   => trim($_POST['start_time'] ?? ''),
    'first_name'   => trim($_POST['first_name'] ?? ''),
    'last_name'    => trim($_POST['last_name'] ?? ''),
    'phone'        => trim($_POST['phone'] ?? ''),
    'email'        => trim($_POST['email'] ?? ''),
    'notes'        => trim($_POST['notes'] ?? ''),
    'payment_method' => ($_POST['payment_method'] ?? 'cash') === 'gcash' && gcash_enabled() ? 'gcash' : 'cash',
    // How the client picked the slot — 'auto' (suggested) or 'manual' (chosen).
    'scheduling_method' => ($_POST['scheduling_method'] ?? '') === 'auto' ? 'auto' : 'manual',
];
$gcashRef = clean_gcash_ref($_POST['gcash_ref'] ?? '');

/** Send the visitor back to the wizard with their choices and an explanation. */
function back_to_wizard(array $in, string $error): void {
    $_SESSION['booking_old'] = $in;
    flash($error, 'error');
    redirect('book.php?' . http_build_query([
        'service' => $in['service_id'] ?: null, 'therapist' => $in['therapist_id'] ?: null,
        'date' => valid_date($in['booking_date']) ? $in['booking_date'] : null,
        'method' => $in['scheduling_method'] ?: null,
    ]));
}

if (!$in['service_id'] || !$in['therapist_id'])                         back_to_wizard($in, 'Choose a treatment and a therapist.');
if (!valid_date($in['booking_date']) || !valid_time($in['start_time'])) back_to_wizard($in, 'Pick a date and time.');
if ($in['first_name'] === '')            back_to_wizard($in, 'Enter your first name.');
if ($in['last_name'] === '')             back_to_wizard($in, 'Enter your last name.');
// The two name fields are stored together as the client's full name.
$in['full_name'] = trim($in['first_name'] . ' ' . $in['last_name']);
// Mobile numbers must be digits only — letters, symbols and spaces are rejected.
if (!preg_match('/^\d{11}$/', $in['phone']))  back_to_wizard($in, MOBILE_ERROR);
if ($in['email'] !== '' && !filter_var($in['email'], FILTER_VALIDATE_EMAIL)) back_to_wizard($in, 'That email address doesn’t look right.');

// Store just the digits so the same number always matches later lookups.
$in['phone'] = mobile_digits($in['phone']);

// The reference number is optional — it is usually read from the screenshot.
// Only validate it when the client actually typed one.
if ($in['payment_method'] === 'gcash' && $gcashRef !== '') {
    if (strlen($gcashRef) < 10 || strlen($gcashRef) > 20) back_to_wizard($in, 'That GCash reference number doesn’t look right — check your receipt, or leave it blank.');
    $dup = get_db()->prepare('SELECT COUNT(*) FROM bookings WHERE payment_ref = ? OR ocr_ref = ?');
    $dup->execute([$gcashRef, $gcashRef]);
    if ((int)$dup->fetchColumn() > 0) back_to_wizard($in, 'That GCash reference number was already used for another booking. Check your receipt.');
}

$pdo = get_db();

// Service must be active AND offered by the chosen therapist
$stmt = $pdo->prepare("
    SELECT s.duration_minutes, s.price FROM services s
    JOIN therapist_services ts ON ts.service_id = s.service_id AND ts.therapist_id = ?
    JOIN therapists t ON t.therapist_id = ts.therapist_id AND t.is_active = 1
    WHERE s.service_id = ? AND s.is_active = 1
");
$stmt->execute([$in['therapist_id'], $in['service_id']]);
$svc = $stmt->fetch();
$duration = (int)($svc['duration_minutes'] ?? 0);
if (!$duration) back_to_wizard($in, 'That therapist doesn’t offer this treatment any more. Choose again.');

$start = substr($in['start_time'], 0, 5) . ':00';
$end   = date('H:i:s', strtotime($start) + $duration * 60);

try {
    $pdo->beginTransaction();

    // Lock this therapist's bookings for the day so two people can't grab the same slot
    $pdo->prepare("SELECT booking_id FROM bookings WHERE therapist_id = ? AND booking_date = ? FOR UPDATE")
        ->execute([$in['therapist_id'], $in['booking_date']]);

    if (!slot_is_available($in['therapist_id'], $in['booking_date'], $start, $duration)) {
        $pdo->rollBack();
        $in['start_time'] = '';
        back_to_wizard($in, 'Sorry — that time was just taken. Please pick another.');
    }

    // Use the logged-in account, otherwise find a guest by phone/email or create one
    $me = current_client();
    $email = $in['email'] ?: null;
    if ($me) {
        $clientId = (int)$me['client_id'];
    } else {
        $stmt = $pdo->prepare('SELECT client_id FROM clients WHERE phone = ? OR (? IS NOT NULL AND email = ?) ORDER BY client_id LIMIT 1');
        $stmt->execute([$in['phone'], $email, $email]);
        $clientId = (int)$stmt->fetchColumn();
        if (!$clientId) {
            $pdo->prepare('INSERT INTO clients (full_name, phone, email) VALUES (?, ?, ?)')
                ->execute([$in['full_name'], $in['phone'], $email]);
            $clientId = (int)$pdo->lastInsertId();
        }
    }

    $bookingId = generate_booking_id();
    $pdo->prepare("
        INSERT INTO bookings (booking_id, client_id, service_id, therapist_id, booking_date, start_time, end_time, status, source, notes,
                              amount, payment_method, payment_status, scheduling_method)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'online', ?, ?, 'cash', 'unpaid', ?)
    ")->execute([$bookingId, $clientId, $in['service_id'], $in['therapist_id'], $in['booking_date'], $start, $end,
                 $in['payment_method'] === 'gcash' ? 'pending' : 'confirmed', $in['notes'] ?: null, $svc['price'],
                 $in['scheduling_method']]);

    $pdo->commit();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Booking failed: ' . $ex->getMessage());
    back_to_wizard($in, 'Something went wrong saving your booking. Please try again.');
}

log_booking_activity($bookingId, 'created', ucfirst($in['scheduling_method']) . ' scheduling · ' . $in['booking_date'] . ' at ' . substr($start, 0, 5), $in['full_name'] ?: 'client');

// TODO (optional): send a confirmation SMS / email here.

remember_verified_booking($bookingId);

// GCash: save the reference number and screenshot. The booking stays "pending"
// (slot held) until staff confirm the payment in Admin → Payments.
if ($in['payment_method'] === 'gcash') {
    $err = submit_gcash_payment($bookingId, $gcashRef, $_FILES['gcash_proof'] ?? null);
    if ($err) {
        get_db()->prepare("UPDATE bookings SET status = 'confirmed' WHERE booking_id = ?")->execute([$bookingId]);
        flash("Your booking is saved, but we couldn't attach the payment: $err You can add it from the booking page, or pay at the studio.", 'error');
    }
}
redirect('confirm.php?id=' . urlencode($bookingId));
