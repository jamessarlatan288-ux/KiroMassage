<?php
require __DIR__ . '/includes/bootstrap.php';
require_owner();
$pdo = get_db();

$presets = [
    'this_month' => ['This month',   date('Y-m-01'), date('Y-m-t')],
    'last_month' => ['Last month',   date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'last_30'    => ['Last 30 days', date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
    'this_year'  => ['This year',    date('Y-01-01'), date('Y-12-31')],
];
$preset = $_GET['range'] ?? (isset($_GET['from']) ? 'custom' : 'this_month');
if (isset($presets[$preset])) { [, $from, $to] = $presets[$preset]; }
else {
    $from = valid_date($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
    $to   = valid_date($_GET['to'] ?? '')   ? $_GET['to']   : date('Y-m-d');
    if ($to < $from) [$from, $to] = [$to, $from];
}

$q = function (string $sql) use ($pdo, $from, $to) { $s = $pdo->prepare($sql); $s->execute([$from, $to]); return $s; };

$totals = $q("
    SELECT COUNT(*) AS all_bookings,
           SUM(b.status = 'completed') AS completed,
           SUM(b.status = 'cancelled') AS cancelled,
           SUM(b.status = 'no_show') AS no_show,
           SUM(b.source = 'walk_in') AS walk_in,
           COALESCE(SUM(CASE WHEN b.status = 'completed' THEN COALESCE(b.amount, s.price) END), 0) AS revenue
    FROM bookings b JOIN services s ON s.service_id = b.service_id
    WHERE b.booking_date BETWEEN ? AND ?")->fetch();

$byService = $q("
    SELECT s.name, COUNT(*) AS n, SUM(COALESCE(b.amount, s.price)) AS revenue
    FROM bookings b JOIN services s ON s.service_id = b.service_id
    WHERE b.status = 'completed' AND b.booking_date BETWEEN ? AND ?
    GROUP BY s.service_id, s.name ORDER BY revenue DESC")->fetchAll();

$byTherapist = $q("
    SELECT t.full_name, COUNT(*) AS n, SUM(COALESCE(b.amount, s.price)) AS revenue, SUM(s.duration_minutes) AS minutes
    FROM bookings b JOIN services s ON s.service_id = b.service_id JOIN therapists t ON t.therapist_id = b.therapist_id
    WHERE b.status = 'completed' AND b.booking_date BETWEEN ? AND ?
    GROUP BY t.therapist_id, t.full_name ORDER BY revenue DESC")->fetchAll();

$byMethod = $q("
    SELECT b.payment_method, COUNT(*) AS n, SUM(COALESCE(b.amount, s.price)) AS revenue
    FROM bookings b JOIN services s ON s.service_id = b.service_id
    WHERE b.status = 'completed' AND b.booking_date BETWEEN ? AND ?
    GROUP BY b.payment_method ORDER BY revenue DESC")->fetchAll();

// Inventory: show item names if the inventory app's table exists
$hasItems = (bool)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'inventory_items'")->fetchColumn();
$inventory = $q("SELECT iu.item_id, SUM(iu.quantity_used) AS total_used FROM inventory_usage iu
       JOIN sessions se ON se.session_id = iu.session_id JOIN bookings b ON b.booking_id = se.booking_id
       WHERE b.booking_date BETWEEN ? AND ? GROUP BY iu.item_id ORDER BY total_used DESC")->fetchAll();
$itemNames = [];
if ($hasItems && $inventory) {
    $ids = implode(',', array_map(fn($r) => (int)$r['item_id'], $inventory));
    foreach ($pdo->query("SELECT * FROM inventory_items WHERE item_id IN ($ids)") as $it) {
        $itemNames[$it['item_id']] = $it['item_name'] ?? $it['name'] ?? null;
    }
}

$maxSvc = max(1, ...array_map(fn($r) => (float)$r['revenue'], $byService ?: [['revenue' => 1]]));
$maxTh  = max(1, ...array_map(fn($r) => (float)$r['revenue'], $byTherapist ?: [['revenue' => 1]]));
$all = max(1, (int)$totals['all_bookings']);

admin_header('Reports', e(fmt_date($from, 'M j, Y')) . ' – ' . e(fmt_date($to, 'M j, Y')));
?>
<div class="toolbar">
  <nav class="segmented" aria-label="Date range">
    <?php foreach ($presets as $key => [$label]): ?>
      <a href="?range=<?= $key ?>" <?= $preset === $key ? 'aria-current="true"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
  </nav>
  <form method="GET" class="range-form">
    <input type="date" name="from" value="<?= e($from) ?>" aria-label="From"> <span class="sub">to</span>
    <input type="date" name="to" value="<?= e($to) ?>" aria-label="To">
    <button class="btn btn-ghost">Apply</button>
  </form>
</div>

<div class="stats">
  <div class="stat"><span class="stat-label">Revenue (completed)</span><strong><?= e(money($totals['revenue'])) ?></strong><span class="stat-sub">from <?= (int)$totals['completed'] ?> sessions</span></div>
  <div class="stat"><span class="stat-label">Average per session</span><strong><?= e(money($totals['completed'] ? $totals['revenue'] / $totals['completed'] : 0)) ?></strong><span class="stat-sub">&nbsp;</span></div>
  <div class="stat"><span class="stat-label">Cancelled or no-show</span><strong><?= round(((int)$totals['cancelled'] + (int)$totals['no_show']) / $all * 100) ?>%</strong><span class="stat-sub"><?= (int)$totals['cancelled'] ?> cancelled · <?= (int)$totals['no_show'] ?> no-show</span></div>
  <div class="stat"><span class="stat-label">Walk-ins</span><strong><?= round((int)$totals['walk_in'] / $all * 100) ?>%</strong><span class="stat-sub"><?= (int)$totals['walk_in'] ?> of <?= (int)$totals['all_bookings'] ?> bookings</span></div>
</div>

<div class="grid-1-1">
  <section class="card">
    <div class="card-head"><h2>Revenue by treatment</h2></div>
    <?php if (!$byService): ?><p class="empty">No completed sessions in this range.</p><?php else: ?>
    <ul class="bars">
      <?php foreach ($byService as $r): ?>
        <li><span class="bar-label"><?= e($r['name']) ?><span class="sub"><?= (int)$r['n'] ?> sessions</span></span>
          <span class="bar"><span style="width: <?= round($r['revenue'] / $maxSvc * 100) ?>%"></span></span>
          <span class="bar-val tnum"><?= e(money($r['revenue'])) ?></span></li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
  </section>
  <section class="card">
    <div class="card-head"><h2>By therapist</h2></div>
    <?php if (!$byTherapist): ?><p class="empty">No completed sessions in this range.</p><?php else: ?>
    <ul class="bars">
      <?php foreach ($byTherapist as $r): ?>
        <li><span class="bar-label"><?= e($r['full_name']) ?><span class="sub"><?= (int)$r['n'] ?> sessions · <?= round($r['minutes'] / 60, 1) ?> hrs</span></span>
          <span class="bar"><span style="width: <?= round($r['revenue'] / $maxTh * 100) ?>%"></span></span>
          <span class="bar-val tnum"><?= e(money($r['revenue'])) ?></span></li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
  </section>
</div>

<section class="card">
  <div class="card-head"><h2>How clients paid</h2><span class="sub">Completed sessions in this range</span></div>
  <?php if (!$byMethod): ?><p class="empty">No completed sessions in this range.</p><?php else: $maxM = max(array_map(fn($r) => (float)$r['revenue'], $byMethod)) ?: 1; ?>
  <ul class="bars">
    <?php foreach ($byMethod as $r): ?>
      <li><span class="bar-label"><?= e(payment_method_label($r['payment_method'])) ?><span class="sub"><?= (int)$r['n'] ?> sessions</span></span>
        <span class="bar"><span style="width: <?= round($r['revenue'] / $maxM * 100) ?>%"></span></span>
        <span class="bar-val tnum"><?= e(money($r['revenue'])) ?></span></li>
    <?php endforeach; ?>
  </ul><?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h2>Inventory used</h2><span class="sub">Logged automatically when a session ends, using each treatment’s usual amounts</span></div>
  <?php if (!$inventory): ?>
    <p class="empty">No inventory usage in this range. To track it, add rows to <code>service_inventory_map</code> (treatment → item → amount per session).</p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Item</th><th class="right">Total used</th></tr></thead>
    <tbody><?php foreach ($inventory as $r): ?>
      <tr><td><?= e($itemNames[$r['item_id']] ?? ('Item #' . $r['item_id'])) ?></td><td class="right tnum"><?= rtrim(rtrim(number_format($r['total_used'], 2), '0'), '.') ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
