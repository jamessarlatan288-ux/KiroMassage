<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Book a session';
$pdo = get_db();
$me = current_client();

$services = $pdo->query("SELECT service_id, name, description, duration_minutes, price FROM services WHERE is_active = 1 ORDER BY duration_minutes, price")->fetchAll();
$therapists = $pdo->query("SELECT therapist_id, full_name, specialization, photo_url FROM therapists WHERE is_active = 1 ORDER BY full_name")->fetchAll();
$ratings = therapist_ratings();
$links = $pdo->query("SELECT therapist_id, service_id FROM therapist_services")->fetchAll();

$offers = [];
foreach ($links as $l) $offers[$l['therapist_id']][] = (int)$l['service_id'];

$data = [
    'services' => array_map(fn($s) => [
        'id' => (int)$s['service_id'], 'name' => $s['name'], 'desc' => $s['description'],
        'duration' => (int)$s['duration_minutes'], 'price' => (float)$s['price'],
    ], $services),
    'therapists' => array_map(fn($t) => [
        'id' => (int)$t['therapist_id'], 'name' => $t['full_name'], 'spec' => $t['specialization'],
        'services' => $offers[$t['therapist_id']] ?? [],
        'photo' => therapist_photo($t['photo_url']),
        'rating' => $ratings[(int)$t['therapist_id']] ?? null,
    ], $therapists),
    'preselect' => [
        'service'   => (int)($_GET['service'] ?? 0) ?: null,
        'therapist' => (int)($_GET['therapist'] ?? 0) ?: null,
        'date'      => valid_date($_GET['date'] ?? '') ? $_GET['date'] : null,
        'method'    => in_array($_GET['method'] ?? '', ['auto', 'manual'], true) ? $_GET['method'] : null,
    ],
    'today'      => date('Y-m-d'),
    'windowDays' => (int)get_rule('booking_window_days', 60),
    'gcash'      => gcash_enabled(),
];

// Values to refill if the last attempt failed
$old = $_SESSION['booking_old'] ?? [];
unset($_SESSION['booking_old']);
$val = fn($k, $fallback = '') => e($old[$k] ?? $fallback);

// A logged-in client has one stored full name — split it so the two name
// fields start filled in (first word = first name, the rest = last name).
$meFirst = $meLast = '';
if (!empty($me['full_name'])) {
    $parts   = preg_split('/\s+/', trim($me['full_name']));
    $meFirst = array_shift($parts) ?? '';
    $meLast  = implode(' ', $parts);
}

$pageScripts = ['assets/js/booking.js'];
include __DIR__ . '/includes/header.php';
?>

<section class="page-head page-head-compact">
  <div class="wrap">
    <h1>Book a session</h1>
    <p class="lede">Takes about a minute. You can change or cancel up to <?= (int)get_rule('cancellation_hours', 3) ?> hours before.</p>
  </div>
</section>

