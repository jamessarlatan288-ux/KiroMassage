<?php
/** One therapist's profile: specialization, bio, star ratings and client reviews. */
require __DIR__ . '/includes/bootstrap.php';
$pdo = get_db();

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM therapists WHERE therapist_id = ? AND is_active = 1");
$stmt->execute([$id]);
$t = $stmt->fetch();

if (!$t) {
    $pageTitle = 'Therapist not found';
    include __DIR__ . '/includes/header.php';
    echo '<section class="section wrap"><p class="empty">' . icon('search', 26) . 'We couldn’t find that therapist. <a href="therapists.php" class="link">See our whole team</a>.</p></section>';
    include __DIR__ . '/includes/footer.php';
    exit;
}

$pageTitle = $t['full_name'];
$stmt = $pdo->prepare("SELECT s.service_id, s.name, s.duration_minutes, s.price 
                       FROM therapist_services ts 
                       JOIN services s ON s.service_id = ts.service_id AND s.is_active = 1
                       WHERE ts.therapist_id = ? 
                       ORDER BY s.name");
$stmt->execute([$id]);
$services = $stmt->fetchAll();

$reviews = latest_reviews(50, $id);
$ratings = therapist_ratings()[$id] ?? null;

include __DIR__ . '/includes/header.php';
?>

<section class="section profile">
  <div class="wrap profile-grid">
    <div class="profile-main">
      <div class="profile-head">
        <img src="<?= e(therapist_photo($t['photo_url'])) ?>" alt="<?= e($t['full_name']) ?>" class="profile-photo">
        <div>
          <h1><?= e($t['full_name']) ?></h1>
          <p class="profile-spec"><?= e($t['specialization']) ?></p>
          <?= rating_line($id) ?>
        </div>
      </div>
      
      <div class="profile-bio">
        <h2>About <?= e(explode(' ', $t['full_name'])[0]) ?></h2>
        <p><?= nl2br(e($t['bio'])) ?></p>
      </div>
      
      <div class="profile-reviews" id="reviews">
        <h2>What clients say</h2>
        <?php if (!$reviews): ?>
          <p class="empty-inline">No reviews yet for <?= e(explode(' ', $t['full_name'])[0]) ?>. Be the first to rate their session!</p>
        <?php else: ?>
          <div class="quotes quotes-stacked">
            <?php foreach ($reviews as $r) echo review_card($r, false); ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
    
    <aside class="profile-side">
      <div class="card card-tint">
        <h3>Book with <?= e(explode(' ', $t['full_name'])[0]) ?></h3>
        <p class="sub">Choose a treatment to see available times.</p>
        <ul class="profile-services">
          <?php foreach ($services as $s): ?>
            <li>
              <a href="book.php?therapist=<?= $id ?>&service=<?= (int)$s['service_id'] ?>">
                <span class="s-name"><?= e($s['name']) ?></span>
                <span class="s-meta"><?= (int)$s['duration_minutes'] ?> min · <?= e(money($s['price'])) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
        <a href="book.php?therapist=<?= $id ?>" class="btn btn-primary btn-block">Book a session</a>
      </div>
      
      <div class="card card-ghost mt-s">
        <h3>Need help?</h3>
        <p class="sub">Not sure which treatment is right? <a href="contact.php" class="link">Send us a message</a> or call <?= e(BUSINESS_PHONE) ?>.</p>
      </div>
    </aside>
  </div>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
