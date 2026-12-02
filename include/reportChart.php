<?php
// Stacked bar chart with trend lines, drawn as SVG on the server.
//   $labels: one per bar. $stack: [['name', 'color', 'values' => [...]], ...] bottom to top.
//   $trends: [['name', 'color', 'fn' => callable(index) | null, 'label' => bool], ...] drawn over the bars and one slot past them;
//   'label' marks the projected value at the end of the line.
//   $opts: 'format' => callable(value) for the axis and tooltips, 'next' => label of the projected slot, 'title'.

function report_nice_max($max) {
    if ($max <= 0) { return 1; }
    $mag = 10 ** floor(log10($max));
    foreach ([1, 1.25, 2, 2.5, 4, 5, 8, 10] as $m) { if ($max <= $m * $mag) { return $m * $mag; } }
    return 10 * $mag;
}

function report_chart(array $labels, array $stack, array $trends, array $opts) {
    $fmt = $opts['format'];
    $n = count($labels);
    $slots = $n + (isset($opts['next']) ? 1 : 0);
    [$w, $h, $left, $right, $top, $bottom] = [820, 320, 72, 56, 22, 40];
    $plotW = $w - $left - $right; $plotH = $h - $top - $bottom;
    $slotW = $plotW / max(1, $slots);
    $barW = min(72, $slotW * 0.5);

    // The axis fits the bars and the trend lines up to twice the tallest bar; anything higher is clipped.
    $max = 0;
    for ($i = 0; $i < $n; $i++) { $max = max($max, array_sum(array_map(fn($s) => (float) $s['values'][$i], $stack))); }
    if ($max <= 0) { return '<p class="chart-empty">Nothing recorded in this range yet.</p>'; }
    $bars = $max;
    foreach ($trends as $t) {
        if (!$t['fn']) { continue; }
        for ($i = 0; $i < $slots; $i++) { $max = max($max, min($bars * 2, (float) $t['fn']($i))); }
    }
    $max = report_nice_max($max * 1.1);
    $y = fn($v) => $top + $plotH - $plotH * $v / $max;
    $cx = fn($i) => $left + $slotW * ($i + 0.5);

    $svg = '<svg class="rp-chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . h($opts['title']) . '">'
         . '<defs><clipPath id="rp-plot"><rect x="' . $left . '" y="' . $top . '" width="' . $plotW . '" height="' . $plotH . '"/></clipPath></defs>';
    $ticks = 4;
    foreach ([5, 4] as $t) {
        $step = $max / $t;
        $unit = 10 ** (floor(log10($step)) - 1);
        if (abs($step / $unit - round($step / $unit)) < 1e-9) { $ticks = $t; break; }
    }
    for ($g = 0; $g <= $ticks; $g++) {
        $v = $max * $g / $ticks; $gy = round($y($v), 1);
        $svg .= '<line class="grid" x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . $gy . '" y2="' . $gy . '"/>'
              . '<text class="axis" x="' . ($left - 8) . '" y="' . ($gy + 4) . '" text-anchor="end">' . h($fmt($v)) . '</text>';
    }
    for ($i = 0; $i < $n; $i++) {
        $base = 0.0;
        $x0 = round($cx($i) - $barW / 2, 1);
        $bw = round($barW, 1);
        $topIdx = null;
        foreach ($stack as $k => $s) { if ((float) $s['values'][$i] > 0) { $topIdx = $k; } }
        foreach ($stack as $k => $s) {
            $v = (float) $s['values'][$i];
            if ($v > 0) {
                $gap = $base > 0 ? 2 : 0;
                $y1 = $y($base + $v); $y0 = $y($base) - $gap;
                $bh = max(1, round($y0 - $y1, 1));
                $tip = '<title>' . h($labels[$i] . ' · ' . $s['name'] . ': ' . $fmt($v)) . '</title>';
                if ($k === $topIdx) {
                    $r = min(4, $bh, $bw / 2);
                    $yt = round($y0 - $bh, 1); $yb = round($y0, 1);
                    $svg .= '<path d="M' . $x0 . ',' . $yb . ' V' . ($yt + $r) . ' Q' . $x0 . ',' . $yt . ' ' . ($x0 + $r) . ',' . $yt
                          . ' H' . ($x0 + $bw - $r) . ' Q' . ($x0 + $bw) . ',' . $yt . ' ' . ($x0 + $bw) . ',' . ($yt + $r) . ' V' . $yb . ' Z" fill="' . h($s['color']) . '">' . $tip . '</path>';
                } else {
                    $svg .= '<rect x="' . $x0 . '" y="' . round($y0 - $bh, 1) . '" width="' . $bw . '" height="' . $bh . '" fill="' . h($s['color']) . '">' . $tip . '</rect>';
                }
            }
            $base += $v;
        }
        if ($base > 0) {
            $svg .= '<text class="total" x="' . round($cx($i), 1) . '" y="' . round($y($base) - 7, 1) . '" text-anchor="middle">' . h($fmt($base)) . '</text>';
        }
        $svg .= '<text class="axis" x="' . round($cx($i), 1) . '" y="' . ($h - 16) . '" text-anchor="middle">' . h($labels[$i]) . '</text>';
    }
    if (isset($opts['next'])) {
        $svg .= '<text class="axis proj" x="' . round($cx($n), 1) . '" y="' . ($h - 16) . '" text-anchor="middle">' . h($opts['next']) . '</text>'
              . '<text class="axis proj" x="' . round($cx($n), 1) . '" y="' . ($h - 2) . '" text-anchor="middle">projected</text>';
    }
    foreach ($trends as $t) {
        if (!$t['fn']) { continue; }
        $pts = [];
        for ($i = 0; $i < $slots; $i++) { $pts[] = round($cx($i), 1) . ',' . round($y($t['fn']($i)), 1); }
        $svg .= '<polyline class="trend" clip-path="url(#rp-plot)" points="' . implode(' ', $pts) . '" stroke="' . h($t['color']) . '"'
              . ($t['dash'] ?? '' ? ' stroke-dasharray="' . h($t['dash']) . '"' : '') . '><title>' . h($t['name'] . (isset($opts['next']) ? ', projected ' . $opts['next'] . ': ' . $fmt($t['fn']($slots - 1)) : ''))
              . '</title></polyline>';
        if (isset($opts['next']) && !empty($t['label'])) {
            $pv = $t['fn']($slots - 1);
            $py = $y($pv);
            if ($py >= $top) {
                $px = round($cx($slots - 1), 1);
                $svg .= '<circle class="proj-dot" cx="' . $px . '" cy="' . round($py, 1) . '" r="4.5" stroke="' . h($t['color']) . '"/>'
                      . '<text class="total" x="' . ($px + 9) . '" y="' . round($py + 4, 1) . '">' . h($fmt($pv)) . '</text>';
            }
        }
    }
    $svg .= '<line class="axis-line" x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . ($top + $plotH) . '" y2="' . ($top + $plotH) . '"/>';
    return $svg . '</svg>';
}
