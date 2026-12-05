<?php
/**
 * Scheduling management — the rules the automatic scheduler and the manual
 * calendar both obey:
 *   • Salon opening hours (per weekday)
 *   • Blocked dates / holidays (whole salon closed)
 *   • Extra therapist breaks on top of their weekly lunch break
 *   • Timing rules: buffer between sessions, minimum notice, booking window, daily cap
 */
require __DIR__ . '/includes/bootstrap.php';
require_owner();
$pdo = get_db();

$days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    switch ($_POST['action'] ?? '') {

        case 'hours':
            $up = $pdo->prepare('INSERT INTO business_hours (day_of_week, is_open, open_time, close_time)
                                 VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE is_open = VALUES(is_open),
                                 open_time = VALUES(open_time), close_time = VALUES(close_time)');
            $pdo->beginTransaction();
            foreach (range(0, 6) as $d) {
                $h = $_POST['day'][$d] ?? [];
                $open = valid_time($h['open'] ?? '') ? $h['open'] : '09:00';
                $close = valid_time($h['close'] ?? '') ? $h['close'] : '18:00';
                if ($open >= $close) { $pdo->rollBack(); flash("Check {$days[$d]}: closing time must be after opening time.", 'error'); redirect('scheduling.php#hours'); }
                $up->execute([$d, empty($h['on']) ? 0 : 1, $open, $close]);
            }
            $pdo->commit();
            business_hours(true);
            flash('Salon opening hours saved. Online booking follows them right away.');
            break;

        case 'blocked_add':
            $date = $_POST['blocked_date'] ?? '';
            if (!valid_date($date)) { flash('Choose a valid date to block.', 'error'); break; }
            $pdo->prepare('INSERT INTO blocked_dates (blocked_date, reason) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE reason = VALUES(reason)')
                ->execute([$date, trim($_POST['reason'] ?? '') ?: null]);
            blocked_date_set(true);
            $c = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE booking_date = ? AND status IN (' . ACTIVE_STATUS_SQL . ')');
            $c->execute([$date]);
            $n = (int)$c->fetchColumn();
            flash('Date blocked.' . ($n ? " Heads up: $n active booking(s) already fall on that day — move them from the Schedule." : ''), $n ? 'info' : 'success');
            break;

        case 'blocked_delete':
            $pdo->prepare('DELETE FROM blocked_dates WHERE blocked_id = ?')->execute([(int)$_POST['blocked_id']]);
            blocked_date_set(true);
            flash('Date unblocked — it is bookable again.');
            break;

        case 'break_add':
            $tid = (int)($_POST['therapist_id'] ?? 0);
            $dow = (int)($_POST['day_of_week'] ?? -1);
            $from = $_POST['start_time'] ?? '';
            $to = $_POST['end_time'] ?? '';
            if (!$tid || $dow < 0 || $dow > 6 || !valid_time($from) || !valid_time($to) || $from >= $to) {
                flash('Pick a therapist, a day and a valid start/end time.', 'error');
                break;
            }
            $pdo->prepare('INSERT INTO therapist_breaks (therapist_id, day_of_week, start_time, end_time, label) VALUES (?, ?, ?, ?, ?)')
                ->execute([$tid, $dow, $from, $to, trim($_POST['label'] ?? '') ?: null]);
            flash('Break added. Those times are no longer offered to clients.');
            break;

        case 'break_delete':
            $pdo->prepare('DELETE FROM therapist_breaks WHERE break_id = ?')->execute([(int)$_POST['break_id']]);
            flash('Break removed.');
            break;

        case 'rules':
            $up = $pdo->prepare('INSERT INTO booking_rules (rule_key, rule_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE rule_value = VALUES(rule_value)');
            foreach (['break_between_sessions_minutes', 'min_advance_hours', 'booking_window_days', 'max_daily_sessions_per_therapist'] as $key) {
                if (isset($_POST['rules'][$key])) $up->execute([$key, (string)max(0, (int)$_POST['rules'][$key])]);
            }
            get_rules(true);
            flash('Timing rules saved. They apply to automatic and manual scheduling.');
            break;
    }
    redirect('scheduling.php');
}

$hours = business_hours(true);
$hm = fn($t) => $t ? substr($t, 0, 5) : '';

$blocked = $pdo->query('SELECT * FROM blocked_dates WHERE blocked_date >= CURDATE() ORDER BY blocked_date')->fetchAll();

$therapists = $pdo->query('SELECT therapist_id, full_name FROM therapists WHERE is_active = 1 ORDER BY full_name')->fetchAll();

