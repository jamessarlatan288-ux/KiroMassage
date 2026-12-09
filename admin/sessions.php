<?php
/** Sessions — therapists press Start when the client is on the table and End when done.
 *  Ending a session completes the booking and logs inventory used. */
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();
$viewDate = valid_date($_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $bookingId = $_POST['booking_id'] ?? '';
    $action = $_POST['action'] ?? '';
    $b = find_booking($bookingId);

    if ($b && $action === 'start' && in_array($b['status'], ['pending', 'confirmed'], true)) {
        $stmt = $pdo->prepare('SELECT session_id FROM sessions WHERE booking_id = ?');
        $stmt->execute([$bookingId]);
        if ($stmt->fetchColumn()) {
            $pdo->prepare("UPDATE sessions SET started_at = NOW(), status = 'in_progress' WHERE booking_id = ?")->execute([$bookingId]);
        } else {
            $pdo->prepare("INSERT INTO sessions (booking_id, started_at, status) VALUES (?, NOW(), 'in_progress')")->execute([$bookingId]);
        }
        flash("Session started for {$b['client_name']}.");
    }

    if ($b && $action === 'end') {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE sessions SET ended_at = NOW(), status = 'completed' WHERE booking_id = ?")->execute([$bookingId]);
            $pdo->prepare("UPDATE bookings SET status = 'completed' WHERE booking_id = ?")->execute([$bookingId]);
            // Not paid online? Then it was settled at the desk — record it as paid in cash.
            $pdo->prepare("UPDATE bookings SET payment_status = 'paid', payment_method = CASE WHEN payment_status = 'pending' THEN payment_method ELSE 'cash' END,
                           paid_at = NOW() WHERE booking_id = ? AND payment_status IN ('unpaid', 'rejected', 'pending')")->execute([$bookingId]);

            // Log the usual inventory this treatment consumes (see service_inventory_map)
            $stmt = $pdo->prepare('SELECT session_id FROM sessions WHERE booking_id = ?');
            $stmt->execute([$bookingId]);
            $sessionId = (int)$stmt->fetchColumn();
            $items = $pdo->prepare('SELECT item_id, quantity_per_session FROM service_inventory_map WHERE service_id = ?');
            $items->execute([$b['service_id']]);
            $ins = $pdo->prepare('INSERT INTO inventory_usage (session_id, item_id, quantity_used) VALUES (?, ?, ?)');
            foreach ($items->fetchAll() as $it) {
                $ins->execute([$sessionId, $it['item_id'], $it['quantity_per_session']]);
                // If your inventory table tracks stock, deduct it here, e.g.:
                // $pdo->prepare('UPDATE inventory_items SET stock_qty = stock_qty - ? WHERE item_id = ?')->execute([$it['quantity_per_session'], $it['item_id']]);
            }
            $pdo->commit();
            flash("Session ended — {$b['client_name']}'s booking is now completed.");
        } catch (Throwable $ex) {
            $pdo->rollBack();
            flash('Could not end the session: ' . $ex->getMessage(), 'error');
        }
    }

    if ($b && $action === 'no_show') {
        $pdo->prepare("UPDATE bookings SET status = 'no_show' WHERE booking_id = ?")->execute([$bookingId]);
        flash("{$b['client_name']} marked as a no-show.");
    }
    redirect('sessions.php?date=' . $viewDate);
}

$stmt = $pdo->prepare("
    SELECT b.*, c.full_name AS client_name, s.name AS service_name, s.duration_minutes, t.full_name AS therapist_name,
           se.status AS session_status, se.started_at, se.ended_at
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    JOIN therapists t ON t.therapist_id = b.therapist_id
    LEFT JOIN sessions se ON se.booking_id = b.booking_id
    WHERE b.booking_date = ? AND b.status IN ('pending','confirmed','completed')
    ORDER BY b.start_time
");
$stmt->execute([$viewDate]);
$rows = $stmt->fetchAll();

$groups = ['in_progress' => [], 'waiting' => [], 'done' => []];
foreach ($rows as $r) {
    $ss = $r['session_status'] ?? 'not_started';
    if ($ss === 'in_progress') $groups['in_progress'][] = $r;
    elseif ($ss === 'completed' || $r['status'] === 'completed') $groups['done'][] = $r;
    else $groups['waiting'][] = $r;
}
$isToday = $viewDate === date('Y-m-d');

admin_header('Sessions', e(fmt_date($viewDate, 'l, F j')) . ' · Start a session when the client is ready, end it when they leave.',
    '<form method="GET" class="day-nav"><input type="date" name="date" value="' . e($viewDate) . '" onchange="this.form.submit()" aria-label="Date"></form>');

function session_card(array $r, string $viewDate, bool $isToday): void {
    $ss = $r['session_status'] ?? 'not_started';
    ?>
    <article class="session <?= $ss === 'in_progress' ? 'is-live' : '' ?>">
      <div class="session-time tnum"><?= e(fmt_time($r['start_time'])) ?><span><?= (int)$r['duration_minutes'] ?> min</span></div>
      <div class="session-main">
        <strong><a href="booking.php?id=<?= urlencode($r['booking_id']) ?>"><?= e($r['client_name']) ?></a></strong>
        <span class="sub"><?= e($r['service_name']) ?> · <?= e($r['therapist_name']) ?></span>
        <?php if ($ss === 'in_progress'): ?>
          <span class="timer" data-start="<?= e(date('c', strtotime($r['started_at']))) ?>" data-minutes="<?= (int)$r['duration_minutes'] ?>">Started <?= e(fmt_time($r['started_at'])) ?></span>
        <?php elseif ($ss === 'completed' || $r['status'] === 'completed'): ?>
          <span class="sub"><?= $r['ended_at'] ? 'Finished ' . e(fmt_time($r['ended_at'])) : 'Completed' ?></span>
        <?php endif; ?>
      </div>
      <form method="POST" class="session-actions">
        <?= csrf_field() ?>
        <input type="hidden" name="booking_id" value="<?= e($r['booking_id']) ?>">
        <?php if ($ss === 'in_progress'): ?>
          <button name="action" value="end" class="btn btn-dark"><?= icon('stop', 14) ?> End session</button>
        <?php elseif ($ss !== 'completed' && $r['status'] !== 'completed'): ?>
          <?php if ($isToday): ?><button name="action" value="start" class="btn btn-primary"><?= icon('play', 14) ?> Start</button><?php endif; ?>
          <button name="action" value="no_show" class="btn btn-ghost btn-sm" onclick="return confirm('Mark <?= e(addslashes($r['client_name'])) ?> as a no-show?')">No-show</button>
        <?php else: ?>
          <span class="done-mark"><?= icon('check', 16) ?> Done</span>
        <?php endif; ?>
      </form>
    </article>
<?php }
?>

<?php if (!$rows): ?>
  <p class="empty card">No appointments on this day.</p>
<?php endif; ?>

<?php foreach (['in_progress' => 'In session now', 'waiting' => 'Up next', 'done' => 'Finished'] as $key => $label):
  if (!$groups[$key]) continue; ?>
  <section class="session-group">
    <h2><?= $label ?> <span class="count"><?= count($groups[$key]) ?></span></h2>
    <?php foreach ($groups[$key] as $r) session_card($r, $viewDate, $isToday); ?>
  </section>
<?php endforeach; ?>

<?php admin_footer(); ?>
