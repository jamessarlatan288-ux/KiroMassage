<?php
/** Client log in / create account (one page, two tabs). */
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Log in or create an account';

$next = $_GET['next'] ?? $_POST['next'] ?? 'my-bookings.php';
if (!preg_match('/^[a-z0-9\-]+\.php(\?[\w=&%\-]*)?$/i', $next)) $next = 'my-bookings.php'; // only local pages

if (current_client()) redirect($next);

$tab = ($_GET['tab'] ?? $_POST['auth_action'] ?? 'login') === 'signup' ? 'signup' : 'login';
$errors = ['login' => null, 'signup' => null];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $pdo = get_db();

    if ($tab === 'login') {
        $email = trim($_POST['email'] ?? '');
        $stmt = $pdo->prepare('SELECT client_id, password_hash FROM clients WHERE email = ?');
        $stmt->execute([$email]);
        $c = $stmt->fetch();
        if ($c && $c['password_hash'] && password_verify($_POST['password'] ?? '', $c['password_hash'])) {
            log_client_in((int)$c['client_id']);
            redirect($next);
        }
        $errors['login'] = 'That email and password don’t match an account. Check for typos, or create an account.';
    } else {
        $name  = trim($_POST['full_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $pass  = $_POST['password'] ?? '';
        $list = [];
        if ($name === '')                                 $list[] = 'Enter your full name.';
        if (!valid_mobile($phone))                        $list[] = MOBILE_ERROR;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL))   $list[] = 'Enter a valid email address.';
        if (strlen($pass) < 8)                            $list[] = 'Use a password of at least 8 characters.';
        if ($pass !== ($_POST['confirm_password'] ?? '')) $list[] = 'The two passwords don’t match.';

        if (!$list) {
            $phone = mobile_digits($phone); // store digits only so lookups match
            $stmt = $pdo->prepare('SELECT client_id, password_hash FROM clients WHERE email = ?');
            $stmt->execute([$email]);
            $existing = $stmt->fetch();
            $hash = password_hash($pass, PASSWORD_DEFAULT);
            if ($existing && $existing['password_hash']) {
                $list[] = 'An account with this email already exists. Log in instead.';
            } elseif ($existing) {
                // They booked as a guest before — upgrade that record so past bookings appear
                $pdo->prepare('UPDATE clients SET full_name = ?, phone = ?, password_hash = ? WHERE client_id = ?')
                    ->execute([$name, $phone, $hash, $existing['client_id']]);
                log_client_in((int)$existing['client_id']);
                flash('Account created. We found your earlier bookings and added them.');
                redirect($next);
            } else {
                $pdo->prepare('INSERT INTO clients (full_name, phone, email, password_hash) VALUES (?, ?, ?, ?)')
                    ->execute([$name, $phone, $email, $hash]);
                log_client_in((int)$pdo->lastInsertId());
                flash('Welcome, ' . explode(' ', $name)[0] . '! Your account is ready.');
                redirect($next);
            }
        }
        $errors['signup'] = implode(' ', $list);
    }
}
$old = fn($k) => e($_POST[$k] ?? '');

/**
 * A password input with its own show/hide eye toggle. Each field toggles
 * independently, keeps the existing input styling, and is fully keyboard
 * accessible (button, not a link, so it never submits the form).
 */
$passwordField = function (string $id, string $name, string $label, string $auto, int $min = 0, bool $hint = false): void { ?>
  <div class="field">
    <label for="<?= e($id) ?>"><?= e($label) ?></label>
    <div class="pass-wrap">
      <input type="password" name="<?= e($name) ?>" id="<?= e($id) ?>" autocomplete="<?= e($auto) ?>"<?= $min ? ' minlength="' . $min . '"' : '' ?> required>
      <button type="button" class="pass-toggle" data-toggle-password aria-label="Show password" aria-pressed="false" aria-controls="<?= e($id) ?>">
        <span class="pass-icon pass-icon-show"><?= icon('eye', 18) ?></span>
        <span class="pass-icon pass-icon-hide"><?= icon('eye-off', 18) ?></span>
      </button>
    </div>
    <?php if ($hint): ?><p class="hint">At least 8 characters.</p><?php endif; ?>
  </div>
<?php };

include __DIR__ . '/includes/header.php';
?>
<section class="section">
  <div class="wrap auth-wrap">
    <div class="auth-intro">
      <h1>Your Kiro account</h1>
      <p class="lede">An account is optional — you can always book as a guest. With one, your details fill in automatically and every booking is in one place.</p>
      <ul class="tick-list">
        <li><?= icon('check', 16) ?> See all your bookings without a Booking ID</li>
        <li><?= icon('check', 16) ?> Book again in two taps</li>
        <li><?= icon('check', 16) ?> Booked as a guest before? Use the same email and we’ll link those bookings</li>
      </ul>
    </div>

    <div class="panel auth-panel">
      <div class="tabs" role="tablist">
        <a role="tab" href="?tab=login&next=<?= urlencode($next) ?>"  aria-selected="<?= $tab === 'login' ? 'true' : 'false' ?>">Log in</a>
        <a role="tab" href="?tab=signup&next=<?= urlencode($next) ?>" aria-selected="<?= $tab === 'signup' ? 'true' : 'false' ?>">Create account</a>
      </div>

      <?php if ($tab === 'login'): ?>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="auth_action" value="login">
          <input type="hidden" name="next" value="<?= e($next) ?>">
          <?php if ($errors['login']): ?><div class="alert alert-error" role="alert"><?= e($errors['login']) ?></div><?php endif; ?>
          <div class="field"><label for="l_email">Email</label><input type="email" name="email" id="l_email" autocomplete="email" required value="<?= $old('email') ?>"></div>
          <?php $passwordField('l_pass', 'password', 'Password', 'current-password'); ?>
          <button class="btn btn-primary btn-block">Log in</button>
          <p class="small muted center mt-m">Forgot your password? Call <?= e(BUSINESS_PHONE) ?> and we’ll reset it.</p>
        </form>
      <?php else: ?>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="auth_action" value="signup">
          <input type="hidden" name="next" value="<?= e($next) ?>">
          <?php if ($errors['signup']): ?><div class="alert alert-error" role="alert"><?= e($errors['signup']) ?></div><?php endif; ?>
          <div class="field"><label for="s_name">Full name</label><input type="text" name="full_name" id="s_name" autocomplete="name" required value="<?= $old('full_name') ?>"></div>
          <div class="field-row">
            <div class="field"><label for="s_phone">Mobile number</label><input type="tel" name="phone" id="s_phone" autocomplete="tel" inputmode="numeric" required value="<?= $old('phone') ?>"></div>
            <div class="field"><label for="s_email">Email</label><input type="email" name="email" id="s_email" autocomplete="email" required value="<?= $old('email') ?>"></div>
          </div>
          <div class="field-row">
            <?php $passwordField('s_pass', 'password', 'Password', 'new-password', 8, true); ?>
            <?php $passwordField('s_pass2', 'confirm_password', 'Repeat password', 'new-password', 8); ?>
          </div>
          <button class="btn btn-primary btn-block">Create account</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
