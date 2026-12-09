<?php
/**
 * AUTOMATIC SCHEDULING — finds the earliest bookable appointment.
 *
 * GET api/auto_schedule.php?service_id=2[&therapist_id=1][&date=2026-11-26][&window=21][&exclude=…]
 *
 * therapist_id = 0 (or omitted) means "anyone who offers this treatment".
 * date is the earliest day the client is happy with (today by default).
 * exclude is a comma-separated list of "date|H:i|therapist_id" keys already
 * shown to the client, so "Find another time" returns a genuinely new set.
 *
 * Every candidate comes from get_available_slots(), so the scheduler only ever
 * offers slots that are genuinely free — it never invents availability.
 *
 * → {"found":true,"appointment":{…},"alternatives":[{…}],"duration":60}
 * → {"found":false,"message":"No available appointment found. …"}
 */
require __DIR__ . '/../includes/bootstrap.php';

$serviceId   = (int)($_GET['service_id'] ?? 0);
$therapistId = (int)($_GET['therapist_id'] ?? 0);
$fromDate    = valid_date($_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');
$window      = (int)($_GET['window'] ?? 0);
$exclude     = array_slice(array_filter(array_map('trim', explode(',', (string)($_GET['exclude'] ?? '')))), 0, 500);

if (!$serviceId) json_out(['error' => 'service_id is required'], 400);

$stmt = get_db()->prepare('SELECT name, duration_minutes FROM services WHERE service_id = ? AND is_active = 1');
$stmt->execute([$serviceId]);
$service = $stmt->fetch();
if (!$service) json_out(['error' => 'Unknown treatment'], 404);

$result = find_earliest_appointment($serviceId, $therapistId, $fromDate, $window, 6, $exclude);

json_out([
    'found'        => (bool)$result['appointment'],
    'appointment'  => $result['appointment'],
    'alternatives' => $result['alternatives'],
    'duration'     => (int)$service['duration_minutes'],
    'service'      => $service['name'],
    'message'      => $result['appointment']
        ? ''
        : 'No available appointment found. Please choose another date or use Manual Scheduling.',
]);
