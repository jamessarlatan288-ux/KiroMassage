<?php
/** Treatments shown on the client site. */
require __DIR__ . '/includes/bootstrap.php';
require_owner();
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $name = trim($_POST['name'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $dur  = max(15, (int)($_POST['duration_minutes'] ?? 60));
    $price = max(0, (float)($_POST['price'] ?? 0));
    try {
        if ($action === 'add' && $name !== '') {
            $pdo->prepare('INSERT INTO services (name, description, duration_minutes, price) VALUES (?, ?, ?, ?)')->execute([$name, $desc, $dur, $price]);
            flash("“{$name}” added. Assign it to therapists so clients can book it.");
        } elseif ($action === 'save' && $name !== '') {
            $pdo->prepare('UPDATE services SET name = ?, description = ?, duration_minutes = ?, price = ? WHERE service_id = ?')
                ->execute([$name, $desc, $dur, $price, (int)$_POST['service_id']]);
            flash("“{$name}” saved.");
        } elseif ($action === 'toggle') {
            $pdo->prepare('UPDATE services SET is_active = 1 - is_active WHERE service_id = ?')->execute([(int)$_POST['service_id']]);
            flash('Visibility updated.');
        }
    } catch (PDOException $ex) {
        flash('A treatment with that name already exists.', 'error');
    }
    redirect('services.php');
}

$services = $pdo->query("
    SELECT s.*, COUNT(ts.therapist_id) AS therapist_count
    FROM services s LEFT JOIN therapist_services ts ON ts.service_id = s.service_id
    GROUP BY s.service_id, s.name, s.description, s.duration_minutes, s.price, s.is_active, s.created_at
    ORDER BY s.is_active DESC, s.name")->fetchAll();

admin_header('Treatments', 'What clients can book on the website, with prices and durations',
    '<button type="button" class="btn btn-primary" data-open="addService">' . icon('plus', 16) . ' Add treatment</button>');

function service_fields(array $s = []): void { ?>
  <div class="form-grid">
    <div class="span-2"><label>Name</label><input type="text" name="name" required value="<?= e($s['name'] ?? '') ?>"></div>
    <div class="span-2"><label>Description <span class="sub">shown to clients</span></label><textarea name="description" rows="2"><?= e($s['description'] ?? '') ?></textarea></div>
    <div><label>Duration (minutes)</label><input type="number" name="duration_minutes" min="15" step="15" required value="<?= (int)($s['duration_minutes'] ?? 60) ?>"></div>
    <div><label>Price (₱)</label><input type="number" name="price" min="0" step="1" required value="<?= e(isset($s['price']) ? (float)$s['price'] : '') ?>"></div>
  </div>
<?php }
?>
<section class="card">
  <div class="table-wrap"><table>
    <thead><tr><th>Treatment</th><th>Duration</th><th class="right">Price</th><th>Therapists</th><th>On website</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($services as $s): ?>
      <tr class="<?= $s['is_active'] ? '' : 'is-dim' ?>">
        <td><strong><?= e($s['name']) ?></strong><div class="sub clamp"><?= e($s['description']) ?></div></td>
        <td class="nowrap"><?= (int)$s['duration_minutes'] ?> min</td>
        <td class="right tnum"><?= e(money($s['price'])) ?></td>
        <td><?= $s['therapist_count'] ? (int)$s['therapist_count'] : '<span class="badge badge-pending" title="Clients can’t book this until a therapist offers it">None</span>' ?></td>
        <td><form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="service_id" value="<?= $s['service_id'] ?>">
          <button class="switch" role="switch" aria-checked="<?= $s['is_active'] ? 'true' : 'false' ?>" aria-label="Show <?= e($s['name']) ?> on website"><span></span></button></form></td>
        <td class="right"><button type="button" class="btn btn-ghost btn-sm" data-open="edit<?= $s['service_id'] ?>">Edit</button>
          <dialog id="edit<?= $s['service_id'] ?>" class="dialog"><form method="POST">
            <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="service_id" value="<?= $s['service_id'] ?>">
            <div class="dialog-head"><h2>Edit treatment</h2><button type="button" class="btn btn-icon" data-close aria-label="Close"><?= icon('x') ?></button></div>
            <?php service_fields($s); ?>
            <div class="dialog-foot"><button type="button" class="btn btn-ghost" data-close>Cancel</button><button class="btn btn-primary">Save changes</button></div>
          </form></dialog>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$services): ?><tr><td colspan="6" class="empty">No treatments yet. Add your first one.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>
<p class="sub">Turning a treatment off hides it from the website but keeps its past bookings. Assign treatments to people on the <a href="therapists.php">Therapists</a> page.</p>

<dialog id="addService" class="dialog"><form method="POST">
  <?= csrf_field() ?><input type="hidden" name="action" value="add">
  <div class="dialog-head"><h2>Add a treatment</h2><button type="button" class="btn btn-icon" data-close aria-label="Close"><?= icon('x') ?></button></div>
  <?php service_fields(); ?>
  <div class="dialog-foot"><button type="button" class="btn btn-ghost" data-close>Cancel</button><button class="btn btn-primary">Add treatment</button></div>
</form></dialog>
<?php admin_footer(); ?>
