<?php
// Stacked bar chart with trend lines, drawn as SVG on the server.
//   $labels: one per bar. $stack: [['name', 'color', 'values' => [...]], ...] bottom to top.
//   $trends: [['name', 'color', 'fn' => callable(index) | null], ...] drawn over the bars and one slot past them.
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
    [$w, $h, $left, $right, $top, $bottom] = [820, 320, 72, 16, 14, 40];
    $plotW = $w - $left - $right; $plotH = $h - $top - $bottom;
    $slotW = $plotW / max(1, $slots);
    $barW = min(64, $slotW * 0.62);

    // The axis fits the bars; a trend line that runs higher is clipped at the top of the chart.
    $max = 0;
    for ($i = 0; $i < $n; $i++) { $max = max($max, array_sum(array_map(fn($s) => (float) $s['values'][$i], $stack))); }
    if ($max <= 0) { return '<p class="chart-empty">Nothing recorded in this range yet.</p>'; }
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
        $tip = [$labels[$i]];
        foreach ($stack as $s) {
            $v = (float) $s['values'][$i];
            $tip[] = $s['name'] . ': ' . $fmt($v);
            if ($v > 0) {
                $y1 = $y($base + $v); $y0 = $y($base);
                $svg .= '<rect x="' . round($cx($i) - $barW / 2, 1) . '" y="' . round($y1, 1) . '" width="' . round($barW, 1)
                      . '" height="' . max(1, round($y0 - $y1, 1)) . '" fill="' . h($s['color']) . '"><title>' . h($labels[$i] . ' · ' . $s['name'] . ': ' . $fmt($v)) . '</title></rect>';
            }
            $base += $v;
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
    }
    $svg .= '<line class="axis-line" x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . ($top + $plotH) . '" y2="' . ($top + $plotH) . '"/>';
    return $svg . '</svg>';
}
