<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$pdo = get_db();
$owner = is_owner();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'password') {
        $stmt = $pdo->prepare('SELECT password_hash FROM admins WHERE admin_id = ?');
        $stmt->execute([$me['admin_id']]);
        $new = $_POST['new_password'] ?? '';
        if (!password_verify($_POST['current_password'] ?? '', (string)$stmt->fetchColumn())) flash('Your current password is wrong.', 'error');
        elseif (strlen($new) < 8) flash('Use at least 8 characters for the new password.', 'error');
        elseif ($new !== ($_POST['confirm_password'] ?? '')) flash('The new passwords don’t match.', 'error');
        else {
            $pdo->prepare('UPDATE admins SET password_hash = ? WHERE admin_id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['admin_id']]);
            flash('Password changed.');
        }
    }

    if ($owner && $action === 'gcash') {
        $up = $pdo->prepare('INSERT INTO booking_rules (rule_key, rule_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value)');
        $up->execute(['gcash_enabled', isset($_POST['gcash_enabled']) ? '1' : '0']);
        $up->execute(['gcash_name', mb_substr(trim($_POST['gcash_name'] ?? ''), 0, 60)]);
        $up->execute(['gcash_number', mb_substr(trim($_POST['gcash_number'] ?? ''), 0, 60)]);
        $up->execute(['gcash_sim_enabled', isset($_POST['gcash_sim_enabled']) ? '1' : '0']);
        $up->execute(['gcash_public_url', mb_substr(trim($_POST['gcash_public_url'] ?? ''), 0, 120)]);
        $imgDir = __DIR__ . '/../client/assets/img';
        $msg = 'GCash settings saved.';
        if (!empty($_FILES['gcash_qr']['name'])) {
            try {
                $tmp = save_uploaded_image($_FILES['gcash_qr'], $imgDir, 'qr-upload', 1000, 1000);
                foreach (glob($imgDir . '/gcash-qr.*') ?: [] as $old) @unlink($old);
                rename($imgDir . '/' . $tmp, $imgDir . '/gcash-qr.' . pathinfo($tmp, PATHINFO_EXTENSION));
                $msg = 'GCash settings and QR code saved.';
            } catch (RuntimeException $ex) { flash('QR code: ' . $ex->getMessage(), 'error'); }
        } elseif (isset($_POST['remove_qr'])) {
            foreach (glob($imgDir . '/gcash-qr.*') ?: [] as $old) @unlink($old);
            $msg = 'GCash settings saved and QR code removed.';
        }
        flash($msg);
        redirect('settings.php#gcash');
    }

    if ($owner && $action === 'ocr') {
        $pdo->prepare('INSERT INTO booking_rules (rule_key, rule_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value)')
            ->execute(['ocr_receipt_check', isset($_POST['ocr_receipt_check']) ? '1' : '0']);
        flash('Receipt reading saved.');
        redirect('settings.php#ocr');
    }

    if ($owner && $action === 'rules') {
        $up = $pdo->prepare('INSERT INTO booking_rules (rule_key, rule_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value)');
        foreach (RULE_DEFAULTS as $key => $_) {
            if (isset($_POST['rules'][$key])) $up->execute([$key, (string)max(0, (int)$_POST['rules'][$key])]);
        }
        flash('Booking rules saved. They apply to the website right away.');
    }

    if ($owner && $action === 'add_user') {
        $u = trim($_POST['username'] ?? ''); $p = $_POST['password'] ?? '';
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'staff';
        if ($u === '' || strlen($p) < 8) flash('Enter a username and a password of at least 8 characters.', 'error');
        else {
            try {
                $pdo->prepare('INSERT INTO admins (username, password_hash, role) VALUES (?, ?, ?)')->execute([$u, password_hash($p, PASSWORD_DEFAULT), $role]);
                flash("Account “{$u}” created. Share the password with them in person.");
            } catch (PDOException $ex) { flash('That username is already taken.', 'error'); }
        }
    }

    if ($owner && $action === 'delete_user' && (int)$_POST['admin_id'] !== $me['admin_id']) {
        $pdo->prepare('DELETE FROM admins WHERE admin_id = ?')->execute([(int)$_POST['admin_id']]);
        flash('Account removed.');
    }

    if ($owner && $action === 'reset_user' && strlen($_POST['password'] ?? '') >= 8) {
        $pdo->prepare('UPDATE admins SET password_hash = ? WHERE admin_id = ?')->execute([password_hash($_POST['password'], PASSWORD_DEFAULT), (int)$_POST['admin_id']]);
        flash('Password reset.');
    }
    redirect('settings.php');
}

$rules = get_rules(true);
$users = $owner ? $pdo->query('SELECT admin_id, username, role, created_at FROM admins ORDER BY role, username')->fetchAll() : [];

