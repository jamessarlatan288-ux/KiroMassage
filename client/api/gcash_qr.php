<?php
/**
 * GET api/gcash_qr.php[?amt=450.00][&download=1]
 * → an SVG QR code that opens the generated GCash payment slip on a phone.
 *
 * The QR is drawn locally by shared/qr.php (no external QR service, no paid
 * API). It is an ordinary QR code: a phone camera reads the link and opens
 * the slip page. It does NOT move money and is not an official GCash code.
 */
require_once __DIR__ . '/../../shared/functions.php';

if (!gcash_enabled() || !gcash_sim_enabled()) { http_response_code(404); exit; }

$amount = isset($_GET['amt']) ? max(0.0, (float) $_GET['amt']) : 0.0;

try {
    $svg = qr_svg(gcash_slip_url($amount), 8, 4);
} catch (Throwable $ex) {
    http_response_code(500);
    exit;
}

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: no-store');
if (isset($_GET['download'])) {
    header('Content-Disposition: attachment; filename="kiro-gcash-qr.svg"');
}
echo $svg;
