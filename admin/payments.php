<?php
/** Payments — verify pending GCash receipts AND browse all payment records. */
require __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = get_db();

// Two views: 'pending' (the verification queue) and 'records' (everything).
$views = ['pending', 'records'];
$view = in_array($_GET['view'] ?? '', $views, true) ? $_GET['view'] : 'pending';

$url = static function (array $over = []) use ($view) {
    $p = array_merge([
        'view'   => $view,
        'status' => $_GET['status'] ?? '',
        'method' => $_GET['method'] ?? '',
        'q'      => $_GET['q'] ?? '',
        // Keep the revenue-report filters alive when switching views / filters.
        'rrange' => $_GET['rrange'] ?? '',
        'rfrom'  => $_GET['rfrom'] ?? '',
        'rto'    => $_GET['rto'] ?? '',
        'rsvc'   => $_GET['rsvc'] ?? '',
        'rth'    => $_GET['rth'] ?? '',
    ], $over);
    return 'payments.php?' . http_build_query(array_filter($p));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = $_POST['booking_id'] ?? '';
    $action = $_POST['action'] ?? '';

    if ($action === 'approve') {
        // Server-side receipt protection: never approve a payment whose
        // receipt is missing, unreadable, not a GCash receipt, duplicated or
        // for the wrong amount. This runs independently of the buttons.
        $booking = find_booking($id);
        $gate = $booking ? ocr_receipt_gate($booking) : ['block' => true, 'label' => 'BOOKING NOT FOUND', 'message' => 'That booking no longer exists.'];
        if ($gate['block']) {
            flash("Cannot approve $id — {$gate['label']}. {$gate['message']}", 'error');
        } else {
            $pdo->prepare("UPDATE bookings SET payment_status = 'paid', status = 'confirmed', paid_at = NOW() WHERE booking_id = ? AND payment_status = 'pending'")
                ->execute([$id]);
            log_booking_activity($id, 'payment', 'GCash — Approved');
            flash("Payment for $id approved. The booking is now confirmed.");
        }
    } elseif ($action === 'reject') {
        $pdo->prepare("UPDATE bookings SET payment_status = 'rejected' WHERE booking_id = ? AND payment_status = 'pending'")
            ->execute([$id]);
        log_booking_activity($id, 'payment', 'GCash — Rejected');
        flash("Payment for $id rejected. The client will see this status on their booking page.", 'error');
    } elseif ($action === 'record') {
        // Manual payment recording (e.g. cash received at the studio).
        $method  = ($_POST['payment_method'] ?? '') === 'gcash' ? 'gcash' : 'cash';
        $pstatus = in_array($_POST['payment_status'] ?? '', ['paid', 'pending', 'rejected', 'refunded'], true) ? $_POST['payment_status'] : 'paid';
        $ref     = clean_gcash_ref($_POST['payment_ref'] ?? '') ?: null;
        $pdo->prepare("UPDATE bookings SET payment_method = ?, payment_status = ?, payment_ref = ?,
                           paid_at = CASE WHEN ? = 'paid' THEN COALESCE(paid_at, NOW()) ELSE NULL END,
                           status  = CASE WHEN ? = 'paid' AND status = 'pending' THEN 'confirmed' ELSE status END
                           WHERE booking_id = ?")
            ->execute([$method, $pstatus, $ref, $pstatus, $pstatus, $id]);
        log_booking_activity($id, 'payment', payment_method_label($method) . ' — ' . payment_status_label($pstatus));
        flash('Payment recorded: ' . payment_method_label($method) . ' — ' . strtolower(payment_status_label($pstatus)) . ' for ' . $id . '.');
    }
    redirect($url(['view' => $view]));
}

// Bookings that still need a payment recorded (everything not yet settled).
$unpaid = $pdo->query("
    SELECT b.booking_id, b.booking_date, b.start_time, b.status, b.payment_status, b.amount,
           c.full_name AS client_name, s.name AS service_name
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    WHERE b.payment_status NOT IN ('paid', 'refunded')
    ORDER BY b.booking_date ASC, b.start_time ASC
")->fetchAll();

// Automatic receipt check: as soon as this page opens, read any screenshots
// that don't have a result yet, so the verdict below is ready. Reading only —
// it never approves a payment; a person still clicks the buttons.
if (ocr_enabled() && ($_GET['partial'] ?? '') === '') {
    $todo = $pdo->query("SELECT booking_id, payment_proof FROM bookings
                         WHERE payment_status = 'pending' AND payment_proof IS NOT NULL AND payment_proof <> ''
                           AND (ocr_status IS NULL OR ocr_status = '')")->fetchAll();
    foreach ($todo as $t) {
        try { ocr_store_result($t['booking_id'], ocr_read_image(PAYMENT_PROOF_DIR . '/' . $t['payment_proof'])); }
        catch (Throwable $ex) { error_log('OCR failed for ' . $t['booking_id'] . ': ' . $ex->getMessage()); }
    }
}

$pending = $pdo->query("
    SELECT b.*, c.full_name AS client_name, c.phone AS client_phone, s.name AS service_name
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    WHERE b.payment_status = 'pending'
    ORDER BY b.created_at DESC
")->fetchAll();

/* ---- Records: every payment-related row, filterable ---- */
$fStatus = $_GET['status'] ?? '';
$fMethod = $_GET['method'] ?? '';
$q       = trim($_GET['q'] ?? '');
$recSql = "
    SELECT b.booking_id, b.booking_date, b.start_time, b.status, b.payment_method,
           b.payment_status, b.payment_ref, b.payment_submission_id, b.payment_submitted_at,
           b.paid_at, b.amount, b.payment_proof,
           c.full_name AS client_name, s.name AS service_name
    FROM bookings b
    JOIN clients c ON c.client_id = b.client_id
    JOIN services s ON s.service_id = b.service_id
    WHERE 1=1";
$params = [];
if (in_array($fStatus, ['paid', 'pending', 'rejected', 'refunded', 'unpaid'], true)) {
    $recSql .= ' AND b.payment_status = ?';
    $params[] = $fStatus;
}
if (in_array($fMethod, ['cash', 'gcash'], true)) {
    $recSql .= ' AND b.payment_method = ?';
    $params[] = $fMethod;
}
if ($q !== '') {
    $recSql .= ' AND (b.booking_id LIKE ? OR c.full_name LIKE ? OR b.payment_ref LIKE ?)';
    $like = "%$q%";
    array_push($params, $like, $like, $like);
}
$recSql .= ' ORDER BY COALESCE(b.paid_at, b.payment_submitted_at, b.created_at) DESC LIMIT 500';
$recStmt = $pdo->prepare($recSql);
$recStmt->execute($params);
$records = $recStmt->fetchAll();

/* ============================================================
 *  REVENUE REPORT — paid payment records aggregated by treatment
 *  and by assigned therapist, for an arbitrary date range.
 * ============================================================ */

/** Aggregate paid payments into per-treatment and per-therapist rows. */
function payments_revenue_report(PDO $pdo, string $from, string $to, int $serviceId, int $therapistId): array {
    // A payment counts as revenue once it is 'paid'. It is dated by when the
    // payment was recorded, falling back to the appointment date when a paid
    // record has no payment timestamp (e.g. back-filled historical rows).
    $where  = "b.payment_status = 'paid' AND DATE(COALESCE(b.paid_at, b.booking_date)) BETWEEN ? AND ?";
    $params = [$from, $to];
    if ($serviceId > 0)   { $where .= ' AND b.service_id = ?';   $params[] = $serviceId; }
    if ($therapistId > 0) { $where .= ' AND b.therapist_id = ?'; $params[] = $therapistId; }

    $stmt = $pdo->prepare("
        SELECT s.name AS label, COUNT(*) AS txn,
               COALESCE(SUM(COALESCE(b.amount, s.price)), 0) AS revenue
        FROM bookings b JOIN services s ON s.service_id = b.service_id
        WHERE $where GROUP BY s.service_id, s.name
        ORDER BY revenue DESC, s.name ASC");
    $stmt->execute($params);
    $services = $stmt->fetchAll();

    // LEFT JOIN so a paid booking with no assigned therapist is still counted —
    // it falls into an 'Unassigned' bucket instead of silently dropping out of
    // the therapist breakdown (which would leave the percentages short of 100%
    // relative to the overall total).
    $stmt = $pdo->prepare("
        SELECT COALESCE(t.full_name, 'Unassigned') AS label, COUNT(*) AS txn,
               COALESCE(SUM(COALESCE(b.amount, s.price)), 0) AS revenue
        FROM bookings b
        JOIN services s        ON s.service_id = b.service_id
        LEFT JOIN therapists t ON t.therapist_id = b.therapist_id
        WHERE $where GROUP BY b.therapist_id, t.full_name
        ORDER BY revenue DESC, label ASC");
    $stmt->execute($params);
    $therapists = $stmt->fetchAll();

    $totalRevenue = 0.0;
    $totalTxn     = 0;
    foreach ($services as $r) { $totalRevenue += (float)$r['revenue']; $totalTxn += (int)$r['txn']; }

    // Both breakdowns cover the same set of payments, so they share one total.
    $decorate = static function (array $rows) use ($totalRevenue): array {
        foreach ($rows as &$r) {
            $r['revenue'] = (float)$r['revenue'];
            $r['txn']     = (int)$r['txn'];
            $r['avg']     = $r['txn'] > 0 ? $r['revenue'] / $r['txn'] : 0.0;
            $r['pct']     = $totalRevenue > 0 ? $r['revenue'] / $totalRevenue * 100 : 0.0;
        }
        unset($r);
        return $rows;
    };
    return [
        'services'   => $decorate($services),
        'therapists' => $decorate($therapists),
        'totals'     => [
            'revenue' => $totalRevenue,
            'txn'     => $totalTxn,
            'avg'     => $totalTxn > 0 ? $totalRevenue / $totalTxn : 0.0,
        ],
    ];
}

/** CSV export of a report — always exits. */
function payments_report_csv(array $report, string $period, string $serviceLabel, string $therapistLabel): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="kiro-revenue-report-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens it cleanly
    $n = static fn(float $v): string => number_format($v, 2, '.', '');
    fputcsv($out, ['Kiro Massage & Therapy - Revenue report']);
    fputcsv($out, ['Period', $period]);
    fputcsv($out, ['Treatment filter', $serviceLabel]);
    fputcsv($out, ['Therapist filter', $therapistLabel]);
    fputcsv($out, []);
    fputcsv($out, ['Revenue by treatment']);
    fputcsv($out, ['Treatment', 'Transactions', 'Revenue', 'Average transaction', '% of total']);
    foreach ($report['services'] as $r) fputcsv($out, [$r['label'], $r['txn'], $n($r['revenue']), $n($r['avg']), number_format($r['pct'], 1) . '%']);
    if (!$report['services']) fputcsv($out, ['No paid payments in this period']);
    fputcsv($out, []);
    fputcsv($out, ['Revenue by therapist']);
    fputcsv($out, ['Therapist', 'Transactions', 'Revenue', 'Average transaction', '% of total']);
    foreach ($report['therapists'] as $r) fputcsv($out, [$r['label'], $r['txn'], $n($r['revenue']), $n($r['avg']), number_format($r['pct'], 1) . '%']);
    if (!$report['therapists']) fputcsv($out, ['No paid payments in this period']);
    fputcsv($out, []);
    fputcsv($out, ['Total', $report['totals']['txn'], $n($report['totals']['revenue']), $n($report['totals']['avg']),
        $report['totals']['revenue'] > 0 ? '100.0%' : '0.0%']);
    fclose($out);
    exit;
}

/** Dependency-free, paginated PDF export of a report — always exits. */
function payments_report_pdf(array $report, string $period, string $serviceLabel, string $therapistLabel): void {
    $ascii = static function (string $s): string {
        $s = str_replace(['₱', '—', '–', '’', '“', '”', '…'], ['PHP ', '-', '-', "'", '"', '"', '...'], $s);
        if (function_exists('iconv')) {
            $c = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($c !== false) $s = $c;
        }
        $s = preg_replace('/[^\x20-\x7E]/', '', $s);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    };
    $peso  = static fn(float $v): string => 'PHP ' . number_format($v, 2);
    $trunc = static fn(string $s, int $n): string => function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);

    $w = 612; $h = 792; $mx = 48; $top = 716; $bottom = 62;
    $pages = []; $buf = ''; $y = $top;

    $startPage = function () use (&$buf, &$y, $h, $w, $mx, $top, $ascii, $period): void {
        $buf .= sprintf("0.29 0.36 0.23 rg 0 %d %d 70 re f\n", $h - 70, $w);
        $buf .= "BT /F1 17 Tf 1 1 1 rg 1 0 0 1 {$mx} " . ($h - 36) . " Tm (" . $ascii('Kiro Massage & Therapy - Revenue report') . ") Tj ET\n";
        $buf .= "BT /F1 9.5 Tf 0.88 0.91 0.85 rg 1 0 0 1 {$mx} " . ($h - 53) . " Tm (" . $ascii($period) . ") Tj ET\n";
        $y = $top;
    };
    $drawText = function (string $text, float $size, string $font, string $color, float $gap) use (&$buf, &$y, $mx, $ascii): void {
        $buf .= "BT /{$font} {$size} Tf {$color} rg 1 0 0 1 {$mx} {$y} Tm (" . $ascii($text) . ") Tj ET\n";
        $y -= $gap;
    };
    $drawRule = function () use (&$buf, &$y, $w, $mx): void {
        $buf .= "0.82 G {$mx} {$y} m " . ($w - $mx) . " {$y} l S\n";
        $y -= 9;
    };

    // Build the document as a flat list of operations, then paginate.
    $ops  = [];
    $text = static function (string $t, float $size = 10, string $font = 'F1', string $color = '0.12 0.15 0.12', float $gap = 15) use (&$ops): void {
        $ops[] = ['t' => $t, 'size' => $size, 'font' => $font, 'color' => $color, 'gap' => $gap];
    };
    $line = static function () use (&$ops): void { $ops[] = ['rule' => true]; };

    $text('Filters', 9.5, 'F1', '0.35 0.40 0.32', 13);
    $text('Treatment: ' . $serviceLabel . '    Therapist: ' . $therapistLabel, 9.5, 'F1', '0.20 0.24 0.20', 22);
    $text('Totals', 12, 'F1', '0.20 0.27 0.16', 18);
    $text('Total revenue: ' . $peso($report['totals']['revenue'])
        . '      Paid transactions: ' . $report['totals']['txn']
        . '      Average transaction: ' . $peso($report['totals']['avg']), 10.5, 'F1', '0.12 0.15 0.12', 22);
    $line();

    $fmt = static fn(string $name, int $txn, float $rev, float $avg, float $pct): string
        => sprintf('%-30s%8d%18s%18s%10s', $name, $txn, number_format($rev, 2), number_format($avg, 2), number_format($pct, 1) . '%');

    $text('Revenue by treatment', 12, 'F1', '0.20 0.27 0.16', 18);
    $text(sprintf('%-30s%8s%18s%18s%10s', 'Treatment', 'Txn', 'Revenue', 'Avg txn', '% total'), 9, 'F2', '0.36 0.40 0.33', 14);
    $line();
    if (!$report['services']) {
        $text('No paid payments in this period.', 9.5, 'F2', '0.40 0.44 0.40', 18);
    } else {
        foreach ($report['services'] as $r) $text($fmt($trunc($r['label'], 30), $r['txn'], $r['revenue'], $r['avg'], $r['pct']), 9.5, 'F2', '0.12 0.15 0.12', 15);
    }
    $text($fmt('TOTAL', $report['totals']['txn'], $report['totals']['revenue'], $report['totals']['avg'],
        $report['totals']['revenue'] > 0 ? 100.0 : 0.0), 9.5, 'F2', '0.20 0.27 0.16', 26);

    $text('Revenue by therapist', 12, 'F1', '0.20 0.27 0.16', 18);
    $text(sprintf('%-30s%8s%18s%18s%10s', 'Therapist', 'Txn', 'Revenue', 'Avg txn', '% total'), 9, 'F2', '0.36 0.40 0.33', 14);
    $line();
    if (!$report['therapists']) {
        $text('No paid payments in this period.', 9.5, 'F2', '0.40 0.44 0.40', 18);
    } else {
        foreach ($report['therapists'] as $r) $text($fmt($trunc($r['label'], 30), $r['txn'], $r['revenue'], $r['avg'], $r['pct']), 9.5, 'F2', '0.12 0.15 0.12', 15);
    }
    $text($fmt('TOTAL', $report['totals']['txn'], $report['totals']['revenue'], $report['totals']['avg'],
        $report['totals']['revenue'] > 0 ? 100.0 : 0.0), 9.5, 'F2', '0.20 0.27 0.16', 22);
    $text('Revenue is counted from payments marked Paid, dated by the payment date (or the appointment date when no payment timestamp exists).',
        8.5, 'F1', '0.40 0.44 0.40', 12);

    $startPage();
    foreach ($ops as $op) {
        $need = isset($op['rule']) ? 9 : $op['gap'] + 2;
        if ($y - $need < $bottom) { $pages[] = $buf; $buf = ''; $startPage(); }
        if (isset($op['rule'])) $drawRule();
        else $drawText($op['t'], $op['size'], $op['font'], $op['color'], $op['gap']);
    }
    $pages[] = $buf;

    $totalPages = count($pages);
    foreach ($pages as $i => &$pb) {
        $pb .= "BT /F1 8 Tf 0.42 0.46 0.40 rg 1 0 0 1 {$mx} 42 Tm (" . $ascii('Kiro Massage & Therapy') . ") Tj ET\n";
        $pb .= "BT /F1 8 Tf 0.42 0.46 0.40 rg 1 0 0 1 " . ($w - 140) . " 42 Tm (" . $ascii('Page ' . ($i + 1) . ' of ' . $totalPages) . ") Tj ET\n";
    }
    unset($pb);

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
    ];
    $kids = [];
    foreach ($pages as $i => $content) {
        $pageObj = 5 + $i * 2;
        $contObj = $pageObj + 1;
        $kids[] = $pageObj . ' 0 R';
        $objects[$pageObj] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$w} {$h}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contObj} 0 R >>";
        $objects[$contObj] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= $num . " 0 obj\n" . $body . "\nendobj\n";
    }
    $max = max(array_keys($objects));
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= $max; $i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
    $pdf .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="kiro-revenue-report-' . date('Ymd') . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

/** The refreshable half of the revenue report: stat cards, charts and tables.
 *  Rendered inline on load and again by the live refresh (admin.js polls it). */
function payments_report_results(array $report, float $maxSvcRev, float $maxThRev, string $topService, string $topServicePct): void {
    ?>
<div class="stats">
  <div class="stat"><span class="stat-label">Total revenue</span><strong><?= e(money($report['totals']['revenue'])) ?></strong><span class="stat-sub"><?= (int)$report['totals']['txn'] ?> paid transaction<?= $report['totals']['txn'] === 1 ? '' : 's' ?></span></div>
  <div class="stat"><span class="stat-label">Transactions</span><strong><?= (int)$report['totals']['txn'] ?></strong><span class="stat-sub">payments marked paid</span></div>
  <div class="stat"><span class="stat-label">Average transaction</span><strong><?= e(money($report['totals']['avg'])) ?></strong><span class="stat-sub">revenue ÷ transactions</span></div>
  <div class="stat"><span class="stat-label">Top treatment</span><strong class="stat-text"><?= e($topService) ?></strong><span class="stat-sub"><?= e($topServicePct) ?></span></div>
</div>

<?php if ($report['totals']['txn'] === 0): ?>
  <p class="empty card"><?= icon('chart', 24) ?><br>No paid payments in this period. Try a wider date range or clear the treatment / therapist filters.</p>
<?php else: ?>

<div class="grid-1-1">
  <section class="card">
    <div class="card-head"><h2>Revenue by treatment</h2><span class="sub">share of total</span></div>
    <ul class="bars">
      <?php foreach ($report['services'] as $r): ?>
        <li>
          <span class="bar-label"><?= e($r['label']) ?><span class="sub"><?= (int)$r['txn'] ?> txn · <?= number_format($r['pct'], 1) ?>%</span></span>
          <span class="bar"><span style="width: <?= round($r['revenue'] / $maxSvcRev * 100) ?>%"></span></span>
          <span class="bar-val tnum"><?= e(money($r['revenue'])) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <section class="card">
    <div class="card-head"><h2>Revenue by therapist</h2><span class="sub">share of total</span></div>
    <ul class="bars">
      <?php foreach ($report['therapists'] as $r): ?>
        <li>
          <span class="bar-label"><?= e($r['label']) ?><span class="sub"><?= (int)$r['txn'] ?> txn · <?= number_format($r['pct'], 1) ?>%</span></span>
          <span class="bar"><span style="width: <?= round($r['revenue'] / $maxThRev * 100) ?>%"></span></span>
          <span class="bar-val tnum"><?= e(money($r['revenue'])) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>

<div class="grid-1-1">
  <section class="card">
    <div class="card-head"><h2>Revenue by treatment</h2></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Treatment</th><th class="right">Txn</th><th class="right">Revenue</th><th class="right">Avg</th><th class="right">% of total</th></tr></thead>
      <tbody>
        <?php foreach ($report['services'] as $r): ?>
          <tr>
            <td><?= e($r['label']) ?></td>
            <td class="right tnum"><?= (int)$r['txn'] ?></td>
            <td class="right tnum"><?= e(money($r['revenue'])) ?></td>
            <td class="right tnum"><?= e(money($r['avg'])) ?></td>
            <td class="right tnum"><?= number_format($r['pct'], 1) ?>%</td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr>
        <th>Total</th>
        <th class="right tnum"><?= (int)$report['totals']['txn'] ?></th>
        <th class="right tnum"><?= e(money($report['totals']['revenue'])) ?></th>
        <th class="right tnum"><?= e(money($report['totals']['avg'])) ?></th>
        <th class="right tnum">100.0%</th>
      </tr></tfoot>
    </table></div>
  </section>
  <section class="card">
    <div class="card-head"><h2>Revenue by therapist</h2></div>
    <div class="table-wrap"><table>
      <thead><tr><th>Therapist</th><th class="right">Txn</th><th class="right">Revenue</th><th class="right">Avg</th><th class="right">% of total</th></tr></thead>
      <tbody>
        <?php foreach ($report['therapists'] as $r): ?>
          <tr>
            <td><?= e($r['label']) ?></td>
            <td class="right tnum"><?= (int)$r['txn'] ?></td>
            <td class="right tnum"><?= e(money($r['revenue'])) ?></td>
            <td class="right tnum"><?= e(money($r['avg'])) ?></td>
            <td class="right tnum"><?= number_format($r['pct'], 1) ?>%</td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr>
        <th>Total</th>
        <th class="right tnum"><?= (int)$report['totals']['txn'] ?></th>
        <th class="right tnum"><?= e(money($report['totals']['revenue'])) ?></th>
        <th class="right tnum"><?= e(money($report['totals']['avg'])) ?></th>
        <th class="right tnum">100.0%</th>
      </tr></tfoot>
    </table></div>
  </section>
</div>

<?php endif;
}

/* ---- Resolve the report parameters (with presets + validation) ---- */
$reportPresets = [
    'this_month' => ['This month',   date('Y-m-01'), date('Y-m-t')],
    'last_month' => ['Last month',   date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'last_30'    => ['Last 30 days', date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
    'this_year'  => ['This year',    date('Y-01-01'), date('Y-12-31')],
];
$rPreset = $_GET['rrange'] ?? ((isset($_GET['rfrom']) || isset($_GET['rto'])) ? 'custom' : 'this_month');
if (isset($reportPresets[$rPreset])) {
    [, $rFrom, $rTo] = $reportPresets[$rPreset];
} else {
    $rFrom = valid_date($_GET['rfrom'] ?? '') ? $_GET['rfrom'] : date('Y-m-01');
    $rTo   = valid_date($_GET['rto'] ?? '')   ? $_GET['rto']   : date('Y-m-d');
    if ($rTo < $rFrom) { [$rFrom, $rTo] = [$rTo, $rFrom]; }
}
$rService   = (int)($_GET['rsvc'] ?? 0);
$rTherapist = (int)($_GET['rth'] ?? 0);

$svcOptions = $pdo->query('SELECT service_id, name FROM services ORDER BY name')->fetchAll();
$thOptions  = $pdo->query('SELECT therapist_id, full_name FROM therapists ORDER BY full_name')->fetchAll();
$rServiceLabel = 'All treatments';
foreach ($svcOptions as $s) if ((int)$s['service_id'] === $rService) $rServiceLabel = $s['name'];
$rTherapistLabel = 'All therapists';
foreach ($thOptions as $t) if ((int)$t['therapist_id'] === $rTherapist) $rTherapistLabel = $t['full_name'];

$report       = payments_revenue_report($pdo, $rFrom, $rTo, $rService, $rTherapist);
$reportPeriod = fmt_date($rFrom, 'M j, Y') . ' – ' . fmt_date($rTo, 'M j, Y');

// Exports stream their own output, so they must run before any HTML is sent.
if ($view === 'records' && ($export = $_GET['export'] ?? '') !== '') {
    if ($export === 'csv') payments_report_csv($report, $reportPeriod, $rServiceLabel, $rTherapistLabel);
    if ($export === 'pdf') payments_report_pdf($report, $reportPeriod, $rServiceLabel, $rTherapistLabel);
}

// Links that keep the current report filters intact.
$rurl = static function (array $over = []) {
    return 'payments.php?' . http_build_query(array_filter(array_merge([
        'view'   => 'records',
        'rrange' => $_GET['rrange'] ?? '',
        'rfrom'  => $_GET['rfrom'] ?? '',
        'rto'    => $_GET['rto'] ?? '',
        'rsvc'   => $_GET['rsvc'] ?? '',
        'rth'    => $_GET['rth'] ?? '',
        'status' => $_GET['status'] ?? '',
        'method' => $_GET['method'] ?? '',
        'q'      => $_GET['q'] ?? '',
    ], $over), static fn($v) => $v !== '' && $v !== null));
};

$maxSvcRev     = 1.0;
foreach ($report['services'] as $r) $maxSvcRev = max($maxSvcRev, $r['revenue']);
$maxThRev      = 1.0;
foreach ($report['therapists'] as $r) $maxThRev = max($maxThRev, $r['revenue']);
$topService    = $report['services'][0]['label'] ?? '—';
$topServicePct = $report['services'] ? number_format($report['services'][0]['pct'], 1) . '% of revenue' : 'No data yet';

// Live refresh: hand back just the report results so admin.js can swap them in
// without reloading the page or disturbing the filter form.
if ($view === 'records' && ($_GET['partial'] ?? '') === 'results') {
    payments_report_results($report, $maxSvcRev, $maxThRev, $topService, $topServicePct);
    exit;
}

$count = count($pending);
$subtitle = $view === 'pending'
    ? ($count ? "$count waiting for verification" : 'All clear')
    : count($records) . ' payment record' . (count($records) === 1 ? '' : 's');
$recAct = '<button class="btn btn-primary btn-sm" type="button" data-open="recordDialog">' . icon('plus', 16) . ' Record payment</button>';
admin_header('Payments', $subtitle, $recAct);
echo ocr_style();
?>

<!-- View switcher -->
<div class="segmented" role="tablist" aria-label="Payments view">
  <?php foreach (['pending' => 'Pending verification', 'records' => 'Records'] as $v => $lbl): ?>
    <a href="<?= e($url(['view' => $v])) ?>" <?= $view === $v ? 'aria-current="page"' : '' ?>><?= $lbl ?><?php if ($v === 'pending' && $count): ?> <span class="sb-count"><?= $count ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</div>

<!-- Record a manual payment (cash at the studio, GCash confirmed in-app, etc.) -->
<dialog id="recordDialog" class="dialog">
  <form method="POST">
    <?= csrf_field() ?><input type="hidden" name="action" value="record">
    <div class="dialog-head"><h2>Record a payment</h2><button type="button" class="btn btn-icon" data-close aria-label="Close"><?= icon('x') ?></button></div>
    <p class="sub">Log a payment received outside the online flow (for example, cash paid at the studio).</p>
    <div class="form-grid">
      <div class="span-3">
        <label for="record_id">Booking</label>
        <?php if (!$unpaid): ?>
          <p class="sub">All bookings are already paid or refunded.</p>
        <?php else: ?>
          <select name="booking_id" id="record_id" required>
            <option value="">Select a booking…</option>
            <?php foreach ($unpaid as $u): ?>
              <option value="<?= e($u['booking_id']) ?>" data-amount="<?= e($u['amount']) ?>">
                <?= e($u['booking_id']) ?> · <?= e($u['client_name']) ?> · <?= e($u['service_name']) ?> · <?= e(fmt_date($u['booking_date'], 'M j')) ?> <?= e(fmt_time($u['start_time'])) ?> · <?= e(money($u['amount'])) ?> (<?= e(payment_status_label($u['payment_status'])) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>
      <div>
        <label for="record_method">Payment method</label>
        <select name="payment_method" id="record_method">
          <option value="cash">Cash</option>
          <option value="gcash">GCash</option>
        </select>
      </div>
      <div>
        <label for="record_status">Payment status</label>
        <select name="payment_status" id="record_status">
          <option value="paid">Paid</option>
          <option value="pending">Pending</option>
          <option value="rejected">Rejected</option>
          <option value="refunded">Refunded</option>
        </select>
      </div>
      <div>
        <label for="record_ref">Reference number <span class="sub">(optional)</span></label>
        <input type="text" name="payment_ref" id="record_ref" placeholder="GCash ref. no.">
      </div>
    </div>
    <div class="dialog-foot">
      <button type="button" class="btn btn-ghost" data-close>Cancel</button>
      <button type="submit" class="btn btn-primary" <?= $unpaid ? '' : 'disabled' ?>>Record payment</button>
    </div>
  </form>
</dialog>

<?php /* ======================== PENDING VERIFICATION ======================== */ ?>
<?php if ($view === 'pending'): ?>

<?php if (!$pending): ?>
  <p class="empty card"><?= icon('check', 24) ?><br>No pending GCash payments to check. All set!</p>
<?php else: ?>
<div class="stack">
  <?php foreach ($pending as $b): ?>
    <?php $gate = ocr_receipt_gate($b); ?>
    <article class="card payment-check">
      <div class="payment-check-main">
        <div class="payment-info">
          <header>
            <strong><?= e($b['client_name']) ?></strong>
            <span class="sub"><?= e($b['booking_id']) ?> · <?= e($b['service_name']) ?></span>
          </header>
          <dl class="dl dl-sm">
            <div><dt>Appointment</dt><dd><?= e(fmt_date($b['booking_date'], 'D, M j')) ?> at <?= e(fmt_time($b['start_time'])) ?></dd></div>
            <div><dt>Expected booking amount</dt><dd><strong><?= e(money($b['amount'])) ?></strong></dd></div>
            <div><dt>Submitted amount (OCR)</dt><dd><?= $b['ocr_amount'] !== null ? e(money($b['ocr_amount'])) : 'Not readable' ?></dd></div>
            <div><dt>GCash reference (entered/OCR)</dt><dd class="tnum"><?= e(booking_payment_reference($b) ?: 'Not readable') ?></dd></div>
            <div><dt>Payment submitted</dt><dd class="sub"><?= !empty($b['payment_submitted_at']) ? e(date('M j, g:i A', strtotime($b['payment_submitted_at']))) : 'Unavailable' ?></dd></div>
            <div><dt>Receipt validation</dt><dd><span class="ocr-gate-tag"><?= e($gate['label']) ?></span></dd></div>
            <div><dt>Amount comparison</dt><dd><?= e(ocr_amount_comparison($gate)) ?></dd></div>
            <div><dt>OCR recognition</dt><dd><?= e(ocr_recognition_label($gate['ocr'])) ?></dd></div>
            <?php if (!empty($b['payment_submission_id'])): ?><div><dt>Submission ID</dt><dd class="tnum"><?= e($b['payment_submission_id']) ?></dd></div><?php endif; ?>
          </dl>
          <?= ocr_gate_box($b) ?>
          <?php $auto = ocr_auto_check($b); ?>
          <div class="ocr-verdict ov-<?= e($auto['verdict']) ?>">
            <?= icon($auto['verdict'] === 'match' ? 'check' : ($auto['verdict'] === 'none' ? 'image' : 'search'), 18) ?>
            <div>
              <strong>Automatic check: <?= e($auto['headline']) ?></strong>
              <?php if ($auto['reasons']): ?>
                <ul><?php foreach ($auto['reasons'] as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul>
              <?php else: ?>
                <span>Everything we could read lines up with this booking. Confirm it in GCash, then approve.</span>
              <?php endif; ?>
            </div>
          </div>
          <?= ocr_readout($b, 'admin') ?>
          <form method="POST" class="payment-actions">
            <?= csrf_field() ?><input type="hidden" name="booking_id" value="<?= e($b['booking_id']) ?>">
            <button name="action" value="approve" class="btn btn-primary"<?= $gate['block'] ? ' disabled title="' . e($gate['label'] . ' — ' . $gate['message']) . '"' : '' ?>><?= icon('check', 16) ?> Approve payment</button>
            <button name="action" value="reject" class="btn btn-ghost" onclick="return confirm('Reject this payment? The client will be asked to re-submit or pay cash.')">Reject payment</button>
            <?php if ($b['payment_proof']): ?><a href="proof.php?id=<?= urlencode($b['booking_id']) ?>" target="_blank" rel="noopener" class="btn btn-ghost">View receipt</a><?php endif; ?>
            <a href="booking.php?id=<?= urlencode($b['booking_id']) ?>" class="btn btn-ghost">Details</a>
          </form>
        </div>
        
        <?php if ($b['payment_proof']): ?>
          <div class="payment-proof">
            <a href="proof.php?id=<?= urlencode($b['booking_id']) ?>" target="_blank" title="Open full image">
              <img src="proof.php?id=<?= urlencode($b['booking_id']) ?>" alt="Client-uploaded GCash transaction receipt">
            </a>
          </div>
        <?php else: ?>
          <div class="payment-proof no-proof">
            <?= icon('image', 32) ?>
            <span>No screenshot<br>uploaded</span>
          </div>
        <?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php /* ============================= RECORDS ============================= */ ?>
<?php else: ?>

<h2 class="section-title">Revenue report</h2>

<?php /* ---------- Report controls ---------- */ ?>
<section class="card">
  <div class="card-head">
    <h2>Build a report</h2>
    <span class="sub">Paid payments only · segmented by treatment and therapist</span>
  </div>

  <div class="toolbar">
    <nav class="segmented" aria-label="Report date range">
      <?php foreach ($reportPresets as $key => [$label]): ?>
        <a href="<?= e($rurl(['rrange' => $key])) ?>" <?= $rPreset === $key ? 'aria-current="true"' : '' ?>><?= $label ?></a>
      <?php endforeach; ?>
    </nav>
  </div>

  <form method="GET" class="report-form">
    <input type="hidden" name="view" value="records">
    <?php foreach (['status', 'method', 'q'] as $keep): if (($_GET[$keep] ?? '') !== ''): ?>
      <input type="hidden" name="<?= $keep ?>" value="<?= e($_GET[$keep]) ?>">
    <?php endif; endforeach; ?>
    <div class="filter-bar" style="margin-top:14px">
      <div><label for="rfrom">From</label><input type="date" id="rfrom" name="rfrom" value="<?= e($rFrom) ?>"></div>
      <div><label for="rto">To</label><input type="date" id="rto" name="rto" value="<?= e($rTo) ?>"></div>
      <div><label for="rsvc">Treatment</label>
        <select id="rsvc" name="rsvc">
          <option value="0">All treatments</option>
          <?php foreach ($svcOptions as $s): ?>
            <option value="<?= (int)$s['service_id'] ?>" <?= $rService === (int)$s['service_id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div><label for="rth">Therapist</label>
        <select id="rth" name="rth">
          <option value="0">All therapists</option>
          <?php foreach ($thOptions as $t): ?>
            <option value="<?= (int)$t['therapist_id'] ?>" <?= $rTherapist === (int)$t['therapist_id'] ? 'selected' : '' ?>><?= e($t['full_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn btn-primary"><?= icon('chart', 16) ?> Generate report</button>
    </div>
  </form>

  <div class="report-export">
    <a class="btn btn-ghost btn-sm" href="<?= e($rurl(['export' => 'csv'])) ?>">Download CSV</a>
    <a class="btn btn-ghost btn-sm" href="<?= e($rurl(['export' => 'pdf'])) ?>">Download PDF</a>
    <span class="sub report-period"><?= e($reportPeriod) ?> · <?= e($rServiceLabel) ?> · <?= e($rTherapistLabel) ?></span>
  </div>
</section>

<?php /* ---------- Aggregate metrics, charts and tables (live-refreshable) ---------- */ ?>
<div id="reportResults">
<?php payments_report_results($report, $maxSvcRev, $maxThRev, $topService, $topServicePct); ?>
</div>

<h2 class="section-title">All payment records</h2>

<form method="GET" class="filter-bar">
  <div><label>Status</label><select name="status" onchange="this.form.submit()">
    <option value="">All</option>
    <?php foreach (['paid' => 'Paid', 'pending' => 'Pending', 'rejected' => 'Rejected', 'refunded' => 'Refunded', 'unpaid' => 'Unpaid'] as $s => $l): ?>
      <option value="<?= $s ?>" <?= $fStatus === $s ? 'selected' : '' ?>><?= $l ?></option>
    <?php endforeach; ?>
  </select></div>
  <div><label>Method</label><select name="method" onchange="this.form.submit()">
    <option value="">All</option>
    <option value="cash" <?= $fMethod === 'cash' ? 'selected' : '' ?>>Cash</option>
    <option value="gcash" <?= $fMethod === 'gcash' ? 'selected' : '' ?>>GCash</option>
  </select></div>
  <div class="span-2"><label>Search</label><input type="search" name="q" value="<?= e($q) ?>" placeholder="Booking ID, client, or reference…"></div>
  <input type="hidden" name="view" value="records">
  <?php foreach (['rrange', 'rfrom', 'rto', 'rsvc', 'rth'] as $keep): if (($_GET[$keep] ?? '') !== ''): ?>
    <input type="hidden" name="<?= $keep ?>" value="<?= e($_GET[$keep]) ?>">
  <?php endif; endforeach; ?>
  <button class="btn btn-ghost">Filter</button>
</form>

<section class="card">
  <div class="card-head"><h2>Payment records</h2><span class="sub">Most recent first · capped at 500</span></div>
  <?php if (!$records): ?>
    <p class="empty">No payment records match your filters.</p>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <th>Booking</th><th>Client</th><th>Treatment</th><th>Method</th><th>Status</th>
      <th>Amount</th><th>Reference</th><th>Submitted / Paid</th><th>Appointment</th><th></th>
    </tr></thead>
    <tbody>
      <?php foreach ($records as $r): ?>
        <tr>
          <td class="nowrap"><strong><?= e($r['booking_id']) ?></strong>
            <?php if (!empty($r['payment_submission_id'])): ?><div class="sub tnum"><?= e($r['payment_submission_id']) ?></div><?php endif; ?>
          </td>
          <td><?= e($r['client_name']) ?></td>
          <td><?= e($r['service_name']) ?></td>
          <td><?= e(payment_method_label($r['payment_method'])) ?></td>
          <td><?= payment_badge($r['payment_status']) ?></td>
          <td class="nowrap tnum right"><?= e(money($r['amount'])) ?></td>
          <td class="nowrap tnum"><?= e($r['payment_ref'] ?: '—') ?></td>
          <td class="nowrap sub">
            <?php if (!empty($r['paid_at'])): ?>Paid <?= e(date('M j, g:i A', strtotime($r['paid_at']))) ?><br><?php endif; ?>
            <?php if (!empty($r['payment_submitted_at'])): ?>Submitted <?= e(date('M j, g:i A', strtotime($r['payment_submitted_at']))) ?><?php elseif (empty($r['paid_at'])): ?>—<?php endif; ?>
          </td>
          <td class="nowrap"><?= e(fmt_date($r['booking_date'], 'M j')) ?><br><?= e(fmt_time($r['start_time'])) ?></td>
          <td class="nowrap right">
            <?php if ($r['payment_proof']): ?><a href="proof.php?id=<?= urlencode($r['booking_id']) ?>" target="_blank" rel="noopener" class="link">Receipt</a> · <?php endif; ?>
            <a href="booking.php?id=<?= urlencode($r['booking_id']) ?>" class="link">Open</a>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php endif; ?>

<?php admin_footer(); ?>