admin_header($owner ? 'Settings' : 'My password', $owner ? 'Booking rules, staff accounts and your password' : '');
?>
<div class="grid-1-1">
  <?php if ($owner): ?>
  <section class="card">
    <div class="card-head"><h2>Booking rules</h2><span class="sub">Used by the website’s booking form</span></div>
    <form method="POST">
      <?= csrf_field() ?><input type="hidden" name="action" value="rules">
      <?php foreach (RULE_DEFAULTS as $key => [$default, $label]): ?>
        <div class="rule-row">
          <label for="r_<?= $key ?>"><?= e($label) ?></label>
          <input type="number" min="0" id="r_<?= $key ?>" name="rules[<?= $key ?>]" value="<?= e($rules[$key] ?? $default) ?>">
        </div>
      <?php endforeach; ?>
      <button class="btn btn-primary">Save rules</button>
    </form>
  </section>
  <?php endif; ?>

  <section class="card">
    <div class="card-head"><h2>Change your password</h2><span class="sub">Logged in as <?= e($me['username']) ?></span></div>
    <form method="POST">
      <?= csrf_field() ?><input type="hidden" name="action" value="password">
      <label for="cp">Current password</label><input type="password" id="cp" name="current_password" required autocomplete="current-password">
      <label for="np">New password</label><input type="password" id="np" name="new_password" required minlength="8" autocomplete="new-password">
      <label for="np2">Repeat new password</label><input type="password" id="np2" name="confirm_password" required minlength="8" autocomplete="new-password">
      <button class="btn btn-primary">Change password</button>
    </form>
  </section>
</div>

<?php if ($owner): $qr = gcash_qr(); ?>
<section class="card" id="gcash">
  <div class="card-head"><h2>GCash payments</h2><span class="sub">Shown to clients who choose “Pay now with GCash” when booking</span></div>
  <form method="POST" enctype="multipart/form-data" class="gcash-settings">
    <?= csrf_field() ?><input type="hidden" name="action" value="gcash">
    <div>
      <label class="check-row"><input type="checkbox" name="gcash_enabled" value="1" <?= gcash_enabled() ? 'checked' : '' ?>><span>Let clients pay with GCash on the website</span></label>
      <div class="form-grid">
        <div><label for="g_name">Account name</label><input type="text" id="g_name" name="gcash_name" maxlength="60" value="<?= e(get_rule('gcash_name')) ?>" required></div>
        <div><label for="g_num">GCash number</label><input type="text" id="g_num" name="gcash_number" maxlength="60" value="<?= e(get_rule('gcash_number')) ?>" required></div>
      </div>
      <label for="g_qr">Official GCash QR <span class="sub">downloaded from GCash › QR › Download</span></label>
      <input type="file" id="g_qr" name="gcash_qr" accept="image/png,image/jpeg,image/webp">
      <?php if ($qr): ?><label class="check-row"><input type="checkbox" name="remove_qr" value="1"><span>Remove the current QR code</span></label><?php endif; ?>
      <p class="sub">Upload the real QR from the GCash app to enable Scan to Pay. A website-generated text QR cannot open GCash and is not used for payments.</p>

      <label class="check-row"><input type="checkbox" name="gcash_sim_enabled" value="1" <?= gcash_sim_enabled() ? 'checked' : '' ?>><span>Generate a GCash QR + payment slip for testing</span></label>
      <label for="g_pub">Phone address <span class="sub">optional — the address your phone can reach this site on</span></label>
      <input type="text" id="g_pub" name="gcash_public_url" maxlength="120" value="<?= e(get_rule('gcash_public_url')) ?>" placeholder="<?= e(preg_replace('#^https?://#', '', gcash_public_url())) ?>">
      <p class="sub">Leave blank to detect it automatically (now <code><?= e(preg_replace('#^https?://#', '', gcash_public_url())) ?></code>). Your phone must be on the same Wi-Fi as this computer.</p>
      <button class="btn btn-primary">Save GCash settings</button>
    </div>
    <div class="qr-preview">
      <?php if ($qr): ?><img src="../client/<?= e($qr) ?>?v=<?= filemtime(__DIR__ . '/../client/' . $qr) ?>" alt="Current official GCash QR code"><span class="sub">Official scan-to-pay QR code</span>
      <?php else: ?><span class="no-proof"><?= icon('image', 22) ?>No official GCash QR uploaded. Clients can use the account number, but Scan to Pay is unavailable.</span><?php endif; ?>
    </div>
  </form>
</section>

