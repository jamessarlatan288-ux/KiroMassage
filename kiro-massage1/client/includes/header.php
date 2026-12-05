<?php
/** Client site header. Set $pageTitle (and optionally $bodyClass) before including. */
$current = basename($_SERVER['PHP_SELF']);
if ($current === 'therapist.php') $current = 'therapists.php';
$me = current_client();
$nav = [
    'index.php'      => 'Home',
    'services.php'   => 'Treatments',
    'therapists.php' => 'Therapists',
    'about.php'      => 'About',
    'contact.php'    => 'Contact',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= isset($pageTitle) ? e($pageTitle) . ' | ' : '' ?><?= e(BUSINESS_NAME) ?></title>
<meta name="description" content="Book a massage online at <?= e(BUSINESS_NAME) ?>, <?= e(BUSINESS_ADDRESS) ?>.">
<link rel="icon" type="image/png" href="assets/img/favicon.png">
<link rel="stylesheet" href="assets/css/site.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/site.css') ?>">
</head>
<body class="<?= e($bodyClass ?? '') ?>">
<a class="skip-link" href="#main">Skip to content</a>

<header class="site-header">
  <div class="wrap header-row">
    <a href="index.php" class="brand" aria-label="<?= e(BUSINESS_NAME) ?> home">
      <img src="assets/img/logo-mark.png" alt="" class="brand-logo" width="75" height="48">
      <span class="brand-name"><strong>KIRO</strong><span>Massage &amp; Therapy</span></span>
    </a>

    <button class="nav-toggle" id="navToggle" aria-expanded="false" aria-controls="siteNav">
      <?= icon('menu', 22) ?><span class="sr-only">Menu</span>
    </button>

    <nav class="site-nav" id="siteNav" aria-label="Main">
      <ul class="nav-links">
        <?php foreach ($nav as $file => $label): ?>
          <li><a href="<?= $file ?>" <?= $current === $file ? 'aria-current="page"' : '' ?>><?= $label ?></a></li>
        <?php endforeach; ?>
      </ul>
      <div class="nav-actions">
        <a href="my-bookings.php" class="nav-quiet" <?= $current === 'my-bookings.php' ? 'aria-current="page"' : '' ?>>My bookings</a>
        <?php if ($me): ?>
          <span class="nav-user" title="Logged in as <?= e($me['email']) ?>"><span class="avatar-sm"><?= e(initials($me['full_name'])) ?></span><?= e(explode(' ', $me['full_name'])[0]) ?></span>
          <a href="logout.php" class="nav-quiet">Log out</a>
        <?php else: ?>
          <a href="account.php" class="nav-quiet" <?= $current === 'account.php' ? 'aria-current="page"' : '' ?>>Log in</a>
        <?php endif; ?>
        <a href="book.php" class="btn btn-primary btn-sm">Book now</a>
      </div>
    </nav>
  </div>
</header>

<main id="main">
<?php foreach (take_flashes() as $f): ?>
  <div class="wrap"><div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?></div></div>
<?php endforeach; ?>
