<?php
$fbMe = current_client();
$fbTherapists = get_db()->query('SELECT therapist_id, full_name FROM therapists WHERE is_active = 1 ORDER BY full_name')->fetchAll();
$fbReturn = str_replace(["\r", "\n"], '', $_SERVER['REQUEST_URI'] ?? 'index.php');
?>
</main>

<footer class="site-footer">
  <div class="wrap footer-grid">
    <div class="footer-brand">
      <img src="assets/img/logo-full.png" alt="Kiro Massage &amp; Therapy — where science meets the art of relaxation" class="footer-logo" width="900" height="705">
      <p>A quiet room, a skilled therapist and an hour that's entirely yours.</p>
      <a href="book.php" class="btn btn-light btn-sm">Book a session</a>
    </div>
    <div>
      <h2 class="footer-h">Visit</h2>
      <p><?= icon('pin', 16) ?> <?= e(BUSINESS_ADDRESS) ?></p>
      <p><?= icon('clock', 16) ?> <?= e(BUSINESS_HOURS) ?></p>
    </div>
    <div>
      <h2 class="footer-h">Get in touch</h2>
      <p><?= icon('phone', 16) ?> <a href="tel:<?= e(preg_replace('/\D/', '', BUSINESS_PHONE)) ?>"><?= e(BUSINESS_PHONE) ?></a></p>
      <p><?= icon('mail', 16) ?> <a href="mailto:<?= e(BUSINESS_EMAIL) ?>"><?= e(BUSINESS_EMAIL) ?></a></p>
    </div>
    <div>
      <h2 class="footer-h">Your booking</h2>
      <p><a href="my-bookings.php">Find or change a booking</a></p>
      <p><a href="account.php">Create an account</a></p>
    </div>
  </div>

  <div class="wrap footer-feedback">
    <h2 class="footer-h">Share your feedback</h2>
    <p class="footer-feedback-lede">Rate a therapist or the store and leave a message — it goes straight to our team.</p>
    <form method="POST" action="feedback.php" class="footer-feedback-form">
      <?= csrf_field() ?>
      <input type="hidden" name="return" value="<?= e($fbReturn) ?>">
      <div class="footer-feedback-grid">
        <div class="field">
          <label for="fb_target">Who is this about?</label>
          <select name="target" id="fb_target" required>
            <option value="therapist">A therapist</option>
            <option value="store">The store</option>
          </select>
        </div>
        <div class="field" data-therapist-field>
          <label for="fb_therapist">Therapist</label>
          <select name="therapist_id" id="fb_therapist" required>
            <option value="">Choose a therapist…</option>
            <?php foreach ($fbTherapists as $t): ?>
              <option value="<?= (int)$t['therapist_id'] ?>"><?= e($t['full_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="fb_name">Your name</label>
          <input type="text" name="name" id="fb_name" required maxlength="150" autocomplete="name" value="<?= e($fbMe['full_name'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="fb_email">Email <span class="optional">optional</span></label>
          <input type="email" name="email" id="fb_email" maxlength="150" autocomplete="email" value="<?= e($fbMe['email'] ?? '') ?>">
        </div>
      </div>
      <div class="field">
        <label>Your rating</label>
        <fieldset class="star-input">
          <legend class="sr-only">Your rating</legend>
          <?php for ($n = 5; $n >= 1; $n--): ?>
            <input type="radio" name="rating" id="fb_r<?= $n ?>" value="<?= $n ?>" required><label for="fb_r<?= $n ?>" title="<?= $n ?> star<?= $n > 1 ? 's' : '' ?>">★<span class="sr-only"><?= $n ?> star<?= $n > 1 ? 's' : '' ?></span></label>
          <?php endfor; ?>
        </fieldset>
      </div>
      <div class="field">
        <label for="fb_message">Message <span class="optional">optional</span></label>
        <textarea name="message" id="fb_message" rows="3" maxlength="2000" placeholder="What did you like? What could we do better?"></textarea>
      </div>
      <button class="btn btn-light btn-sm">Send feedback</button>
    </form>
  </div>

  <div class="wrap footer-bottom">© <?= date('Y') ?> <?= e(BUSINESS_NAME) ?></div>
</footer>

<script src="assets/js/site.js?v=<?= (int)filemtime(__DIR__ . '/../assets/js/site.js') ?>"></script>
<?php if (!empty($pageScripts)) foreach ($pageScripts as $s): ?>
<script src="<?= e($s) ?>?v=<?= (int)filemtime(__DIR__ . '/../' . $s) ?>"></script>
<?php endforeach; ?>
</body>
</html>