$breaks = $pdo->query('SELECT tb.*, t.full_name FROM therapist_breaks tb
                       JOIN therapists t ON t.therapist_id = tb.therapist_id
                       ORDER BY t.full_name, tb.day_of_week, tb.start_time')->fetchAll();

$rules = get_rules(true);

admin_header('Scheduling', 'Opening hours, blocked dates, therapist breaks and timing — the rules both booking modes follow');
?>
<div class="grid-2-1">
  <div class="stack">

    <section class="card" id="hours">
      <div class="card-head"><h2>Salon opening hours</h2><span class="sub">No appointment can start outside these hours, whatever a therapist's own week says</span></div>
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="hours">
        <div class="table-wrap"><table class="hours-table">
          <thead><tr><th>Day</th><th>Open</th><th>From</th><th>To</th></tr></thead>
          <tbody>
          <?php foreach ([1,2,3,4,5,6,0] as $d): $h = $hours[$d] ?? ['is_open' => false, 'open' => '09:00', 'close' => '18:00']; ?>
            <tr class="hours-row <?= $h['is_open'] ? '' : 'is-off' ?>">
              <th scope="row"><?= substr($days[$d], 0, 3) ?></th>
              <td><label class="check"><input type="checkbox" name="day[<?= $d ?>][on]" value="1" <?= $h['is_open'] ? 'checked' : '' ?> data-hours-toggle><span class="sr-only">Open on <?= $days[$d] ?></span></label></td>
              <td><input type="time" name="day[<?= $d ?>][open]" value="<?= e($hm($h['open'])) ?>" aria-label="<?= $days[$d] ?> opens"></td>
              <td><input type="time" name="day[<?= $d ?>][close]" value="<?= e($hm($h['close'])) ?>" aria-label="<?= $days[$d] ?> closes"></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <button class="btn btn-primary">Save opening hours</button>
      </form>
    </section>

    <section class="card" id="breaks">
      <div class="card-head"><h2>Therapist breaks</h2><span class="sub">Extra blocks on top of each therapist's weekly lunch break</span></div>
      <?php if ($breaks): ?>
        <ul class="leave-list">
          <?php foreach ($breaks as $b): ?>
            <li>
              <span><strong><?= e($b['full_name']) ?></strong> — <?= e($days[(int)$b['day_of_week']]) ?>, <?= e(fmt_time($b['start_time'])) ?>–<?= e(fmt_time($b['end_time'])) ?> <span class="sub"><?= e($b['label']) ?></span></span>
              <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="break_delete"><input type="hidden" name="break_id" value="<?= (int)$b['break_id'] ?>"><button class="btn btn-ghost btn-sm">Remove</button></form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?><p class="sub">No extra breaks. Each therapist keeps only the lunch break set in their own profile.</p><?php endif; ?>
      <?php if ($therapists): ?>
      <form method="POST" class="form-grid form-grid-4">
        <?= csrf_field() ?><input type="hidden" name="action" value="break_add">
        <div><label>Therapist</label><select name="therapist_id"><?php foreach ($therapists as $t): ?><option value="<?= (int)$t['therapist_id'] ?>"><?= e($t['full_name']) ?></option><?php endforeach; ?></select></div>
        <div><label>Day</label><select name="day_of_week"><?php foreach ([1,2,3,4,5,6,0] as $d): ?><option value="<?= $d ?>"><?= $days[$d] ?></option><?php endforeach; ?></select></div>
        <div><label>From</label><input type="time" name="start_time" value="15:00"></div>
        <div><label>To</label><input type="time" name="end_time" value="15:30"></div>
        <div class="span-3"><label>Label <span class="sub">optional</span></label><input type="text" name="label" placeholder="Stretch / admin time"></div>
        <div class="span-3 align-end"><button class="btn btn-ghost">Add break</button></div>
      </form>
      <?php else: ?><p class="sub">Add a therapist first.</p><?php endif; ?>
    </section>

  </div>

  <div class="stack">

    <section class="card" id="rules">
      <div class="card-head"><h2>Timing rules</h2><span class="sub">Used by automatic and manual scheduling</span></div>
      <form method="POST" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="action" value="rules">
        <div class="span-2"><label>Cleanup buffer between sessions (minutes)</label><input type="number" name="rules[break_between_sessions_minutes]" min="0" max="120" value="<?= (int)$rules['break_between_sessions_minutes'] ?>"><p class="hint">Keeps a gap so a therapist isn't booked back-to-back.</p></div>
        <div><label>Minimum notice (hours)</label><input type="number" name="rules[min_advance_hours]" min="0" max="72" value="<?= (int)$rules['min_advance_hours'] ?>"><p class="hint">How soon online booking may start.</p></div>
        <div><label>Booking window (days)</label><input type="number" name="rules[booking_window_days]" min="1" max="365" value="<?= (int)$rules['booking_window_days'] ?>"><p class="hint">How far ahead clients may book.</p></div>
        <div class="span-2"><label>Max sessions per therapist per day</label><input type="number" name="rules[max_daily_sessions_per_therapist]" min="1" max="40" value="<?= (int)$rules['max_daily_sessions_per_therapist'] ?>"><p class="hint">Appointment length comes from each treatment's own duration.</p></div>
        <div class="span-2 align-end"><button class="btn btn-primary">Save rules</button></div>
      </form>
    </section>

    <section class="card" id="blocked">
      <div class="card-head"><h2>Blocked dates</h2><span class="sub">Holidays and days the whole salon is closed</span></div>
      <?php if ($blocked): ?>
        <ul class="leave-list">
          <?php foreach ($blocked as $b): ?>
            <li>
              <span><strong><?= e(fmt_date($b['blocked_date'], 'D, M j, Y')) ?></strong> <span class="sub"><?= e($b['reason']) ?></span></span>
              <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="blocked_delete"><input type="hidden" name="blocked_id" value="<?= (int)$b['blocked_id'] ?>"><button class="btn btn-ghost btn-sm">Unblock</button></form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?><p class="sub">No upcoming blocked dates.</p><?php endif; ?>
      <form method="POST" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="action" value="blocked_add">
        <div><label>Date</label><input type="date" name="blocked_date" min="<?= date('Y-m-d') ?>" required></div>
        <div><label>Reason <span class="sub">optional</span></label><input type="text" name="reason" placeholder="Public holiday"></div>
        <div class="span-2 align-end"><button class="btn btn-ghost">Block this date</button></div>
      </form>
    </section>

  </div>
</div>
<?php admin_footer(); ?>
