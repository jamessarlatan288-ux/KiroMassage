<?php
/** One booking: details, status, move, notes. */
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();

$b = find_booking($_GET['id'] ?? $_POST['booking_id'] ?? '');
if (!$b) { flash('Booking not found.', 'error'); redirect('bookings.php'); }
$id = $b['booking_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'status' && in_array($_POST['status'] ?? '', ALL_STATUSES, true)) {
        $pdo->prepare('UPDATE bookings SET status = ? WHERE booking_id = ?')->execute([$_POST['status'], $id]);
        log_booking_activity($id, 'status', 'Changed to ' . status_label($_POST['status']));
        flash('Status changed to ' . strtolower(status_label($_POST['status'])) . '.');
    }
    if ($action === 'payment') {
        $method = ($_POST['payment_method'] ?? '') === 'gcash' ? 'gcash' : 'cash';
        $pstatus = in_array($_POST['payment_status'] ?? '', ['unpaid', 'pending', 'paid', 'rejected', 'refunded'], true) ? $_POST['payment_status'] : 'unpaid';
        $ref = clean_gcash_ref($_POST['payment_ref'] ?? '') ?: null;
        $pdo->prepare("UPDATE bookings SET payment_method = ?, payment_status = ?, payment_ref = ?,
                       paid_at = CASE WHEN ? = 'paid' THEN COALESCE(paid_at, NOW()) ELSE paid_at END,
                       status = CASE WHEN ? = 'paid' AND status = 'pending' THEN 'confirmed' ELSE status END
                       WHERE booking_id = ?")
            ->execute([$method, $pstatus, $ref, $pstatus, $pstatus, $id]);
        log_booking_activity($id, 'payment', payment_method_label($method) . ' — ' . payment_status_label($pstatus));
        flash('Payment updated: ' . payment_method_label($method) . ' — ' . strtolower(payment_status_label($pstatus)) . '.');
    }
    if ($action === 'notes') {
        $pdo->prepare('UPDATE bookings SET notes = ? WHERE booking_id = ?')->execute([trim($_POST['notes'] ?? '') ?: null, $id]);
        flash('Notes saved.');
    }
    if ($action === 'move') {
        $tid = (int)($_POST['therapist_id'] ?? 0);
        $date = $_POST['booking_date'] ?? '';
        $time = $_POST['start_time'] ?? '';
        if (!valid_date($date) || !valid_time($time) || !$tid) {
            flash('Pick a therapist, date and time.', 'error');
        } elseif (!slot_is_available($tid, $date, $time, (int)$b['duration_minutes'], $id, true)) {
            flash('That time isn’t free. Choose one of the listed times.', 'error');
        } else {
            $start = substr($time, 0, 5) . ':00';
            $end = date('H:i:s', strtotime($start) + $b['duration_minutes'] * 60);
            $pdo->prepare('UPDATE bookings SET therapist_id = ?, booking_date = ?, start_time = ?, end_time = ? WHERE booking_id = ?')
                ->execute([$tid, $date, $start, $end, $id]);
            $st = $pdo->prepare('SELECT full_name FROM therapists WHERE therapist_id = ?');
            $st->execute([$tid]);
            log_booking_activity($id, 'reschedule', 'Moved to ' . fmt_date($date, 'D, M j, Y') . ' at ' . fmt_time($start) . ' with ' . (string)$st->fetchColumn());
            flash('Booking moved to ' . fmt_date($date, 'D, M j') . ' at ' . fmt_time($start) . '.');
        }
    }
    redirect('booking.php?id=' . urlencode($id));
}

$stmt = $pdo->prepare('SELECT * FROM sessions WHERE booking_id = ?');
$stmt->execute([$id]);
$session = $stmt->fetch();

$stmt = $pdo->prepare("SELECT COUNT(*) AS visits, MIN(booking_date) AS first FROM bookings WHERE client_id = ? AND status = 'completed'");
$stmt->execute([$b['client_id']]);
$history = $stmt->fetch();

$stmt = $pdo->prepare('SELECT * FROM reviews WHERE booking_id = ?');
$stmt->execute([$id]);
$review = $stmt->fetch();

