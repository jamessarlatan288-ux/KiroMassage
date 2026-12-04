<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Massage & therapy in Tuburan, Cebu';
$pdo = get_db();

$services   = $pdo->query("SELECT * FROM services WHERE is_active = 1 ORDER BY price DESC, name")->fetchAll();
$therapists = $pdo->query("SELECT * FROM therapists WHERE is_active = 1 ORDER BY full_name")->fetchAll();
$offers = [];
foreach ($pdo->query("SELECT ts.therapist_id, s.name FROM therapist_services ts JOIN services s ON s.service_id = ts.service_id AND s.is_active = 1 ORDER BY s.name") as $r) {
    $offers[$r['therapist_id']][] = $r['name'];
}
$overall = $pdo->query("SELECT AVG(rating) AS avg, COUNT(*) AS n FROM reviews WHERE is_visible = 1")->fetch();
$reviews = latest_reviews(3);

/**
 * "Next openings" — the first free 60-minute slot per therapist,
 * looking up to a week ahead. Gives visitors something to act on
 * the moment they land.
 */
$openings = [];
for ($d = 0; $d < 7 && count($openings) < 4; $d++) {
    $date = date('Y-m-d', strtotime("+$d day"));
    foreach ($therapists as $t) {
        $slots = get_available_slots((int)$t['therapist_id'], $date, 60);
        if ($slots) {
            $openings[] = ['date' => $date, 'time' => $slots[0], 'therapist' => $t];
            if (count($openings) >= 4) break;
        }
    }
}
function day_word(string $date): string {
    if ($date === date('Y-m-d')) return 'Today';
    if ($date === date('Y-m-d', strtotime('+1 day'))) return 'Tomorrow';
    return date('D, M j', strtotime($date));
}

include __DIR__ . '/includes/header.php';
?>

<section class="hero">
  <div class="wrap hero-grid">
    <div class="hero-copy">
      <p class="hero-tagline">Where science meets the art of relaxation</p>
      <h1>An hour that’s entirely yours.</h1>
      <p class="lede">Licensed therapists, private rooms and honest prices. Pick a treatment, choose your therapist and book in about a minute — pay at the studio or with GCash.</p>
      <?php if ((int)$overall['n'] > 0): ?>
        <a href="#reviews" class="hero-rating"><?= stars((float)$overall['avg']) ?> <strong><?= number_format((float)$overall['avg'], 1) ?></strong> from <?= (int)$overall['n'] ?> client review<?= $overall['n'] == 1 ? '' : 's' ?></a>
      <?php endif; ?>
      <div class="btn-row">
        <a href="book.php" class="btn btn-primary">Book a session</a>
        <a href="services.php" class="btn btn-ghost">See treatments &amp; prices</a>
      </div>
      <ul class="hero-facts">
        <li><?= icon('shield', 16) ?> Licensed therapists</li>
        <li><?= icon('leaf', 16) ?> Private, sanitized rooms</li>
        <li><?= icon('wallet', 16) ?> Cash or GCash</li>
        <li><?= icon('clock', 16) ?> Free changes up to <?= (int)get_rule('cancellation_hours', 3) ?> hrs before</li>
      </ul>
    </div>

    <div class="hero-visual">
      <img src="assets/img/hero-spa.jpg" alt="A calm treatment room with a massage table, candles and plants" width="1200" height="896">

      <aside class="openings" aria-labelledby="openingsTitle">
        <h2 id="openingsTitle" class="openings-title"><?= icon('calendar', 16) ?> Next openings</h2>
        <?php if ($openings): ?>
          <ul>
            <?php foreach ($openings as $o): ?>
              <li>
                <a href="book.php?therapist=<?= (int)$o['therapist']['therapist_id'] ?>&date=<?= e($o['date']) ?>">
                  <img class="o-photo" src="<?= e(therapist_photo($o['therapist']['photo_url'])) ?>" alt="">
                  <span class="o-when"><strong><?= e(day_word($o['date'])) ?></strong> <?= e(fmt_time($o['time'])) ?></span>
                  <span class="o-who"><?= e($o['therapist']['full_name']) ?></span>
                  <span class="o-go" aria-hidden="true"><?= icon('chevr', 16) ?></span>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="muted">We're fully booked this week. Call <?= e(BUSINESS_PHONE) ?> and we'll find you a time.</p>
        <?php endif; ?>
      </aside>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap menu-layout">
    <header class="section-head">
      <h2>Treatments</h2>
      <p>Every session includes a short chat about pressure and focus areas before we start.</p>
      <a href="services.php" class="link-arrow">Full treatment details <?= icon('arrow', 16) ?></a>
    </header>
    <ol class="treatment-menu">
      <?php foreach ($services as $s): ?>
        <li>
          <a href="book.php?service=<?= (int)$s['service_id'] ?>">
            <span class="t-line">
              <span class="t-name"><?= e($s['name']) ?></span>
              <span class="t-leader" aria-hidden="true"></span>
              <span class="t-price"><?= e(money($s['price'])) ?></span>
            </span>
            <span class="t-desc"><?= e($s['description']) ?></span>
            <span class="t-meta"><?= icon('clock', 14) ?> <?= (int)$s['duration_minutes'] ?> minutes <span class="t-book">· Book this</span></span>
          </a>
        </li>
      <?php endforeach; ?>
    </ol>
  </div>
