<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();

$q = trim($_GET['q'] ?? '');
$selected = (int)($_GET['id'] ?? 0);

$sql = "
    SELECT c.client_id, c.full_name, c.phone, c.email, c.created_at, (c.password_hash IS NOT NULL) AS has_account,
           COUNT(b.booking_id) AS total,
           SUM(b.status = 'completed') AS visits,
           MAX(CASE WHEN b.status = 'completed' THEN b.booking_date END) AS last_visit,
           MIN(CASE WHEN b.status IN ('pending','confirmed') AND b.booking_date >= CURDATE() THEN b.booking_date END) AS next_visit
    FROM clients c
    LEFT JOIN bookings b ON b.client_id = c.client_id
";
$params = [];
if ($q !== '') {
    $sql .= ' WHERE c.full_name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?';
    $params = ["%$q%", "%$q%", "%$q%"];
}
$sql .= ' GROUP BY c.client_id, c.full_name, c.phone, c.email, c.created_at, c.password_hash ORDER BY c.full_name LIMIT 200';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$clients = $stmt->fetchAll();

$detail = null; $history = [];
if ($selected) {
    $stmt = $pdo->prepare('SELECT * FROM clients WHERE client_id = ?');
    $stmt->execute([$selected]);
    $detail = $stmt->fetch();
    if ($detail) {
        $stmt = $pdo->prepare("SELECT b.*, s.name AS service_name, s.price, t.full_name AS therapist_name FROM bookings b
            JOIN services s ON s.service_id = b.service_id JOIN therapists t ON t.therapist_id = b.therapist_id
            WHERE b.client_id = ? ORDER BY b.booking_date DESC, b.start_time DESC");
        $stmt->execute([$selected]);
        $history = $stmt->fetchAll();
    }
}

admin_header('Clients', count($clients) . ($q ? ' matching “' . e($q) . '”' : ' clients') . ' · everyone who has booked online or walked in');
?>
<form method="GET" class="search">
  <?= icon('search', 18) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by name, mobile or email" aria-label="Search clients">
  <?php if ($q): ?><a href="clients.php" class="link">Clear</a><?php endif; ?>
</form>

<?php if ($detail): ?>
<section class="card">
  <div class="card-head">
    <div class="client-card">
      <span class="avatar"><?= e(initials($detail['full_name'])) ?></span>
      <div><h2><?= e($detail['full_name']) ?></h2>
        <div class="sub"><a href="tel:<?= e($detail['phone']) ?>"><?= e($detail['phone']) ?></a><?= $detail['email'] ? ' · <a href="mailto:' . e($detail['email']) . '">' . e($detail['email']) . '</a>' : '' ?> · <?= $detail['password_hash'] ? 'Has an account' : 'Guest' ?> · client since <?= e(fmt_date($detail['created_at'], 'M Y')) ?></div>
      </div>
    </div>
    <a href="clients.php<?= $q ? '?q=' . urlencode($q) : '' ?>" class="btn btn-icon" aria-label="Close"><?= icon('x') ?></a>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Date</th><th>Treatment</th><th>Therapist</th><th>Price</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): ?>
      <tr><td class="nowrap"><a href="booking.php?id=<?= urlencode($h['booking_id']) ?>"><?= e(fmt_date($h['booking_date'], 'M j, Y')) ?></a> <span class="sub"><?= e(fmt_time($h['start_time'])) ?></span></td>
        <td><?= e($h['service_name']) ?></td><td><?= e($h['therapist_name']) ?></td><td class="tnum"><?= e(money($h['price'])) ?></td><td><?= status_badge($h['status']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$history): ?><tr><td colspan="5" class="sub">No bookings yet.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>

<section class="card">
  <?php if (!$clients): ?>
    <p class="empty"><?= $q ? 'No clients match that search.' : 'No clients yet — they’re added automatically when someone books.' ?></p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Name</th><th>Contact</th><th class="right">Visits</th><th>Last visit</th><th>Next booking</th><th>Type</th></tr></thead>
    <tbody>
    <?php foreach ($clients as $c): ?>
      <tr class="<?= $c['client_id'] == $selected ? 'is-selected' : '' ?>">
        <td><a href="?id=<?= (int)$c['client_id'] ?><?= $q ? '&q=' . urlencode($q) : '' ?>"><strong><?= e($c['full_name']) ?></strong></a></td>
        <td><?= e($c['phone']) ?><div class="sub"><?= e($c['email']) ?></div></td>
        <td class="right tnum"><?= (int)$c['visits'] ?></td>
        <td><?= $c['last_visit'] ? e(fmt_date($c['last_visit'], 'M j, Y')) : '<span class="sub">—</span>' ?></td>
        <td><?= $c['next_visit'] ? e(fmt_date($c['next_visit'], 'M j')) : '<span class="sub">—</span>' ?></td>
        <td><?= $c['has_account'] ? '<span class="badge badge-confirmed">Account</span>' : '<span class="badge badge-no_show">Guest</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
