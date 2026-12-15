<?php
/**
 * CLIENT SITE bootstrap — every page in /client starts with:
 *     require __DIR__ . '/includes/bootstrap.php';
 *
 * Uses its own session cookie (KIRO_CLIENT), completely separate
 * from the admin panel's session (KIRO_ADMIN).
 */
require_once __DIR__ . '/../../shared/functions.php';
start_app_session('KIRO_CLIENT');
ensure_schema();

/** The logged-in client, or null for guests. */
function current_client(): ?array {
    static $client = false;
    if ($client !== false) return $client;
    if (empty($_SESSION['client_id'])) return $client = null;
    $stmt = get_db()->prepare('SELECT client_id, full_name, phone, email, created_at FROM clients WHERE client_id = ?');
    $stmt->execute([$_SESSION['client_id']]);
    return $client = ($stmt->fetch() ?: null);
}

function log_client_in(int $clientId): void {
    session_regenerate_id(true);
    $_SESSION['client_id'] = $clientId;
}

function require_client_login(): void {
    if (!current_client()) {
        flash('Log in to see that page.', 'info');
        redirect('account.php?next=' . urlencode(basename($_SERVER['REQUEST_URI'])));
    }
}

function get_client_bookings(int $clientId): array {
    $stmt = get_db()->prepare("
        SELECT b.*, s.name AS service_name, s.duration_minutes, s.price, t.full_name AS therapist_name, r.rating AS my_rating
        FROM bookings b
        JOIN services s   ON s.service_id = b.service_id
        JOIN therapists t ON t.therapist_id = b.therapist_id
        LEFT JOIN reviews r ON r.booking_id = b.booking_id
        WHERE b.client_id = ?
        ORDER BY b.booking_date DESC, b.start_time DESC
    ");
    $stmt->execute([$clientId]);
    return $stmt->fetchAll();
}

/**
 * Can the visitor manage this booking? Either it's in their account,
 * or they proved ownership with the phone/email on the booking.
 */
function client_owns_booking(array $booking, string $contact = ''): bool {
    $me = current_client();
    if ($me && (int)$me['client_id'] === (int)$booking['client_id']) return true;
    $contact = trim($contact);
    if ($contact === '') return false;
    return strcasecmp($contact, (string)$booking['client_phone']) === 0
        || ($booking['client_email'] && strcasecmp($contact, $booking['client_email']) === 0);
}

/** Remember which bookings a guest has verified this visit (so links don't carry their phone). */
function remember_verified_booking(string $bookingId): void {
    $_SESSION['verified_bookings'][$bookingId] = true;
}
function booking_verified(array $booking): bool {
    return client_owns_booking($booking) || !empty($_SESSION['verified_bookings'][$booking['booking_id']]);
}

/** Booking card details used on confirm / manage pages. */
function booking_details_list(array $b, bool $withId = true): string {
    $rows = [];
    if ($withId) $rows[] = ['Booking ID', '<strong class="mono-id">' . e($b['booking_id']) . '</strong>'];
    $rows = array_merge($rows, [
        ['Treatment',  e($b['service_name']) . ' <span class="muted">(' . (int)$b['duration_minutes'] . ' min)</span>'],
        ['Therapist',  e($b['therapist_name'])],
        ['Date',       e(fmt_date($b['booking_date'], 'l, F j, Y'))],
        ['Time',       e(fmt_time($b['start_time'])) . ' – ' . e(fmt_time($b['end_time']))],
        ['Scheduling', e(scheduling_method_label($b['scheduling_method'] ?? null)) . ' <span class="muted">selection</span>'],
        ['Payment',    payment_summary($b)],
    ]);
    $html = '<dl class="details">';
    foreach ($rows as [$k, $v]) $html .= "<div><dt>$k</dt><dd>$v</dd></div>";
    return $html . '</dl>';
}

/** "₱650 · GCash · Paid" style summary for a booking. */
function payment_summary(array $b): string {
    $amount = e(money($b['amount'] ?? $b['price'] ?? 0));
    $method = $b['payment_method'] ?? 'cash';
    $status = $b['payment_status'] ?? 'unpaid';
    if ($method === 'cash' && $status === 'unpaid') return "<strong>$amount</strong> <span class=\"muted\">· pay at the studio (cash or GCash)</span>";
    $out = "<strong>$amount</strong> <span class=\"muted\">· " . e(payment_method_label($method)) . '</span> ' . payment_badge($status);
    if (!empty($b['payment_ref'])) $out .= '<br><span class="muted small">Ref. ' . e($b['payment_ref']) . '</span>';
    return $out;
}

/** Therapist card used on the home page and the Therapists page. */
function therapist_card(array $t, array $offers = []): string {
    $id = (int)$t['therapist_id'];
    $first = e(explode(' ', $t['full_name'])[0]);
    ob_start(); ?>
    <article class="t-card">
      <a class="t-photo" href="therapist.php?id=<?= $id ?>" tabindex="-1" aria-hidden="true">
        <img src="<?= e(therapist_photo($t['photo_url'])) ?>" alt="" loading="lazy">
      </a>
      <div class="t-body">
        <h3><a href="therapist.php?id=<?= $id ?>"><?= e($t['full_name']) ?></a></h3>
        <p class="t-spec"><?= e($t['specialization']) ?></p>
        <?= rating_line($id) ?>
        <?php if ($offers): ?><p class="t-offers"><?= e(implode(' · ', $offers)) ?></p><?php endif; ?>
        <div class="t-actions">
          <a href="book.php?therapist=<?= $id ?>" class="btn btn-primary btn-sm">Book with <?= $first ?></a>
          <a href="therapist.php?id=<?= $id ?>" class="link-arrow">Profile &amp; reviews</a>
        </div>
      </div>
    </article>
    <?php return ob_get_clean();
}

/** Latest visible reviews (optionally for one therapist). */
function latest_reviews(int $limit = 3, ?int $therapistId = null, bool $withCommentOnly = true): array {
    $sql = "SELECT r.*, c.full_name AS client_name, t.full_name AS therapist_name, s.name AS service_name
            FROM reviews r
            JOIN clients c ON c.client_id = r.client_id
            JOIN therapists t ON t.therapist_id = r.therapist_id
            JOIN bookings b ON b.booking_id = r.booking_id
            JOIN services s ON s.service_id = b.service_id
            WHERE r.is_visible = 1";
    $params = [];
    if ($therapistId) { $sql .= ' AND r.therapist_id = ?'; $params[] = $therapistId; }
    if ($withCommentOnly) $sql .= " AND r.comment IS NOT NULL AND r.comment <> ''";
    $sql .= ' ORDER BY r.created_at DESC LIMIT ' . (int)$limit;
    $stmt = get_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** "Anna L." — first name + last initial, for public reviews. */
function public_name(string $full): string {
    $p = preg_split('/\s+/', trim($full));
    return count($p) > 1 ? $p[0] . ' ' . mb_substr(end($p), 0, 1) . '.' : $p[0];
}

function review_card(array $r, bool $showTherapist = true): string {
    ob_start(); ?>
    <figure class="review">
      <?= stars((float)$r['rating']) ?>
      <blockquote><?= nl2br(e($r['comment'])) ?></blockquote>
      <figcaption><strong><?= e(public_name($r['client_name'])) ?></strong>
        <span><?= e($r['service_name']) ?><?= $showTherapist ? ' with ' . e(explode(' ', $r['therapist_name'])[0]) : '' ?> · <?= e(fmt_date($r['created_at'], 'M Y')) ?></span></figcaption>
    </figure>
    <?php return ob_get_clean();
}

/**
 * Save a GCash payment (optional reference + required transaction receipt image).
 * The reference number is OPTIONAL — it is usually read from the screenshot by
 * OCR. Returns an error message, or null on success.
 *
 * When receipt reading (Tesseract OCR) is available, the image is inspected
 * first: an upload that is not a recognisable GCash receipt is rejected with
 * a clear message and nothing is recorded. When OCR is unavailable the image
 * is accepted and staff verify it by hand, so the workflow never breaks.
 */
function submit_gcash_payment(string $bookingId, string $ref, ?array $proofFile): ?string {
    $ref = clean_gcash_ref($ref);
    if ($ref !== '' && (strlen($ref) < 10 || strlen($ref) > 20)) {
        return 'That reference number doesn’t look right — check your GCash receipt, or leave it blank.';
    }
    if ($ref !== '') {
        if (ocr_ref_used_elsewhere($ref, $bookingId)) return 'That reference number was already used for another booking. Check your GCash receipt.';
    }
    if (!$proofFile || ($proofFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return 'Upload the transaction receipt image from GCash before submitting payment.';
    }
    try { $proof = save_uploaded_image($proofFile, PAYMENT_PROOF_DIR, $bookingId, 1200, 2000); }
    catch (RuntimeException $ex) { return 'Receipt image: ' . $ex->getMessage(); }

    // Read the receipt so the client (and staff) can see what it says, and so
    // images that are clearly not GCash receipts are rejected before the
    // payment is recorded. OCR only reads the image — it never approves payment.
    $ocr = null;
    if (ocr_enabled()) {
        try { $ocr = ocr_read_image(PAYMENT_PROOF_DIR . '/' . $proof); }
        catch (Throwable $ex) { error_log('OCR failed for ' . $bookingId . ': ' . $ex->getMessage()); }
        if ($ocr && ($reason = ocr_reject_reason($ocr))) {
            @unlink(PAYMENT_PROOF_DIR . '/' . $proof);   // discard the invalid image
            return $reason;
        }
    }

    $submissionId = bin2hex(random_bytes(16));
    get_db()->prepare("UPDATE bookings SET payment_method = 'gcash', payment_status = 'pending',
                       payment_ref = ?, payment_proof = ?, payment_submission_id = ?,
                       payment_submitted_at = NOW() WHERE booking_id = ?")
        ->execute([$ref ?: null, $proof, $submissionId, $bookingId]);

    // Persist the reading. Any failure is swallowed so the booking still stands.
    if ($ocr) {
        try { ocr_store_result($bookingId, $ocr); }
        catch (Throwable $ex) { error_log('OCR save failed for ' . $bookingId . ': ' . $ex->getMessage()); }
    }
    return null;
}

/** GCash instructions + QR + fields (used in the booking wizard and on the manage page). */
function gcash_panel(float $amount): string {
    $qrImg = gcash_qr();  // an official QR image the owner uploaded, if any
    $sim   = !$qrImg && gcash_sim_enabled();  // otherwise the QR we generate here
    $hasQr = (bool)$qrImg || $sim;
    $amt   = number_format($amount, 2, '.', '');
    $copyNumber = preg_replace('/\s+/', '', (string)get_rule('gcash_number', ''));
    ob_start(); ?>
    <div class="gcash">
      <div class="gcash-head">
        <span class="gcash-logo">G</span>
        <div><strong>Pay <span class="js-amount"><?= e(money($amount)) ?></span> with GCash</strong><span><?= $sim ? 'Scan with your phone to open a payment slip, save it, then upload it here.' : 'Scan to pay, confirm the recipient in GCash, then upload its transaction receipt.' ?></span></div>
      </div>
      <div class="gcash-body<?= $hasQr ? '' : ' gcash-body-no-qr' ?>">
        <?php if ($qrImg): ?>
          <div class="gcash-qr-wrap">
            <img src="<?= e($qrImg) ?>?v=<?= (int)filemtime(__DIR__ . '/../' . $qrImg) ?>"
                 alt="Official GCash QR code for <?= e(get_rule('gcash_name')) ?>" class="gcash-qr">
            <a class="btn btn-ghost btn-sm gcash-download" href="<?= e($qrImg) ?>" download="kiro-massage-gcash-qr.<?= e(pathinfo($qrImg, PATHINFO_EXTENSION)) ?>">Download QR code</a>
          </div>
        <?php elseif ($sim): ?>
          <div class="gcash-qr-wrap">
            <a class="gcash-qr-link" href="gcash_slip.php?amt=<?= e($amt) ?>" target="_blank" rel="noopener"
               data-gcash-qr-link aria-label="Open the GCash payment slip in a new tab">
              <img src="api/gcash_qr.php?amt=<?= e($amt) ?>" data-gcash-qr
                   alt="Tap to open the GCash payment slip, or scan it with your phone" class="gcash-qr">
              <span class="gcash-scan" data-gcash-scan hidden aria-hidden="true"><span class="gcash-scan-line"></span></span>
            </a>
            <span class="gcash-qr-tap">Tap the code to open the payment slip — or scan it with your phone</span>
            <a class="btn btn-ghost btn-sm gcash-download" href="api/gcash_qr.php?amt=<?= e($amt) ?>&amp;download=1" download="kiro-gcash-qr.svg">Download QR code</a>
          </div>
        <?php else: ?>
          <div class="gcash-qr-missing" role="status">
            <strong>GCash QR not set up yet</strong>
            <span>The owner needs to upload the QR from the GCash app, or switch on the generated QR, in Admin → Settings → GCash payments.</span>
          </div>
        <?php endif; ?>
        <ol class="gcash-steps">
          <?php if ($sim): ?>
            <li>Scan the QR with your phone camera — it opens a payment slip.</li>
            <li>Save the slip image on your phone.</li>
            <li>Pay <strong class="js-amount"><?= e(money($amount)) ?></strong> to <strong><?= e(get_rule('gcash_name')) ?></strong> in GCash.</li>
            <li>Upload the saved image below as your receipt, then submit. Staff confirm it by hand.</li>
          <?php else: ?>
            <li>Open GCash and choose <strong><?= $hasQr ? 'Scan QR' : 'Send Money' ?></strong>.</li>
            <li><?= $hasQr ? 'Scan and check the recipient' : 'Send to this account' ?>: <strong><?= e(get_rule('gcash_name')) ?></strong>.</li>
            <li>Enter or confirm the exact amount: <strong class="js-amount"><?= e(money($amount)) ?></strong>, then complete the payment in GCash.</li>
            <li>Return here and upload the actual receipt shown by GCash. The receipt is checked by staff before payment is approved.</li>
          <?php endif; ?>
        </ol>
      </div>
      <div class="gcash-account-row">
        <div><span class="gcash-account-label">GCash account number</span><strong class="gcash-acct"><?= e(get_rule('gcash_number')) ?></strong></div>
        <button class="btn btn-ghost btn-sm js-copy-gcash" type="button" data-copy="<?= e($copyNumber) ?>">Copy account number</button>
        <span class="gcash-copy-status" aria-live="polite"></span>
      </div>
      <div class="field-row">
        <div class="field">
          <label for="gcash_proof">Actual GCash transaction receipt <span class="required">required</span></label>
          <input type="file" name="gcash_proof" id="gcash_proof" accept="image/jpeg,image/png,image/webp">
        </div>
        <div class="field">
          <label for="gcash_ref">Reference number <span class="optional">optional</span></label>
          <input type="text" name="gcash_ref" id="gcash_ref" inputmode="numeric" autocomplete="off" placeholder="Filled in from your screenshot">
        </div>
      </div>
      <p class="hint">Your screenshot is checked automatically — an image that is not a clear GCash receipt is refused before it is submitted. Reading a receipt is never proof of payment; staff still verify every payment by hand.</p>
      <?= ocr_style() ?>
      <div class="ocr-preview" data-ocr-preview hidden aria-live="polite"></div>
    </div>
    <?php return ob_get_clean();
}
