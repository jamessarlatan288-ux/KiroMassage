<?php
/**
 * MANUAL SCHEDULING — which days in a month have any free time at all.
 *
 * GET api/calendar.php?service_id=2[&therapist_id=1][&month=2026-11]
 *
 * therapist_id = 0 (or omitted) counts every therapist who offers the treatment.
 * The manual calendar uses this to grey out days that can't be booked, so the
 * client never picks a day that turns out to be empty.
 *
 * → {"month":"2026-11","days":{"2026-11-26":{"n":12,"first":"09:00"}, …}}
 */
require __DIR__ . '/../includes/bootstrap.php';

$serviceId   = (int)($_GET['service_id'] ?? 0);
$therapistId = (int)($_GET['therapist_id'] ?? 0);
$month       = (string)($_GET['month'] ?? date('Y-m'));

if (!$serviceId) json_out(['error' => 'service_id is required'], 400);
if (!preg_match('/^\d{4}-\d{2}$/', $month)) json_out(['error' => 'month must look like 2026-11'], 400);

$stmt = get_db()->prepare('SELECT duration_minutes FROM services WHERE service_id = ? AND is_active = 1');
$stmt->execute([$serviceId]);
$duration = (int)$stmt->fetchColumn();
if ($duration <= 0) json_out(['error' => 'Unknown treatment'], 404);

// Which therapists count?
$sql = 'SELECT t.therapist_id FROM therapists t
        JOIN therapist_services ts ON ts.therapist_id = t.therapist_id
        WHERE ts.service_id = ? AND t.is_active = 1';
$params = [$serviceId];
if ($therapistId > 0) { $sql .= ' AND t.therapist_id = ?'; $params[] = $therapistId; }
$stmt = get_db()->prepare($sql);
$stmt->execute($params);
$therapists = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
if (!$therapists) json_out(['month' => $month, 'days' => []]);

$today = date('Y-m-d');
$last  = date('Y-m-d', strtotime('+' . max(0, (int)get_rule('booking_window_days', 60) - 1) . ' day'));
$total = (int)date('t', strtotime($month . '-01'));

$days = [];
for ($d = 1; $d <= $total; $d++) {
    $date = sprintf('%s-%02d', $month, $d);
    if ($date < $today || $date > $last) continue;

    $count = 0;
    $first = null;
    foreach ($therapists as $tid) {
        $slots = get_available_slots($tid, $date, $duration);
        if (!$slots) continue;
        $count += count($slots);
        if ($first === null || $slots[0] < $first) $first = $slots[0];
    }
    if ($count > 0) $days[$date] = ['n' => $count, 'first' => $first];
}

json_out(['month' => $month, 'days' => $days]);
