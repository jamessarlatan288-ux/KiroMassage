<?php
/**
 * POST api/ocr_receipt.php  (multipart: gcash_proof=<screenshot>, optional booking_id)
 * → JSON: {ok, ref, amount, date, date_raw, recipient, confidence, checks[]}
 *
 * Runs local Tesseract over the uploaded GCash screenshot and returns what it
 * read, so the client sees the details before submitting.
 *
 * OCR only READS the receipt — it is never proof that money was received and
 * it never approves anything. Staff still confirm every payment by hand.
 */
require __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST requests only.'], 405);
csrf_check();

if (!ocr_enabled()) json_out(['error' => 'Receipt reading is switched off on this site.'], 503);

$file = $_FILES['gcash_proof'] ?? null;
if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    json_out(['error' => 'No screenshot uploaded.'], 400);
}
if ($file['error'] !== UPLOAD_ERR_OK) json_out(['error' => 'The upload failed. Try a smaller image (max 5 MB).'], 400);
if ($file['size'] > 5 * 1024 * 1024) json_out(['error' => 'That image is over 5 MB.'], 400);

$info  = @getimagesize($file['tmp_name']);
$types = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
if (!$info || !in_array($info[2], $types, true)) {
    json_out(['error' => 'Please upload a JPG, PNG or WEBP image.'], 422);
}

// Move to a temp file Tesseract can read, then clean it up.
$ext = match ($info[2]) { IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', default => 'webp' };
$tmp = tempnam(sys_get_temp_dir(), 'kiro_up_');
$img = $tmp . '.' . $ext;
if (!$tmp || !move_uploaded_file($file['tmp_name'], $img)) {
    json_out(['error' => 'Could not read the uploaded image.'], 500);
}
@unlink($tmp);

$ocr = ocr_read_image($img);
@unlink($img);

// If a booking was given and the visitor owns it, add the comparison checks.
$checks = [];
$bookingId = $_POST['booking_id'] ?? '';
if ($bookingId !== '' && ($b = find_booking($bookingId)) && booking_verified($b)) {
    $checks = ocr_compare($ocr, $b);
}

json_out([
    'ok'         => (bool) $ocr['ok'],
    'ref'        => $ocr['ref'],
    'amount'     => $ocr['amount'],
    'date'       => $ocr['date'],
    'date_raw'   => $ocr['date_raw'],
    'time'       => $ocr['time'],
    'recipient'  => $ocr['recipient'],
    'confidence' => (int) $ocr['confidence'],
    'text'       => mb_substr((string) $ocr['text'], 0, 4000),
    'error'      => $ocr['error'],
    'checks'     => array_map(fn($c) => [
        'label' => $c['label'], 'status' => $c['status'], 'expected' => $c['expected'], 'found' => $c['found'],
    ], $checks),
]);
