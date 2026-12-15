<?php
/**
 * Schedule — every appointment in one place.
 *
 * Four views (the links keep whatever filters are set):
 *   day   — timeline of one day, every therapist side by side, plus a table
 *   week  — seven day-columns at a glance
 *   month — calendar of the month with the day's bookings
 *   list  — filterable table of everything
 *
 * Appointment status (pending → confirmed → …) is kept separate from payment
 * status. Approving a booking never marks it paid.
 */
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();

$views   = ['day', 'week', 'month', 'list'];
$view    = in_array($_GET['view'] ?? '', $views, true) ? $_GET['view'] : 'day';
$method  = in_array($_GET['method'] ?? '', ['auto', 'manual'], true) ? $_GET['method'] : '';
$statusF = in_array($_GET['status'] ?? '', ALL_STATUSES, true) ? $_GET['status'] : '';
$q       = trim($_GET['q'] ?? '');
$viewDate = valid_date($_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');

/** Quick status changes offered as one-click buttons on the schedule. */
const QUICK_CHANGES = [
    'approve'  => 'confirmed',
    'reject'   => 'rejected',
    'cancel'   => 'cancelled',
    'awaiting' => 'awaiting_payment',
    'complete' => 'completed',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $viewDate = valid_date($_POST['view_date'] ?? '') ? $_POST['view_date'] : $viewDate;
    $view    = in_array($_POST['view'] ?? '', $views, true) ? $_POST['view'] : $view;
    $method  = in_array($_POST['method'] ?? '', ['auto', 'manual'], true) ? $_POST['method'] : '';
    $statusF = in_array($_POST['status'] ?? '', ALL_STATUSES, true) ? $_POST['status'] : '';

    if ($action === 'set_status' && in_array($_POST['status'] ?? '', ALL_STATUSES, true)) {
        $bid = $_POST['booking_id'] ?? '';
        $pdo->prepare('UPDATE bookings SET status = ? WHERE booking_id = ?')->execute([$_POST['status'], $bid]);
        log_booking_activity($bid, 'status', 'Changed to ' . status_label($_POST['status']));
        flash('Booking ' . $bid . ' marked ' . strtolower(status_label($_POST['status'])) . '.');
    }

    if ($action === 'quick' && isset(QUICK_CHANGES[$_POST['change'] ?? ''])) {
        $bid = $_POST['booking_id'] ?? '';
        $new = QUICK_CHANGES[$_POST['change']];
        $pdo->prepare('UPDATE bookings SET status = ? WHERE booking_id = ?')->execute([$new, $bid]);
        log_booking_activity($bid, 'status', 'Marked ' . status_label($new));
        flash('Booking ' . $bid . ' marked ' . strtolower(status_label($new)) . '.');
    }

    if ($action === 'walk_in') {
        $serviceId   = (int)($_POST['service_id'] ?? 0);
        $therapistId = (int)($_POST['therapist_id'] ?? 0);
        $date  = $_POST['booking_date'] ?? '';
        $time  = $_POST['start_time'] ?? '';
        $name  = trim($_POST['full_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');

        $stmt = $pdo->prepare('SELECT duration_minutes, price FROM services WHERE service_id = ?');
        $stmt->execute([$serviceId]);
        $svcRow = $stmt->fetch();
        $duration = (int)($svcRow['duration_minutes'] ?? 0);

        if (!$duration || !$therapistId || !valid_date($date) || !valid_time($time) || $name === '') {
            flash('Fill in every field to add a walk-in.', 'error');
        } elseif (!valid_mobile($phone)) {
            flash(MOBILE_ERROR, 'error');
        } elseif (!slot_is_available($therapistId, $date, $time, $duration, null, true)) {
            flash('That therapist isn’t free at ' . fmt_time($time) . '. Pick one of the listed times.', 'error');
        } else {
            $phone = mobile_digits($phone); // store digits only so lookups match
            $stmt = $pdo->prepare('SELECT client_id FROM clients WHERE phone = ? LIMIT 1');
            $stmt->execute([$phone]);
            $clientId = (int)$stmt->fetchColumn();
            if (!$clientId) {
                $pdo->prepare('INSERT INTO clients (full_name, phone) VALUES (?, ?)')->execute([$name, $phone]);
                $clientId = (int)$pdo->lastInsertId();
            }
            $start = substr($time, 0, 5) . ':00';
            $end = date('H:i:s', strtotime($start) + $duration * 60);
            $id = generate_booking_id();
            $pdo->prepare("INSERT INTO bookings (booking_id, client_id, service_id, therapist_id, booking_date, start_time, end_time, status, source, notes, amount)
                           VALUES (?, ?, ?, ?, ?, ?, ?, 'confirmed', 'walk_in', ?, ?)")
                ->execute([$id, $clientId, $serviceId, $therapistId, $date, $start, $end, trim($_POST['notes'] ?? '') ?: null, $svcRow['price']]);
            log_booking_activity($id, 'created', 'Walk-in added at the desk');
            flash("Walk-in added: $name at " . fmt_time($start) . " ($id).");
            $viewDate = $date;
        }
    }
    redirect('bookings.php?' . http_build_query(array_filter([
        'view' => $view, 'date' => $viewDate, 'method' => $method, 'status' => $statusF, 'q' => trim($_POST['q'] ?? ''),
    ], fn($v) => $v !== '' && $v !== null)));
}

// ---------------------------------------------------------------- shared SQL
$methodSql  = $method ? ' AND b.scheduling_method = ' . $pdo->quote($method) : '';
$statusSql  = $statusF ? ' AND b.status = ' . $pdo->quote($statusF) : '';
$searchSql  = $q !== '' ? ' AND (c.full_name LIKE ' . $pdo->quote('%' . $q . '%') . ' OR c.phone LIKE ' . $pdo->quote('%' . $q . '%') . ' OR b.booking_id LIKE ' . $pdo->quote('%' . $q . '%') . ')' : '';
$baseSelect = "SELECT b.*, c.full_name AS client_name, c.phone, s.name AS service_name, t.full_name AS therapist_name
               FROM bookings b
               JOIN clients c ON c.client_id = b.client_id
               JOIN services s ON s.service_id = b.service_id
               JOIN therapists t ON t.therapist_id = b.therapist_id";

$therapists = $pdo->query("SELECT therapist_id, full_name FROM therapists WHERE is_active = 1 ORDER BY full_name")->fetchAll();
$services   = $pdo->query("SELECT service_id, name, duration_minutes FROM services WHERE is_active = 1 ORDER BY name")->fetchAll();

// ---------------------------------------------------------------- day data
$bookings = [];
if ($view === 'day') {
    $stmt = $pdo->prepare(str_replace('FROM bookings b', ', se.status AS session_status FROM bookings b', $baseSelect) .
        ' LEFT JOIN sessions se ON se.booking_id = b.booking_id WHERE b.booking_date = ?' . $methodSql . ' ORDER BY b.start_time');
    $stmt->execute([$viewDate]);
    $bookings = $stmt->fetchAll();
}

$stmt = $pdo->prepare('SELECT * FROM therapist_schedules WHERE day_of_week = ?');
$stmt->execute([(int)date('w', strtotime($viewDate))]);
$hours = array_column($stmt->fetchAll(), null, 'therapist_id');

$stmt = $pdo->prepare('SELECT therapist_id, reason FROM therapist_time_off WHERE ? BETWEEN date_from AND date_to');
$stmt->execute([$viewDate]);
$off = array_column($stmt->fetchAll(), 'reason', 'therapist_id');

$toMin = fn($t) => (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2);
$dayFrom = 9 * 60; $dayTo = 18 * 60;
foreach ($hours as $h) { $dayFrom = min($dayFrom, $toMin($h['start_time'])); $dayTo = max($dayTo, $toMin($h['end_time'])); }
foreach ($bookings as $b) { $dayFrom = min($dayFrom, $toMin($b['start_time'])); $dayTo = max($dayTo, $toMin($b['end_time'])); }
$dayFrom = intdiv($dayFrom, 60) * 60; $dayTo = (int)ceil($dayTo / 60) * 60;
$PPM = 1.5;
$byTherapist = [];
foreach ($bookings as $b) $byTherapist[$b['therapist_id']][] = $b;
$activeCount = count(array_filter($bookings, fn($b) => in_array($b['status'], ACTIVE_STATUSES, true)));

// ---------------------------------------------------------------- week data
$weekStart = $weekDays = [];
$weekBookings = [];
if ($view === 'week') {
    $dow = (int)date('N', strtotime($viewDate));
    $weekStart = date('Y-m-d', strtotime("$viewDate -" . ($dow - 1) . ' day'));
    $weekEnd   = date('Y-m-d', strtotime("$weekStart +6 day"));
    for ($i = 0; $i < 7; $i++) $weekDays[] = date('Y-m-d', strtotime("$weekStart +$i day"));
    $stmt = $pdo->prepare($baseSelect . ' WHERE b.booking_date BETWEEN ? AND ? AND b.status IN (' . ACTIVE_STATUS_SQL . ')' . $methodSql . ' ORDER BY b.booking_date, b.start_time');
    $stmt->execute([$weekStart, $weekEnd]);
    foreach ($stmt->fetchAll() as $b) $weekBookings[$b['booking_date']][] = $b;
}

// ---------------------------------------------------------------- month data
$monthDays = [];
$monthStart = $monthEnd = '';
if ($view === 'month') {
    $monthStart = date('Y-m-01', strtotime($viewDate));
    $monthEnd   = date('Y-m-t', strtotime($viewDate));
    $stmt = $pdo->prepare($baseSelect . ' WHERE b.booking_date BETWEEN ? AND ? AND b.status IN (' . ACTIVE_STATUS_SQL . ')' . $methodSql . ' ORDER BY b.booking_date, b.start_time');
    $stmt->execute([$monthStart, $monthEnd]);
    foreach ($stmt->fetchAll() as $b) $monthDays[$b['booking_date']][] = $b;
}

// ---------------------------------------------------------------- list data
$listBookings = [];
if ($view === 'list') {
    $stmt = $pdo->prepare($baseSelect . " WHERE b.status <> ''" . $methodSql . $statusSql . $searchSql . ' ORDER BY b.booking_date DESC, b.start_time DESC LIMIT 300');
    $stmt->execute();
    $listBookings = $stmt->fetchAll();
}

// ---------------------------------------------------------------- view helpers
$prevWeek = $weekStart ? date('Y-m-d', strtotime("$weekStart -7 day")) : '';
$nextWeek = $weekStart ? date('Y-m-d', strtotime("$weekStart +7 day")) : '';
$prevMonth = date('Y-m-d', strtotime(date('Y-m-01', strtotime($viewDate)) . ' -1 month'));
$nextMonth = date('Y-m-d', strtotime(date('Y-m-01', strtotime($viewDate)) . ' +1 month'));
$prev = date('Y-m-d', strtotime("$viewDate -1 day"));
$next = date('Y-m-d', strtotime("$viewDate +1 day"));
$isToday = $viewDate === date('Y-m-d');

$viewUrl = fn(array $over = []) => 'bookings.php?' . http_build_query(array_filter($over, fn($v) => $v !== '' && $v !== null));
$methodPill = fn($m) => $m ? '<span class="pill pill-' . e($m) . '">' . e(scheduling_method_label($m)) . '</span>' : '<span class="sub">—</span>';

/** One-click approve / reject / cancel buttons for a booking row. */
function quick_actions(array $b): string {
    global $view, $viewDate, $method, $statusF, $q;
    $f = '<form method="POST" class="verify-actions" onsubmit="return confirm(\'Change this booking?\')">' . csrf_field()
        . '<input type="hidden" name="action" value="quick"><input type="hidden" name="booking_id" value="' . e($b['booking_id']) . '">'
        . '<input type="hidden" name="view" value="' . e($view) . '"><input type="hidden" name="view_date" value="' . e($viewDate) . '">'
        . '<input type="hidden" name="method" value="' . e($method) . '"><input type="hidden" name="status" value="' . e($statusF) . '">'
        . '<input type="hidden" name="q" value="' . e($q) . '">';
    if (in_array($b['status'], ['pending', 'awaiting_payment'], true)) {
        $f .= '<button name="change" value="approve" class="btn btn-sm btn-primary">Approve</button>'
            . '<button name="change" value="reject" class="btn btn-sm btn-ghost">Reject</button>';
    } elseif (in_array($b['status'], ['confirmed', 'paid'], true)) {
        $f .= '<button name="change" value="complete" class="btn btn-sm btn-ghost">Complete</button>'
            . '<button name="change" value="cancel" class="btn btn-sm btn-ghost">Cancel</button>';
    } else {
        return '';
    }
    return $f . '</form>';
}

$titleDate = ['day' => fmt_date($viewDate, 'l, F j, Y'),
              'week' => fmt_date($weekStart ?: $viewDate, 'M j') . ' – ' . fmt_date($weekStart ? date('Y-m-d', strtotime("$weekStart +6 day")) : $viewDate, 'M j, Y'),
              'month' => fmt_date($monthStart ?: $viewDate, 'F Y'),
              'list' => 'All appointments'][$view];

admin_header('Schedule', e($titleDate) . ($view === 'day' && $isToday ? ' · Today' : '') . ($view === 'day' ? " · $activeCount booked" : ''),
    '<button type="button" class="btn btn-primary" data-open="walkinDialog">' . icon('plus', 16) . ' Add walk-in</button>');
?>

<div class="toolbar">
  <div class="segmented" role="tablist" aria-label="View">
    <?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'list' => 'List'] as $v => $lbl): ?>
      <a href="<?= e($viewUrl(['view' => $v, 'date' => $viewDate, 'method' => $method, 'status' => $statusF, 'q' => $q])) ?>" <?= $view === $v ? 'aria-current="page"' : '' ?>><?= $lbl ?></a>
    <?php endforeach; ?>
  </div>

  <div class="day-nav">
    <?php if ($view === 'day'): ?>
      <a href="<?= e($viewUrl(['view' => 'day', 'date' => $prev, 'method' => $method])) ?>" class="btn btn-icon" aria-label="Previous day"><?= icon('chevl') ?></a>
      <form method="GET"><input type="hidden" name="view" value="day"><input type="date" name="date" value="<?= e($viewDate) ?>" onchange="this.form.submit()" aria-label="Go to date"></form>
      <a href="<?= e($viewUrl(['view' => 'day', 'date' => $next, 'method' => $method])) ?>" class="btn btn-icon" aria-label="Next day"><?= icon('chevr') ?></a>
      <?php if (!$isToday): ?><a href="<?= e($viewUrl(['view' => 'day'])) ?>" class="btn btn-ghost">Today</a><?php endif; ?>
    <?php elseif ($view === 'week'): ?>
      <a href="<?= e($viewUrl(['view' => 'week', 'date' => $prevWeek, 'method' => $method])) ?>" class="btn btn-icon" aria-label="Previous week"><?= icon('chevl') ?></a>
      <strong class="tnum"><?= e(fmt_date($weekStart, 'M j')) ?> – <?= e(fmt_date(date('Y-m-d', strtotime("$weekStart +6 day")), 'M j')) ?></strong>
      <a href="<?= e($viewUrl(['view' => 'week', 'date' => $nextWeek, 'method' => $method])) ?>" class="btn btn-icon" aria-label="Next week"><?= icon('chevr') ?></a>
    <?php elseif ($view === 'month'): ?>
      <a href="<?= e($viewUrl(['view' => 'month', 'date' => $prevMonth, 'method' => $method])) ?>" class="btn btn-icon" aria-label="Previous month"><?= icon('chevl') ?></a>
      <strong><?= e(fmt_date($monthStart ?: $viewDate, 'F Y')) ?></strong>
      <a href="<?= e($viewUrl(['view' => 'month', 'date' => $nextMonth, 'method' => $method])) ?>" class="btn btn-icon" aria-label="Next month"><?= icon('chevr') ?></a>
    <?php endif; ?>
  </div>

  <form method="GET" class="filter-bar">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <?php if ($view === 'day' || $view === 'week' || $view === 'month'): ?><input type="hidden" name="date" value="<?= e($viewDate) ?>"><?php endif; ?>
    <div><label>Scheduling</label><select name="method" onchange="this.form.submit()">
      <option value="">All methods</option>
      <option value="auto" <?= $method === 'auto' ? 'selected' : '' ?>>Automatic</option>
      <option value="manual" <?= $method === 'manual' ? 'selected' : '' ?>>Manual</option>
    </select></div>
    <?php if ($view === 'list'): ?>
      <div><label>Status</label><select name="status" onchange="this.form.submit()">
        <option value="">Any status</option>
        <?php foreach (ALL_STATUSES as $st): ?><option value="<?= $st ?>" <?= $statusF === $st ? 'selected' : '' ?>><?= status_label($st) ?></option><?php endforeach; ?>
      </select></div>
      <div><label>Search</label><input type="search" name="q" value="<?= e($q) ?>" placeholder="Name, phone or ID"></div>
      <div class="align-end"><button class="btn btn-ghost">Filter</button></div>
    <?php endif; ?>
  </form>

  <?php if ($view === 'day'): ?>
  <div class="legend">
    <span><i class="lg lg-confirmed"></i>Confirmed</span>
    <span><i class="lg lg-live"></i>In session</span>
    <span><i class="lg lg-completed"></i>Completed</span>
    <span><i class="lg lg-break"></i>Break / off</span>
  </div>
  <?php endif; ?>
</div>

<?php /* ============================== DAY ============================== */ ?>
<?php if ($view === 'day'): ?>
  <?php if (!$therapists): ?>
    <p class="empty card">Add a therapist first in Therapists.</p>
  <?php else: ?>
  <section class="card timeline-card">
    <div class="timeline" style="--cols: <?= count($therapists) ?>; --h: <?= ($dayTo - $dayFrom) * $PPM ?>px">
      <div class="tl-head tl-corner"></div>
      <?php foreach ($therapists as $t): $h = $hours[$t['therapist_id']] ?? null; ?>
        <div class="tl-head">
          <strong><?= e($t['full_name']) ?></strong>
          <span><?php
            if (isset($off[$t['therapist_id']])) echo 'On leave';
            elseif ($h) echo e(fmt_time($h['start_time']) . ' – ' . fmt_time($h['end_time']));
            else echo 'Day off';
          ?></span>
        </div>
      <?php endforeach; ?>

      <div class="tl-hours">
        <?php for ($m = $dayFrom; $m < $dayTo; $m += 60): ?>
          <span style="top: <?= ($m - $dayFrom) * $PPM ?>px"><?= e(date('g A', mktime(intdiv($m, 60), 0))) ?></span>
        <?php endfor; ?>
      </div>

      <?php foreach ($therapists as $t): $tid = $t['therapist_id']; $h = $hours[$tid] ?? null; ?>
        <div class="tl-col">
          <?php
          $blocks = [];
          if (isset($off[$tid]) || !$h) {
              $blocks[] = [$dayFrom, $dayTo, isset($off[$tid]) ? ('On leave' . ($off[$tid] ? ': ' . $off[$tid] : '')) : 'Not working'];
          } else {
              if ($toMin($h['start_time']) > $dayFrom) $blocks[] = [$dayFrom, $toMin($h['start_time']), ''];
              if ($toMin($h['end_time']) < $dayTo)     $blocks[] = [$toMin($h['end_time']), $dayTo, ''];
              if ($h['break_start'] && $h['break_end']) $blocks[] = [$toMin($h['break_start']), $toMin($h['break_end']), 'Break'];
              foreach (therapist_breaks($tid, (int)date('w', strtotime($viewDate))) as $eb) {
                  $blocks[] = [$toMin($eb['start_time']), $toMin($eb['end_time']), $eb['label'] ?: 'Break'];
              }
          }
          foreach ($blocks as [$a, $z, $label]): ?>
            <div class="tl-off" style="top: <?= ($a - $dayFrom) * $PPM ?>px; height: <?= ($z - $a) * $PPM ?>px"><?= e($label) ?></div>
          <?php endforeach; ?>

          <?php foreach ($byTherapist[$tid] ?? [] as $b):
            if (in_array($b['status'], ['cancelled', 'rejected'], true)) continue;
            $top = ($toMin($b['start_time']) - $dayFrom) * $PPM;
            $hgt = max(28, ($toMin($b['end_time']) - $toMin($b['start_time'])) * $PPM - 3);
            $cls = $b['session_status'] === 'in_progress' ? 'live' : $b['status'];
          ?>
            <a class="tl-booking tl-<?= e($cls) ?>" href="booking.php?id=<?= urlencode($b['booking_id']) ?>" style="top: <?= $top ?>px; height: <?= $hgt ?>px"
               title="<?= e($b['client_name'] . ' — ' . $b['service_name']) ?>">
              <strong><?= e($b['client_name']) ?></strong>
              <span><?= e(fmt_time($b['start_time'])) ?> · <?= e($b['service_name']) ?></span>
              <?php if ($b['source'] === 'walk_in'): ?><em>Walk-in</em><?php endif; ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>

      <?php if ($isToday): $nowM = (int)date('G') * 60 + (int)date('i'); if ($nowM > $dayFrom && $nowM < $dayTo): ?>
        <div class="tl-now" style="top: calc(var(--head) + <?= ($nowM - $dayFrom) * $PPM ?>px)"><span><?= date('g:i') ?></span></div>
      <?php endif; endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="card">
    <div class="card-head"><h2>All bookings on this day</h2><span class="sub">Approve, change a status, or open a booking for full details</span></div>
    <?php if (!$bookings): ?>
      <p class="empty">Nothing booked for <?= e(fmt_date($viewDate, 'l, M j')) ?>.</p>
    <?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th>Time</th><th>Client</th><th>Treatment</th><th>Therapist</th><th>Method</th><th>Payment</th><th>Status</th><th>Quick</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($bookings as $b): ?>
        <tr class="<?= in_array($b['status'], ['cancelled', 'rejected', 'no_show'], true) ? 'is-dim' : '' ?>">
          <td class="nowrap tnum"><?= e(fmt_time($b['start_time'])) ?><div class="sub">to <?= e(fmt_time($b['end_time'])) ?></div></td>
          <td><?= e($b['client_name']) ?><div class="sub"><a href="tel:<?= e($b['phone']) ?>"><?= e($b['phone']) ?></a></div></td>
          <td><?= e($b['service_name']) ?><?php if ($b['notes']): ?><div class="sub" title="<?= e($b['notes']) ?>">Note: <?= e(mb_strimwidth($b['notes'], 0, 40, '…')) ?></div><?php endif; ?></td>
          <td><?= e($b['therapist_name']) ?></td>
          <td><?= $b['source'] === 'walk_in' ? '<span class="sub">Walk-in</span>' : $methodPill($b['scheduling_method']) ?></td>
          <td><?= payment_badge($b['payment_status']) ?><div class="sub"><?= $b['payment_method'] === 'gcash' ? 'GCash' : 'Cash' ?></div></td>
          <td>
            <form method="POST" class="status-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="set_status">
              <input type="hidden" name="booking_id" value="<?= e($b['booking_id']) ?>">
              <input type="hidden" name="view_date" value="<?= e($viewDate) ?>">
              <input type="hidden" name="view" value="day">
              <input type="hidden" name="method" value="<?= e($method) ?>">
              <select name="status" class="status-select s-<?= e($b['status']) ?>" onchange="this.form.submit()" aria-label="Status for <?= e($b['client_name']) ?>">
                <?php foreach (ALL_STATUSES as $st): ?><option value="<?= $st ?>" <?= $st === $b['status'] ? 'selected' : '' ?>><?= status_label($st) ?></option><?php endforeach; ?>
              </select>
            </form>
          </td>
          <td><?= quick_actions($b) ?></td>
          <td class="right"><a href="booking.php?id=<?= urlencode($b['booking_id']) ?>" class="link">Open</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php /* ============================== WEEK ============================== */ ?>
<?php if ($view === 'week'): ?>
  <section class="card">
    <div class="card-head"><h2>Week at a glance</h2><span class="sub">Active appointments only</span></div>
    <div class="week-strip">
      <?php foreach ($weekDays as $d): $blocked = date_is_blocked($d); $bh = business_hours_for($d); ?>
        <div class="week-day <?= $d === date('Y-m-d') ? 'is-today' : '' ?> <?= $blocked ? 'is-blocked' : '' ?>">
          <div class="week-head">
            <strong><?= e(fmt_date($d, 'D j')) ?></strong>
            <span class="sub"><?= $blocked ? 'Blocked' : (!$bh ? 'Closed' : (count($weekBookings[$d] ?? []) . ' booked')) ?></span>
          </div>
          <div class="week-body">
            <?php if (empty($weekBookings[$d])): ?>
              <span class="sub">—</span>
            <?php else: foreach ($weekBookings[$d] as $b): ?>
              <a class="week-item <?= in_array($b['status'], ['cancelled', 'rejected', 'no_show'], true) ? 'is-dim' : '' ?>" href="booking.php?id=<?= urlencode($b['booking_id']) ?>">
                <span class="t"><?= e(fmt_time($b['start_time'])) ?></span> <?= e($b['client_name']) ?>
                <div class="sub"><?= e($b['service_name']) ?> · <?= e($b['therapist_name']) ?></div>
              </a>
            <?php endforeach; endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>

<?php /* ============================== MONTH ============================== */ ?>
<?php if ($view === 'month'):
  $firstTs = strtotime($monthStart); $daysInMonth = (int)date('t', $firstTs); $lead = (int)date('w', $firstTs);
?>
  <section class="card">
    <div class="card-head"><h2><?= e(fmt_date($monthStart, 'F Y')) ?></h2><span class="sub">Counts include active appointments</span></div>
    <div class="month-grid">
      <?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $dw): ?><div class="month-dow"><?= $dw ?></div><?php endforeach; ?>
      <?php for ($i = 0; $i < $lead; $i++): ?><div></div><?php endfor; ?>
      <?php for ($d = 1; $d <= $daysInMonth; $d++):
        $date = sprintf('%s-%02d', date('Y-m', $firstTs), $d);
        $blocked = date_is_blocked($date);
        $closed = !business_hours_for($date);
        $items = $monthDays[$date] ?? [];
      ?>
        <a class="month-cell <?= $date === date('Y-m-d') ? 'is-today' : '' ?> <?= $blocked ? 'is-blocked' : '' ?> <?= $closed && !$blocked ? 'is-closed' : '' ?>"
           href="<?= e($viewUrl(['view' => 'day', 'date' => $date, 'method' => $method])) ?>">
          <span class="month-date"><?= $d ?></span>
          <?php if ($blocked): ?><span class="month-blocked-tag">Blocked</span>
          <?php elseif ($closed): ?><span class="month-count">Closed</span>
          <?php elseif ($items): ?>
            <span class="month-count"><?= count($items) ?> booked</span>
            <?php foreach (array_slice($items, 0, 3) as $b): ?>
              <span class="month-chip"><?= e(fmt_time($b['start_time'])) ?> <?= e($b['client_name']) ?></span>
            <?php endforeach; ?>
            <?php if (count($items) > 3): ?><span class="month-count">+<?= count($items) - 3 ?> more</span><?php endif; ?>
          <?php endif; ?>
        </a>
      <?php endfor; ?>
    </div>
  </section>
