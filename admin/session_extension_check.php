<?php
/**
 * JSON: is a therapist free for a session extension?
 *
 * Used by the Extend menu in Admin → Sessions to check, in real time, whether the
 * originally assigned therapist can take extra time after the current appointment
 * ends — and, if not, which other therapists could. Availability is read straight
 * from the same scheduling rules the rest of the app uses, so it is always current.
 *
 * GET booking_id, minutes (1–120), [therapist_id]
 */
require __DIR__ . '/includes/bootstrap.php';
if (!current_admin()) json_out(['error' => 'Not logged in'], 401);

$b = find_booking($_GET['booking_id'] ?? '');
if (!$b) json_out(['error' => 'Booking not found'], 404);
if (!in_array($b['status'], ['pending', 'confirmed'], true)) {
    json_out(['error' => 'This booking can no longer be extended'], 409);
}

$minutes = (int)($_GET['minutes'] ?? 0);
if ($minutes < 5) $minutes = 5;
if ($minutes > MAX_EXTENSION_MINUTES) $minutes = MAX_EXTENSION_MINUTES;

// The extension runs on from where the appointment ends — or from now if the
// session has already overrun its booked slot.
$endTs   = strtotime($b['booking_date'] . ' ' . $b['end_time']);
$startTs = max($endTs, time());
$start   = date('H:i', $startTs);
$windowEnd = date('H:i', $startTs + $minutes * 60);

$originalId   = (int)$b['therapist_id'];
$originalFree = therapist_free_for_window($originalId, $b['booking_date'], $start, $minutes, $b['booking_id']);

$alternatives = $originalFree
    ? []
    : extension_alternatives((int)$b['service_id'], $originalId, $b['booking_date'], $start, $minutes);

$pickId   = (int)($_GET['therapist_id'] ?? 0) ?: $originalId;
$pickFree = $pickId === $originalId
    ? $originalFree
    : therapist_free_for_window($pickId, $b['booking_date'], $start, $minutes, $b['booking_id']);

json_out([
    'ok'           => true,
    'max_minutes'  => MAX_EXTENSION_MINUTES,
    'minutes'      => $minutes,
    'window'       => ['date' => $b['booking_date'], 'start' => $start, 'end' => $windowEnd],
    'original'     => ['id' => $originalId, 'name' => $b['therapist_name'], 'free' => $originalFree],
    'picked_free'  => $pickFree,
    'alternatives' => $alternatives,
    'charge'       => extension_charge($b, $minutes),
]);
