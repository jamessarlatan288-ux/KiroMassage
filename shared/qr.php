<?php
/**
 * ============================================================
 *  QR Code generator — tiny and dependency-free (inline SVG)
 * ============================================================
 *  Draws a QR code locally: no GD/Imagick, no Composer, no network,
 *  no paid API. Byte mode, error-correction level L, versions 1–5
 *  (single data block) — plenty for a short payload such as a GCash
 *  account number plus the business name.
 *
 *  Usage:  echo qr_svg("0917 000 0000\nKiro Massage");
 *
 *  Note: this is an ordinary QR code, NOT an official GCash/QR-Ph
 *  payment code. A phone camera can read it; the GCash app will not
 *  move money from it.
 * ============================================================
 */

if (!function_exists('qr_gf_mul')) {

/** Multiply two bytes in GF(2^8) using the QR primitive polynomial 0x11D. */
function qr_gf_mul(int $x, int $y): int {
    $z = 0;
    for ($i = 7; $i >= 0; $i--) {
        $z = ($z << 1) ^ ((($z >> 7) & 1) * 0x11D);
        $z ^= (($y >> $i) & 1) * $x;
    }
    return $z & 0xFF;
}

/** Reed–Solomon generator polynomial coefficients (highest degree first). */
function qr_rs_divisor(int $degree): array {
    $result = array_fill(0, $degree, 0);
    $result[$degree - 1] = 1;
    $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        for ($j = 0; $j < $degree; $j++) {
            $result[$j] = qr_gf_mul($result[$j], $root);
            if ($j + 1 < $degree) $result[$j] ^= $result[$j + 1];
        }
        $root = qr_gf_mul($root, 0x02);
    }
    return $result;
}

/** Reed–Solomon remainder — the error-correction codewords for one block. */
function qr_rs_remainder(array $data, array $divisor): array {
    $result = array_fill(0, count($divisor), 0);
    foreach ($data as $byte) {
        $factor = $byte ^ array_shift($result);
        $result[] = 0;
        foreach ($divisor as $i => $coef) $result[$i] ^= qr_gf_mul($coef, $factor);
    }
    return $result;
}

/** 15-bit format information (ECC level + mask), BCH(15,5) protected. */
function qr_format_bits(int $ecFormat, int $mask): int {
    $data = ($ecFormat << 3) | $mask;
    $rem  = $data;
    for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
    return (($data << 10) | $rem) ^ 0x5412;
}

/** Data-codeword / ECC-codeword counts for error-correction level L, v1–5. */
function qr_tables(): array {
    return [1 => [19, 7], 2 => [34, 10], 3 => [55, 15], 4 => [80, 20], 5 => [108, 26]];
}

/** Alignment-pattern centre coordinates for a version. */
function qr_alignment_positions(int $version): array {
    if ($version === 1) return [];
    $size     = 17 + 4 * $version;
    $numAlign = intdiv($version, 7) + 2;
    $step     = (int) ceil(($version * 4 + $numAlign * 2 + 1) / ($numAlign * 2 - 2)) * 2;
    $result   = [6];
    for ($pos = $size - 7; count($result) < $numAlign; $pos -= $step) array_splice($result, 1, 0, [$pos]);
    return $result;
}

/** Write the 15 format bits (both copies) plus the always-dark module. */
function qr_draw_format(callable $setFn, int $size, int $bits): void {
    for ($i = 0; $i <= 5; $i++) $setFn(8, $i, (($bits >> $i) & 1) === 1);
    $setFn(8, 7, (($bits >> 6) & 1) === 1);
    $setFn(8, 8, (($bits >> 7) & 1) === 1);
    $setFn(7, 8, (($bits >> 8) & 1) === 1);
    for ($i = 9; $i < 15; $i++) $setFn(14 - $i, 8, (($bits >> $i) & 1) === 1);

    for ($i = 0; $i < 8; $i++)  $setFn($size - 1 - $i, 8, (($bits >> $i) & 1) === 1);
    for ($i = 8; $i < 15; $i++) $setFn(8, $size - 15 + $i, (($bits >> $i) & 1) === 1);
    $setFn(8, $size - 8, true);   // fixed dark module
}

/** XOR a mask over every data (non-function) module. */
function qr_apply_mask(array &$modules, array $isFunction, int $size, int $mask): void {
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            if ($isFunction[$y][$x]) continue;
            switch ($mask) {
                case 0:  $invert = ($x + $y) % 2 === 0; break;
                case 1:  $invert = $y % 2 === 0; break;
                case 2:  $invert = $x % 3 === 0; break;
                case 3:  $invert = ($x + $y) % 3 === 0; break;
                case 4:  $invert = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                case 5:  $invert = ($x * $y) % 2 + ($x * $y) % 3 === 0; break;
                case 6:  $invert = (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0; break;
                default: $invert = (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0; break;
            }
            if ($invert) $modules[$y][$x] = !$modules[$y][$x];
        }
    }
}