<section class="section section-tight">
  <div class="wrap booking-layout">

    <form id="bookingForm" class="booking-panel" action="process_booking.php" method="POST" enctype="multipart/form-data" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="service_id"   id="f_service">
      <input type="hidden" name="therapist_id" id="f_therapist">
      <input type="hidden" name="booking_date" id="f_date">
      <input type="hidden" name="start_time"   id="f_time">
      <input type="hidden" name="scheduling_method" id="f_method">

      <ol class="progress" aria-label="Booking steps">
        <li data-step-tab="1">Treatment</li>
        <li data-step-tab="2">Therapist</li>
        <li data-step-tab="3">Schedule</li>
        <li data-step-tab="4">Your details</li>
        <li data-step-tab="5">Pay &amp; confirm</li>
      </ol>

      <div id="stepAlert" class="alert alert-error" role="alert" hidden></div>

      <!-- STEP 1 — treatment + how to pick the time -->
      <fieldset class="step" data-step="1">
        <legend>How would you like to book?</legend>

        <div class="method-cards" id="methodCards">
          <label class="method-card">
            <input type="radio" name="scheduling_method" value="auto">
            <span class="mc-body">
              <span class="mc-badge"><?= icon('sparkle', 15) ?> Automatic scheduling</span>
              <strong>Find the best time for me</strong>
              <span class="mc-desc">Let Kiro Massage automatically find the best available appointment from your treatment, therapist availability and our schedule.</span>
            </span>
          </label>
          <label class="method-card">
            <input type="radio" name="scheduling_method" value="manual">
            <span class="mc-body">
              <span class="mc-badge"><?= icon('calendar', 15) ?> Manual scheduling</span>
              <strong>I’ll choose my own time</strong>
              <span class="mc-desc">Pick your preferred date and time yourself from the slots that are really free.</span>
            </span>
          </label>
        </div>

        <h3 class="step-sub">Which treatment would you like?</h3>
        <div class="choice-list" id="serviceChoices"></div>
      </fieldset>

      <!-- STEP 2 -->
      <fieldset class="step" data-step="2" hidden>
        <legend>Who would you like to see?</legend>
        <p class="step-hint" id="therapistHint"></p>
        <div class="choice-list" id="therapistChoices"></div>
      </fieldset>

      <!-- STEP 3 — automatic suggestion OR manual calendar -->
      <fieldset class="step" data-step="3" hidden>
        <legend>When suits you?</legend>

        <div id="autoPanel" hidden>
          <div id="autoResult" class="auto-result" aria-live="polite"></div>
          <div class="auto-actions" id="autoActions" hidden>
            <button type="button" class="btn btn-ghost btn-sm" id="autoRetry"><?= icon('sparkle', 15) ?> Find another time</button>
          </div>
          <p class="step-hint">Only times that are genuinely free are shown. Nothing is booked until you confirm on the last step.</p>
        </div>

        <div id="manualPanel">
          <div class="cal-wrap">
            <div class="cal-head">
              <button type="button" class="strip-nav" id="calPrev" aria-label="Earlier month"><?= icon('chevl') ?></button>
              <strong id="calLabel"></strong>
              <button type="button" class="strip-nav" id="calNext" aria-label="Later month"><?= icon('chevr') ?></button>
            </div>
            <div class="cal-dow" aria-hidden="true">
              <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
            </div>
            <div class="cal-grid" id="calGrid" role="group" aria-label="Choose a date"></div>
          </div>
          <div id="slotArea" class="slot-area" aria-live="polite"></div>
          <p class="step-hint">Online bookings need at least <?= (int)get_rule('min_advance_hours', 2) ?> hours' notice. For sooner, call <?= e(BUSINESS_PHONE) ?>.</p>
        </div>
      </fieldset>

      <!-- STEP 4 -->
      <fieldset class="step" data-step="4" hidden>
        <legend>Your details</legend>
        <?php if ($me): ?>
          <p class="step-hint">Filled in from your account. Changes here apply to this booking only.</p>
        <?php else: ?>
          <p class="step-hint">No account needed. Have one? <a href="account.php?next=book.php">Log in</a> to fill this in automatically.</p>
        <?php endif; ?>
        <div class="field-row">
          <div class="field">
            <label for="first_name">First name</label>
            <input type="text" name="first_name" id="first_name" autocomplete="given-name" required value="<?= $val('first_name', $meFirst) ?>">
          </div>
          <div class="field">
            <label for="last_name">Last name</label>
            <input type="text" name="last_name" id="last_name" autocomplete="family-name" required value="<?= $val('last_name', $meLast) ?>">
          </div>
        </div>
        <div class="field-row">
          <div class="field">
            <label for="phone">Mobile number</label>
            <input type="tel" name="phone" id="phone" autocomplete="tel" inputmode="numeric" maxlength="11" placeholder="09XX XXX XXXX" required value="<?= $val('phone', $me['phone'] ?? '') ?>">
            <p class="hint">Exactly 11 digits, numbers only.</p>
          </div>
          <div class="field">
            <label for="email">Email <span class="optional">optional</span></label>
            <input type="email" name="email" id="email" autocomplete="email" value="<?= $val('email', $me['email'] ?? '') ?>">
          </div>
        </div>
        <div class="field">
          <label for="notes">Anything we should know? <span class="optional">optional</span></label>
          <textarea name="notes" id="notes" rows="3" placeholder="Preferred pressure, injuries, areas to avoid…"><?= $val('notes') ?></textarea>
        </div>
      </fieldset>

      <!-- STEP 5 -->
      <fieldset class="step" data-step="5" hidden>
        <legend>Check, pay and confirm</legend>
        <dl class="details" id="reviewList"></dl>

        <h3 class="pay-title">How would you like to pay?</h3>
        <div class="pay-options">
          <label class="choice pay-choice">
            <input type="radio" name="payment_method" value="cash" checked>
            <span class="pay-icon"><?= icon('cash', 22) ?></span>
            <span class="choice-body"><span class="choice-title">Pay at the studio</span><span class="choice-desc">Cash or GCash after your session. Nothing to pay now.</span></span>
          </label>
          <?php if (gcash_enabled()): ?>
          <label class="choice pay-choice">
            <input type="radio" name="payment_method" value="gcash">
            <span class="pay-icon pay-icon-gcash">G</span>
            <span class="choice-body"><span class="choice-title">Pay now with GCash</span><span class="choice-desc">Use the official GCash QR when available, or transfer to the account shown, then upload your GCash receipt. No reference number to type.</span></span>
          </label>
          <?php endif; ?>
        </div>
        <div id="gcashPanel" hidden><?= gcash_enabled() ? gcash_panel(0) : '' ?></div>

        <p class="step-hint">By confirming you agree to arrive on time. Free changes up to <?= (int)get_rule('cancellation_hours', 3) ?> hours before; late cancellations or no-shows may be charged.</p>
      </fieldset>

      <div class="step-actions">
        <button type="button" class="btn btn-ghost" id="backBtn" hidden><?= icon('back', 16) ?> Back</button>
        <button type="button" class="btn btn-primary" id="nextBtn">Continue</button>
        <button type="submit" class="btn btn-primary" id="submitBtn" hidden><?= icon('check', 16) ?> Confirm booking</button>
      </div>
    </form>

    <aside class="summary" aria-label="Your booking so far">
      <h2>Your booking</h2>
      <dl>
        <div><dt>Treatment</dt><dd id="sumService" class="muted">Not chosen yet</dd></div>
        <div><dt>Booking</dt><dd id="sumMethod" class="muted">—</dd></div>
        <div><dt>Therapist</dt><dd id="sumTherapist" class="muted">—</dd></div>
        <div><dt>Date</dt><dd id="sumDate" class="muted">—</dd></div>
        <div><dt>Time</dt><dd id="sumTime" class="muted">—</dd></div>
      </dl>
      <div class="summary-total"><span>Total</span><strong id="sumPrice">—</strong></div>
      <p class="small muted" id="sumPay">Pay at the studio, or with GCash now.</p>
    </aside>
  </div>
</section>

<script>window.BOOKING_DATA = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
