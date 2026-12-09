<?php
/** View one booking, move it to another time, or cancel it. */
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Manage booking';

$booking = find_booking($_GET['id'] ?? $_POST['booking_id'] ?? '');
if (!$booking || !booking_verified($booking)) {
    flash('Enter your Booking ID and phone number to manage a booking.', 'info');
    redirect('my-bookings.php');
}
$id = $booking['booking_id'];
$canChange = client_can_change($booking);
$hours = (int)get_rule('cancellation_hours', 3);

$stmt = get_db()->prepare('SELECT * FROM reviews WHERE booking_id = ?');
$stmt->execute([$id]);
$myReview = $stmt->fetch();
$isUpcoming = in_array($booking['status'], ['pending', 'confirmed'], true)
           && ($booking['booking_date'] . ' ' . $booking['end_time']) >= date('Y-m-d H:i:s');
$canPay = $isUpcoming && gcash_enabled() && in_array($booking['payment_status'], ['unpaid', 'rejected'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'review') {
        $rating = (int)($_POST['rating'] ?? 0);
        $comment = trim(mb_substr($_POST['comment'] ?? '', 0, 1000));
        if ($booking['status'] !== 'completed') {
            flash('You can rate a session once it’s completed.', 'error');
        } elseif ($myReview) {
            flash('You’ve already rated this session — thank you!', 'info');
        } elseif ($rating < 1 || $rating > 5) {
            flash('Choose from 1 to 5 stars.', 'error');
        } else {
            get_db()->prepare('INSERT INTO reviews (booking_id, therapist_id, client_id, rating, comment) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, $booking['therapist_id'], $booking['client_id'], $rating, $comment ?: null]);
            flash('Thank you! Your rating helps other clients choose a therapist.');
        }
        redirect('manage.php?id=' . urlencode($id));
    }
    if ($action === 'pay') {
        if (!$canPay) {
            flash('This booking can’t be paid online right now. You can pay at the studio.', 'error');
        } elseif ($err = submit_gcash_payment($id, $_POST['gcash_ref'] ?? '', $_FILES['gcash_proof'] ?? null)) {
            flash($err, 'error');
        } else {
            flash('Payment details sent. We’ll confirm once we’ve checked your GCash payment.');
        }
        redirect('manage.php?id=' . urlencode($id));
    }

    if (!$canChange) {
        flash("This booking can’t be changed online any more (changes close {$hours} hours before). Please call " . BUSINESS_PHONE . '.', 'error');
    } elseif ($action === 'cancel') {
        get_db()->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?")->execute([$id]);
        flash('Your booking has been cancelled.' . (in_array($booking['payment_status'], ['paid', 'pending'], true)
            ? ' Since you paid with GCash, we’ll contact you about your refund.' : ' We hope to see you another time.'));
    } elseif ($action === 'reschedule') {
        $date = $_POST['new_date'] ?? '';
        $time = $_POST['new_time'] ?? '';
        if (!valid_date($date) || !valid_time($time)) {
            flash('Pick a new date and time first.', 'error');
        } elseif (!slot_is_available((int)$booking['therapist_id'], $date, $time, (int)$booking['duration_minutes'], $id)) {
            flash('That time is no longer free. Please pick another.', 'error');
        } else {
            $start = substr($time, 0, 5) . ':00';
            $end = date('H:i:s', strtotime($start) + $booking['duration_minutes'] * 60);
            get_db()->prepare("UPDATE bookings SET booking_date = ?, start_time = ?, end_time = ? WHERE booking_id = ?")
                ->execute([$date, $start, $end, $id]);
            flash('Moved to ' . fmt_date($date, 'l, F j') . ' at ' . fmt_time($start) . '.');
        }
    }
    redirect('manage.php?id=' . urlencode($id));
}

include __DIR__ . '/includes/header.php';
?>
<section class="section">
  <div class="wrap narrow">
    <a href="my-bookings.php" class="link-back"><?= icon('back', 16) ?> My bookings</a>

    <div class="panel">
      <div class="panel-head">
        <h1 class="h2"><?= e($booking['service_name']) ?></h1>
        <?= status_badge($booking['status']) ?>
      </div>
      <?= booking_details_list($booking) ?>
    </div>

    <?php if ($booking['status'] === 'completed'): ?>
      <div class="panel" id="rate">
        <?php if ($myReview): ?>
          <h2 class="h3">Your rating</h2>
          <p><?= stars((float)$myReview['rating']) ?> <strong><?= (int)$myReview['rating'] ?>/5</strong></p>
          <?php if ($myReview['comment']): ?><blockquote class="my-review">“<?= nl2br(e($myReview['comment'])) ?>”</blockquote><?php endif; ?>
          <p class="muted small">Thanks for helping other clients choose. <a href="therapist.php?id=<?= (int)$booking['therapist_id'] ?>">See <?= e(explode(' ', $booking['therapist_name'])[0]) ?>’s profile</a></p>
        <?php else: ?>
          <h2 class="h3">How was your session with <?= e(explode(' ', $booking['therapist_name'])[0]) ?>?</h2>
          <form method="POST">
            <?= csrf_field() ?><input type="hidden" name="booking_id" value="<?= e($id) ?>"><input type="hidden" name="action" value="review">
            <fieldset class="star-input">
              <legend class="sr-only">Your rating</legend>
              <?php for ($n = 5; $n >= 1; $n--): ?>
                <input type="radio" name="rating" id="r<?= $n ?>" value="<?= $n ?>" required><label for="r<?= $n ?>" title="<?= $n ?> star<?= $n > 1 ? 's' : '' ?>">★<span class="sr-only"><?= $n ?> star<?= $n > 1 ? 's' : '' ?></span></label>
              <?php endfor; ?>
            </fieldset>
            <div class="field">
              <label for="comment">Tell others about it <span class="optional">optional</span></label>
              <textarea name="comment" id="comment" rows="3" maxlength="1000" placeholder="What did you like? Was the pressure right?"></textarea>
              <p class="hint">Shown on the therapist’s profile with your first name and last initial.</p>
            </div>
            <button class="btn btn-primary">Submit rating</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ($isUpcoming && $booking['payment_status'] === 'pending'): ?>
      <div class="alert alert-info">We’re checking your GCash payment<?= $booking['payment_ref'] ? ' (Ref. ' . e($booking['payment_ref']) . ')' : '' ?>. Your booking will be confirmed once it’s verified.</div>
    <?php elseif ($isUpcoming && $booking['payment_status'] === 'paid'): ?>
      <div class="alert alert-success">Paid with <?= e(payment_method_label($booking['payment_method'])) ?> — nothing to pay at the studio.</div>
    <?php endif; ?>

    <?= $booking['payment_status'] === 'pending' ? ocr_readout($booking, 'client') : '' ?>
    <?php if (!empty($booking['payment_submission_id'])): ?>
      <div class="btn-row">
        <a class="btn btn-ghost" href="payment_receipt.php?id=<?= urlencode($booking['booking_id']) ?>">View payment submission receipt</a>
      </div>
    <?php endif; ?>

    <?php if (in_array($booking['payment_status'], ['pending', 'paid'], true) && $isUpcoming): ?>
      <div class="btn-row">
        <a class="btn btn-ghost" href="index.php"><?= icon('home', 16) ?> Go back to homepage</a>
      </div>
    <?php endif; ?>

    <?php if ($canPay): ?>
      <div class="panel" id="pay">
        <?php if ($booking['payment_status'] === 'rejected'): ?>
          <div class="alert alert-error">We couldn’t verify your GCash payment<?= $booking['payment_ref'] ? ' (Ref. ' . e($booking['payment_ref']) . ')' : '' ?>. Upload a clear GCash receipt and try again, or pay at the studio. The reference field is optional.</div>
        <?php endif; ?>
        <details <?= $booking['payment_status'] === 'rejected' ? 'open' : '' ?>>
          <summary class="pay-summary"><span class="pay-icon pay-icon-gcash">G</span><span><strong>Pay now with GCash</strong><span class="muted small">Optional — you can also pay at the studio.</span></span></summary>
          <form method="POST" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="booking_id" value="<?= e($id) ?>"><input type="hidden" name="action" value="pay">
            <?= gcash_panel((float)($booking['amount'] ?? $booking['price'])) ?>
            <button class="btn btn-primary">Submit payment</button>
          </form>
        </details>
      </div>
    <?php endif; ?>

    <?php if ($canChange): ?>
      <div class="panel" id="move">
        <h2 class="h3">Move to another time</h2>
        <p class="muted small">Same treatment and therapist (<?= e($booking['therapist_name']) ?>). Choose a new day, then a time.</p>
        <form method="POST" id="rescheduleForm">
          <?= csrf_field() ?>
          <input type="hidden" name="booking_id" value="<?= e($id) ?>">
          <input type="hidden" name="action" value="reschedule">
          <input type="hidden" name="new_time" id="new_time">
          <div class="field field-inline">
            <label for="new_date">New date</label>
            <input type="date" name="new_date" id="new_date" min="<?= date('Y-m-d') ?>"
                   max="<?= date('Y-m-d', strtotime('+' . (int)get_rule('booking_window_days', 60) . ' days')) ?>"
                   value="<?= e(max($booking['booking_date'], date('Y-m-d'))) ?>">
          </div>
          <div id="rescheduleSlots" class="slot-area" aria-live="polite"></div>
          <button type="submit" class="btn btn-primary" id="confirmMove" disabled>Move my booking</button>
        </form>
      </div>

      <div class="panel panel-danger">
        <h2 class="h3">Cancel this booking</h2>
        <?php if (in_array($booking['payment_status'], ['paid', 'pending'], true)): ?><p class="small">You paid with GCash — if you cancel, we’ll contact you about a refund.</p><?php endif; ?>
        <p class="muted small">Free to cancel until <?= e(date('g:i A \o\n M j', strtotime($booking['booking_date'] . ' ' . $booking['start_time']) - $hours * 3600)) ?>.</p>
        <form method="POST" onsubmit="return confirm('Cancel your <?= e(addslashes($booking['service_name'])) ?> booking? This can’t be undone.');">
          <?= csrf_field() ?>
          <input type="hidden" name="booking_id" value="<?= e($id) ?>">
          <input type="hidden" name="action" value="cancel">
          <button type="submit" class="btn btn-danger">Cancel booking</button>
        </form>
      </div>

      <script>
      (function () {
        const dateInput = document.getElementById('new_date');
        const area = document.getElementById('rescheduleSlots');
        const timeField = document.getElementById('new_time');
        const btn = document.getElementById('confirmMove');
        const fmt = (hm) => { const [h, m] = hm.split(':').map(Number); return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`; };
        function load() {
          btn.disabled = true; timeField.value = '';
          area.innerHTML = '<p class="muted">Checking free times…</p>';
          fetch(`api/availability.php?therapist_id=<?= (int)$booking['therapist_id'] ?>&service_id=<?= (int)$booking['service_id'] ?>&booking_id=<?= urlencode($id) ?>&date=${dateInput.value}`)
            .then((r) => r.json()).then((d) => {
              const slots = d.slots || [];
              if (!slots.length) { area.innerHTML = '<p class="empty">No free times that day. Try another date.</p>'; return; }
              area.innerHTML = '<div class="slot-grid">' + slots.map((s) => `<button type="button" class="slot" data-time="${s}">${fmt(s)}</button>`).join('') + '</div>';
              area.querySelectorAll('.slot').forEach((b) => b.addEventListener('click', () => {
                area.querySelectorAll('.slot').forEach((x) => x.classList.toggle('is-selected', x === b));
                timeField.value = b.dataset.time; btn.disabled = false;
                btn.textContent = `Move to ${fmt(b.dataset.time)}`;
              }));
            });
        }
        dateInput.addEventListener('change', load); load();
      })();
      </script>
    <?php elseif (in_array($booking['status'], ['pending', 'confirmed'], true)): ?>
      <div class="alert alert-info">Online changes close <?= $hours ?> hours before your appointment. To change or cancel now, call <a href="tel:<?= e(preg_replace('/\D/', '', BUSINESS_PHONE)) ?>"><?= e(BUSINESS_PHONE) ?></a>.</div>
    <?php else: ?>
      <div class="btn-row"><a href="book.php?service=<?= (int)$booking['service_id'] ?>&therapist=<?= (int)$booking['therapist_id'] ?>" class="btn btn-primary">Book this again</a></div>
    <?php endif; ?>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
