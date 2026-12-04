<?php
/** Logs the CLIENT out. The admin panel has its own session and is not affected. */
require __DIR__ . '/includes/bootstrap.php';
$_SESSION = [];
$p = session_get_cookie_params();
setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
session_destroy();
start_app_session('KIRO_CLIENT');
flash('You’re logged out.', 'info');
redirect('index.php');
