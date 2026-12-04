<?php
/**
 * Feedback inbox — contact-form messages, website feedback (store & therapist)
 * and session reviews, merged into one list. Every entry is tagged Store or
 * Therapist so staff can tell at a glance who it's about.
 */
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();

// Keep the current filters when bouncing back after an action.
$returnUrl = 'feedback.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $back = (string)($_POST['return'] ?? 'feedback.php');
    $back = str_replace(["\r", "\n"], '', $back);
    if (!preg_match('~^feedback\.php(\?[^\s]*)?$~', $back)) $back = 'feedback.php';

    // Website feedback (store or therapist)
    if (isset($_POST['feedback_id'])) {
        $fid = (int)$_POST['feedback_id'];
        switch ($action) {
            case 'read':   $pdo->prepare('UPDATE feedback SET is_read = 1 WHERE feedback_id = ?')->execute([$fid]); break;
            case 'unread': $pdo->prepare('UPDATE feedback SET is_read = 0 WHERE feedback_id = ?')->execute([$fid]); break;
            case 'delete': $pdo->prepare('DELETE FROM feedback WHERE feedback_id = ?')->execute([$fid]); flash('Feedback deleted.'); break;
        }
        redirect($back);
    }

    // Contact-form messages
    if (isset($_POST['message_id'])) {
        $mid = (int)$_POST['message_id'];
        switch ($action) {
            case 'read':   $pdo->prepare('UPDATE contact_messages SET is_read = 1 WHERE message_id = ?')->execute([$mid]); break;
            case 'unread': $pdo->prepare('UPDATE contact_messages SET is_read = 0 WHERE message_id = ?')->execute([$mid]); break;
            case 'delete': $pdo->prepare('DELETE FROM contact_messages WHERE message_id = ?')->execute([$mid]); flash('Message deleted.'); break;
        }
        redirect($back);
    }

    // Session reviews — moderated by administrators only.
    if (isset($_POST['review_id'])) {
        if (!is_owner()) {
            flash('Only an administrator can moderate session reviews.', 'error');
            redirect($back);
        }
        $rid = (int)$_POST['review_id'];
        if ($action === 'hide') {
            $pdo->prepare('UPDATE reviews SET is_visible = 0 WHERE review_id = ?')->execute([$rid]);
            flash('Review hidden from the website.');
        } elseif ($action === 'show') {
            $pdo->prepare('UPDATE reviews SET is_visible = 1 WHERE review_id = ?')->execute([$rid]);
            flash('Review is now visible on the website.');
        } elseif ($action === 'delete') {
            $pdo->prepare('DELETE FROM reviews WHERE review_id = ?')->execute([$rid]);
            flash('Review deleted.');
        }
        redirect($back);
    }

    if ($action === 'all_read') {
        $pdo->exec('UPDATE contact_messages SET is_read = 1');
        $pdo->exec('UPDATE feedback SET is_read = 1');
        flash('Everything marked as read.');
    }
    redirect($back);
}

// ---- Merge every entry into one list --------------------------------------
$items = [];

foreach ($pdo->query('SELECT * FROM contact_messages ORDER BY created_at DESC LIMIT 300') as $m) {
    $items[] = [
        'kind' => 'message', 'for' => 'store', 'source' => 'Contact form',
        'id' => (int)$m['message_id'], 'name' => $m['name'], 'email' => $m['email'], 'phone' => $m['phone'],
        'rating' => null, 'therapist' => '', 'therapist_id' => 0, 'service' => '',
        'text' => (string)$m['message'], 'is_read' => (int)$m['is_read'], 'is_visible' => 1,
        'created_at' => $m['created_at'],
    ];
}

foreach ($pdo->query('SELECT f.*, t.full_name AS therapist_name FROM feedback f LEFT JOIN therapists t ON t.therapist_id = f.therapist_id ORDER BY f.created_at DESC LIMIT 300') as $f) {
    $items[] = [
        'kind' => 'feedback', 'for' => $f['target'], 'source' => 'Website feedback',
        'id' => (int)$f['feedback_id'], 'name' => $f['name'], 'email' => $f['email'], 'phone' => '',
        'rating' => (int)$f['rating'], 'therapist' => (string)$f['therapist_name'], 'therapist_id' => (int)$f['therapist_id'], 'service' => '',
        'text' => (string)$f['message'], 'is_read' => (int)$f['is_read'], 'is_visible' => (int)$f['is_visible'],
        'created_at' => $f['created_at'],
    ];
}