</section>

<section class="section section-tint">
  <div class="wrap">
    <header class="section-head center">
      <h2>How booking works</h2>
      <p>Three steps, and you'll get a Booking ID you can use to change or cancel later.</p>
    </header>
    <ol class="steps-row">
      <li><span class="step-n">1</span><h3>Choose a treatment</h3><p>Pick what your body needs today — prices and durations are shown up front.</p></li>
      <li><span class="step-n">2</span><h3>Pick a therapist &amp; time</h3><p>You'll only see times that are genuinely free, already accounting for breaks.</p></li>
      <li><span class="step-n">3</span><h3>Confirm and relax</h3><p>Pay now with GCash or later at the studio. Arrive 5–10 minutes early and we’ll take it from there.</p></li>
    </ol>
    <p class="center"><a href="book.php" class="btn btn-primary">Start booking</a></p>
  </div>
</section>

<section class="section" id="therapists">
  <div class="wrap">
    <header class="section-head section-head-row">
      <div>
        <h2>Meet your therapists</h2>
        <p>Small team, so you’ll see the same familiar faces each visit. Ratings come from clients after their session.</p>
      </div>
      <a href="therapists.php" class="link-arrow">All therapists <?= icon('arrow', 16) ?></a>
    </header>
    <div class="t-grid">
      <?php foreach (array_slice($therapists, 0, 3) as $t) echo therapist_card($t, $offers[$t['therapist_id']] ?? []); ?>
    </div>
  </div>
</section>

<?php if ($reviews): ?>
<section class="section section-tint" id="reviews">
  <div class="wrap">
    <header class="section-head center">
      <h2>What clients say</h2>
      <p><?= stars((float)$overall['avg']) ?> <strong><?= number_format((float)$overall['avg'], 1) ?> out of 5</strong> from <?= (int)$overall['n'] ?> rated session<?= $overall['n'] == 1 ? '' : 's' ?></p>
    </header>
    <div class="quotes">
      <?php foreach ($reviews as $r) echo review_card($r); ?>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="section">
  <div class="wrap faq-layout">
    <header class="section-head">
      <h2>Before your visit</h2>
      <p>Still unsure? <a href="contact.php">Send us a message</a> or call <?= e(BUSINESS_PHONE) ?>.</p>
    </header>
    <div class="faq">
      <details><summary>How early should I arrive?</summary><p>5–10 minutes before your time. That gives you a moment to settle in and tell your therapist about any areas to focus on or avoid.</p></details>
      <details><summary>What do I wear?</summary><p>Undress to your comfort level. You'll be covered with a sheet and blanket the whole time, with only the area being worked on uncovered.</p></details>
      <details><summary>Can I choose my therapist?</summary><p>Yes. After you pick a treatment, you'll see every therapist who offers it and their free times.</p></details>
      <details><summary>How do I cancel or change my booking?</summary><p>Go to <a href="my-bookings.php">My bookings</a> and enter your Booking ID with your phone or email. Changes are free up to <?= (int)get_rule('cancellation_hours', 3) ?> hours before your appointment; after that, please call us.</p></details>
      <details><summary>How do I pay?</summary><p>Pay with GCash when you book (send to our number or scan the QR code, then enter your reference number), or pay at the studio in cash or GCash after your session. Prices on the site are the full price — no hidden fees.</p></details>
      <details><summary>Do you have gift cards or packages?</summary><p>Yes — ask at the front desk or <a href="contact.php">message us</a> for current packages.</p></details>
    </div>
  </div>
</section>

<section class="wrap">
  <div class="cta-band">
    <div>
      <h2>Ready when you are.</h2>
      <p><?= e(BUSINESS_HOURS) ?> · <?= e(BUSINESS_ADDRESS) ?></p>
    </div>
    <a href="book.php" class="btn btn-light">Book a session</a>
  </div>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
