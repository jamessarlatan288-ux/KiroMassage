<?php
/** This page was merged into feedback.php — redirect old bookmarks/links. */
require __DIR__ . '/includes/bootstrap.php';
require_login();

// Preserve a therapist filter if it came through from booking.php's old link.
$qs = [];
$t = (int)($_GET['t'] ?? 0);
if ($t) { $qs['for'] = 'therapist'; $qs['t'] = $t; }
redirect('feedback.php' . ($qs ? '?' . http_build_query($qs) : ''));
