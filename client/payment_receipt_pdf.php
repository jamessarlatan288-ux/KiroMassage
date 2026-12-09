<?php
require __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store, max-age=0');

$booking = find_booking(trim($_GET['id'] ?? ''));
if (!$booking || !booking_verified($booking) || empty($booking['payment_submission_id'])) {
    http_response_code(404);
    exit('Payment submission receipt not found.');
}

function receipt_pdf_ascii(string $value): string {
    $value = str_replace(['₱', '—', '–', '’', '“', '”'], ['PHP ', '-', '-', "'", '"', '"'], $value);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($converted !== false) $value = $converted;
    }
    return preg_replace('/[^\x20-\x7E]/', '', $value);
}
function receipt_pdf_escape(string $value): string {
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], receipt_pdf_ascii($value));
}

$ref = booking_payment_reference($booking) ?: 'Not read from receipt';
$submitted = !empty($booking['payment_submitted_at'])
    ? date('M j, Y g:i A', strtotime($booking['payment_submitted_at']))
    : 'Unavailable';
// Always read the CURRENT GCash account from admin settings.
$gcashAccountName   = trim((string) get_rule('gcash_name', '')) ?: BUSINESS_NAME;
$gcashAccountNumber = trim((string) get_rule('gcash_number', ''));
$paidTo = $gcashAccountName . ($gcashAccountNumber ? ' — ' . $gcashAccountNumber : '');
$rows = [
    ['Booking ID', $booking['booking_id']],
    ['Customer', $booking['client_name']],
    ['Massage service', $booking['service_name']],
    ['Booking date and time', fmt_date($booking['booking_date'], 'l, F j, Y') . ' at ' . fmt_time($booking['start_time'])],
    ['Payment amount', 'PHP ' . number_format((float)($booking['amount'] ?? $booking['price']), 2)],
    ['Paid to (GCash account)', $paidTo],
    ['GCash reference number', $ref],
    ['Submission date', $submitted],
    ['Verification status', payment_submission_status_label((string)$booking['payment_status'])],
    ['Payment submission ID', $booking['payment_submission_id']],
];

$content = "0.04 0.34 0.88 rg 0 690 612 102 re f\n";
$draw = static function (float $x, float $y, int $size, string $text, string $color = '0.12 0.17 0.25') use (&$content): void {
    $content .= "BT /F1 {$size} Tf {$color} rg 1 0 0 1 {$x} {$y} Tm (" . receipt_pdf_escape($text) . ") Tj ET\n";
};
$draw(48, 752, 18, BUSINESS_NAME, '1 1 1');
$draw(48, 720, 15, 'PAYMENT SUBMISSION RECEIPT', '1 1 1');
$draw(48, 672, 9, 'Kiro receipt for website submission only. Not an official GCash receipt.', '0.25 0.32 0.42');

$y = 638;
foreach ($rows as [$label, $value]) {
    $wrapped = explode("\n", wordwrap(receipt_pdf_ascii((string)$value), 76, "\n", true));
    $draw(48, $y, 9, strtoupper((string)$label), '0.04 0.34 0.78');
    $y -= 17;
    foreach ($wrapped as $line) {
        $draw(48, $y, 12, $line);
        $y -= 15;
    }
    $content .= "0.86 G 48 " . ($y + 3) . " m 564 " . ($y + 3) . " l S\n";
    $y -= 16;
}

$disclaimer = 'This receipt confirms that payment details were submitted to Kiro Massage. It does not confirm that funds were received. Staff must verify the payment independently.';
$disclaimerLines = explode("\n", wordwrap($disclaimer, 84, "\n", true));
$draw(48, max(95, $y - 4), 9, 'IMPORTANT', '0.04 0.34 0.78');
$discY = max(78, $y - 20);
foreach ($disclaimerLines as $line) {
    $draw(48, $discY, 9, $line, '0.25 0.32 0.42');
    $discY -= 13;
}

$stream = $content;
$objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream",
];
$pdf = "%PDF-1.4\n";
$offsets = [0];
foreach ($objects as $index => $object) {
    $offsets[] = strlen($pdf);
    $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
}
$xref = strlen($pdf);
$pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
for ($i = 1; $i < count($offsets); $i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
$pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

$filenameId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$booking['booking_id']);
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="kiro-payment-submission-' . $filenameId . '.pdf"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
exit;