/* --- Penalty scoring (used only to pick the clearest mask) --- */
function qr_finder_add_history(int $runLength, array &$history, int $size): void {
    if ($history[0] === 0) $runLength += $size;   // add light border to the initial run
    array_pop($history);
    array_unshift($history, $runLength);
}
function qr_finder_count(array $history): int {
    $n    = $history[1];
    $core = $n > 0 && $history[2] === $n && $history[3] === $n * 3 && $history[4] === $n && $history[5] === $n;
    return ($core && $history[0] >= $n * 4 && $history[6] >= $n ? 1 : 0)
         + ($core && $history[6] >= $n * 4 && $history[0] >= $n ? 1 : 0);
}
function qr_finder_terminate(bool $runColor, int $runLength, array &$history, int $size): int {
    if ($runColor) { qr_finder_add_history($runLength, $history, $size); $runLength = 0; }
    $runLength += $size;
    qr_finder_add_history($runLength, $history, $size);
    return qr_finder_count($history);
}

function qr_penalty(array $m, int $size): int {
    $N1 = 3; $N2 = 3; $N3 = 40; $N4 = 10;
    $result = 0;

    // Adjacent modules of the same colour + finder-like patterns, in rows.
    for ($y = 0; $y < $size; $y++) {
        $runColor = false; $runX = 0; $hist = [0, 0, 0, 0, 0, 0, 0];
        for ($x = 0; $x < $size; $x++) {
            if ($m[$y][$x] === $runColor) {
                $runX++;
                if ($runX === 5) $result += $N1; elseif ($runX > 5) $result++;
            } else {
                qr_finder_add_history($runX, $hist, $size);
                if (!$runColor) $result += qr_finder_count($hist) * $N3;
                $runColor = $m[$y][$x]; $runX = 1;
            }
        }
        $result += qr_finder_terminate($runColor, $runX, $hist, $size) * $N3;
    }

    // Same, in columns.
    for ($x = 0; $x < $size; $x++) {
        $runColor = false; $runY = 0; $hist = [0, 0, 0, 0, 0, 0, 0];
        for ($y = 0; $y < $size; $y++) {
            if ($m[$y][$x] === $runColor) {
                $runY++;
                if ($runY === 5) $result += $N1; elseif ($runY > 5) $result++;
            } else {
                qr_finder_add_history($runY, $hist, $size);
                if (!$runColor) $result += qr_finder_count($hist) * $N3;
                $runColor = $m[$y][$x]; $runY = 1;
            }
        }
        $result += qr_finder_terminate($runColor, $runY, $hist, $size) * $N3;
    }

    // 2×2 blocks of one colour.
    for ($y = 0; $y < $size - 1; $y++) {
        for ($x = 0; $x < $size - 1; $x++) {
            $c = $m[$y][$x];
            if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) $result += $N2;
        }
    }

    // Overall balance of dark vs light.
    $dark = 0;
    for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) if ($m[$y][$x]) $dark++;
    $total  = $size * $size;
    $result += ((int) ceil(abs($dark * 20 - $total * 10) / $total) - 1) * $N4;

    return $result;
}

/**
 * Encode text into a QR matrix (error-correction level L).
 * Returns ['size' => int, 'modules' => bool[][], 'version' => int, 'mask' => int].
 */
