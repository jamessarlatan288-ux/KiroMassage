<?php
/** Edit one therapist: profile, treatments, weekly hours, leave. */
require __DIR__ . '/includes/bootstrap.php';
require_owner();
$pdo = get_db();

$id = (int)($_GET['id'] ?? $_POST['therapist_id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM therapists WHERE therapist_id = ?');
$stmt->execute([$id]);
$t = $stmt->fetch();
if (!$t) { flash('Therapist not found.', 'error'); redirect('therapists.php'); }

$days = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    switch ($_POST['action'] ?? '') {
        case 'profile':
            try {
                $pdo->prepare('UPDATE therapists SET full_name = ?, specialization = ?, bio = ?, is_active = ? WHERE therapist_id = ?')
                    ->execute([trim($_POST['full_name']), trim($_POST['specialization'] ?? ''), trim($_POST['bio'] ?? ''),
                               isset($_POST['is_active']) ? 1 : 0, $id]);
                flash('Profile saved.');
            } catch (PDOException $ex) { flash('Another therapist already has that name.', 'error'); }
            break;

        case 'photo':
            if (!empty($_FILES['photo']['name'])) {
                try {
                    $file = save_uploaded_image($_FILES['photo'], THERAPIST_PHOTO_DIR, 'therapist-' . $id, 600, 800);
                    $pdo->prepare('UPDATE therapists SET photo_url = ? WHERE therapist_id = ?')->execute(['assets/img/therapists/' . $file, $id]);
                    flash('Photo uploaded. It now shows on the website.');
                } catch (RuntimeException $ex) { flash($ex->getMessage(), 'error'); }
            } elseif (($_POST['choose'] ?? '') === '__none') {
                $pdo->prepare('UPDATE therapists SET photo_url = NULL WHERE therapist_id = ?')->execute([$id]);
                flash('Photo removed. The default picture will show instead.');
            } elseif (in_array($_POST['choose'] ?? '', therapist_photo_library(), true)) {
                $pdo->prepare('UPDATE therapists SET photo_url = ? WHERE therapist_id = ?')->execute([$_POST['choose'], $id]);
                flash('Photo updated.');
            } else {
                flash('Choose a photo from the list or upload a new one.', 'error');
            }
            break;

        case 'services':
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM therapist_services WHERE therapist_id = ?')->execute([$id]);
            $ins = $pdo->prepare('INSERT INTO therapist_services (therapist_id, service_id) VALUES (?, ?)');
            foreach (array_unique(array_map('intval', $_POST['services'] ?? [])) as $sid) $ins->execute([$id, $sid]);
            $pdo->commit();
            flash('Treatments updated.');
            break;

        case 'hours':
            $rows = [];
            foreach (range(0, 6) as $d) {
                $h = $_POST['day'][$d] ?? [];
                if (empty($h['on'])) continue;
                $start = $h['start'] ?? ''; $end = $h['end'] ?? '';
                if (!valid_time($start) || !valid_time($end) || $start >= $end) { flash("Check the hours for {$days[$d]} — the end must be after the start.", 'error'); redirect("therapist.php?id=$id#hours"); }
                $bs = valid_time($h['break_start'] ?? '') ? $h['break_start'] : null;
                $be = valid_time($h['break_end'] ?? '') ? $h['break_end'] : null;
                if (!$bs || !$be || $bs >= $be) { $bs = $be = null; }
                $rows[] = [$id, $d, $start, $end, $bs, $be];
            }
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM therapist_schedules WHERE therapist_id = ?')->execute([$id]);
            $ins = $pdo->prepare('INSERT INTO therapist_schedules (therapist_id, day_of_week, start_time, end_time, break_start, break_end) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($rows as $r) $ins->execute($r);
            $pdo->commit();
            flash('Weekly hours saved. Existing bookings are not moved.');
            break;

        case 'leave_add':
            $from = $_POST['date_from'] ?? ''; $to = $_POST['date_to'] ?? '' ?: $from;
            if (!valid_date($from) || !valid_date($to) || $to < $from) { flash('Choose a valid date range.', 'error'); break; }
            $pdo->prepare('INSERT INTO therapist_time_off (therapist_id, date_from, date_to, reason) VALUES (?, ?, ?, ?)')
                ->execute([$id, $from, $to, trim($_POST['reason'] ?? '') ?: null]);
            $c = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE therapist_id = ? AND booking_date BETWEEN ? AND ? AND status IN ('pending','confirmed')");
            $c->execute([$id, $from, $to]);
            $n = (int)$c->fetchColumn();
            flash('Leave added.' . ($n ? " Heads up: $n existing booking(s) fall on those dates — move them from the Schedule." : ''), $n ? 'info' : 'success');
            break;

        case 'leave_delete':
            $pdo->prepare('DELETE FROM therapist_time_off WHERE time_off_id = ? AND therapist_id = ?')->execute([(int)$_POST['time_off_id'], $id]);
            flash('Leave removed.');
            break;
    }
    redirect("therapist.php?id=$id");
}

$services = $pdo->query('SELECT service_id, name, duration_minutes, is_active FROM services ORDER BY is_active DESC, name')->fetchAll();
$stmt = $pdo->prepare('SELECT service_id FROM therapist_services WHERE therapist_id = ?');
$stmt->execute([$id]);
$offered = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

$stmt = $pdo->prepare('SELECT * FROM therapist_schedules WHERE therapist_id = ?');
$stmt->execute([$id]);
$sched = array_column($stmt->fetchAll(), null, 'day_of_week');

$stmt = $pdo->prepare('SELECT * FROM therapist_time_off WHERE therapist_id = ? AND date_to >= CURDATE() ORDER BY date_from');
$stmt->execute([$id]);
$leave = $stmt->fetchAll();

$hm = fn($t) => $t ? substr($t, 0, 5) : '';
$currentPhoto = therapist_photo($t['photo_url']);

admin_header($t['full_name'], e($t['specialization'] ?: 'Therapist') . ($t['is_active'] ? '' : ' · hidden from the website'),
    '<a href="therapists.php" class="btn btn-ghost">' . icon('back', 16) . ' All therapists</a>');
?>
<div class="grid-2-1">
  <div class="stack">
    <section class="card" id="hours">
      <div class="card-head"><h2>Weekly hours</h2><span class="sub">Clients can only book inside these hours, outside the break</span></div>
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="hours">
        <div class="table-wrap"><table class="hours-table">
          <thead><tr><th>Day</th><th>Works</th><th>From</th><th>To</th><th>Break from</th><th>Break to</th></tr></thead>
          <tbody>
          <?php foreach ([1,2,3,4,5,6,0] as $d): $s = $sched[$d] ?? null; ?>
            <tr class="hours-row <?= $s ? '' : 'is-off' ?>">
              <th scope="row"><?= substr($days[$d], 0, 3) ?></th>
              <td><label class="check"><input type="checkbox" name="day[<?= $d ?>][on]" value="1" <?= $s ? 'checked' : '' ?> data-hours-toggle><span class="sr-only">Works on <?= $days[$d] ?></span></label></td>
              <td><input type="time" name="day[<?= $d ?>][start]" value="<?= e($hm($s['start_time'] ?? '09:00:00')) ?>" aria-label="<?= $days[$d] ?> start"></td>
              <td><input type="time" name="day[<?= $d ?>][end]" value="<?= e($hm($s['end_time'] ?? '18:00:00')) ?>" aria-label="<?= $days[$d] ?> end"></td>
              <td><input type="time" name="day[<?= $d ?>][break_start]" value="<?= e($hm($s ? $s['break_start'] : '12:00:00')) ?>" aria-label="<?= $days[$d] ?> break start"></td>
              <td><input type="time" name="day[<?= $d ?>][break_end]" value="<?= e($hm($s ? $s['break_end'] : '13:00:00')) ?>" aria-label="<?= $days[$d] ?> break end"></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <p class="sub">Leave the break times empty for no break.</p>
        <button class="btn btn-primary">Save hours</button>
      </form>
    </section>

    <section class="card">
      <div class="card-head"><h2>Leave &amp; days off</h2><span class="sub">Blocks all online booking on these dates</span></div>
      <?php if ($leave): ?>
        <ul class="leave-list">
          <?php foreach ($leave as $l): ?>
            <li>
              <span><strong><?= e(fmt_date($l['date_from'], 'M j')) ?><?= $l['date_to'] !== $l['date_from'] ? ' – ' . e(fmt_date($l['date_to'], 'M j, Y')) : ', ' . e(fmt_date($l['date_from'], 'Y')) ?></strong> <span class="sub"><?= e($l['reason']) ?></span></span>
              <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="leave_delete"><input type="hidden" name="time_off_id" value="<?= $l['time_off_id'] ?>"><button class="btn btn-ghost btn-sm">Remove</button></form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?><p class="sub">No upcoming leave.</p><?php endif; ?>
      <form method="POST" class="form-grid form-grid-4">
        <?= csrf_field() ?><input type="hidden" name="action" value="leave_add">
        <div><label>From</label><input type="date" name="date_from" min="<?= date('Y-m-d') ?>" required></div>
        <div><label>To</label><input type="date" name="date_to" min="<?= date('Y-m-d') ?>"></div>
        <div><label>Reason <span class="sub">optional</span></label><input type="text" name="reason" placeholder="Vacation"></div>
        <div class="align-end"><button class="btn btn-ghost">Add leave</button></div>
      </form>
    </section>
  </div>

  <div class="stack">
    <section class="card" id="photo">
      <div class="card-head"><h2>Photo</h2><span class="sub">Shown on the website, booking form and reviews</span></div>
      <div class="photo-current">
        <img src="../client/<?= e($currentPhoto) ?>" alt="Current photo of <?= e($t['full_name']) ?>">
        <div>
          <?php if ($currentPhoto === DEFAULT_THERAPIST_PHOTO): ?>
            <p><strong>No photo yet.</strong> The default picture is showing. Upload one or pick from the photos below.</p>
          <?php else: ?>
            <p class="sub">Current photo</p>
          <?php endif; ?>
        </div>
      </div>
      <form method="POST" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="photo">
        <label for="photoUpload">Upload a new photo</label>
        <input type="file" name="photo" id="photoUpload" accept="image/jpeg,image/png,image/webp">
        <p class="hint">JPG, PNG or WEBP, up to 5 MB. A portrait (taller than wide) looks best.</p>
        <?php $library = therapist_photo_library(); if ($library): ?>
          <label>…or choose one already uploaded</label>
          <div class="photo-pick">
            <?php foreach ($library as $img): ?>
              <label class="photo-opt"><input type="radio" name="choose" value="<?= e($img) ?>" <?= $img === $currentPhoto ? 'checked' : '' ?>><img src="../client/<?= e($img) ?>" alt="<?= e(basename($img)) ?>" loading="lazy"></label>
            <?php endforeach; ?>
            <label class="photo-opt photo-none"><input type="radio" name="choose" value="__none" <?= $currentPhoto === DEFAULT_THERAPIST_PHOTO ? 'checked' : '' ?>><span>No photo</span></label>
          </div>
        <?php endif; ?>
        <button class="btn btn-primary"><?= icon('upload', 14) ?> Save photo</button>
      </form>
    </section>

    <section class="card">
      <div class="card-head"><h2>Treatments offered</h2></div>
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="services">
        <div class="checks">
          <?php foreach ($services as $s): ?>
            <label class="check-row <?= $s['is_active'] ? '' : 'is-dim' ?>"><input type="checkbox" name="services[]" value="<?= $s['service_id'] ?>" <?= in_array((int)$s['service_id'], $offered, true) ? 'checked' : '' ?>>
              <span><?= e($s['name']) ?> <span class="sub"><?= (int)$s['duration_minutes'] ?> min<?= $s['is_active'] ? '' : ' · hidden' ?></span></span></label>
          <?php endforeach; ?>
        </div>
        <button class="btn btn-primary">Save treatments</button>
      </form>
    </section>

    <section class="card">
      <div class="card-head"><h2>Profile</h2></div>
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="profile">
        <label>Full name</label><input type="text" name="full_name" required value="<?= e($t['full_name']) ?>">
        <label>Specialization</label><input type="text" name="specialization" value="<?= e($t['specialization']) ?>">
        <label>Bio</label><textarea name="bio" rows="3"><?= e($t['bio']) ?></textarea>
                <label class="check-row"><input type="checkbox" name="is_active" value="1" <?= $t['is_active'] ? 'checked' : '' ?>><span>Show on the website and accept bookings</span></label>
        <button class="btn btn-primary">Save profile</button>
      </form>
    </section>
  </div>
</div>
<?php admin_footer(); ?>
