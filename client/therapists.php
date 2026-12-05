<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'Our therapists';
$pdo = get_db();

$therapists = $pdo->query("SELECT * FROM therapists WHERE is_active = 1 ORDER BY full_name")->fetchAll();
$offers = [];
foreach ($pdo->query("SELECT ts.therapist_id, s.name FROM therapist_services ts
                      JOIN services s ON s.service_id = ts.service_id AND s.is_active = 1 ORDER BY s.name") as $r) {
    $offers[$r['therapist_id']][] = $r['name'];
}

include __DIR__ . '/includes/header.php';
?>
<section class="page-head">
  <div class="wrap">
    <h1>Our therapists</h1>
    <p class="lede">Every therapist is trained and licensed. Ratings come from clients after a completed session and from feedback left on the site, so you know what to expect.</p>
  </div>
</section>

<section class="section section-tight">
  <div class="wrap t-grid">
    <?php foreach ($therapists as $t) echo therapist_card($t, $offers[$t['therapist_id']] ?? []); ?>
    <?php if (!$therapists): ?><p class="empty"><?= icon('users', 26) ?>Our team page is being updated. Call <?= e(BUSINESS_PHONE) ?> to book.</p><?php endif; ?>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
