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

    if ($b && $action === 'extend') {
        $minutes     = (int)($_POST['minutes'] ?? 0);
        $therapistId = (int)($_POST['therapist_id'] ?? 0) ?: (int)$b['therapist_id'];

        $stmt = $pdo->prepare('SELECT full_name FROM therapists WHERE therapist_id = ?');
        $stmt->execute([$therapistId]);
        $therapistName = (string)$stmt->fetchColumn();

        // The extension starts when the booked slot ends — or now, if it has overrun.
        $startTs = max(strtotime($b['booking_date'] . ' ' . $b['end_time']), time());
        $start   = date('H:i', $startTs);
        $origId  = (int)$b['therapist_id'];

        if ($minutes < 5 || $minutes > MAX_EXTENSION_MINUTES) {
            flash('Choose an extension between 5 and ' . MAX_EXTENSION_MINUTES . ' minutes (2 hours).', 'error');
        } elseif (!in_array($b['status'], ['pending', 'confirmed'], true)) {
            flash('This booking is finished — it can’t be extended.', 'error');
        } elseif (!$therapistName) {
            flash('Pick a therapist for the extra time.', 'error');
        } elseif (!therapist_free_for_window($therapistId, $b['booking_date'], $start, $minutes, $bookingId)) {
            // Re-checked here too, so two staff extending at once can’t overlap.
            flash('That window is no longer free for ' . $therapistName . '. Choose another therapist.', 'error');
        } else {
            $alternatives = extension_alternatives((int)$b['service_id'], $origId, $b['booking_date'], $start, $minutes);
            $charge       = extension_charge($b, $minutes);
            $oldEnd       = substr($b['end_time'], 0, 5);
            $newEnd       = date('H:i:s', strtotime($b['booking_date'] . ' ' . $b['end_time']) + $minutes * 60);
            $newAmount    = round((float)($b['amount'] ?? $b['price'] ?? 0) + $charge, 2);
            $admin        = current_admin();
            try {
                $pdo->beginTransaction();
                // Keep the calendar truthful: the extra time belongs to whoever performs it.
                $pdo->prepare('UPDATE bookings SET end_time = ?, amount = ?, therapist_id = ? WHERE booking_id = ?')
                    ->execute([$newEnd, $newAmount, $therapistId, $bookingId]);
                $pdo->prepare('UPDATE sessions SET extension_minutes = extension_minutes + ? WHERE booking_id = ?')
                    ->execute([$minutes, $bookingId]);
                $sid = $pdo->prepare('SELECT session_id FROM sessions WHERE booking_id = ?');
                $sid->execute([$bookingId]);
                $sessionId = (int)$sid->fetchColumn() ?: null;
                $pdo->prepare("INSERT INTO session_extensions
                    (booking_id, session_id, requested_minutes, original_therapist_id, assigned_therapist_id,
                     assigned_therapist_name, requester, requester_role, alternatives, charged_amount, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'staff', ?, ?, 'approved')")
                    ->execute([$bookingId, $sessionId, $minutes, $origId, $therapistId, $therapistName,
                               $admin['username'] ?? 'staff', $alternatives ? json_encode($alternatives) : null, $charge]);
                $pdo->commit();
                log_booking_activity($bookingId, 'extend',
                    'Added ' . $minutes . ' min with ' . $therapistName . ' (' . $oldEnd . ' → ' . substr($newEnd, 0, 5) . '), +' . money($charge),
                    $admin['username'] ?? '');
                flash('Extended ' . $b['client_name'] . '’s session by ' . $minutes . ' minutes — now ends at ' . fmt_time($newEnd) . '.');
            } catch (Throwable $ex) {
                $pdo->rollBack();
                flash('Could not extend the session: ' . $ex->getMessage(), 'error');
            }
        }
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
          <button name="action" value="end" class="btn btn-dark" data-extend-open data-booking="<?= e($r['booking_id']) ?>" data-client="<?= e($r['client_name']) ?>" data-therapist="<?= e($r['therapist_name']) ?>" data-end="<?= e($r['end_time']) ?>" data-intent="end"><?= icon('stop', 14) ?> End session</button>
          <button type="button" class="btn btn-ghost btn-sm" data-extend-open data-booking="<?= e($r['booking_id']) ?>" data-client="<?= e($r['client_name']) ?>" data-therapist="<?= e($r['therapist_name']) ?>" data-end="<?= e($r['end_time']) ?>" data-intent="extend"><?= icon('clock', 14) ?> Add time</button>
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

<?php if ($groups['in_progress']): ?>
<dialog id="extendDialog" class="dialog extend-dialog" aria-labelledby="exTitle">
  <form method="POST" id="extendForm" class="extend-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="extend">
    <input type="hidden" name="booking_id" id="exBookingId">
    <input type="hidden" name="minutes" id="exMinutes" value="30">
    <input type="hidden" name="therapist_id" id="exTherapistId">

    <header class="extend-head">
      <div>
        <h2 id="exTitle">Add time to the session</h2>
        <p class="extend-sub" id="exSub"></p>
      </div>
      <button type="button" class="extend-close" data-close aria-label="Close"><?= icon('x', 18) ?></button>
    </header>

    <div class="extend-block">
      <span class="extend-label">Extra time</span>
      <div class="extend-chips" id="exChips">
        <?php foreach ([15 => '15 min', 30 => '30 min', 45 => '45 min', 60 => '1 hour', 90 => '1 h 30', 120 => '2 hours'] as $m => $label): ?>
          <button type="button" data-min="<?= $m ?>"><?= $label ?></button>
        <?php endforeach; ?>
      </div>
      <div class="extend-slider">
        <input type="range" id="exRange" min="5" max="120" step="5" value="30" aria-label="Extension length in minutes">
        <output id="exOutput" class="tnum">30 min</output>
      </div>
      <p class="extend-limit" id="exLimit">Maximum 2 hours (120 min) per extension.</p>
    </div>

    <div class="extend-avail" id="exAvail" aria-live="polite"><span class="sub">Checking availability…</span></div>

    <fieldset class="extend-alt" id="exAlt" hidden>
      <legend>Choose another therapist</legend>
      <div id="exAltList"></div>
    </fieldset>

    <p class="extend-charge" id="exCharge" hidden></p>

    <footer class="extend-actions">
      <button type="submit" class="btn btn-primary" id="exConfirm" disabled>Add time</button>
      <button type="submit" class="btn btn-dark" form="extendEndForm" id="exEndNow">End session instead</button>
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
    </footer>
  </form>

  <form method="POST" id="extendEndForm" hidden>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="end">
    <input type="hidden" name="booking_id" id="exEndBookingId">
  </form>
</dialog>
<?php endif; ?>

<?php admin_footer(); ?>
