<?php
/** Payments — verify pending GCash receipts AND browse all payment records. */
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();

// Two views: 'pending' (the verification queue) and 'records' (everything).
$views = ['pending', 'records'];
$view = in_array($_GET['view'] ?? '', $views, true) ? $_GET['view'] : 'pending';

$url = static function (array $over = []) use ($view) {
    $p = array_merge([
        'view'   => $view,
        'status' => $_GET['status'] ?? '',
        'method' => $_GET['method'] ?? '',
        'q'      => $_GET['q'] ?? '',
    ], $over);
    return 'payments.php?' . http_build_query(array_filter($p));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = $_POST['booking_id'] ?? '';
    $action = $_POST['action'] ?? '';

    if ($action === 'approve') {
        $pdo->prepare("UPDATE bookings SET payment_status = 'paid', status = 'confirmed', paid_at = NOW() WHERE booking_id = ? AND payment_status = 'pending'")
            ->execute([$id]);
        log_booking_activity($id, 'payment', 'GCash — Approved');
        flash("Payment for $id approved. The booking is now confirmed.");
    } elseif ($action === 'reject') {
        $pdo->prepare("UPDATE bookings SET payment_status = 'rejected' WHERE booking_id = ? AND payment_status = 'pending'")
            ->execute([$id]);
        log_booking_activity($id, 'payment', 'GCash — Rejected');
        flash("Payment for $id rejected. The client will see this status on their booking page.", 'error');
    } elseif ($action === 'record') {
        // Manual payment recording (e.g. cash received at the studio).
        $method  = ($_POST['payment_method'] ?? '') === 'gcash' ? 'gcash' : 'cash';
        $pstatus = in_array($_POST['payment_status'] ?? '', ['paid', 'pending', 'rejected', 'refunded'], true) ? $_POST['payment_status'] : 'paid';
        $ref     = clean_gcash_ref($_POST['payment_ref'] ?? '') ?: null;
        $pdo->prepare("UPDATE bookings SET payment_method = ?, payment_status = ?, payment_ref = ?,
                           paid_at = CASE WHEN ? = 'paid' THEN COALESCE(paid_at, NOW()) ELSE NULL END,
                           status  = CASE WHEN ? = 'paid' AND status = 'pending' THEN 'confirmed' ELSE status END
                           WHERE booking_id = ?")
            ->execute([$method, $pstatus, $ref, $pstatus, $pstatus, $id]);
        log_booking_activity($id, 'payment', payment_method_label($method) . ' — ' . payment_status_label($pstatus));
        flash('Payment recorded: ' . payment_method_label($method) . ' — ' . strtolower(payment_status_label($pstatus)) . ' for ' . $id . '.');
    }
    redirect($url(['view' => $view]));
}

// Bookings that still need a payment recorded (everything not yet settled).
$unpaid = $pdo->query("
    SELECT b.booking_id, b.booking_date, b.start_time, b.status, b.payment_status, b.amount,
           c.full_name AS client_name, s.name AS service_name
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    WHERE b.payment_status NOT IN ('paid', 'refunded')
    ORDER BY b.booking_date ASC, b.start_time ASC
")->fetchAll();

// Automatic receipt check: as soon as this page opens, read any screenshots
// that don't have a result yet, so the verdict below is ready. Reading only —
// it never approves a payment; a person still clicks the buttons.
if (ocr_enabled()) {
    $todo = $pdo->query("SELECT booking_id, payment_proof FROM bookings
                         WHERE payment_status = 'pending' AND payment_proof IS NOT NULL AND payment_proof <> ''
                           AND (ocr_status IS NULL OR ocr_status = '')")->fetchAll();
    foreach ($todo as $t) {
        try { ocr_store_result($t['booking_id'], ocr_read_image(PAYMENT_PROOF_DIR . '/' . $t['payment_proof'])); }
        catch (Throwable $ex) { error_log('OCR failed for ' . $t['booking_id'] . ': ' . $ex->getMessage()); }
    }
}

$pending = $pdo->query("
    SELECT b.*, c.full_name AS client_name, c.phone AS client_phone, s.name AS service_name
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    WHERE b.payment_status = 'pending'
    ORDER BY b.created_at DESC
")->fetchAll();

/* ---- Records: every payment-related row, filterable ---- */
$fStatus = $_GET['status'] ?? '';
$fMethod = $_GET['method'] ?? '';
$q       = trim($_GET['q'] ?? '');
$recSql = "
    SELECT b.booking_id, b.booking_date, b.start_time, b.status, b.payment_method,
           b.payment_status, b.payment_ref, b.payment_submission_id, b.payment_submitted_at,
           b.paid_at, b.amount, b.payment_proof,
           c.full_name AS client_name, s.name AS service_name
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    WHERE 1=1";
$params = [];
if (in_array($fStatus, ['paid', 'pending', 'rejected', 'refunded', 'unpaid'], true)) {
    $recSql .= ' AND b.payment_status = ?';
    $params[] = $fStatus;
}
if (in_array($fMethod, ['cash', 'gcash'], true)) {
    $recSql .= ' AND b.payment_method = ?';
    $params[] = $fMethod;
}
if ($q !== '') {
    $recSql .= ' AND (b.booking_id LIKE ? OR c.full_name LIKE ? OR b.payment_ref LIKE ?)';
    $like = "%$q%";
    array_push($params, $like, $like, $like);
}
$recSql .= ' ORDER BY COALESCE(b.paid_at, b.payment_submitted_at, b.created_at) DESC LIMIT 500';
$recStmt = $pdo->prepare($recSql);
$recStmt->execute($params);
$records = $recStmt->fetchAll();

$count = count($pending);
$subtitle = $view === 'pending'
    ? ($count ? "$count waiting for verification" : 'All clear')
    : count($records) . ' payment record' . (count($records) === 1 ? '' : 's');
$recAct = '<button class="btn btn-primary btn-sm" type="button" data-open="recordDialog">' . icon('plus', 16) . ' Record payment</button>';
admin_header('Payments', $subtitle, $recAct);
echo ocr_style();
?>

<!-- View switcher -->
<div class="segmented" role="tablist" aria-label="Payments view">
  <?php foreach (['pending' => 'Pending verification', 'records' => 'Records'] as $v => $lbl): ?>
    <a href="<?= e($url(['view' => $v])) ?>" <?= $view === $v ? 'aria-current="page"' : '' ?>><?= $lbl ?><?php if ($v === 'pending' && $count): ?> <span class="sb-count"><?= $count ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</div>

<!-- Record a manual payment (cash at the studio, GCash confirmed in-app, etc.) -->
<dialog id="recordDialog" class="dialog">
  <form method="POST">
    <?= csrf_field() ?><input type="hidden" name="action" value="record">
    <div class="dialog-head"><h2>Record a payment</h2><button type="button" class="btn btn-icon" data-close aria-label="Close"><?= icon('x') ?></button></div>
    <p class="sub">Log a payment received outside the online flow (for example, cash paid at the studio).</p>
    <div class="form-grid">
      <div class="span-3">
        <label for="record_id">Booking</label>
        <?php if (!$unpaid): ?>
          <p class="sub">All bookings are already paid or refunded.</p>
        <?php else: ?>
          <select name="booking_id" id="record_id" required>
            <option value="">Select a booking…</option>
            <?php foreach ($unpaid as $u): ?>
              <option value="<?= e($u['booking_id']) ?>" data-amount="<?= e($u['amount']) ?>">
                <?= e($u['booking_id']) ?> · <?= e($u['client_name']) ?> · <?= e($u['service_name']) ?> · <?= e(fmt_date($u['booking_date'], 'M j')) ?> <?= e(fmt_time($u['start_time'])) ?> · <?= e(money($u['amount'])) ?> (<?= e(payment_status_label($u['payment_status'])) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>
      <div>
        <label for="record_method">Payment method</label>
        <select name="payment_method" id="record_method">
          <option value="cash">Cash</option>
          <option value="gcash">GCash</option>
        </select>
      </div>
      <div>
        <label for="record_status">Payment status</label>
        <select name="payment_status" id="record_status">
          <option value="paid">Paid</option>
          <option value="pending">Pending</option>
          <option value="rejected">Rejected</option>
          <option value="refunded">Refunded</option>
        </select>
      </div>
      <div>
        <label for="record_ref">Reference number <span class="sub">(optional)</span></label>
        <input type="text" name="payment_ref" id="record_ref" placeholder="GCash ref. no.">
      </div>
    </div>
    <div class="dialog-foot">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button type="submit" class="btn btn-primary" <?= $unpaid ? '' : 'disabled' ?>>Record payment</button>
    </div>
  </form>
</dialog>

<?php /* ======================== PENDING VERIFICATION ======================== */ ?>
<?php if ($view === 'pending'): ?>

<?php if (!$pending): ?>
  <p class="empty card"><?= icon('check', 24) ?><br>No pending GCash payments to check. All set!</p>
<?php else: ?>
<div class="stack">
  <?php foreach ($pending as $b): ?>
    <article class="card payment-check">
      <div class="payment-check-main">
        <div class="payment-info">
          <header>
            <strong><?= e($b['client_name']) ?></strong>
            <span class="sub"><?= e($b['booking_id']) ?> · <?= e($b['service_name']) ?></span>
          </header>
          <dl class="dl dl-sm">
            <div><dt>Appointment</dt><dd><?= e(fmt_date($b['booking_date'], 'D, M j')) ?> at <?= e(fmt_time($b['start_time'])) ?></dd></div>
            <div><dt>Expected booking amount</dt><dd><strong><?= e(money($b['amount'])) ?></strong></dd></div>
            <div><dt>Submitted amount (OCR)</dt><dd><?= $b['ocr_amount'] !== null ? e(money($b['ocr_amount'])) : 'Not read' ?></dd></div>
            <div><dt>GCash reference (entered/OCR)</dt><dd class="tnum"><?= e(booking_payment_reference($b) ?: 'Not read') ?></dd></div>
            <div><dt>Payment submitted</dt><dd class="sub"><?= !empty($b['payment_submitted_at']) ? e(date('M j, g:i A', strtotime($b['payment_submitted_at']))) : 'Unavailable' ?></dd></div>
            <?php if (!empty($b['payment_submission_id'])): ?><div><dt>Submission ID</dt><dd class="tnum"><?= e($b['payment_submission_id']) ?></dd></div><?php endif; ?>
          </dl>
          <?php $auto = ocr_auto_check($b); ?>
          <div class="ocr-verdict ov-<?= e($auto['verdict']) ?>">
            <?= icon($auto['verdict'] === 'match' ? 'check' : ($auto['verdict'] === 'none' ? 'image' : 'search'), 18) ?>
            <div>
              <strong>Automatic check: <?= e($auto['headline']) ?></strong>
              <?php if ($auto['reasons']): ?>
                <ul><?php foreach ($auto['reasons'] as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul>
              <?php else: ?>
                <span>Everything we could read lines up with this booking. Confirm it in GCash, then approve.</span>
              <?php endif; ?>
            </div>
          </div>
          <?= ocr_readout($b, 'admin') ?>
          <form method="POST" class="payment-actions">
            <?= csrf_field() ?><input type="hidden" name="booking_id" value="<?= e($b['booking_id']) ?>">
            <button name="action" value="approve" class="btn btn-primary"><?= icon('check', 16) ?> Approve payment</button>
            <button name="action" value="reject" class="btn btn-ghost" onclick="return confirm('Reject this payment? The client will be asked to re-submit or pay cash.')">Reject payment</button>
            <?php if ($b['payment_proof']): ?><a href="proof.php?id=<?= urlencode($b['booking_id']) ?>" target="_blank" rel="noopener" class="btn btn-ghost">View receipt</a><?php endif; ?>
            <a href="booking.php?id=<?= urlencode($b['booking_id']) ?>" class="btn btn-ghost">Details</a>
          </form>
        </div>
        
        <?php if ($b['payment_proof']): ?>
          <div class="payment-proof">
            <a href="proof.php?id=<?= urlencode($b['booking_id']) ?>" target="_blank" title="Open full image">
              <img src="proof.php?id=<?= urlencode($b['booking_id']) ?>" alt="Client-uploaded GCash transaction receipt">
            </a>
          </div>
        <?php else: ?>
          <div class="payment-proof no-proof">
            <?= icon('image', 32) ?>
            <span>No screenshot<br>uploaded</span>
          </div>
        <?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php /* ============================= RECORDS ============================= */ ?>
<?php else: ?>

<form method="GET" class="filter-bar">
  <div><label>Status</label><select name="status" onchange="this.form.submit()">
    <option value="">All</option>
    <?php foreach (['paid' => 'Paid', 'pending' => 'Pending', 'rejected' => 'Rejected', 'refunded' => 'Refunded', 'unpaid' => 'Unpaid'] as $s => $l): ?>
      <option value="<?= $s ?>" <?= $fStatus === $s ? 'selected' : '' ?>><?= $l ?></option>
    <?php endforeach; ?>
  </select></div>
  <div><label>Method</label><select name="method" onchange="this.form.submit()">
    <option value="">All</option>
    <option value="cash" <?= $fMethod === 'cash' ? 'selected' : '' ?>>Cash</option>
    <option value="gcash" <?= $fMethod === 'gcash' ? 'selected' : '' ?>>GCash</option>
  </select></div>
  <div class="span-2"><label>Search</label><input type="search" name="q" value="<?= e($q) ?>" placeholder="Booking ID, client, or reference…"></div>
  <input type="hidden" name="view" value="records">
  <button class="btn btn-ghost">Filter</button>
</form>

<section class="card">
  <div class="card-head"><h2>Payment records</h2><span class="sub">Most recent first · capped at 500</span></div>
  <?php if (!$records): ?>
    <p class="empty">No payment records match your filters.</p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <th>Booking</th><th>Client</th><th>Treatment</th><th>Method</th><th>Status</th>
      <th>Amount</th><th>Reference</th><th>Submitted / Paid</th><th>Appointment</th><th></th>
    </tr></thead>
    <tbody>
      <?php foreach ($records as $r): ?>
        <tr>
          <td class="nowrap"><strong><?= e($r['booking_id']) ?></strong>
            <?php if (!empty($r['payment_submission_id'])): ?><div class="sub tnum"><?= e($r['payment_submission_id']) ?></div><?php endif; ?>
          </td>
          <td><?= e($r['client_name']) ?></td>
          <td><?= e($r['service_name']) ?></td>
          <td><?= e(payment_method_label($r['payment_method'])) ?></td>
          <td><?= payment_badge($r['payment_status']) ?></td>
          <td class="nowrap tnum right"><?= e(money($r['amount'])) ?></td>
          <td class="nowrap tnum"><?= e($r['payment_ref'] ?: '—') ?></td>
          <td class="nowrap sub">
            <?php if (!empty($r['paid_at'])): ?>Paid <?= e(date('M j, g:i A', strtotime($r['paid_at']))) ?><br><?php endif; ?>
            <?php if (!empty($r['payment_submitted_at'])): ?>Submitted <?= e(date('M j, g:i A', strtotime($r['payment_submitted_at']))) ?><?php elseif (empty($r['paid_at'])): ?>—<?php endif; ?>
          </td>
          <td class="nowrap"><?= e(fmt_date($r['booking_date'], 'M j')) ?><br><?= e(fmt_time($r['start_time'])) ?></td>
          <td class="nowrap right">
            <?php if ($r['payment_proof']): ?><a href="proof.php?id=<?= urlencode($r['booking_id']) ?>" target="_blank" rel="noopener" class="link">Receipt</a> · <?php endif; ?>
            <a href="booking.php?id=<?= urlencode($r['booking_id']) ?>" class="link">Open</a>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php endif; ?>

<?php admin_footer(); ?>
