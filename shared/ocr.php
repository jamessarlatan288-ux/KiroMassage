<?php
/**
 * ============================================================
 *  GCash receipt OCR — free and local (Tesseract 5)
 * ============================================================
 *  Reads the reference number, amount, date and recipient from a
 *  screenshot the client uploads, so staff don't have to type them.
 *
 *  IMPORTANT: OCR only READS what is printed on the image.
 *  A screenshot is NEVER proof that money was received — someone can
 *  photograph any receipt. Staff always confirm every payment by hand
 *  in Admin → Payments. Nothing here auto-approves anything.
 *
 *  If Tesseract isn't installed the site keeps working exactly as
 *  before, just without the automatic reading.
 * ============================================================
 */

/** Is the receipt reader switched on (Admin → Settings) and usable? */
function ocr_enabled(): bool {
    return get_rule('ocr_receipt_check', '1') === '1' && ocr_engine_available();
}

/**
 * Cheap "is a Tesseract binary configured?" check (no process spawned).
 * A bare name (no slash) is assumed to be on the system PATH.
 */
function ocr_engine_available(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $bin = trim((string) TESSERACT_PATH);
    if ($bin === '') return $ok = false;
    return $ok = strpbrk($bin, '/\\') !== false ? is_file($bin) : true;
}

/** Details for the Settings page: availability, path, version. */
function ocr_engine_info(): array {
    $info = ['available' => ocr_engine_available(), 'path' => (string) TESSERACT_PATH, 'version' => ''];
    if (!$info['available']) return $info;
    $res = ocr_run_process(ocr_bin() . ' --version', 8);
    if ($res) {
        $line = trim(strtok($res['out'] . "\n" . $res['err'], "\n"));
        $info['version'] = $line !== '' ? $line : '';
        $info['available'] = $res['code'] === 0;
    }
    return $info;
}

/** The Tesseract binary, shell-quoted. */
function ocr_bin(): string {
    return escapeshellarg((string) TESSERACT_PATH);
}

/**
 * Run a shell command, capturing stdout/stderr, with a timeout.
 * Returns ['code'=>int,'out'=>string,'err'=>string] or null when shell
 * execution is disabled by the host.
 */
function ocr_run_process(string $cmd, int $timeout = 20): ?array {
    if (!function_exists('proc_open')) return null;
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) return null;
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = ''; $err = ''; $start = microtime(true);
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) break;
        if (microtime(true) - $start > $timeout) { @proc_terminate($proc); $err .= ' [timed out]'; break; }
        usleep(40000);
    }
    $out .= (string) stream_get_contents($pipes[1]);
    $err .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'out' => $out, 'err' => $err];
}

/** Run Tesseract on one image file and return the raw text (or null). */
function ocr_run_tesseract(string $imagePath, ?string &$err = null): ?string {
    if (ocr_run_process('', 1) === null) { $err = 'Shell execution is disabled on this server.'; return null; }
    $base = tempnam(sys_get_temp_dir(), 'kiro_ocr_');
    if ($base === false) { $err = 'Could not create a temporary file.'; return null; }
    @unlink($base);
    $outBase = $base . '_o';
    $cmd = ocr_bin() . ' ' . escapeshellarg($imagePath) . ' ' . escapeshellarg($outBase)
         . ' -l ' . escapeshellarg(OCR_LANG) . ' --psm ' . (int) OCR_PSM . ' --oem 3';
    $res = ocr_run_process($cmd, (int) OCR_TIMEOUT);
    $text = null;
    if (is_file($outBase . '.txt')) { $text = (string) file_get_contents($outBase . '.txt'); @unlink($outBase . '.txt'); }
    @unlink($base);
    if ($res === null) { $err = 'Shell execution is disabled on this server.'; return null; }
    if ($text === null) { $err = trim($res['err']) ?: 'Tesseract did not return any text.'; return null; }
    return $text;
}

/**
 * Pull the receipt fields we care about out of the OCR text.
 * Written to be forgiving: GCash layouts change, so each field has a
 * labelled match and a looser fallback.
 */
