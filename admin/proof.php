<?php
/** Serves payment proof screenshots to logged-in staff only. */
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();

$id = $_GET['id'] ?? '';
$stmt = $pdo->prepare("SELECT payment_proof FROM bookings WHERE booking_id = ?");
$stmt->execute([$id]);
$proof = $stmt->fetchColumn();

if (!$proof) {
    header("HTTP/1.0 404 Not Found");
    exit('No proof found for this booking.');
}

$file = __DIR__ . '/../uploads/payments/' . $proof;
if (!is_file($file)) {
    header("HTTP/1.0 404 Not Found");
    exit('File missing on server.');
}

$info = getimagesize($file);
if (!$info) {
    header("HTTP/1.0 403 Forbidden");
    exit('Invalid image file.');
}

header('Content-Type: ' . $info['mime']);
header('Content-Length: ' . filesize($file));
readfile($file);
exit;
