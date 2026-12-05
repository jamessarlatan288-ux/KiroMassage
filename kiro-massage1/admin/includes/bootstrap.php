<?php
/**
 * ADMIN PANEL bootstrap — every page in /admin starts with:
 *     require __DIR__ . '/includes/bootstrap.php';
 *
 * Uses its own session cookie (KIRO_ADMIN), separate from the
 * client site's (KIRO_CLIENT). Being logged in as a client gives
 * no access here, and logging out here doesn't affect the client site.
 */
require_once __DIR__ . '/../../shared/functions.php';
require_once __DIR__ . '/layout.php';
start_app_session('KIRO_ADMIN');
ensure_schema();

function current_admin(): ?array {
    if (empty($_SESSION['admin_id'])) return null;
    return [
        'admin_id' => (int)$_SESSION['admin_id'],
        'username' => $_SESSION['admin_username'] ?? '',
        'role'     => $_SESSION['admin_role'] ?? 'staff',
    ];
}
function is_owner(): bool {
    return (current_admin()['role'] ?? '') === 'admin';
}

/** Every admin page except login.php calls this. */
function require_login(): array {
    $a = current_admin();
    if (!$a) redirect('login.php');
    return $a;
}

/** Pages that change prices, staff or rules are for the 'admin' role only. */
function require_owner(): array {
    $a = require_login();
    if ($a['role'] !== 'admin') {
        flash('Only an administrator can open that page.', 'error');
        redirect('dashboard.php');
    }
    return $a;
}

function unread_messages(): int {
    static $n = null;
    if ($n !== null) return $n;
    $contact  = (int)get_db()->query('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0')->fetchColumn();
    $feedback = (int)get_db()->query('SELECT COUNT(*) FROM feedback WHERE is_read = 0')->fetchColumn();
    return $n = $contact + $feedback;
}

function pending_payments(): int {
    static $n = null;
    return $n ??= (int)get_db()->query("SELECT COUNT(*) FROM bookings WHERE payment_status = 'pending'")->fetchColumn();
}
