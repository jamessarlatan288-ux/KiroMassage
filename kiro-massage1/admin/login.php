<?php
require __DIR__ . '/includes/bootstrap.php';
if (current_admin()) redirect('dashboard.php');

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // Slow down repeated guessing
    $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
    if ($_SESSION['login_attempts'] > 5) sleep(min(5, $_SESSION['login_attempts'] - 5));

    $stmt = get_db()->prepare('SELECT * FROM admins WHERE username = ?');
    $stmt->execute([trim($_POST['username'] ?? '')]);
    $admin = $stmt->fetch();

    if ($admin && password_verify($_POST['password'] ?? '', $admin['password_hash'])) {
        session_regenerate_id(true);
        unset($_SESSION['login_attempts']);
        $_SESSION['admin_id'] = $admin['admin_id'];
        $_SESSION['admin_username'] = $admin['username'];
        $_SESSION['admin_role'] = $admin['role'];
        redirect('dashboard.php');
    }
    $error = 'Wrong username or password.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Staff login · Kiro</title>
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="stylesheet" href="assets/admin.css">
</head>
<body class="login-page">
  <main class="login-box">
    <div class="login-brand"><span class="sb-mark"><img src="assets/logo-mark.png" alt=""></span><div><strong>Kiro staff panel</strong><small>Bookings, sessions and setup</small></div></div>
    <form method="POST" class="card">
      <?= csrf_field() ?>
      <h1>Log in</h1>
      <?php if (isset($_GET['out'])): ?><div class="alert alert-info">You’re logged out.</div><?php endif; ?>
      <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <label for="username">Username or email</label>
      <input type="text" name="username" id="username" required autofocus autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>">
      <label for="password">Password</label>
      <input type="password" name="password" id="password" required autocomplete="current-password">
      <button class="btn btn-primary btn-block">Log in</button>
    </form>
    <p class="login-foot">Not staff? <a href="../client/">Go to the booking site</a></p>
  </main>
</body>
</html>