<?php endif; ?>

<?php /* ============================== LIST ============================== */ ?>
<?php if ($view === 'list'): ?>
  <section class="card">
    <div class="card-head"><h2>Appointments</h2><span class="sub"><?= count($listBookings) ?> shown · newest first (max 300)</span></div>
    <?php if (!$listBookings): ?>
      <p class="empty">No appointments match those filters.</p>
    <?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th>Date</th><th>Time</th><th>Client</th><th>Treatment</th><th>Therapist</th><th>Method</th><th>Payment</th><th>Status</th><th>Quick</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($listBookings as $b): ?>
        <tr class="<?= in_array($b['status'], ['cancelled', 'rejected', 'no_show'], true) ? 'is-dim' : '' ?>">
          <td class="nowrap"><?= e(fmt_date($b['booking_date'], 'D, M j')) ?><div class="sub tnum"><?= e($b['booking_id']) ?></div></td>
          <td class="nowrap tnum"><?= e(fmt_time($b['start_time'])) ?></td>
          <td><?= e($b['client_name']) ?><div class="sub"><a href="tel:<?= e($b['phone']) ?>"><?= e($b['phone']) ?></a></div></td>
          <td><?= e($b['service_name']) ?></td>
          <td><?= e($b['therapist_name']) ?></td>
          <td><?= $b['source'] === 'walk_in' ? '<span class="sub">Walk-in</span>' : $methodPill($b['scheduling_method']) ?></td>
          <td><?= payment_badge($b['payment_status']) ?></td>
          <td><?= status_badge($b['status']) ?></td>
          <td><?= quick_actions($b) ?></td>
          <td class="right"><a href="booking.php?id=<?= urlencode($b['booking_id']) ?>" class="link">Open</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<dialog id="walkinDialog" class="dialog" <?= isset($_GET['walkin']) ? 'data-autoopen' : '' ?>>
  <form method="POST" id="walkinForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="walk_in">
    <input type="hidden" name="view_date" value="<?= e($viewDate) ?>">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <div class="dialog-head"><h2>Add a walk-in</h2><button type="button" class="btn btn-icon" data-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="form-grid">
      <div><label for="w_name">Client name</label><input type="text" name="full_name" id="w_name" required></div>
      <div><label for="w_phone">Mobile number</label><input type="tel" name="phone" id="w_phone" inputmode="numeric" required><p class="hint">Exactly 11 digits. Returning clients are matched by number.</p></div>
      <div><label for="w_service">Treatment</label>
        <select name="service_id" id="w_service" required>
          <?php foreach ($services as $s): ?><option value="<?= $s['service_id'] ?>"><?= e($s['name']) ?> (<?= (int)$s['duration_minutes'] ?> min)</option><?php endforeach; ?>
        </select></div>
      <div><label for="w_therapist">Therapist</label>
        <select name="therapist_id" id="w_therapist" required>
          <?php foreach ($therapists as $t): ?><option value="<?= $t['therapist_id'] ?>"><?= e($t['full_name']) ?></option><?php endforeach; ?>
        </select></div>
      <div><label for="w_date">Date</label><input type="date" name="booking_date" id="w_date" value="<?= e($viewDate) ?>" required></div>
      <div><label for="w_time">Start time</label><select name="start_time" id="w_time" required><option value="">Loading…</option></select></div>
      <div class="span-2"><label for="w_notes">Notes <span class="sub">optional</span></label><input type="text" name="notes" id="w_notes" placeholder="Pressure, focus areas…"></div>
    </div>
    <div class="dialog-foot">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button class="btn btn-primary">Add walk-in</button>
    </div>
  </form>
</dialog>

<?php admin_footer(); ?>