$stmt = $pdo->prepare("SELECT t.therapist_id, t.full_name FROM therapists t JOIN therapist_services ts ON ts.therapist_id = t.therapist_id
                       WHERE ts.service_id = ? AND t.is_active = 1 ORDER BY t.full_name");
$stmt->execute([$b['service_id']]);
$eligible = $stmt->fetchAll();

$activity = booking_activity($id);
$extensions = session_extensions_for($id);

// Therapist names for the extension audit trail (recorded by id at the time).
$extNames = [];
if ($extensions) {
    $ids = [];
    foreach ($extensions as $x) { $ids[] = (int)$x['original_therapist_id']; $ids[] = (int)$x['assigned_therapist_id']; }
    $ids = array_values(array_unique(array_filter($ids)));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stn = $pdo->prepare("SELECT therapist_id, full_name FROM therapists WHERE therapist_id IN ($in)");
        $stn->execute($ids);
        foreach ($stn->fetchAll() as $t) $extNames[(int)$t['therapist_id']] = $t['full_name'];
    }
}

admin_header($b['client_name'], e($id) . ' · ' . e($b['service_name']) . ' · ' . e(fmt_date($b['booking_date'], 'D, M j')),
    '<a href="bookings.php?date=' . e($b['booking_date']) . '" class="btn btn-ghost">' . icon('back', 16) . ' Back to schedule</a>');
