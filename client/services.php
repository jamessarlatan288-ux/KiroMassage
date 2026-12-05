<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Treatments & prices';
$pdo = get_db();

$services = $pdo->query("SELECT * FROM services WHERE is_active = 1 ORDER BY duration_minutes, price")->fetchAll();

$byService = [];
foreach ($pdo->query("
    SELECT ts.service_id, t.full_name FROM therapist_services ts
    JOIN therapists t ON t.therapist_id = ts.therapist_id AND t.is_active = 1
    ORDER BY t.full_name") as $r) {
    $byService[$r['service_id']][] = $r['full_name'];
}

include __DIR__ . '/includes/header.php';
?>

<section class="page-head">
  <div class="wrap">
    <h1>Treatments &amp; prices</h1>
    <p class="lede">All treatments take place in a private room. Prices are per session and paid at the studio.</p>
  </div>
</section>

<section class="section section-tight">
  <div class="wrap">
    <div class="service-list">
      <?php foreach ($services as $s): $who = $byService[$s['service_id']] ?? []; ?>
        <article class="service-row">
          <div class="service-main">
            <h2><?= e($s['name']) ?></h2>
            <p><?= e($s['description']) ?></p>
            <p class="muted small"><?= icon('user', 14) ?>
              <?= $who ? 'With ' . e(implode(' or ', $who)) : 'Ask us about availability' ?>
            </p>
          </div>
          <div class="service-side">
            <div class="service-price"><?= e(money($s['price'])) ?></div>
            <div class="muted small"><?= (int)$s['duration_minutes'] ?> minutes</div>
            <?php if ($who): ?>
              <a href="book.php?service=<?= (int)$s['service_id'] ?>" class="btn btn-primary btn-sm">Book this</a>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
      <?php if (!$services): ?><p class="empty"><?= icon('tag', 26) ?>Our treatment list is being updated. Call <?= e(BUSINESS_PHONE) ?> to book.</p><?php endif; ?>
    </div>
  </div>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