function ocr_parse_gcash_receipt(string $text): array {
    $t    = str_replace(["\r\n", "\r", "\xC2\xA0", "\xE2\x80\xAF"], ["\n", "\n", ' ', ' '], $text);
    $lines = preg_split('/\n/', $t) ?: [];
    $flat  = trim(preg_replace('/[ \t]+/', ' ', $t));

    // --- Reference number (GCash uses 13 digits; accept 10–20) ---
    $ref = '';
    if (preg_match('/ref(?:erence)?\s*(?:no\.?|number|#|id)?\s*[:\-]?\s*((?:\d[\s\-]?){9,22})/i', $flat, $m)) {
        $ref = preg_replace('/\D/', '', $m[1]);
    }
    if ($ref === '' && preg_match('/\b((?:\d[ \-]?){12}\d)\b/', $flat, $m2)) {
        $ref = preg_replace('/\D/', '', $m2[1]);
    }
    if (strlen($ref) < 10 || strlen($ref) > 20) $ref = '';

    // --- Amount: ₱ / PHP / "Amount" then a number ---
    $amount = null;
    $cands  = [];
    if (preg_match_all('/(?:₱|php|peso)\s*([0-9][0-9,]*(?:\.\d{1,2})?)/i', $flat, $ma)) {
        foreach ($ma[1] as $v) { $n = (float) str_replace(',', '', $v); if ($n > 0) $cands[] = $n; }
    }
    if (preg_match('/amount[^\d]{0,15}([0-9][0-9,]*(?:\.\d{1,2})?)/i', $flat, $mb)) {
        $cands[] = (float) str_replace(',', '', $mb[1]);
    }
    if ($cands) $amount = max($cands);

    // --- Date ---
    $date = null; $dateRaw = '';
    $patterns = [
        '/\b(\d{4}-\d{1,2}-\d{1,2})\b/',
        '/\b(\d{1,2}\/\d{1,2}\/\d{2,4})\b/',
        '/\b((?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\.?\s+\d{1,2},?\s+\d{2,4})\b/i',
        '/\b(\d{1,2}\s+(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\.?,?\s+\d{2,4})\b/i',
    ];
    foreach ($patterns as $p) {
        if (preg_match($p, $flat, $md)) {
            $ts = strtotime($md[1]);
            if ($ts) { $date = date('Y-m-d', $ts); $dateRaw = trim($md[1]); break; }
        }
    }
    $time = '';
    if (preg_match('/\b((?:0?[1-9]|1[0-2]):[0-5]\d\s*[ap]\.?m\.?|(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?)\b/i', $flat, $mt)) {
        $timeTs = strtotime($mt[1]);
        if ($timeTs !== false) $time = date('g:i A', $timeTs);
    }

    // --- Recipient name (a labelled line, or the next non-empty line) ---
    $recipient = '';
    $labelRe   = '/^\s*(?:sent to|send to|to|recipient|receiver|pay to|paid to|you sent)\b\s*[:\-]?\s*(.*)$/i';
    $stopRe    = '/^(gcash|ref|reference|amount|date|php|peso|total|fee|status|completed|successful|sent|send|to|paid)\b/i';
    foreach ($lines as $i => $line) {
        $line = trim($line);
        if ($line === '' || !preg_match($labelRe, $line, $mr)) continue;
        $cand = trim(preg_replace('/(?:\d|[*•·]|\s){5,}$/', '', trim($mr[1])));
        $cand = trim(preg_replace('/\s{2,}/', ' ', $cand));
        if ($cand !== '' && preg_match('/[A-Za-z]{2,}/', $cand)) { $recipient = $cand; break; }
        // Nothing on the label line — the name is usually the next non-empty line.
        for ($j = $i + 1; $j <= $i + 3 && $j < count($lines); $j++) {
            $nxt = trim($lines[$j]);
            if ($nxt === '') continue;
            if (preg_match('/^[A-Za-z][A-Za-z .\'\-]{2,}$/', $nxt) && !preg_match($stopRe, $nxt)) $recipient = $nxt;
            break;
        }
        if ($recipient !== '') break;
    }

    $found      = ($ref !== '' ? 1 : 0) + ($amount !== null ? 1 : 0) + ($date !== null ? 1 : 0) + ($recipient !== '' ? 1 : 0);
    $confidence = (int) round($found / 4 * 100);

    return [
        'ref'        => $ref,
        'amount'     => $amount,
        'date'       => $date,
        'date_raw'   => $dateRaw,
        'time'       => $time,
        'recipient'  => $recipient,
        'confidence' => $confidence,
    ];
}

/** Read one receipt image. Always returns an array — never throws. */
function ocr_read_image(string $imagePath): array {
    $out = ['ok' => false, 'engine' => 'tesseract', 'text' => '', 'ref' => '', 'amount' => null,
            'date' => null, 'date_raw' => '', 'time' => '', 'recipient' => '', 'confidence' => 0, 'error' => null];
    if (!is_file($imagePath)) { $out['error'] = 'Image not found.'; return $out; }
    if (!ocr_engine_available()) { $out['error'] = 'Tesseract is not installed on this server.'; return $out; }
    $err  = null;
    $text = ocr_run_tesseract($imagePath, $err);
    if ($text === null) { $out['error'] = $err ?: 'The receipt could not be read.'; return $out; }
    $out['ok']   = true;
    $out['text'] = trim($text);
    return array_merge($out, ocr_parse_gcash_receipt($text));
}

