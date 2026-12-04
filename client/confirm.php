<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Booking confirmed';

$booking = find_booking($_GET['id'] ?? '');
if ($booking && !booking_verified($booking)) $booking = null; // don't show other people's bookings

include __DIR__ . '/includes/header.php';
?>
<section class="section">
  <div class="wrap narrow">
    <?php if (!$booking): ?>
      <div class="panel center">
        <h1 class="h2">We couldn’t show that booking</h1>
        <p class="muted">Look it up with your Booking ID and phone number instead.</p>
        <a href="my-bookings.php" class="btn btn-primary">Find my booking</a>
      </div>
    <?php else:
      $start = strtotime($booking['booking_date'] . ' ' . $booking['start_time']);
      $end   = strtotime($booking['booking_date'] . ' ' . $booking['end_time']);
      $ics = implode("\r\n", [
          'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Kiro Massage//Booking//EN', 'BEGIN:VEVENT',
          'UID:' . $booking['booking_id'] . '@kiromassage',
          'DTSTART;TZID=Asia/Manila:' . date('Ymd\THis', $start),
          'DTEND;TZID=Asia/Manila:' . date('Ymd\THis', $end),
          'SUMMARY:' . $booking['service_name'] . ' at Kiro Massage',
          'LOCATION:' . str_replace(',', '\,', BUSINESS_ADDRESS),
          'DESCRIPTION:Booking ID ' . $booking['booking_id'] . ' with ' . $booking['therapist_name'],
          'END:VEVENT', 'END:VCALENDAR',
      ]);
    ?>
      <div class="panel confirm">
        <div class="confirm-mark" aria-hidden="true"><?= icon('check', 28) ?></div>
        <?php if ($booking['payment_status'] === 'pending'): ?>
          <h1 class="h2">Almost done, <?= e(explode(' ', $booking['client_name'])[0]) ?>.</h1>
          <p class="muted">Your time on <?= e(fmt_date($booking['booking_date'], 'l, F j')) ?> at <?= e(fmt_time($booking['start_time'])) ?> is held for you. We’re checking your GCash payment<?= $booking['payment_ref'] ? ' (Ref. ' . e($booking['payment_ref']) . ')' : '' ?> and will confirm it shortly — you can check the status anytime on your booking page.</p>
        <?php else: ?>
          <h1 class="h2">You’re booked, <?= e(explode(' ', $booking['client_name'])[0]) ?>.</h1>
          <p class="muted">See you on <?= e(fmt_date($booking['booking_date'], 'l, F j')) ?> at <?= e(fmt_time($booking['start_time'])) ?>. Please arrive 5–10 minutes early.</p>
        <?php endif; ?>

        <div class="id-callout">
          <span>Your Booking ID</span>
          <strong><?= e($booking['booking_id']) ?></strong>
          <small>Keep this — you’ll need it with your phone number to change or cancel.</small>
        </div>

        <?= booking_details_list($booking, false) ?>
        <?= ocr_readout($booking, 'client') ?>

        <?php
          // Next payment step, based on how they chose to pay.
          $ps = $booking['payment_status'];
          if ($ps === 'pending'):
            $next = 'Your GCash payment is being checked by our staff — this usually takes a few minutes. You can track the status anytime from your booking page. No need to pay again.';
          elseif ($ps === 'paid'):
            $next = 'We’ve received your payment — you’re all set. Just show your Booking ID when you arrive.';
          elseif ($booking['payment_method'] === 'gcash'):
            $next = 'Complete your GCash payment and upload the receipt from your booking page so we can confirm it.';
          else:
            $next = 'Nothing to pay online. Please settle ' . money($booking['amount']) . ' at the studio on arrival — cash or GCash are both welcome.';
          endif;
        ?>
        <div class="alert alert-info">
          <strong><?= icon('check', 15) ?> What happens next:</strong>
          <?= e($next) ?>
        </div>

        <?php if (!empty($booking['payment_submission_id'])): ?>
          <div class="btn-row">
            <a class="btn btn-primary" href="payment_receipt.php?id=<?= urlencode($booking['booking_id']) ?>">View payment submission receipt</a>
          </div>
        <?php endif; ?>
        <p class="small muted"><?= icon('pin', 14) ?> <?= e(BUSINESS_ADDRESS) ?></p>

        <div class="btn-row">
          <a class="btn btn-primary" href="data:text/calendar;charset=utf-8,<?= rawurlencode($ics) ?>" download="kiro-<?= e($booking['booking_id']) ?>.ics"><?= icon('calendar', 16) ?> Add to calendar</a>
          <a class="btn btn-ghost" href="manage.php?id=<?= urlencode($booking['booking_id']) ?>">View, change or cancel</a>
        </div>
        <div class="btn-row">
          <a class="btn btn-ghost" href="index.php"><?= icon('home', 16) ?> Go back to homepage</a>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
