<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_login();
$pdo = get_db();
$today = date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT b.*, c.full_name AS client_name, c.phone, s.name AS service_name, s.price,
           t.full_name AS therapist_name, se.status AS session_status
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    JOIN therapists t ON t.therapist_id = b.therapist_id
    LEFT JOIN sessions se ON se.booking_id = b.booking_id
    WHERE b.booking_date = ? AND b.status NOT IN ('cancelled')
    ORDER BY b.start_time, t.full_name
");
$stmt->execute([$today]);
$todayList = $stmt->fetchAll();

$active   = array_filter($todayList, fn($b) => $b['status'] !== 'no_show');
$expected = array_sum(array_map(fn($b) => $b['price'], $active));
$inRoom   = count(array_filter($todayList, fn($b) => $b['session_status'] === 'in_progress'));
$nowStr   = date('H:i:s');
$next     = null;
foreach ($todayList as $b) {
    if ($b['start_time'] >= $nowStr && $b['session_status'] !== 'in_progress' && in_array($b['status'], ['pending', 'confirmed'], true)) { $next = $b; break; }
}

$month = $pdo->prepare("
    SELECT COUNT(*) AS n, COALESCE(SUM(COALESCE(b.amount, s.price)), 0) AS revenue
    FROM bookings b JOIN services s ON s.service_id = b.service_id
    WHERE b.status = 'completed' AND b.booking_date BETWEEN ? AND ?
");
$month->execute([date('Y-m-01'), date('Y-m-t')]);
$month = $month->fetch();

// Next 7 days, bookings per day
$week = [];
$stmt = $pdo->prepare("SELECT booking_date, COUNT(*) AS n FROM bookings
                       WHERE booking_date BETWEEN ? AND ? AND status IN ('pending','confirmed')
                       GROUP BY booking_date");
$stmt->execute([date('Y-m-d', strtotime('+1 day')), date('Y-m-d', strtotime('+7 days'))]);
$counts = array_column($stmt->fetchAll(), 'n', 'booking_date');
for ($i = 1; $i <= 7; $i++) {
    $d = date('Y-m-d', strtotime("+$i day"));
    $week[$d] = (int)($counts[$d] ?? 0);
}
$weekMax = max(1, max($week));

$recent = $pdo->query("
    SELECT b.booking_id, b.booking_date, b.start_time, b.created_at, b.source, c.full_name AS client_name, s.name AS service_name
    FROM bookings b JOIN clients c ON c.client_id = b.client_id JOIN services s ON s.service_id = b.service_id
    ORDER BY b.created_at DESC LIMIT 6
")->fetchAll();

admin_header('Overview', e(fmt_date($today, 'l, F j, Y')),
    '<a href="bookings.php?walkin=1" class="btn btn-primary">' . icon('plus', 16) . ' Add walk-in</a>');
?>

<div class="stats">
  <div class="stat"><span class="stat-label">Appointments today</span><strong><?= count($active) ?></strong><span class="stat-sub"><?= e(money($expected)) ?> expected</span></div>
  <div class="stat"><span class="stat-label">In session now</span><strong><?= $inRoom ?></strong><span class="stat-sub"><a href="sessions.php">Open sessions</a></span></div>
  <div class="stat"><span class="stat-label">Next client</span>
    <?php if ($next): ?><strong class="stat-text"><?= e(fmt_time($next['start_time'])) ?></strong><span class="stat-sub"><?= e($next['client_name']) ?> · <?= e($next['therapist_name']) ?></span>
    <?php else: ?><strong class="stat-text">—</strong><span class="stat-sub">No one else today</span><?php endif; ?>
  </div>
  <div class="stat"><span class="stat-label">Completed this month</span><strong><?= (int)$month['n'] ?></strong><span class="stat-sub"><?= e(money($month['revenue'])) ?> earned</span></div>
</div>

<?php if (pending_payments()): ?>
  <a href="payments.php" class="notice notice-lg"><?= icon('wallet', 18) ?> <?= pending_payments() ?> GCash payment<?= pending_payments() > 1 ? 's' : '' ?> waiting for you to check <?= icon('arrow', 16) ?></a>
<?php endif; ?>

<div class="grid-2-1">
  <section class="card">
    <div class="card-head">
      <h2>Today’s appointments</h2>
      <a href="bookings.php" class="link">Full schedule <?= icon('arrow', 14) ?></a>
    </div>
    <?php if (!$todayList): ?>
      <p class="empty"><?= icon('calendar', 26) ?>No appointments today. Walk-ins can be added from the Schedule page.</p>
    <?php else: ?>
      <div class="table-wrap"><table>
        <thead><tr><th>Time</th><th>Client</th><th>Treatment</th><th>Therapist</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($todayList as $b): $isPast = $b['end_time'] < $nowStr; ?>
          <tr class="<?= $isPast ? 'is-dim' : '' ?> <?= $b['session_status'] === 'in_progress' ? 'is-live' : '' ?>">
            <td class="nowrap tnum"><a href="booking.php?id=<?= urlencode($b['booking_id']) ?>"><?= e(fmt_time($b['start_time'])) ?></a></td>
            <td><?= e($b['client_name']) ?><div class="sub"><?= e($b['phone']) ?></div></td>
            <td><?= e($b['service_name']) ?></td>
            <td><?= e($b['therapist_name']) ?></td>
            <td><?= $b['session_status'] === 'in_progress' ? '<span class="badge badge-live">In session</span>' : status_badge($b['status']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <div class="stack">
    <section class="card">
      <div class="card-head"><h2>Next 7 days</h2></div>
      <ul class="week-bars">
        <?php foreach ($week as $d => $n): ?>
          <li><a href="bookings.php?date=<?= $d ?>">
            <span class="wb-day"><?= e(fmt_date($d, 'D j')) ?></span>
            <span class="wb-bar"><span style="width: <?= round($n / $weekMax * 100) ?>%"></span></span>
            <span class="wb-n tnum"><?= $n ?></span>
          </a></li>
        <?php endforeach; ?>
      </ul>
    </section>

    <section class="card">
      <div class="card-head"><h2>Latest bookings</h2></div>
      <ul class="feed">
        <?php foreach ($recent as $r): ?>
          <li><a href="booking.php?id=<?= urlencode($r['booking_id']) ?>">
            <strong><?= e($r['client_name']) ?></strong> — <?= e($r['service_name']) ?>
            <span class="sub"><?= e(fmt_date($r['booking_date'], 'M j')) ?>, <?= e(fmt_time($r['start_time'])) ?> · <?= $r['source'] === 'walk_in' ? 'Walk-in' : 'Online' ?></span>
          </a></li>
        <?php endforeach; ?>
        <?php if (!$recent): ?><li class="sub">No bookings yet.</li><?php endif; ?>
      </ul>
      <?php if (unread_messages()): ?>
        <a href="feedback.php" class="notice"><?= icon('inbox', 16) ?> <?= unread_messages() ?> unread message<?= unread_messages() > 1 ? 's' : '' ?> and feedback from the website</a>
      <?php endif; ?>
    </section>
  </div>
</div>

<?php admin_footer(); ?>