?>
<div class="grid-2-1">
  <div class="stack">
    <section class="card">
      <div class="card-head"><h2>Appointment</h2><?= status_badge($b['status']) ?></div>
      <dl class="dl">
        <div><dt>When</dt><dd><?= e(fmt_date($b['booking_date'], 'l, F j, Y')) ?>, <?= e(fmt_time($b['start_time'])) ?> – <?= e(fmt_time($b['end_time'])) ?></dd></div>
        <div><dt>Treatment</dt><dd><?= e($b['service_name']) ?> · <?= (int)$b['duration_minutes'] ?> min · <?= e(money($b['amount'] ?? $b['price'])) ?></dd></div>
        <div><dt>Therapist</dt><dd><?= e($b['therapist_name']) ?></dd></div>
        <div><dt>Scheduling</dt><dd><?= $b['source'] === 'walk_in' ? 'Walk-in at the desk' : e(scheduling_method_label($b['scheduling_method'])) ?></dd></div>
        <div><dt>Booked</dt><dd><?= $b['source'] === 'walk_in' ? 'Walk-in at the desk' : 'Online' ?>, <?= e(date('M j, g:i A', strtotime($b['created_at']))) ?></dd></div>
        <div><dt>Session</dt><dd><?php
          if (!$session || $session['status'] === 'not_started') echo 'Not started';
          elseif ($session['status'] === 'in_progress') echo 'In progress since ' . e(fmt_time($session['started_at']));
          else echo 'Ran ' . e(fmt_time($session['started_at'])) . ' – ' . e(fmt_time($session['ended_at']));
        ?></dd></div>
      </dl>
      <form method="POST" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="status">
        <label for="st">Change status</label>
        <select name="status" id="st"><?php foreach (ALL_STATUSES as $st): ?><option value="<?= $st ?>" <?= $st === $b['status'] ? 'selected' : '' ?>><?= status_label($st) ?></option><?php endforeach; ?></select>
        <button class="btn btn-ghost">Save status</button>
        <?php if ($b['booking_date'] === date('Y-m-d') && in_array($b['status'], ['pending', 'confirmed'], true)): ?>
          <a href="sessions.php" class="btn btn-primary"><?= icon('play', 14) ?> Go to sessions</a>
        <?php endif; ?>
      </form>
    </section>

    <?php if (in_array($b['status'], ['pending', 'confirmed'], true)): ?>
    <section class="card">
      <div class="card-head"><h2>Move or reassign</h2></div>
      <form method="POST" class="form-grid form-grid-3" id="moveForm" data-service="<?= (int)$b['service_id'] ?>" data-exclude="<?= e($id) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="move">
        <div><label for="m_t">Therapist</label><select name="therapist_id" id="m_t">
          <?php foreach ($eligible as $t): ?><option value="<?= $t['therapist_id'] ?>" <?= $t['therapist_id'] == $b['therapist_id'] ? 'selected' : '' ?>><?= e($t['full_name']) ?></option><?php endforeach; ?>
        </select></div>
        <div><label for="m_d">Date</label><input type="date" name="booking_date" id="m_d" value="<?= e($b['booking_date']) ?>"></div>
        <div><label for="m_s">Time</label><select name="start_time" id="m_s" data-current="<?= e(substr($b['start_time'], 0, 5)) ?>"></select></div>
        <div class="span-3"><button class="btn btn-primary">Move booking</button></div>
      </form>
    </section>
    <?php endif; ?>

    <section class="card">
      <div class="card-head"><h2>Payment</h2><?= payment_badge($b['payment_status']) ?></div>
      <dl class="dl">
        <div><dt>Amount</dt><dd class="tnum"><strong><?= e(money($b['amount'] ?? $b['price'])) ?></strong></dd></div>
        <div><dt>Method</dt><dd><?= e(payment_method_label($b['payment_method'])) ?><?= $b['payment_method'] === 'cash' && $b['payment_status'] === 'unpaid' ? ' <span class="sub">(collect at the studio)</span>' : '' ?></dd></div>
        <?php if ($b['payment_ref']): ?><div><dt>GCash ref.</dt><dd class="tnum"><?= e($b['payment_ref']) ?></dd></div><?php endif; ?>
        <?php if ($b['payment_proof']): ?><div><dt>Screenshot</dt><dd><a href="proof.php?id=<?= urlencode($id) ?>" target="_blank" class="proof-thumb"><img src="proof.php?id=<?= urlencode($id) ?>" alt="GCash receipt"></a></dd></div><?php endif; ?>
        <?php if ($b['paid_at']): ?><div><dt>Paid</dt><dd><?= e(date('M j, Y g:i A', strtotime($b['paid_at']))) ?></dd></div><?php endif; ?>
      </dl>
      <?= ocr_readout($b, 'admin') ?>
      <?php if ($b['payment_status'] === 'pending'): ?>
        <p class="notice"><?= icon('wallet', 16) ?> Waiting for you to check this GCash payment — approve it on the <a href="payments.php">Payments</a> page or below.</p>
      <?php endif; ?>
      <form method="POST" class="form-grid form-grid-4">
        <?= csrf_field() ?><input type="hidden" name="action" value="payment">
        <div><label for="pm">Method</label><select name="payment_method" id="pm"><option value="cash" <?= $b['payment_method'] === 'cash' ? 'selected' : '' ?>>Cash</option><option value="gcash" <?= $b['payment_method'] === 'gcash' ? 'selected' : '' ?>>GCash</option></select></div>
        <div><label for="ps">Status</label><select name="payment_status" id="ps">
          <?php foreach (['unpaid', 'pending', 'paid', 'rejected', 'refunded'] as $st): ?><option value="<?= $st ?>" <?= $b['payment_status'] === $st ? 'selected' : '' ?>><?= e(payment_status_label($st)) ?></option><?php endforeach; ?>
        </select></div>
        <div><label for="pr">GCash ref. <span class="sub">if any</span></label><input type="text" name="payment_ref" id="pr" value="<?= e($b['payment_ref']) ?>" inputmode="numeric"></div>
        <div class="align-end"><button class="btn btn-ghost">Save payment</button></div>
      </form>
    </section>

    <?php if ($review): ?>
    <section class="card">
      <div class="card-head"><h2>Client’s rating</h2><a href="feedback.php?for=therapist&amp;t=<?= (int)$b['therapist_id'] ?>" class="link">All reviews <?= icon('arrow', 14) ?></a></div>
      <p><?= stars((float)$review['rating']) ?> <strong><?= (int)$review['rating'] ?>/5</strong> <?= $review['is_visible'] ? '' : '<span class="badge badge-no_show">Hidden</span>' ?></p>
      <?php if ($review['comment']): ?><p><?= nl2br(e($review['comment'])) ?></p><?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="card">
      <div class="card-head"><h2>Notes</h2><span class="sub">Visible to staff only. Client’s own notes from booking appear here too.</span></div>
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="notes">
        <textarea name="notes" rows="3" placeholder="e.g. Prefers light pressure, avoid lower back"><?= e($b['notes']) ?></textarea>
        <button class="btn btn-ghost mt-s">Save notes</button>
      </form>
    </section>

    <section class="card">
      <div class="card-head"><h2>Session extensions</h2><span class="sub">Extra time added to this booking</span></div>
      <?php if (!$extensions): ?>
        <p class="sub">No extension was requested for this booking.</p>
      <?php else: ?>
        <ul class="activity-list">
          <?php foreach ($extensions as $x):
            $origId = (int)$x['original_therapist_id'];
            $assId  = (int)$x['assigned_therapist_id'];
            $origName = $extNames[$origId] ?? ('#' . $origId);
            $alts = $x['alternatives'] ? json_decode($x['alternatives'], true) : [];
            $altNames = is_array($alts) ? array_map(fn($a) => $a['name'] ?? '', $alts) : [];
            $altNames = array_values(array_filter($altNames));
          ?>
            <li>
              <span class="a-when"><?= e(date('M j, g:i A', strtotime($x['created_at']))) ?></span>
              <span>
                <strong>+<?= (int)$x['requested_minutes'] ?> min</strong> with <?= e($x['assigned_therapist_name'] ?: ('#' . $assId)) ?>
                <?php if ($assId !== $origId): ?><span class="a-actor">(original: <?= e($origName) ?>)</span><?php endif; ?>
                — <?= e(money($x['charged_amount'])) ?>
                <span class="badge badge-<?= $x['status'] === 'approved' ? 'confirmed' : 'cancelled' ?>"><?= e(ucfirst($x['status'])) ?></span>
                <?php if ($x['requester']): ?><span class="a-actor">by <?= e($x['requester']) ?> (<?= e($x['requester_role']) ?>)</span><?php endif; ?>
                <?php if ($altNames): ?><span class="a-actor">Alternatives offered: <?= e(implode(', ', $altNames)) ?></span><?php endif; ?>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-head"><h2>Activity</h2><span class="sub">Who changed what, and when</span></div>
      <?php if (!$activity): ?>
        <p class="sub">No activity recorded yet.</p>
      <?php else: ?>
        <ul class="activity-list">
          <?php foreach ($activity as $a): ?>
            <li>
              <span class="a-when"><?= e(date('M j, g:i A', strtotime($a['created_at']))) ?></span>
              <span><strong><?= e(ucfirst($a['action'])) ?></strong><?= $a['detail'] ? ' — ' . e($a['detail']) : '' ?><?= $a['actor'] ? ' <span class="a-actor">by ' . e($a['actor']) . '</span>' : '' ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </div>

  <section class="card">
    <div class="card-head"><h2>Client</h2></div>
    <div class="client-card">
      <span class="avatar"><?= e(initials($b['client_name'])) ?></span>
      <div><strong><?= e($b['client_name']) ?></strong><div class="sub"><?= (int)$history['visits'] ?> completed visit<?= $history['visits'] == 1 ? '' : 's' ?><?= $history['first'] ? ' since ' . e(fmt_date($history['first'], 'M Y')) : '' ?></div></div>
    </div>
    <dl class="dl">
      <div><dt>Mobile</dt><dd><a href="tel:<?= e($b['client_phone']) ?>"><?= e($b['client_phone']) ?></a></dd></div>
      <div><dt>Email</dt><dd><?= $b['client_email'] ? '<a href="mailto:' . e($b['client_email']) . '">' . e($b['client_email']) . '</a>' : '<span class="sub">—</span>' ?></dd></div>
    </dl>
    <a href="clients.php?id=<?= (int)$b['client_id'] ?>" class="link">See booking history <?= icon('arrow', 14) ?></a>
  </section>
</div>
<?php admin_footer(); ?>
