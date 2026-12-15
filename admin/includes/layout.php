<?php
/** Admin page chrome. Usage: admin_header('Title', 'optional subtitle'); … admin_footer(); */

function admin_nav(): array {
    $nav = [
        'Daily' => [
            'dashboard.php' => ['Overview', 'home'],
            'bookings.php'  => ['Schedule', 'calendar'],
            'sessions.php'  => ['Sessions', 'play'],
            'payments.php'  => ['Payments', 'wallet'],
        ],
        'People' => [
            'clients.php'  => ['Clients', 'users'],
            'feedback.php' => ['Feedback', 'inbox'],
        ],
    ];
    if (is_owner()) {
        $nav['Business'] = [
            'reports.php'    => ['Reports', 'chart'],
            'services.php'   => ['Treatments', 'tag'],
            'therapists.php' => ['Therapists', 'user'],
            'scheduling.php' => ['Scheduling', 'clock'],
            'settings.php'   => ['Settings', 'cog'],
        ];
    } else {
        $nav['Account'] = ['settings.php' => ['My password', 'cog']];
    }
    return $nav;
}

function admin_header(string $title, string $subtitle = '', string $actionsHtml = ''): void {
    $current = basename($_SERVER['PHP_SELF']);
    if ($current === 'therapist.php') $current = 'therapists.php';
    $me = current_admin();
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title><?= e($title) ?> · Kiro staff</title>
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="stylesheet" href="assets/admin.css?v=<?= (int)filemtime(__DIR__ . '/../assets/admin.css') ?>">
</head>
<body>
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <a href="dashboard.php" class="sb-brand">
      <span class="sb-mark"><img src="assets/logo-mark.png" alt=""></span>
      <span><strong>Kiro</strong><small>Staff panel</small></span>
    </a>
    <nav aria-label="Admin">
      <?php foreach (admin_nav() as $group => $items): ?>
        <div class="sb-group"><?= e($group) ?></div>
        <?php foreach ($items as $file => [$label, $ic]): ?>
          <a href="<?= $file ?>" class="sb-link" <?= $current === $file ? 'aria-current="page"' : '' ?>>
            <?= icon($ic, 18) ?><span><?= e($label) ?></span>
            <?php if ($file === 'feedback.php' && unread_messages()): ?><span class="sb-count"><?= unread_messages() ?></span><?php endif; ?>
            <?php if ($file === 'payments.php' && pending_payments()): ?><span class="sb-count"><?= pending_payments() ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="sb-foot">
      <a href="../client/" target="_blank" rel="noopener" class="sb-link"><?= icon('external', 18) ?><span>View client site</span></a>
      <div class="sb-user">
        <span class="sb-avatar"><?= e(initials($me['username'])) ?></span>
        <span class="sb-user-text"><strong><?= e($me['username']) ?></strong><small><?= $me['role'] === 'admin' ? 'Administrator' : 'Front desk' ?></small></span>
        <a href="logout.php" class="sb-logout" title="Log out" aria-label="Log out"><?= icon('logout', 18) ?></a>
      </div>
    </div>
  </aside>
  <div class="sb-scrim" id="sbScrim"></div>

  <div class="main">
    <header class="topbar">
      <button class="sb-toggle" id="sbToggle" aria-label="Open menu" aria-controls="sidebar"><?= icon('menu', 22) ?></button>
      <div class="topbar-title">
        <h1><?= e($title) ?></h1>
        <?php if ($subtitle): ?><p><?= $subtitle ?></p><?php endif; ?>
      </div>
      <?php if ($actionsHtml): ?><div class="topbar-actions"><?= $actionsHtml ?></div><?php endif; ?>
    </header>
    <div class="content">
      <?php foreach (take_flashes() as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?></div>
      <?php endforeach; ?>
<?php
}

function admin_footer(): void { ?>
    </div>
  </div>
</div>
<script src="assets/admin.js?v=<?= (int)filemtime(__DIR__ . '/../assets/admin.js') ?>"></script>
</body>
</html>
<?php }
