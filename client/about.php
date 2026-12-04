<?php
require __DIR__ . '/includes/bootstrap.php';
$pageTitle = 'About us';
include __DIR__ . '/includes/header.php';
?>
<section class="page-head">
  <div class="wrap">
    <h1>About Kiro</h1>
    <p class="lede">A neighbourhood massage studio in, built around one idea: you should leave feeling better than you arrived.</p>
  </div>
</section>

<section class="section section-tight">
  <div class="wrap about-grid">
    <img src="assets/img/hero-spa.jpg" alt="One of our treatment rooms" class="about-img" loading="lazy">
    <div class="prose">
      <h2>Who we are</h2>
      <p>Kiro Massage &amp; Therapy offers professional massage in a clean, quiet and welcoming space. Every therapist on our team is trained and experienced, and each session is shaped around what your body needs that day.</p>
      <h2>What we offer</h2>
      <p>From relaxing Swedish massage to deep-tissue and therapeutic work, our treatments cover everyday stress relief as well as specific muscle and joint concerns. See the full <a href="services.php">treatment list</a> or meet <a href="therapists.php">our therapists</a>.</p>
      <h2>How we work</h2>
      <p>Good therapy starts with feeling safe and heard. That means talking about pressure and comfort before we begin, a private and hygienic room, and a schedule that respects your time — no waiting around.</p>
      <h2>Your privacy</h2>
      <p>We only use your details to manage your bookings. Rooms, linens and tools are cleaned between every session.</p>
    </div>
  </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