foreach ($pdo->query('SELECT r.*, c.full_name AS client_name, t.full_name AS therapist_name, s.name AS service_name
    FROM reviews r
    JOIN clients c ON c.client_id = r.client_id
    JOIN therapists t ON t.therapist_id = r.therapist_id
    JOIN bookings b ON b.booking_id = r.booking_id
    JOIN services s ON s.service_id = b.service_id
    ORDER BY r.created_at DESC LIMIT 300') as $r) {
    $items[] = [
        'kind' => 'review', 'for' => 'therapist', 'source' => 'Session review',
        'id' => (int)$r['review_id'], 'name' => $r['client_name'], 'email' => '', 'phone' => '',
        'rating' => (int)$r['rating'], 'therapist' => (string)$r['therapist_name'], 'therapist_id' => (int)$r['therapist_id'], 'service' => (string)$r['service_name'],
        'text' => (string)$r['comment'], 'is_read' => 1, 'is_visible' => (int)$r['is_visible'],
        'created_at' => $r['created_at'],
    ];
}

$therapistFilter = (int)($_GET['t'] ?? 0);

$view = array_values(array_filter($items, function ($i) use ($therapistFilter) {
    if ($therapistFilter && $i['therapist_id'] !== $therapistFilter) return false;
    return true;
}));
usort($view, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

$unread = unread_messages();

admin_header('Feedback', $unread ? "$unread unread" : 'All caught up',
    $unread ? '<form method="POST">' . csrf_field() . '<input type="hidden" name="return" value="' . e($returnUrl) . '"><button name="action" value="all_read" class="btn btn-ghost">' . icon('check', 16) . ' Mark all read</button></form>' : '');
?>

<?php if (!$view): ?>
  <p class="empty card">Nothing here yet. Contact-page messages, footer feedback and session reviews all land in this list.</p>
<?php endif; ?>

<div class="messages">
<?php foreach ($view as $i): ?>
  <?php $isUnread = $i['kind'] !== 'review' && !$i['is_read']; ?>
  <article class="card message <?= $isUnread ? 'is-unread' : '' ?>">
    <header>
      <div class="fb-meta">
        <span class="badge <?= $i['for'] === 'store' ? 'badge-store' : 'badge-therapist' ?>"><?= $i['for'] === 'store' ? 'Store' : 'Therapist' ?></span>
        <span class="badge badge-source"><?= e($i['source']) ?></span>
        <strong><?= e($i['name']) ?></strong>
        <?php if ($i['email']): ?><span class="sub"><a href="mailto:<?= e($i['email']) ?>"><?= e($i['email']) ?></a><?= $i['phone'] ? ' · ' . e($i['phone']) : '' ?></span>
        <?php elseif ($i['phone']): ?><span class="sub"><?= e($i['phone']) ?></span><?php endif; ?>
        <?php if ($i['rating'] !== null): ?><span class="sub"><?= stars((float)$i['rating']) ?> <?= (int)$i['rating'] ?>/5</span><?php endif; ?>
        <?php if ($i['therapist']): ?><span class="sub">· <?= e($i['therapist']) ?><?= $i['service'] ? ' — ' . e($i['service']) : '' ?></span><?php endif; ?>
      </div>
      <time class="sub" datetime="<?= e($i['created_at']) ?>"><?= e(date('M j, Y g:i A', strtotime($i['created_at']))) ?></time>
    </header>
    <p><?= $i['text'] !== '' ? nl2br(e($i['text'])) : '<span class="sub">(no message — rating only)</span>' ?></p>
    <form method="POST" class="message-actions">
      <?= csrf_field() ?><input type="hidden" name="return" value="<?= e($returnUrl) ?>">
      <?php if ($i['kind'] === 'message'): ?>
        <input type="hidden" name="message_id" value="<?= $i['id'] ?>">
      <?php elseif ($i['kind'] === 'feedback'): ?>
        <input type="hidden" name="feedback_id" value="<?= $i['id'] ?>">
      <?php else: ?>
        <input type="hidden" name="review_id" value="<?= $i['id'] ?>">
      <?php endif; ?>

      <?php if ($i['email']): ?>
        <a href="mailto:<?= e($i['email']) ?>?subject=<?= rawurlencode('Re: your ' . ($i['for'] === 'store' ? 'message' : 'feedback') . ' to Kiro Massage') ?>" class="btn btn-primary btn-sm"><?= icon('mail', 14) ?> Reply by email</a>
      <?php endif; ?>

      <?php if ($i['kind'] === 'review'): ?>
        <span class="badge <?= $i['is_visible'] ? 'badge-confirmed' : 'badge-no_show' ?>"><?= $i['is_visible'] ? 'Visible on site' : 'Hidden' ?></span>
        <?php if (is_owner()): ?>
          <button name="action" value="<?= $i['is_visible'] ? 'hide' : 'show' ?>" class="btn btn-ghost btn-sm"><?= $i['is_visible'] ? 'Hide' : 'Show' ?></button>
        <?php endif; ?>
      <?php else: ?>
        <button name="action" value="<?= $i['is_read'] ? 'unread' : 'read' ?>" class="btn btn-ghost btn-sm"><?= $i['is_read'] ? 'Mark unread' : 'Mark read' ?></button>
      <?php endif; ?>

      <?php if ($i['kind'] !== 'review' || is_owner()): ?>
        <button name="action" value="delete" class="btn btn-ghost btn-sm" onclick="return confirm('Delete this entry?')">Delete</button>
      <?php endif; ?>
    </form>
  </article>
<?php endforeach; ?>
</div>
<?php admin_footer(); ?>
