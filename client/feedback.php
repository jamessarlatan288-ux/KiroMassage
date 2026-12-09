<?php
/**
 * Handles the feedback form in the site footer.
 *
 * A visitor can rate a therapist or the store (1–5 stars) and leave a message
 * without needing a booking or an account. Therapist feedback shows up in
 * Admin → Reviews; store feedback shows up in Admin → Messages.
 */
require __DIR__ . '/includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('index.php');
}
csrf_check();

/** Where to send the visitor back to — the page they submitted from. */
function feedback_back(): string {
    $back = (string)($_POST['return'] ?? '');
    $back = str_replace(["\r", "\n"], '', $back);
    // Only a local path (starts with a single "/") is allowed.
    return (strlen($back) > 1 && $back[0] === '/' && $back[1] !== '/') ? $back : 'index.php';
}

$target      = $_POST['target'] ?? '';
$name        = trim(mb_substr($_POST['name'] ?? '', 0, 150));
$email       = trim(mb_substr($_POST['email'] ?? '', 0, 150));
$message     = trim(mb_substr($_POST['message'] ?? '', 0, 2000));
$rating      = (int)($_POST['rating'] ?? 0);
$therapistId = (int)($_POST['therapist_id'] ?? 0);

$errors = [];
if (!in_array($target, ['therapist', 'store'], true))  $errors[] = 'Choose whether your feedback is about a therapist or the store.';
if ($name === '')                                       $errors[] = 'Add your name.';
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'That email address doesn’t look right.';
if ($rating < 1 || $rating > 5)                         $errors[] = 'Choose a star rating from 1 to 5.';
if ($target === 'therapist') {
    $stmt = get_db()->prepare('SELECT 1 FROM therapists WHERE therapist_id = ? AND is_active = 1');
    $stmt->execute([$therapistId]);
    if (!$stmt->fetchColumn()) $errors[] = 'Pick the therapist you’re leaving feedback for.';
}

if ($errors) {
    flash(implode(' ', $errors), 'error');
    redirect(feedback_back());
}

$me = current_client();
get_db()->prepare('INSERT INTO feedback (client_id, name, email, target, therapist_id, rating, message) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([
        $me['client_id'] ?? null,
        $name,
        $email ?: null,
        $target,
        $target === 'therapist' ? $therapistId : null,
        $rating,
        $message ?: null,
    ]);

flash($target === 'therapist'
    ? 'Thank you! Your feedback about your therapist has been sent to the team.'
    : 'Thank you! Your feedback about the store has been sent to the team.');
redirect(feedback_back());
