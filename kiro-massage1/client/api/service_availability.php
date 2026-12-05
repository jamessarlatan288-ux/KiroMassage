<?php
/**
 * WHICH TREATMENTS CAN ACTUALLY BE BOOKED?
 *
 * GET api/service_availability.php[?days=30][&therapist_id=0]
 *
 * Returns, for every active treatment, the earliest genuinely free appointment
 * within the scan window. The booking page uses this in Automatic mode so it
 * only lists treatments the client can really book soon.
 *
 *   therapist_id = 0 (or omitted) means "anyone who offers this treatment".
 *   days = how far ahead to look (defaults to min(booking_window_days, 30), max 60).
 *
 * → {"window":30,"services":[{"id":1,"found":true,"date":"2026-11-25","time":"09:00","therapist_name":"…"},
 *                            {"id":2,"found":false}]}
 */
require __DIR__ . '/../includes/bootstrap.php';

$therapistId = (int)($_GET['therapist_id'] ?? 0);
$cap         = (int)get_rule('booking_window_days', 60);
$default     = max(1, min($cap, 30));
$days        = (int)($_GET['days'] ?? 0);
if ($days <= 0) $days = $default;
$days        = max(1, min($days, min($cap, 60)));

$today = date('Y-m-d');

$services = get_db()->query("SELECT service_id FROM services WHERE is_active = 1 ORDER BY service_id")->fetchAll();
$out = [];
foreach ($services as $s) {
    $id  = (int)$s['service_id'];
    // maxAlternatives = 0 → stop at the first free day, so this stays cheap.
    $res = find_earliest_appointment($id, $therapistId, $today, $days, 0);
    $ap  = $res['appointment'];
    $out[] = $ap
        ? ['id' => $id, 'found' => true,  'date' => $ap['date'], 'time' => $ap['time'], 'therapist_name' => $ap['therapist_name']]
        : ['id' => $id, 'found' => false];
}

json_out(['window' => $days, 'services' => $out]);