function qr_encode(string $text, ?int $forceMask = null): array {
    $tables = qr_tables();
    $data   = $text === '' ? [] : array_values(unpack('C*', $text));
    $len    = count($data);

    // Smallest version that fits (byte mode, 8-bit length field for v1–9).
    $version = 0;
    foreach ([1, 2, 3, 4, 5] as $v) {
        if (4 + 8 + 8 * $len <= $tables[$v][0] * 8) { $version = $v; break; }
    }
    if (!$version) throw new RuntimeException('QR payload is too long (' . $len . ' bytes).');

    [$dataCw, $ecCw] = $tables[$version];
    $size = 17 + 4 * $version;

    // Bit stream: mode + length + payload + terminator + padding.
    $bits = [];
    $put  = function (int $val, int $n) use (&$bits): void {
        for ($i = $n - 1; $i >= 0; $i--) $bits[] = ($val >> $i) & 1;
    };
    $put(0b0100, 4);        // byte mode
    $put($len, 8);          // character count
    foreach ($data as $byte) $put($byte, 8);

    $capBits = $dataCw * 8;
    for ($i = 0; $i < 4 && count($bits) < $capBits; $i++) $bits[] = 0;   // terminator
    while (count($bits) % 8 !== 0) $bits[] = 0;                          // pad to byte
    for ($i = 0; count($bits) < $capBits; $i++) $put($i % 2 ? 0x11 : 0xEC, 8);

    // Bit stream → data codewords.
    $cw = [];
    for ($i = 0; $i < count($bits); $i += 8) {
        $byte = 0;
        for ($j = 0; $j < 8; $j++) $byte = ($byte << 1) | $bits[$i + $j];
        $cw[] = $byte;
    }

    // ECC codewords (a single block for level L, v1–5).
    $allCw = array_merge($cw, qr_rs_remainder($cw, qr_rs_divisor($ecCw)));
    $bitLen = count($allCw) * 8;

    // Matrix scaffolding.
    $modules    = array_fill(0, $size, array_fill(0, $size, false));
    $isFunction = array_fill(0, $size, array_fill(0, $size, false));
    $setFn = function (int $x, int $y, bool $dark) use (&$modules, &$isFunction, $size): void {
        if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) return;
        $modules[$y][$x]    = $dark;
        $isFunction[$y][$x] = true;
    };

    // Timing patterns.
    for ($i = 0; $i < $size; $i++) { $setFn(6, $i, $i % 2 === 0); $setFn($i, 6, $i % 2 === 0); }

    // Finder patterns with separators, centred at (3,3), (size-4,3), (3,size-4).
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $setFn($cx + $dx, $cy + $dy, $dist !== 2 && $dist !== 4);
            }
        }
    }

    // Alignment patterns.
    $align = qr_alignment_positions($version);
    $nA    = count($align);
    for ($i = 0; $i < $nA; $i++) {
        for ($j = 0; $j < $nA; $j++) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $nA - 1) || ($i === $nA - 1 && $j === 0)) continue;
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $setFn($align[$j] + $dx, $align[$i] + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }

    // Reserve the format-info areas (real bits drawn after masking).
    qr_draw_format($setFn, $size, qr_format_bits(1, 0));

    // Place data codewords in the standard zig-zag, skipping function modules.
    $bitIdx = 0;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) $right = 5;
        for ($vert = 0; $vert < $size; $vert++) {
            for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $upward = ((($right + 1) & 2) === 0);
                $y = $upward ? $size - 1 - $vert : $vert;
                if (!$isFunction[$y][$x] && $bitIdx < $bitLen) {
                    $modules[$y][$x] = (($allCw[$bitIdx >> 3] >> (7 - ($bitIdx & 7))) & 1) === 1;
                    $bitIdx++;
                }
            }
        }
    }

    // Choose the lowest-penalty mask.
    $masks = $forceMask !== null ? [$forceMask] : range(0, 7);
    $best = $modules; $bestMask = 0; $bestScore = PHP_INT_MAX;
    foreach ($masks as $mk) {
        $cand = $modules;
        qr_apply_mask($cand, $isFunction, $size, $mk);
        $setCand = function (int $x, int $y, bool $dark) use (&$cand, $size): void {
            if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) return;
            $cand[$y][$x] = $dark;
        };
        qr_draw_format($setCand, $size, qr_format_bits(1, $mk));
        $score = qr_penalty($cand, $size);
        if ($score < $bestScore) { $bestScore = $score; $best = $cand; $bestMask = $mk; }
    }

    return ['size' => $size, 'modules' => $best, 'version' => $version, 'mask' => $bestMask];
}

/**
 * Render a QR code as inline SVG (sharp at any size, no GD needed).
 *
 * @param string $text  Payload to encode.
 * @param int    $scale Nominal pixel size of one module (the width/height attribute).
 * @param int    $border Quiet-zone width in modules.
 */
function qr_svg(string $text, int $scale = 6, int $border = 4): string {
    $qr   = qr_encode($text);
    $size = $qr['size'];
    $dim  = $size + $border * 2;
    $path = '';
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            if ($qr['modules'][$y][$x]) $path .= 'M' . ($x + $border) . ' ' . ($y + $border) . 'h1v1h-1z';
        }
    }
    $px = $dim * $scale;
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $px . '" height="' . $px
         . '" viewBox="0 0 ' . $dim . ' ' . $dim . '" shape-rendering="crispEdges" role="img" aria-label="QR code">'
         . '<rect width="' . $dim . '" height="' . $dim . '" fill="#fff"/>'
         . '<path d="' . $path . '" fill="#000"/></svg>';
}

} // if (!function_exists('qr_gf_mul'))