/** ok = read at least 3 fields, partial = 1–2, failed = none. */
function ocr_status_for(array $ocr): string {
    if (empty($ocr['ok'])) return 'failed';
    $n = ($ocr['ref'] !== '' ? 1 : 0) + ($ocr['amount'] !== null ? 1 : 0)
       + ($ocr['date'] !== null ? 1 : 0) + ($ocr['recipient'] !== '' ? 1 : 0);
    return $n >= 3 ? 'ok' : ($n >= 1 ? 'partial' : 'failed');
}

/** Persist one OCR reading onto a booking (adds columns via ensure_schema). */
function ocr_store_result(string $bookingId, array $ocr): void {
    get_db()->prepare("UPDATE bookings SET ocr_status = ?, ocr_ref = ?, ocr_amount = ?, ocr_date = ?, ocr_time = ?,
                       ocr_recipient = ?, ocr_confidence = ?, ocr_text = ?, ocr_checked_at = NOW()
                       WHERE booking_id = ?")
        ->execute([
            ocr_status_for($ocr),
            $ocr['ref'] ?: null,
            $ocr['amount'] !== null ? $ocr['amount'] : null,
            ($ocr['date'] ?: ($ocr['date_raw'] ?? '')) ?: null,
            $ocr['time'] ?: null,
            $ocr['recipient'] ?: null,
            (int) $ocr['confidence'],
            mb_substr((string) $ocr['text'], 0, 20000),
            $bookingId,
        ]);
}

/** Rebuild an OCR array from the columns saved on a booking row. */
function ocr_from_booking(array $b): ?array {
    $status = (string) ($b['ocr_status'] ?? '');
    if ($status === '' || $status === 'skipped') return null;
    return [
        'ok'         => $status !== 'failed',
        'status'     => $status,
        'ref'        => (string) ($b['ocr_ref'] ?? ''),
        'amount'     => isset($b['ocr_amount']) && $b['ocr_amount'] !== null ? (float) $b['ocr_amount'] : null,
        'date'       => $b['ocr_date'] ?? null,
        'time'       => (string) ($b['ocr_time'] ?? ''),
        'recipient'  => (string) ($b['ocr_recipient'] ?? ''),
        'confidence' => (int) ($b['ocr_confidence'] ?? 0),
        'text'       => (string) ($b['ocr_text'] ?? ''),
    ];
}

function ocr_money($n): string {
    return $n === null ? '' : '₱' . number_format((float) $n, 2);
}

/** Was this reference number already used by a different booking? */
function ocr_ref_used_elsewhere(string $ref, string $bookingId): ?string {
    if ($ref === '') return null;
    $st = get_db()->prepare('SELECT booking_id FROM bookings WHERE (payment_ref = ? OR ocr_ref = ?) AND booking_id <> ? LIMIT 1');
    $st->execute([$ref, $ref, $bookingId]);
    return $st->fetchColumn() ?: null;
}

/**
 * Compare what OCR read with what the booking says. Returns a list of
 * checks. Nothing here approves or blocks a payment — it only helps staff
 * (and the client) see whether the screenshot lines up.
 */
function ocr_compare(array $ocr, array $booking): array {
    $checks   = [];
    $expected = (float) ($booking['amount'] ?? $booking['price'] ?? 0);

    // Amount
    if ($ocr['amount'] === null) {
        $checks[] = ['key' => 'amount', 'label' => 'Amount', 'status' => 'unknown', 'expected' => ocr_money($expected), 'found' => 'not read'];
    } else {
        $checks[] = ['key' => 'amount', 'label' => 'Amount',
            'status'   => abs((float) $ocr['amount'] - $expected) < 0.01 ? 'match' : 'mismatch',
            'expected' => ocr_money($expected), 'found' => ocr_money($ocr['amount'])];
    }

    // Reference number vs what the client typed
    $entered = clean_gcash_ref((string) ($booking['payment_ref'] ?? ''));
    if ($ocr['ref'] === '') {
        $checks[] = ['key' => 'ref', 'label' => 'Reference No.', 'status' => 'unknown', 'expected' => $entered ?: '—', 'found' => 'not read'];
    } elseif ($entered === '') {
        $checks[] = ['key' => 'ref', 'label' => 'Reference No.', 'status' => 'unknown', 'expected' => 'not typed', 'found' => $ocr['ref']];
    } else {
        $checks[] = ['key' => 'ref', 'label' => 'Reference No.',
            'status' => $ocr['ref'] === $entered ? 'match' : 'mismatch', 'expected' => $entered, 'found' => $ocr['ref']];
    }

    // Date vs when the booking was made (receipts are usually sent the same day)
    $booked = strtotime((string) ($booking['created_at'] ?? 'now'));
    if ($ocr['date'] !== null && $booked) {
        $days = abs((strtotime($ocr['date']) - $booked) / 86400);
        $checks[] = ['key' => 'date', 'label' => 'Date', 'status' => $days <= 3 ? 'match' : 'mismatch',
            'expected' => date('M j, Y', $booked), 'found' => date('M j, Y', strtotime($ocr['date']))];
    } else {
        $checks[] = ['key' => 'date', 'label' => 'Date', 'status' => 'unknown',
            'expected' => $booked ? date('M j, Y', $booked) : '—', 'found' => 'not read'];
    }
    $checks[] = ['key' => 'time', 'label' => 'Transaction time', 'status' => 'unknown',
        'expected' => '—', 'found' => $ocr['time'] !== '' ? $ocr['time'] : 'not read'];

    // Recipient vs the GCash account name the client was told to pay
    $acctName = (string) get_rule('gcash_name', '');
    if ($ocr['recipient'] === '') {
        $checks[] = ['key' => 'recipient', 'label' => 'Recipient', 'status' => 'unknown', 'expected' => $acctName ?: '—', 'found' => 'not read'];
    } else {
        $checks[] = ['key' => 'recipient', 'label' => 'Recipient',
            'status' => ocr_names_look_alike($ocr['recipient'], $acctName) ? 'match' : 'unknown',
            'expected' => $acctName ?: '—', 'found' => $ocr['recipient']];
    }

    return $checks;
}

/** Loose name match: shares a whole word (ignores case and punctuation). */
function ocr_names_look_alike(string $a, string $b): bool {
    if ($a === '' || $b === '') return false;
    $words = function (string $s): array {
        $s = preg_replace('/[^a-z0-9 ]/i', ' ', strtolower($s));
        return array_values(array_filter(preg_split('/\s+/', (string) $s), fn($w) => strlen($w) >= 3));
    };
    return (bool) array_intersect($words($a), $words($b));
}

/* ============================================================
 *  Automatic check — reads the saved OCR result and gives staff a
 *  plain verdict. It reads the screenshot only; it NEVER approves a
 *  payment. A human still clicks Approve in Admin → Payments.
 * ============================================================ */
/**
 * @return array{verdict:string,headline:string,reasons:string[],checks:array}
 *         verdict = 'match' (everything lines up) | 'review' (something to look at) | 'none' (nothing to read)
 */
function ocr_auto_check(array $booking): array {
    $ocr = ocr_from_booking($booking);
    if (!$ocr) {
        return ['verdict' => 'none', 'headline' => 'No receipt to check',
                'reasons' => ['The client didn’t upload a screenshot, so there’s nothing to read automatically. Check the GCash app yourself.'],
                'checks' => []];
    }
    if ($ocr['status'] === 'failed') {
        return ['verdict' => 'review', 'headline' => 'Receipt attached but not readable',
                'reasons' => ['Tesseract couldn’t read any details from the screenshot. Open the image and check it yourself.'],
                'checks' => []];
    }

    // 0. A slip this website generated is not a GCash receipt at all.
    if (preg_match('/simulated|not an official gcash|test receipt/i', (string) ($ocr['text'] ?? ''))) {
        return ['verdict' => 'review', 'headline' => 'This looks like a generated test slip',
                'reasons' => ['The image is one of the slips this website generates for testing, not an official GCash receipt. It is not evidence that money was received — check the payment in the GCash app before approving.'],
                'checks' => ocr_compare($ocr, $booking)];
    }

    $expected = (float) ($booking['amount'] ?? $booking['price'] ?? 0);
    $reasons  = [];

    // 1. Duplicate reference numbers always deserve a look.
    $entered = clean_gcash_ref((string) ($booking['payment_ref'] ?? ''));
    $candidateRef = $ocr['ref'] ?: $entered;
    $dup = $candidateRef !== '' ? ocr_ref_used_elsewhere($candidateRef, (string) $booking['booking_id']) : null;
    if ($dup) $reasons[] = 'Reference ' . $candidateRef . ' is already on booking ' . $dup . '.';
    if ($ocr['ref'] === '') $reasons[] = 'The receipt reference number could not be read; compare it manually.';

    // 2. The amount is the one detail that must line up.
    if ($ocr['amount'] === null) {
        $reasons[] = 'The amount could not be read from the receipt.';
    } elseif (abs((float) $ocr['amount'] - $expected) >= 0.01) {
        $reasons[] = 'The receipt shows ' . ocr_money($ocr['amount']) . ' but the booking is ' . ocr_money($expected) . '.';
    }
    if ($ocr['date'] === null) $reasons[] = 'The transaction date could not be read; check the receipt manually.';
    if ($ocr['recipient'] === '') $reasons[] = 'The recipient name could not be read; check the recipient in GCash.';

    // 3. A typed reference must match what the receipt says.
    if ($entered !== '' && $ocr['ref'] !== '' && $entered !== $ocr['ref']) {
        $reasons[] = 'Reference differs — the client typed ' . $entered . ' but the receipt shows ' . $ocr['ref'] . '.';
    }

    // 4. The receipt should have been sent to the GCash account name.
    $acctName = (string) get_rule('gcash_name', '');
    if ($ocr['recipient'] !== '' && $acctName !== '' && !ocr_names_look_alike($ocr['recipient'], $acctName)) {
        $reasons[] = 'The receipt was sent to “' . $ocr['recipient'] . '”, not “' . $acctName . '”.';
    }

    if ($reasons) {
        return ['verdict' => 'review', 'headline' => 'Needs your review', 'reasons' => $reasons, 'checks' => ocr_compare($ocr, $booking)];
    }
    return ['verdict' => 'match', 'headline' => 'All checked details match the booking', 'reasons' => [], 'checks' => ocr_compare($ocr, $booking)];
}

/* ============================================================
 *  Strict receipt validation
 *  ------------------------------------------------------------------
 *  These helpers decide whether an uploaded image is actually a GCash
 *  transaction receipt, and whether it may be approved. They only read
 *  the screenshot — they never prove that money was received.
 *
 *  When Tesseract is unavailable (for example on the live InfinityFree
 *  host, where shell execution is disabled) OCR cannot run at all. In
 *  that case a submission is treated as MANUAL REVIEW so the admin can
 *  still verify and approve it by hand — the workflow is never locked.
 * ============================================================ */

/**
 * Does the OCR text contain wording you only see on a payment receipt?
 * Used to reject selfies, chat screenshots and random pictures.
 */
function ocr_looks_like_receipt(string $text): bool {
    if (trim($text) === '') return false;
    return (bool) preg_match(
        '/(gcash|g-cash|express\s+send|send\s+money|sent\s+money|reference\s*(no|number|#)?|ref\.?\s*(no|#)|'
        . 'amount\s+sent|total\s+amount|you\s+sent|sent\s+to|pay\s+to|paid\s+to|recipient|'
        . 'mpin|transaction\s+(no|id|ref|date)|successful|completed|receipt)/i',
        $text
    );
}

/**
 * Should this upload be rejected before the payment is recorded?
 * Returns the message to show the client, or null to accept it.
 * Only called when OCR actually ran (receipt reading is switched on).
 */
function ocr_reject_reason(array $ocr): ?string {
    $text = (string)($ocr['text'] ?? '');
    $amount = $ocr['amount'] ?? null;
    $ref = (string)($ocr['ref'] ?? '');

    // Not a payment receipt at all (selfie, scenery, chat, random image).
    if (!ocr_looks_like_receipt($text)) {
        return 'Invalid Receipt Image! Please upload a clear screenshot or image of your GCash transaction receipt showing the payment amount and reference number.';
    }
    // Receipt-looking, but the amount and/or reference could not be read.
    if ($amount === null || $ref === '') {
        return 'We could not read the payment amount and reference number from that image. Please upload a clearer screenshot or image of your GCash transaction receipt.';
    }
    return null;
}

/** Human label for the OCR reading quality. */
function ocr_recognition_label(?array $ocr): string {
    if (!$ocr) return 'Not read automatically';
    return ['ok' => 'Read clearly', 'partial' => 'Partly read', 'failed' => 'Could not be read'][$ocr['status'] ?? 'failed'] ?? 'Read';
}

/** MATCHED / MISMATCH / not read — the amount comparison result. */
function ocr_amount_comparison(array $gate): string {
    if ($gate['submitted'] === null) return 'Not read from the receipt';
    return abs((float)$gate['submitted'] - (float)$gate['expected']) < 0.01 ? 'MATCHED' : 'MISMATCH';
}

/**
 * The single source of truth for whether a pending GCash payment may be
 * approved. Built entirely from what is already saved on the booking
 * (payment_proof + ocr_* columns), so the admin view and the server-side
 * approval check always agree.
 *
 * @return array{status:string,block:bool,label:string,message:string,expected:float,submitted:?float,reference:string,ocr:?array}
 *         status = none | invalid | duplicate | mismatch | review | valid
 */
function ocr_receipt_gate(array $booking): array {
    $expected = (float)($booking['amount'] ?? $booking['price'] ?? 0);
    $make = static fn(string $status, bool $block, string $label, string $message, $submitted, string $reference, ?array $ocr): array
        => compact('status', 'block', 'label', 'message', 'submitted', 'reference', 'ocr') + ['expected' => $expected];

    // No screenshot at all.
    if (trim((string)($booking['payment_proof'] ?? '')) === '') {
        return $make('none', true, 'NO RECEIPT SUBMITTED',
            'No receipt image was uploaded. Ask the client to send their GCash receipt before approving.', null, '', null);
    }

    $ocr = ocr_from_booking($booking);
    $entered = clean_gcash_ref((string)($booking['payment_ref'] ?? ''));

    // Receipt reading is not available / never ran (e.g. no Tesseract on host).
    if (!$ocr) {
        return $make('review', false, 'MANUAL REVIEW',
            'Automatic receipt reading is not available for this submission. Open the image and confirm the payment in GCash before approving.',
            null, $entered, null);
    }

    $reference = $ocr['ref'] !== '' ? $ocr['ref'] : $entered;

    // Unreadable image.
    if ($ocr['status'] === 'failed' || trim((string)($ocr['text'] ?? '')) === '') {
        return $make('invalid', true, 'INVALID RECEIPT',
            'The uploaded image could not be read as a GCash receipt. Ask the client to upload a clear screenshot of their GCash transaction receipt.',
            $ocr['amount'], $reference, $ocr);
    }

    // Duplicate reference number (entered or read from the receipt).
    $dup = $reference !== '' ? ocr_ref_used_elsewhere($reference, (string)$booking['booking_id']) : null;
    if ($dup) {
        return $make('duplicate', true, 'DUPLICATE REFERENCE',
            'Reference ' . $reference . ' is already recorded on booking ' . $dup . '. A duplicate reference cannot be approved as a new payment.',
            $ocr['amount'], $reference, $ocr);
    }

    // Not a recognisable GCash receipt.
    if (!ocr_looks_like_receipt((string)($ocr['text'] ?? ''))) {
        return $make('invalid', true, 'INVALID RECEIPT',
            'The uploaded image does not look like a GCash transaction receipt. Ask the client to upload a clear screenshot showing the payment amount and reference number.',
            $ocr['amount'], $reference, $ocr);
    }

    // Required details missing.
    if ($ocr['amount'] === null) {
        return $make('invalid', true, 'INVALID RECEIPT',
            'The payment amount could not be read from the receipt. Ask the client for a clearer image that shows the amount.',
            null, $reference, $ocr);
    }
    if ($reference === '') {
        return $make('invalid', true, 'INVALID RECEIPT',
            'The GCash reference number could not be read from the receipt. Ask the client for a clearer image that shows the reference number.',
            $ocr['amount'], '', $ocr);
    }

    // Amount must line up with the booking.
    if (abs((float)$ocr['amount'] - $expected) >= 0.01) {
        return $make('mismatch', true, 'AMOUNT MISMATCH',
            'The receipt shows ' . ocr_money($ocr['amount']) . ' but the booking is ' . ocr_money($expected) . '. Approval is blocked until this is resolved.',
            $ocr['amount'], $reference, $ocr);
    }

    // Readable and matching — but flag anything a human should still double-check.
    $warn = [];
    if ($entered !== '' && $ocr['ref'] !== '' && $entered !== $ocr['ref']) {
        $warn[] = 'the reference typed by the client (' . $entered . ') differs from the receipt (' . $ocr['ref'] . ')';
    }
    $acctName = (string) get_rule('gcash_name', '');
    if ($ocr['recipient'] !== '' && $acctName !== '' && !ocr_names_look_alike($ocr['recipient'], $acctName)) {
        $warn[] = 'the recipient on the receipt (“' . $ocr['recipient'] . '”) does not match “' . $acctName . '”';
    }
    if (preg_match('/simulated|not an official gcash|test receipt/i', (string)($ocr['text'] ?? ''))) {
        $warn[] = 'the image looks like a test slip generated by this website, not an official GCash receipt';
    }
    if ($warn) {
        return $make('review', false, 'MANUAL REVIEW',
            'The receipt is readable and the amount matches, but please check: ' . implode('; ', $warn) . '. Confirm in GCash before approving.',
            $ocr['amount'], $reference, $ocr);
    }

    return $make('valid', false, 'VALID RECEIPT',
        'Receipt recognised, amount matches the booking and the reference number was read. OCR is not proof of payment — confirm the transaction in GCash before approving.',
        $ocr['amount'], $reference, $ocr);
}

/** The admin "Receipt validation" panel — status, amount comparison, OCR result. */
function ocr_gate_box(array $booking): string {
    $gate = ocr_receipt_gate($booking);
    $tone = ['valid' => 'ok', 'review' => 'partial', 'none' => 'none'][$gate['status']] ?? 'failed';
    $cmp  = ocr_amount_comparison($gate);
    $ocrLabel = ocr_recognition_label($gate['ocr']);
    ob_start(); ?>
    <div class="ocr-gate og-<?= e($tone) ?>">
      <div class="ocr-gate-head">
        <span class="ocr-gate-tag"><?= e($gate['label']) ?></span>
        <?php if ($gate['block']): ?><span class="ocr-gate-lock"><?= icon('shield', 15) ?> Approval blocked</span><?php endif; ?>
      </div>
      <p class="ocr-gate-msg"><?= e($gate['message']) ?></p>
      <dl class="ocr-gate-meta">
        <div><dt>Amount comparison</dt><dd class="<?= $cmp === 'MISMATCH' ? 'is-bad' : ($cmp === 'MATCHED' ? 'is-good' : '') ?>"><?= e($cmp) ?></dd></div>
        <div><dt>OCR recognition</dt><dd><?= e($ocrLabel) ?></dd></div>
      </dl>
    </div>
    <?php return ob_get_clean();
}

/* ============================================================
 *  Display — a small "what we read from the receipt" panel.
 *  $audience = 'client' (plain) or 'admin' (with all the checks).
 * ============================================================ */
function ocr_readout(array $booking, string $audience = 'client'): string {
    $ocr = ocr_from_booking($booking);
    if (!$ocr) return '';
    $checks = ocr_compare($ocr, $booking);

    $reference = $ocr['ref'] ?: clean_gcash_ref((string)($booking['payment_ref'] ?? ''));
    $dup = $reference !== '' ? ocr_ref_used_elsewhere($reference, (string) $booking['booking_id']) : null;

    ob_start(); ?>
    <?= ocr_style() ?>
    <div class="ocr-box ocr-<?= e($ocr['status']) ?>">
      <div class="ocr-head">
        <?= icon('search', 18) ?>
        <strong><?= $audience === 'admin' ? 'What OCR read from the receipt' : 'What we read from your receipt' ?></strong>
        <span class="ocr-badge"><?= e(['ok' => 'Read clearly', 'partial' => 'Partly read', 'failed' => 'Not readable'][$ocr['status']] ?? 'Read') ?></span>
      </div>
      <ul class="ocr-list">
        <?php foreach ($checks as $c): ?>
          <li class="ocr-line">
            <span class="ocr-k"><?= e($c['label']) ?></span>
            <span class="ocr-v"><?= e($c['found']) ?></span>
            <?php if ($c['status'] !== 'unknown'): ?><em class="ocr-tag ocr-<?= e($c['status']) ?>"><?= $c['status'] === 'match' ? 'matches booking' : 'differs' ?></em><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($dup): ?>
        <p class="ocr-warn"><?= icon('shield', 15) ?> This reference number is already on booking <strong><?= e($dup) ?></strong>. Check before approving.</p>
      <?php endif; ?>
      <p class="ocr-note"><?= icon('shield', 15) ?> OCR only reads the screenshot — it is <strong>not</strong> proof that money was received. Staff confirm every payment by hand.</p>
      <?php if ($audience === 'admin' && $ocr['text'] !== ''): ?>
        <details class="ocr-raw"><summary>Raw text Tesseract read</summary><pre><?= e($ocr['text']) ?></pre></details>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

/** The OCR panel styles, printed once per page. */
function ocr_style(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<style>
.ocr-box{margin-top:14px;border:1px solid var(--line,#e3e0d8);border-radius:10px;padding:14px 16px;background:#fbfbf8}
.ocr-head{display:flex;align-items:center;gap:8px;margin-bottom:10px;flex-wrap:wrap}
.ocr-head .icon{color:var(--muted,#8a867c)}
.ocr-badge{margin-left:auto;font-size:.74rem;font-weight:600;padding:2px 9px;border-radius:999px;background:#ececea;color:#5a5a55}
.ocr-ok .ocr-badge{background:#dfe9d2;color:#3f5a25}
.ocr-partial .ocr-badge{background:#f6e6c6;color:#7a5520}
.ocr-failed .ocr-badge{background:#f2d6cd;color:#7d2e1f}
.ocr-list{list-style:none;margin:0;padding:0;display:grid;gap:2px}
.ocr-line{display:grid;grid-template-columns:110px 1fr auto;gap:10px;align-items:baseline;padding:6px 0;border-top:1px solid var(--line,#eeeae0);font-size:.9rem}
.ocr-line:first-child{border-top:0}
.ocr-k{color:var(--muted,#8a867c)}
.ocr-v{font-weight:600;font-variant-numeric:tabular-nums;word-break:break-word}
.ocr-tag{font-size:.72rem;font-weight:600;padding:1px 8px;border-radius:999px;white-space:nowrap}
.ocr-tag.ocr-match{background:#dfe9d2;color:#3f5a25}
.ocr-tag.ocr-mismatch{background:#f2d6cd;color:#7d2e1f}
.ocr-warn{display:flex;gap:7px;align-items:center;margin:10px 0 0;padding:8px 10px;border-radius:8px;background:#f2d6cd;color:#7d2e1f;font-size:.84rem;font-weight:600}
.ocr-note{display:flex;gap:7px;align-items:flex-start;margin:10px 0 0;color:var(--muted,#8a867c);font-size:.8rem}
.ocr-note .icon,.ocr-warn .icon{flex-shrink:0;margin-top:1px}
.ocr-raw{margin-top:10px;font-size:.82rem;color:var(--muted,#8a867c)}
.ocr-raw summary{cursor:pointer;font-weight:600}
.ocr-raw pre{white-space:pre-wrap;word-break:break-word;background:#fff;border:1px solid var(--line,#eeeae0);border-radius:8px;padding:10px;margin:8px 0 0;max-height:240px;overflow:auto}
.ocr-preview{margin-top:12px}
.ocr-loading{margin:0;color:var(--muted,#8a867c);font-size:.85rem}
.ocr-verdict{display:flex;gap:9px;align-items:flex-start;margin:12px 0 0;padding:10px 12px;border-radius:9px;border:1px solid var(--line,#e3e0d8);font-size:.88rem;line-height:1.45}
.ocr-verdict .icon{flex-shrink:0;margin-top:1px}
.ocr-verdict ul{margin:5px 0 0;padding-left:18px;display:grid;gap:3px}
.ov-match{background:#eef4e5;border-color:#cfe0b8;color:#3f5a25}
.ov-review{background:#fdf3dd;border-color:#f0dcb0;color:#7a5520}
.ov-none{background:#f4f2ec;border-color:#e3e0d8;color:#6a675e}
.ocr-gate{margin-top:12px;border:1px solid var(--line,#e3e0d8);border-radius:10px;padding:12px 14px;background:#fbfbf8}
.ocr-gate-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px}
.ocr-gate-tag{font-size:.78rem;font-weight:700;letter-spacing:.02em;padding:3px 10px;border-radius:999px;background:#ececea;color:#5a5a55}
.ocr-gate-lock{display:inline-flex;align-items:center;gap:5px;font-size:.76rem;font-weight:600;color:#7d2e1f}
.ocr-gate-msg{margin:0;font-size:.86rem;line-height:1.45;color:var(--ink,#2a2a26)}
.ocr-gate-meta{display:grid;grid-template-columns:1fr 1fr;gap:4px 18px;margin:10px 0 0}
.ocr-gate-meta dt{font-size:.74rem;text-transform:uppercase;letter-spacing:.03em;color:var(--muted,#8a867c)}
.ocr-gate-meta dd{margin:0;font-weight:600;font-size:.9rem}
.ocr-gate-meta .is-good{color:#3f5a25}
.ocr-gate-meta .is-bad{color:#7d2e1f}
.og-ok{background:#eef4e5;border-color:#cfe0b8}
.og-ok .ocr-gate-tag{background:#dfe9d2;color:#3f5a25}
.og-partial{background:#fdf3dd;border-color:#f0dcb0}
.og-partial .ocr-gate-tag{background:#f6e6c6;color:#7a5520}
.og-failed{background:#fdf0ec;border-color:#eecabf}
.og-failed .ocr-gate-tag{background:#f2d6cd;color:#7d2e1f}
.og-none{background:#f4f2ec;border-color:#e3e0d8}
@media (max-width:520px){.ocr-gate-meta{grid-template-columns:1fr}}
</style>';
}
