<?php
require __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store, max-age=0');
$pageTitle = 'Payment submission receipt';
$booking = find_booking(trim($_GET['id'] ?? ''));
if (!$booking || !booking_verified($booking)) {
    flash('Verify your booking to view its payment receipt.', 'info');
    redirect('my-bookings.php');
}
if (empty($booking['payment_submission_id'])) {
    flash('There is no payment submission receipt for this booking yet.', 'info');
    redirect('manage.php?id=' . urlencode($booking['booking_id']));
}

$reference = booking_payment_reference($booking) ?: 'Not read from receipt';
$submitted = !empty($booking['payment_submitted_at'])
    ? date('M j, Y g:i A', strtotime($booking['payment_submitted_at']))
    : 'Unavailable';
$verification = payment_submission_status_label((string)$booking['payment_status']);
$appointment = fmt_date($booking['booking_date'], 'l, F j, Y') . ' at ' . fmt_time($booking['start_time']);
// Always read the CURRENT GCash account details from admin settings, so if the
// owner changes the number, receipts reflect the new one immediately.
$gcashAccountName   = trim((string) get_rule('gcash_name', '')) ?: BUSINESS_NAME;
$gcashAccountNumber = trim((string) get_rule('gcash_number', ''));
$pageScripts = ['assets/js/payment-receipt.js'];
include __DIR__ . '/includes/header.php';
?>
<section class="section">
  <div class="wrap">
    <a href="manage.php?id=<?= urlencode($booking['booking_id']) ?>" class="link-back"><?= icon('back', 16) ?> Return to booking</a>

    <article class="submission-receipt" id="submissionReceipt">
      <header class="submission-receipt-head">
        <p class="receipt-business"><?= e(BUSINESS_NAME) ?></p>
        <h1>PAYMENT SUBMISSION RECEIPT</h1>
        <p>GCash payment information received by Kiro Massage</p>
      </header>
      <div class="submission-receipt-body">
        <span class="receipt-status <?= $booking['payment_status'] === 'paid' ? 'is-paid' : ($booking['payment_status'] === 'rejected' ? 'is-rejected' : '') ?>">
          <?= e($verification) ?>
        </span>
        <dl class="receipt-grid">
          <div class="receipt-row"><dt>Booking ID</dt><dd class="receipt-id"><?= e($booking['booking_id']) ?></dd></div>
          <div class="receipt-row"><dt>Customer</dt><dd><?= e($booking['client_name']) ?></dd></div>
          <div class="receipt-row"><dt>Massage service</dt><dd><?= e($booking['service_name']) ?></dd></div>
          <div class="receipt-row"><dt>Booking date and time</dt><dd><?= e($appointment) ?></dd></div>
          <div class="receipt-row"><dt>Payment amount</dt><dd><?= e(money($booking['amount'] ?? $booking['price'])) ?></dd></div>
          <div class="receipt-row"><dt>Paid to (GCash account)</dt><dd><?= e($gcashAccountName) ?><?= $gcashAccountNumber ? ' · ' . e($gcashAccountNumber) : '' ?></dd></div>
          <div class="receipt-row"><dt>GCash reference number</dt><dd class="receipt-id"><?= e($reference) ?></dd></div>
          <div class="receipt-row"><dt>Submission date</dt><dd><?= e($submitted) ?></dd></div>
          <div class="receipt-row"><dt>Verification status</dt><dd><?= e($verification) ?></dd></div>
          <div class="receipt-row"><dt>Payment submission ID</dt><dd class="receipt-id"><?= e($booking['payment_submission_id']) ?></dd></div>
        </dl>
        <p class="receipt-disclaimer"><strong>Important:</strong> This is a Kiro Massage payment submission receipt. It confirms that payment details were submitted to this website. It is <strong>not an official GCash receipt</strong> and does not prove that funds were received.</p>
      </div>
    </article>

    <div class="btn-row receipt-actions">
      <button type="button" class="btn btn-primary" data-receipt-png>Download PNG</button>
      <a class="btn btn-ghost" href="payment_receipt_pdf.php?id=<?= urlencode($booking['booking_id']) ?>">Download PDF</a>
      <button type="button" class="btn btn-ghost" data-receipt-share hidden>Share receipt</button>
      <button type="button" class="btn btn-ghost" data-receipt-print>Print</button>
    </div>
    <div class="btn-row">
      <a class="btn btn-ghost" href="index.php"><?= icon('home', 16) ?> Go back to homepage</a>
    </div>
    <p class="receipt-action-status" aria-live="polite"></p>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
