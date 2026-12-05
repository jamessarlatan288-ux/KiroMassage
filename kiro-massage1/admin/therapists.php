<?php
require __DIR__ . '/includes/bootstrap.php';
require_owner();
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'add' && trim($_POST['full_name'] ?? '') !== '') {
        try {
            $pdo->prepare('INSERT INTO therapists (full_name, specialization, bio) VALUES (?, ?, ?)')
                ->execute([trim($_POST['full_name']), trim($_POST['specialization'] ?? ''), trim($_POST['bio'] ?? '')]);
            $id = (int)$pdo->lastInsertId();
            // Give new therapists the standard Mon–Sat 9–6 week so they're bookable straight away
            $ins = $pdo->prepare("INSERT INTO therapist_schedules (therapist_id, day_of_week, start_time, end_time, break_start, break_end) VALUES (?, ?, '09:00', '18:00', '12:00', '13:00')");
            for ($d = 1; $d <= 6; $d++) $ins->execute([$id, $d]);
            flash('Therapist added with Mon–Sat 9–6 hours. Now choose which treatments they offer.');
            redirect("therapist.php?id=$id");
        } catch (PDOException $ex) {
            flash('A therapist with that name already exists.', 'error');
        }
    }
    redirect('therapists.php');
}

$therapists = $pdo->query("SELECT * FROM therapists ORDER BY is_active DESC, full_name")->fetchAll();
$svc = []; foreach ($pdo->query('SELECT ts.therapist_id, s.name FROM therapist_services ts JOIN services s ON s.service_id = ts.service_id ORDER BY s.name') as $r) $svc[$r['therapist_id']][] = $r['name'];
$days = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
$work = []; foreach ($pdo->query('SELECT therapist_id, day_of_week FROM therapist_schedules ORDER BY day_of_week') as $r) $work[$r['therapist_id']][] = (int)$r['day_of_week'];
$stmt = $pdo->prepare('SELECT therapist_id, COUNT(*) FROM bookings WHERE booking_date BETWEEN ? AND ? AND status IN (\'pending\',\'confirmed\') GROUP BY therapist_id');
$stmt->execute([date('Y-m-d'), date('Y-m-d', strtotime('+6 days'))]);
$upcoming = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

admin_header('Therapists', 'Profiles, treatments offered, weekly hours and leave',
    '<button type="button" class="btn btn-primary" data-open="addTherapist">' . icon('plus', 16) . ' Add therapist</button>');
?>
<div class="people">
<?php foreach ($therapists as $t): $wd = $work[$t['therapist_id']] ?? []; ?>
  <a class="card person-card <?= $t['is_active'] ? '' : 'is-dim' ?>" href="therapist.php?id=<?= $t['therapist_id'] ?>">
    <div class="client-card">
      <img class="avatar-photo" src="../client/<?= e(therapist_photo($t['photo_url'])) ?>" alt="">
      <div><strong><?= e($t['full_name']) ?></strong><div class="sub"><?= e($t['specialization'] ?: 'No specialization set') ?></div><div class="sub"><?= rating_line((int)$t['therapist_id']) ?></div></div>
      <?= $t['is_active'] ? '' : '<span class="badge badge-no_show">Hidden</span>' ?>
    </div>
    <div class="week-dots" aria-label="Works <?= e(implode(', ', array_map(fn($d) => $days[$d], $wd)) ?: 'no days') ?>">
      <?php foreach ([1,2,3,4,5,6,0] as $d): ?><span class="<?= in_array($d, $wd, true) ? 'on' : '' ?>"><?= $days[$d][0] ?></span><?php endforeach; ?>
    </div>
    <div class="sub"><?= $svc[$t['therapist_id']] ?? false ? e(implode(', ', $svc[$t['therapist_id']])) : '<span class="warn">No treatments assigned — not bookable</span>' ?></div>
    <div class="sub"><?= (int)($upcoming[$t['therapist_id']] ?? 0) ?> bookings in the next 7 days<?= therapist_photo($t['photo_url']) === DEFAULT_THERAPIST_PHOTO ? ' · <span class="warn">no photo yet</span>' : '' ?></div>
  </a>
<?php endforeach; ?>
</div>

<dialog id="addTherapist" class="dialog"><form method="POST">
  <?= csrf_field() ?><input type="hidden" name="action" value="add">
  <div class="dialog-head"><h2>Add a therapist</h2><button type="button" class="btn btn-icon" data-close aria-label="Close"><?= icon('x') ?></button></div>
  <div class="form-grid">
    <div class="span-2"><label>Full name</label><input type="text" name="full_name" required></div>
    <div class="span-2"><label>Specialization <span class="sub">shown to clients</span></label><input type="text" name="specialization" placeholder="e.g. Deep tissue & sports massage"></div>
    <div class="span-2"><label>Short bio</label><textarea name="bio" rows="3"></textarea></div>
  </div>
  <div class="dialog-foot"><button type="button" class="btn btn-ghost" data-close>Cancel</button><button class="btn btn-primary">Add and continue</button></div>
</form></dialog>
<?php admin_footer(); ?>
