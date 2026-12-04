<?php
/**
 * GET api/availability.php?therapist_id=1&service_id=2&date=2026-10-20[&booking_id=KM-…]
 * → {"slots": ["09:00","09:30", …]}
 * booking_id is only honoured for a booking the visitor has already verified (reschedule).
 */
require __DIR__ . '/../includes/bootstrap.php';

$therapistId = (int)($_GET['therapist_id'] ?? 0);
$serviceId   = (int)($_GET['service_id'] ?? 0);
$date        = $_GET['date'] ?? '';

if (!$therapistId || !$serviceId || !valid_date($date)) {
    json_out(['error' => 'therapist_id, service_id and a valid date are required'], 400);
}
$window = (int)get_rule('booking_window_days', 60);
if ($date < date('Y-m-d') || $date > date('Y-m-d', strtotime("+$window days"))) {
    json_out(['slots' => []]);
}

$stmt = get_db()->prepare('SELECT duration_minutes FROM services WHERE service_id = ? AND is_active = 1');
$stmt->execute([$serviceId]);
$duration = (int)$stmt->fetchColumn();
if (!$duration) json_out(['error' => 'Unknown service'], 404);

$exclude = null;
if (!empty($_GET['booking_id']) && ($b = find_booking($_GET['booking_id'])) && booking_verified($b)) {
    $exclude = $b['booking_id'];
}

json_out(['slots' => get_available_slots($therapistId, $date, $duration, $exclude)]);
