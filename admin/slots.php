<?php
/** JSON: free start times for staff (ignores the "minimum notice" rule). Used by walk-in and move forms. */
require __DIR__ . '/includes/bootstrap.php';
if (!current_admin()) json_out(['error' => 'Not logged in'], 401);

$tid  = (int)($_GET['therapist_id'] ?? 0);
$sid  = (int)($_GET['service_id'] ?? 0);
$date = $_GET['date'] ?? '';
$stmt = get_db()->prepare('SELECT duration_minutes FROM services WHERE service_id = ?');
$stmt->execute([$sid]);
$duration = (int)$stmt->fetchColumn();
if (!$tid || !$duration || !valid_date($date)) json_out(['slots' => []]);

$slots = get_available_slots($tid, $date, $duration, $_GET['exclude'] ?? null, true);
// Don't offer times that have already passed today
if ($date === date('Y-m-d')) $slots = array_values(array_filter($slots, fn($s) => $s >= date('H:i', strtotime('-15 minutes'))));
json_out(['slots' => array_map(fn($s) => ['value' => $s, 'label' => fmt_time($s)], $slots)]);
