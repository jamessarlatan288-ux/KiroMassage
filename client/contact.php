<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Contact';
$me = current_client();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $name  = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $msg   = trim($_POST['message'] ?? '');
    if ($name === '' || $msg === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Add your name, a valid email and a message.';
    } elseif ($phone !== '' && !valid_mobile($phone)) {
        $error = MOBILE_ERROR;
    } else {
        // Saved for the team — it appears in Admin → Messages
        get_db()->prepare('INSERT INTO contact_messages (name, email, phone, message) VALUES (?, ?, ?, ?)')
            ->execute([$name, $email, $phone !== '' ? mobile_digits($phone) : null, mb_substr($msg, 0, 4000)]);
        flash('Message sent. We usually reply within one working day.');
        redirect('contact.php');
    }
}
$old = fn($k, $d = '') => e($_POST[$k] ?? $d);

include __DIR__ . '/includes/header.php';
?>
<section class="page-head page-head-compact">
  <div class="wrap">
    <h1>Contact us</h1>
    <p class="lede">Questions about a treatment, a group booking or gift cards? Message us or drop by.</p>
  </div>
</section>

<section class="section section-tight">
  <div class="wrap contact-grid">
    <div>
      <ul class="contact-list">
        <li><?= icon('pin') ?><div><strong>Studio</strong><span><?= e(BUSINESS_ADDRESS) ?></span></div></li>
        <li><?= icon('clock') ?><div><strong>Hours</strong><span><?= e(BUSINESS_HOURS) ?></span></div></li>
        <li><?= icon('phone') ?><div><strong>Call or text</strong><a href="tel:<?= e(preg_replace('/\D/', '', BUSINESS_PHONE)) ?>"><?= e(BUSINESS_PHONE) ?></a></div></li>
        <li><?= icon('mail') ?><div><strong>Email</strong><a href="mailto:<?= e(BUSINESS_EMAIL) ?>"><?= e(BUSINESS_EMAIL) ?></a></div></li>
      </ul>
      <div class="map">
        <iframe title="Map to the studio" src="https://www.google.com/maps?q=<?= urlencode(BUSINESS_ADDRESS) ?>&output=embed" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
      </div>
    </div>

    <form method="POST" class="panel">
      <?= csrf_field() ?>
      <h2 class="h3">Send a message</h2>
      <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <div class="field"><label for="c_name">Name</label><input type="text" name="name" id="c_name" required autocomplete="name" value="<?= $old('name', $me['full_name'] ?? '') ?>"></div>
      <div class="field-row">
        <div class="field"><label for="c_email">Email</label><input type="email" name="email" id="c_email" required autocomplete="email" value="<?= $old('email', $me['email'] ?? '') ?>"></div>
        <div class="field"><label for="c_phone">Mobile <span class="optional">optional</span></label><input type="tel" name="phone" id="c_phone" autocomplete="tel" inputmode="numeric" value="<?= $old('phone', $me['phone'] ?? '') ?>"></div>
      </div>
      <div class="field"><label for="c_msg">Message</label><textarea name="message" id="c_msg" rows="5" required><?= $old('message') ?></textarea></div>
      <button class="btn btn-primary btn-block">Send message</button>
    </form>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
