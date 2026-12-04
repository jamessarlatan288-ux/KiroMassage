<?php
/**
 * Generated GCash payment slip.
 *
 * Opened by scanning the generated QR (see api/gcash_qr.php). It shows a
 * slip for the amount, drawn in the browser, that the visitor can save and
 * upload back on the booking page as their payment receipt.
 *
 * It is deliberately labelled SIMULATED: it is a test slip made by this
 * website, NOT an official GCash receipt and NOT proof that money moved.
 * Staff still approve every payment by hand in Admin → Payments.
 */
require __DIR__ . '/includes/bootstrap.php';

$available = gcash_enabled() && gcash_sim_enabled();
$amount    = isset($_GET['amt']) ? max(0.0, (float) $_GET['amt']) : 0.0;
$reference = isset($_GET['ref']) ? clean_gcash_ref((string) $_GET['ref']) : '';
if (strlen($reference) < 13 || strlen($reference) > 20) $reference = gcash_slip_reference();

$recipient = trim((string) get_rule('gcash_name', '')) ?: BUSINESS_NAME;
$number    = (string) get_rule('gcash_number', '');
$now       = time();

$pageTitle = 'GCash payment slip';
$bodyClass = 'slip-page';
require __DIR__ . '/includes/header.php';
?>
<section class="wrap narrow">
<?php if (!$available): ?>
  <div class="card empty"><?= icon('image', 24) ?><br>The payment slip generator is switched off. Ask the studio to enable GCash payments.</div>
<?php else: ?>
  <h1 class="slip-title">GCash payment slip</h1>
  <p class="slip-lead">Scanning the studio’s QR brought you here. The slip saves to this phone automatically — then upload it when you book.</p>

  <div class="slip-card" id="slipCard"
       data-amount="<?= e(number_format($amount, 2, '.', '')) ?>"
       data-ref="<?= e($reference) ?>"
       data-recipient="<?= e($recipient) ?>"
       data-number="<?= e($number) ?>"
       data-business="<?= e(BUSINESS_NAME) ?>"
       data-date="<?= e(date('M j, Y', $now)) ?>"
       data-time="<?= e(date('g:i A', $now)) ?>">

    <div class="slip-amount">
      <label for="slipAmount">Amount</label>
      <div class="slip-amount-input"><span>₱</span><input id="slipAmount" type="number" min="1" step="0.01" inputmode="decimal" value="<?= $amount > 0 ? e(number_format($amount, 2, '.', '')) : '' ?>" placeholder="0.00"></div>
    </div>

    <div class="slip-stage">
      <canvas id="slipCanvas" width="720" height="1040" aria-label="Generated GCash payment slip"></canvas>
    </div>

    <div class="slip-actions">
      <button type="button" class="btn btn-primary" data-slip-download><?= icon('check', 16) ?> Save as image (PNG)</button>
      <button type="button" class="btn btn-ghost" data-slip-share hidden>Share</button>
      <button type="button" class="btn btn-ghost" data-slip-print>Print</button>
      <a class="btn btn-ghost" href="book.php"><?= icon('arrow', 16) ?> Go to booking</a>
    </div>
    <p class="slip-status" data-slip-status role="status"></p>

    <ol class="slip-steps">
      <li>This page saves the slip to your <strong>Downloads</strong> automatically. If it didn’t, tap <strong>Save as image</strong>.</li>
      <li>Open the booking page and choose <strong>Pay now with GCash</strong>.</li>
      <li>Upload the saved image as your <strong>GCash receipt</strong>, then submit.</li>
    </ol>

    <p class="slip-note"><?= icon('clock', 16) ?> <span>This is a <strong>simulated test slip</strong> made by this website. It is not an official GCash receipt, and it is never treated as proof that money was received — the studio still confirms every payment by hand.</span></p>
  </div>
<?php endif; ?>
</section>
<script src="assets/js/payment-slip.js?v=<?= (int)filemtime(__DIR__ . '/assets/js/payment-slip.js') ?>" defer></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