<section class="card" id="gcash-generator">
  <div class="card-head"><h2>Generated GCash QR</h2><span class="sub">Made on this server — scan it to open the payment slip</span></div>
  <?php if (!gcash_sim_enabled()): ?>
    <p class="empty"><?= icon('image', 22) ?><br>Switched off. Tick “Generate a GCash QR + payment slip for testing” above and save to use it.</p>
  <?php else: ?>
    <div class="gcash-settings">
      <div class="qr-preview">
        <img src="../client/api/gcash_qr.php?v=<?= e(substr(md5(gcash_slip_url()), 0, 8)) ?>" alt="Generated GCash QR code" width="240" height="240">
        <span class="sub">Points to the payment slip</span>
      </div>
      <div>
        <p class="sub">A phone opening this link lands at <code><?= e(gcash_slip_url()) ?></code>. The slip is drawn in the phone's browser, so the client can save it and upload it as their receipt.</p>
        <?php $pub = gcash_public_url(); ?>
        <?php if (str_contains($pub, 'localhost') || str_contains($pub, '127.0.0.1')): ?>
          <p class="sub gcash-warn"><strong>Phones can’t open “localhost”</strong> — it means the phone itself. Put this computer’s LAN address in <em>Phone address</em> above<?= detected_lan_ip() ? ' (looks like <code>' . e(detected_lan_ip()) . '</code>)' : '' ?>, then save.</p>
        <?php else: ?>
          <p class="sub">Open this link on a phone that is on the <strong>same Wi-Fi</strong>. If it won’t load, check the <em>phone address</em> above.</p>
        <?php endif; ?>
        <p class="sub">This QR is an ordinary QR code, not a GCash payment code — it does not move money. The slip it opens is clearly marked <strong>simulated</strong>, and the Payments page flags it, so it can never be mistaken for proof of payment.</p>
        <div class="gen-qr-actions">
          <a class="btn btn-ghost btn-sm" href="../client/api/gcash_qr.php?download=1" download="kiro-gcash-qr.svg">Download QR</a>
          <a class="btn btn-ghost btn-sm" href="../client/gcash_slip.php" target="_blank" rel="noopener">Open the slip</a>
        </div>
      </div>
    </div>
  <?php endif; ?>
</section>

<?php $ocr = ocr_engine_info(); ?>
<section class="card" id="ocr">
  <div class="card-head"><h2>Receipt reading (OCR)</h2><span class="sub">Free and local — Tesseract 5, no paid service</span></div>
  <form method="POST">
    <?= csrf_field() ?><input type="hidden" name="action" value="ocr">
    <label class="check-row"><input type="checkbox" name="ocr_receipt_check" value="1" <?= get_rule('ocr_receipt_check', '1') === '1' ? 'checked' : '' ?>><span>Read uploaded GCash receipts automatically</span></label>
    <p class="sub">When a client uploads a screenshot, OCR fills in the <strong>reference number, amount, transaction date/time and recipient</strong> for you and shows how they compare to the booking. It only <strong>reads</strong> the image — a screenshot is never proof that money was received, so you still approve every payment by hand on the <a href="payments.php">Payments</a> page.</p>
    <div class="notice">
      <?php if ($ocr['available']): ?>
        <?= icon('check', 16) ?> <span>Tesseract is installed. <span class="sub"><?= e($ocr['version'] ?: 'Version unknown') ?> · <?= e($ocr['path']) ?></span></span>
      <?php else: ?>
        <?= icon('x', 16) ?> <span>Tesseract was not found at <code><?= e($ocr['path']) ?></code>. Receipt reading stays off; the rest of the site works as normal. Install it, then reload this page.</span>
      <?php endif; ?>
    </div>
    <button class="btn btn-primary">Save</button>
  </form>
</section>

<section class="card">
  <div class="card-head"><h2>Staff accounts</h2><span class="sub"><strong>Administrator</strong>: everything. <strong>Front desk</strong>: overview, schedule, sessions, clients and messages only.</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Username</th><th>Role</th><th>Created</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr>
        <td><strong><?= e($u['username']) ?></strong><?= $u['admin_id'] == $me['admin_id'] ? ' <span class="sub">(you)</span>' : '' ?></td>
        <td><?= $u['role'] === 'admin' ? 'Administrator' : 'Front desk' ?></td>
        <td><?= e(fmt_date($u['created_at'], 'M j, Y')) ?></td>
        <td class="right">
          <?php if ($u['admin_id'] != $me['admin_id']): ?>
            <form method="POST" class="inline-form" onsubmit="const p = prompt('New password for <?= e(addslashes($u['username'])) ?> (8+ characters):'); if (!p) return false; this.password.value = p;">
              <?= csrf_field() ?><input type="hidden" name="action" value="reset_user"><input type="hidden" name="admin_id" value="<?= $u['admin_id'] ?>"><input type="hidden" name="password">
              <button class="btn btn-ghost btn-sm">Reset password</button>
            </form>
            <form method="POST" class="inline-form" onsubmit="return confirm('Remove <?= e(addslashes($u['username'])) ?>? They will no longer be able to log in.')">
              <?= csrf_field() ?><input type="hidden" name="action" value="delete_user"><input type="hidden" name="admin_id" value="<?= $u['admin_id'] ?>">
              <button class="btn btn-ghost btn-sm">Remove</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <form method="POST" class="form-grid form-grid-4 mt-s">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_user">
    <div><label>Username</label><input type="text" name="username" required autocomplete="off"></div>
    <div><label>Password</label><input type="password" name="password" required minlength="8" autocomplete="new-password"></div>
    <div><label>Role</label><select name="role"><option value="staff">Front desk</option><option value="admin">Administrator</option></select></div>
    <div class="align-end"><button class="btn btn-ghost"><?= icon('plus', 14) ?> Add account</button></div>
  </form>
</section>
<?php endif; ?>
<?php admin_footer(); ?>
