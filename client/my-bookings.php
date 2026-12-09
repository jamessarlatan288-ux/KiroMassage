<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'My bookings';
$me = current_client();
$error = null;

// Guest lookup: Booking ID + phone or email
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id      = strtoupper(trim($_POST['booking_id'] ?? ''));
    $contact = trim($_POST['contact'] ?? '');
    $booking = $id ? find_booking($id) : null;
    if ($booking && client_owns_booking($booking, $contact)) {
        remember_verified_booking($booking['booking_id']);
        redirect('manage.php?id=' . urlencode($booking['booking_id']));
    }
    $error = 'We couldn’t find a booking with that ID and phone/email. Check both and try again — the ID looks like KM-' . date('Y') . '-0001.';
}

$upcoming = $past = [];
if ($me) {
    foreach (get_client_bookings((int)$me['client_id']) as $b) {
        $isFuture = ($b['booking_date'] . ' ' . $b['end_time']) >= date('Y-m-d H:i:s');
        if ($isFuture && in_array($b['status'], ['pending', 'confirmed'], true)) $upcoming[] = $b; else $past[] = $b;
    }
    $upcoming = array_reverse($upcoming); // soonest first
}

function booking_row(array $b): string {
    ob_start(); ?>
    <a class="booking-row" href="manage.php?id=<?= urlencode($b['booking_id']) ?>">
      <span class="br-date"><span><?= e(fmt_date($b['booking_date'], 'M')) ?></span><strong><?= e(fmt_date($b['booking_date'], 'j')) ?></strong></span>
      <span class="br-main">
        <strong><?= e($b['service_name']) ?></strong>
        <span class="muted"><?= e(fmt_date($b['booking_date'], 'l')) ?>, <?= e(fmt_time($b['start_time'])) ?> · with <?= e($b['therapist_name']) ?></span>
      </span>
      <span class="br-side">
        <?php if ($b['status'] === 'completed' && !$b['my_rating']): ?><span class="badge badge-rate">★ Rate this session</span>
        <?php elseif ($b['my_rating']): ?><?= stars((float)$b['my_rating']) ?>
        <?php elseif ($b['payment_status'] === 'pending'): ?><?= payment_badge('pending') ?>
        <?php else: ?><?= status_badge($b['status']) ?><?php endif; ?>
        <span class="mono-id small"><?= e($b['booking_id']) ?></span>
      </span>
    </a>
    <?php return ob_get_clean();
}

include __DIR__ . '/includes/header.php';
?>
<section class="page-head page-head-compact">
  <div class="wrap">
    <h1>My bookings</h1>
    <p class="lede"><?= $me ? 'Everything you’ve booked with us. Select a booking to change or cancel it.' : 'Find a booking to see its details, move it to another time or cancel it.' ?></p>
  </div>
</section>

<section class="section section-tight">
  <div class="wrap <?= $me ? 'narrow-wide' : 'lookup-layout' ?>">
  <?php if ($me): ?>
    <h2 class="h3">Coming up</h2>
    <?php if ($upcoming): ?>
      <div class="booking-list"><?php foreach ($upcoming as $b) echo booking_row($b); ?></div>
    <?php else: ?>
      <div class="empty-block"><?= icon('calendar', 26) ?><p>No upcoming bookings.</p><a href="book.php" class="btn btn-primary btn-sm">Book a session</a></div>
    <?php endif; ?>

    <?php if ($past): ?>
      <h2 class="h3 mt-l">Past &amp; cancelled</h2>
      <div class="booking-list is-past"><?php foreach ($past as $b) echo booking_row($b); ?></div>
    <?php endif; ?>

    <details class="mt-l small-details">
      <summary>Booked as a guest with a different number?</summary>
      <form method="POST" class="inline-lookup">
        <?= csrf_field() ?>
        <input type="text" name="booking_id" placeholder="Booking ID" required aria-label="Booking ID">
        <input type="text" name="contact" placeholder="Phone or email" required aria-label="Phone or email">
        <button class="btn btn-ghost btn-sm">Find</button>
      </form>
    </details>
  <?php else: ?>
    <form method="POST" class="panel">
      <?= csrf_field() ?>
      <h2 class="h3">Find a booking</h2>
      <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <div class="field">
        <label for="booking_id">Booking ID</label>
        <input type="text" name="booking_id" id="booking_id" placeholder="KM-<?= date('Y') ?>-0001" required autocapitalize="characters" value="<?= e($_POST['booking_id'] ?? '') ?>">
        <p class="hint">It’s on your confirmation page and starts with “KM-”.</p>
      </div>
      <div class="field">
        <label for="contact">Mobile number or email</label>
        <input type="text" name="contact" id="contact" required value="<?= e($_POST['contact'] ?? '') ?>">
        <p class="hint">The one you used when booking.</p>
      </div>
      <button type="submit" class="btn btn-primary btn-block">Find my booking</button>
    </form>
    <aside class="lookup-aside">
      <h2 class="h3">Book often?</h2>
      <p class="muted">Create a free account and all your bookings show up here automatically — no Booking ID needed.</p>
      <a href="account.php?tab=signup" class="btn btn-ghost btn-sm">Create an account</a>
      <p class="muted small mt-m">Lost your Booking ID? Call <?= e(BUSINESS_PHONE) ?> and we’ll look it up.</p>
    </aside>
  <?php endif; ?>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
