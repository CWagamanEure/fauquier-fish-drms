<?php
// Reports: Giving, Donors, Campaigns and Volunteers tabs for a date range, with the range's totals below.
require_once 'include/fishnet-layout.php';
require_once 'include/permissions.php';
require_once 'include/reportChart.php';
require_once 'database/dbReports.php';

$tabs = ['giving' => 'Giving', 'donors' => 'Donors', 'campaigns' => 'Campaigns', 'volunteers' => 'Volunteers'];
$tab = array_key_exists(fish_str($_GET, 'tab'), $tabs) ? fish_str($_GET, 'tab') : 'giving';
$range = array_key_exists(fish_str($_GET, 'range'), REPORT_RANGES) ? fish_str($_GET, 'range') : 'y3';
// Reports view opens the page; each figure also needs view on the area that owns it, like the pages for that area.
$canView = fish_can('reports', 'view');
$canMoney = $canView && fish_can('donations', 'view');
$canDonors = $canView && fish_can('donors', 'view');
$canCampaigns = $canView && fish_can('campaigns', 'view');

$money = fn($n) => '$' . number_format((float) $n);
$count = fn($n) => number_format((float) $n);
$hrs = fn($n) => rtrim(rtrim(number_format((float) $n, 1), '0'), '.');
$pct = fn($v) => $v === null ? '&mdash;' : ($v >= 0 ? '+' : '&minus;') . number_format(abs($v)) . '%';
$change = fn($now, $then) => $then > 0 ? ($now - $then) / $then * 100 : null;

$p = report_periods($range);
$labels = array_map(fn($x) => $x['label'] . ($x['complete'] ? '' : '*'), $p['periods']);
$complete = array_column($p['periods'], 'complete');
$per = $p['by'] === 'year' ? 'year' : 'month';
$error = false;
$campaigns = [];
$campaign = 0;
try {
  if ($canView) {
    $tiles = report_tiles($p);
    if ($tab === 'giving' && $canMoney) { $giving = report_giving($p); }
    if ($tab === 'donors' && $canDonors) { $status = report_donor_status($p); }
    if ($tab === 'volunteers') { $hours = report_hours($p); $topVolunteers = $canDonors ? report_top_volunteers($p) : null; }
    if ($tab === 'campaigns' && $canCampaigns) {
      $campaigns = report_campaigns();
      $campaign = isset($campaigns[(int) fish_str($_GET, 'campaign')]) ? (int) fish_str($_GET, 'campaign') : 0;
      $compare = report_campaign_compare($campaign);
    }
  }
} catch (mysqli_sql_exception $e) {
  error_log('reports.php: ' . $e->getMessage());
  $error = true;
}
$link = fn(array $over) => 'reports.php?' . http_build_query(array_merge(['tab' => $tab, 'range' => $range], $over));

// Latest complete period against the one before it, and the average of the complete periods.
function rep_summary(array $values, array $complete) {
  $done = array_values(array_filter($values, fn($i) => $complete[$i], ARRAY_FILTER_USE_KEY));
  $n = count($done);
  return ['last' => $n ? $done[$n - 1] : null, 'prev' => $n > 1 ? $done[$n - 2] : null, 'avg' => $n ? array_sum($done) / $n : null];
}
$completeLabels = array_values(array_filter(array_column($p['periods'], 'label'), fn($i) => $complete[$i], ARRAY_FILTER_USE_KEY));
$cmpLabel = count($completeLabels) > 1 ? end($completeLabels) . ' vs ' . $completeLabels[count($completeLabels) - 2] : '';

fishnet_open('Reports', 'reports', ['donor.css', 'forms.css', 'reports.css']);
?>

      <section class="page-head">
        <div>
          <p class="crumbs">Reports</p>
          <h1>Reports</h1>
          <p class="lede">Giving, donor and volunteer trends</p>
        </div>
        <form class="rp-filters" method="get" action="reports.php">
          <input type="hidden" name="tab" value="<?= h($tab) ?>">
          <?php if ($campaign): ?><input type="hidden" name="campaign" value="<?= $campaign ?>"><?php endif; ?>
          <select name="range" aria-label="Date range" onchange="this.form.submit()">
            <?php foreach (REPORT_RANGES as $k => $label): ?><option value="<?= h($k) ?>"<?= $k === $range ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
          </select>
          <noscript><button type="submit" class="btn btn-outline">Apply</button></noscript>
          <button type="button" class="btn btn-outline" onclick="window.print()">Download PDF</button>
        </form>
      </section>

      <?php if (!$canView): ?>
      <div class="notice" role="alert">Your account cannot view reports.</div>
      <?php elseif ($error): ?>
      <div class="notice" role="alert">Could not load the reports. Please try again shortly.</div>
      <?php else: ?>
      <section class="card tabs-card rp-card">
        <nav class="rp-tabs" aria-label="Report sections">
          <?php foreach ($tabs as $k => $label): ?>
          <a href="<?= h($link(['tab' => $k])) ?>"<?= $k === $tab ? ' class="on" aria-current="page"' : '' ?>><?= h($label) ?></a>
          <?php endforeach; ?>
        </nav>

        <?php if (($tab === 'giving' && !$canMoney) || ($tab === 'donors' && !$canDonors) || ($tab === 'campaigns' && !$canCampaigns)): ?>
        <p class="chart-empty">Your account cannot view <?= ['giving' => 'donations', 'donors' => 'donors', 'campaigns' => 'campaigns'][$tab] ?>, so this report is hidden.</p>

        <?php elseif ($tab === 'giving'):
          $total = array_map(fn($c, $nc) => $c + $nc, $giving['cash'], $giving['noncash']);
          $sum = rep_summary($total, $complete); ?>
        <h2 class="rp-title">Giving by <?= $per ?></h2>
        <p class="rp-note">Cash gifts and the estimated value of non-cash gifts. Trend lines follow the complete <?= $per ?>s<?= $p['next'] ? ' and continue one ' . $per . ' ahead' : '' ?>.<?= count(array_filter($complete)) === 2 ? ' With only two complete ' . $per . 's the trend is a rough guide.' : '' ?></p>
        <?= report_chart($labels, [
              ['name' => 'Cash', 'color' => '#2a7f92', 'values' => $giving['cash']],
              ['name' => 'Non-cash (est.)', 'color' => '#e8b630', 'values' => $giving['noncash']],
            ], [
              ['name' => 'Cash trend', 'color' => '#1d2e44', 'dash' => '8 5', 'fn' => report_trend($giving['cash'], $complete), 'label' => true],
              ['name' => 'Non-cash trend', 'color' => '#a87a00', 'dash' => '2 5', 'fn' => report_trend($giving['noncash'], $complete), 'label' => true],
            ], ['format' => $money, 'next' => $p['next'], 'title' => 'Giving by ' . $per]) ?>
        <div class="legend">
          <span><i class="c1"></i>Cash</span><span><i class="c2"></i>Non-cash (est.)</span>
          <span><i class="ln dash"></i>Cash trend</span><span><i class="ln dot"></i>Non-cash trend</span>
          <?php if (in_array(false, $complete, true)): ?><span class="muted">* so far</span><?php endif; ?>
        </div>
        <div class="rp-stats">
          <div><p class="label">Total cash</p><p class="num"><?= h($money(array_sum($giving['cash']))) ?></p><p class="sub"><?= h(strtolower(REPORT_RANGES[$range])) ?></p></div>
          <div><p class="label">Total non-cash (est.)</p><p class="num"><?= h($money(array_sum($giving['noncash']))) ?></p><p class="sub"><?= h(strtolower(REPORT_RANGES[$range])) ?></p></div>
          <div><p class="label">Change<?= $cmpLabel ? ' ' . h($cmpLabel) : '' ?></p><?php $gc = $sum['prev'] === null ? null : $change($sum['last'], $sum['prev']); ?><p class="num"><?= $pct($gc) ?></p><p class="sub<?= $gc === null || $gc == 0 ? '' : ($gc > 0 ? ' up' : ' down') ?>">cash and non-cash</p></div>
          <div><p class="label">Average per <?= $per ?></p><p class="num"><?= $sum['avg'] === null ? '&mdash;' : h($money($sum['avg'])) ?></p><p class="sub">complete <?= $per ?>s</p></div>
        </div>

        <?php elseif ($tab === 'donors'):
          $colors = ['new' => '#e0a92a', 'active' => '#1d4f5c', 'lybunt' => '#3a8fa1', 'sybunt' => '#7ab6c2', 'inactive' => '#e2ded2'];
          $stack = $trends = [];
          foreach (['inactive', 'sybunt', 'lybunt', 'active', 'new'] as $k) {
            $stack[] = ['name' => REPORT_STATUSES[$k], 'color' => $colors[$k], 'values' => $status[$k]];
          }
          foreach (REPORT_STATUSES as $k => $label) {
            $trends[] = ['name' => "$label trend", 'color' => $k === 'inactive' ? '#7c8077' : ($k === 'new' ? '#a87a00' : $colors[$k]), 'dash' => '3 5', 'fn' => report_trend($status[$k], $complete)];
          }
          $totals = array_map(fn($i) => array_sum(array_column(array_map(fn($k) => $status[$k], array_keys(REPORT_STATUSES)), $i)), array_keys($labels));
          $firstI = 0; $lastI = count($labels) - 1; ?>
        <h2 class="rp-title">Donors by status, <?= $per ?> by <?= $per ?></h2>
        <p class="rp-note">Everyone who had given by the end of each <?= $per ?>, by their last gift: New (first gift that <?= $per ?>), Active (last 12 months), LYBUNT (12&ndash;24 months), SYBUNT (24&ndash;36 months), Inactive (longer). Dotted lines show each group's trend and continue one <?= $per ?> ahead.</p>
        <?= report_chart($labels, $stack, $trends, ['format' => $count, 'next' => $p['next'], 'title' => 'Donors by status']) ?>
        <div class="legend">
          <?php foreach (REPORT_STATUSES as $k => $label): ?><span><i style="background:<?= $colors[$k] ?>"></i><?= h($label) ?></span><?php endforeach; ?>
          <span><i class="ln dot neutral"></i>Trend (in each group's colour)</span>
          <?php if (in_array(false, $complete, true)): ?><span class="muted">* so far</span><?php endif; ?>
        </div>
        <div class="rp-stats">
          <div><p class="label">Total donors (<?= h($labels[$lastI]) ?>)</p><p class="num"><?= h($count($totals[$lastI])) ?></p>
            <?php $tc = $change($totals[$lastI], $totals[$firstI]); ?><p class="sub<?= $tc === null || $tc == 0 ? '' : ($tc > 0 ? ' up' : ' down') ?>"><?= $pct($tc) ?> since <?= h($labels[$firstI]) ?></p></div>
          <?php foreach (['active', 'lybunt', 'sybunt', 'inactive'] as $k): $d = $status[$k][$lastI] - $status[$k][$firstI]; ?>
          <div><p class="label"><?= h(REPORT_STATUSES[$k]) ?></p><p class="num"><?= h($count($status[$k][$lastI])) ?></p>
            <p class="sub<?= $d === 0 ? '' : (($d > 0) === ($k === 'active') ? ' up' : ' down') ?>"><?= $d > 0 ? '+' : ($d < 0 ? '&minus;' : '') ?><?= abs($d) ?> since <?= h($labels[$firstI]) ?></p></div>
          <?php endforeach; ?>
        </div>

        <?php elseif ($tab === 'campaigns'): ?>
        <form class="rp-filters rp-inline" method="get" action="reports.php">
          <input type="hidden" name="tab" value="campaigns"><input type="hidden" name="range" value="<?= h($range) ?>">
          <label for="campaign">Campaign</label>
          <select id="campaign" name="campaign" onchange="this.form.submit()">
            <option value="">All campaigns</option>
            <?php foreach ($campaigns as $id => $name): ?><option value="<?= (int) $id ?>"<?= $id === $campaign ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
          </select>
          <noscript><button type="submit" class="btn btn-outline">Show</button></noscript>
        </form>
        <h2 class="rp-title"><?= h($compare['this_label']) ?></h2>
        <p class="rp-note"><?= $compare['last'] === null
            ? 'No campaign with this name ran the year before, so there is nothing to compare yet.'
            : 'Compared with ' . h($compare['last_label']) . '.' ?> The date range at the top applies to the totals below, not to this comparison.</p>
        <div class="rp-compare">
          <?php foreach (['total' => ['Total donations', $money], 'gifts' => ['Number of donations', $count], 'hours' => ['Volunteer hours', $hrs]] as $k => [$label, $fmt]):
            $now = $compare['this'][$k]; $then = $compare['last'][$k] ?? null; $top = max($now, (float) $then, 0.0001); ?>
          <div class="cmp">
            <p class="label"><?= h($label) ?></p>
            <?php if ($then !== null): ?>
            <div class="cmp-row"><span class="who"><?= $compare['year'] - 1 ?></span><div class="bar"><i class="c3" style="width:<?= round($then / $top * 100, 1) ?>%"></i></div><span class="val"><?= h($fmt($then)) ?></span></div>
            <?php endif; ?>
            <div class="cmp-row"><span class="who"><?= $compare['year'] ?></span><div class="bar"><i class="c1" style="width:<?= round($now / $top * 100, 1) ?>%"></i></div><span class="val"><?= h($fmt($now)) ?></span></div>
            <?php if ($then !== null): $cc = $change($now, $then); ?><p class="sub<?= $cc === null || $cc == 0 ? '' : ($cc > 0 ? ' up' : ' down') ?>"><?= $pct($cc) ?> from <?= $compare['year'] - 1 ?></p><?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="legend"><?php if ($compare['last'] !== null): ?><span><i class="c3"></i><?= $compare['year'] - 1 ?></span><?php endif; ?><span><i class="c1"></i><?= $compare['year'] ?></span></div>

        <?php else: $sum = rep_summary($hours, $complete); ?>
            <h2 class="rp-title">Volunteer hours by <?= $per ?></h2>
            <p class="rp-note">All logged hours</p>
            <?= report_chart($labels, [['name' => 'Hours', 'color' => '#2a7f92', 'values' => $hours]], [],
                             ['format' => $hrs, 'title' => 'Volunteer hours by ' . $per]) ?>
            <?php if (in_array(false, $complete, true)): ?><div class="legend"><span class="muted">* so far</span></div><?php endif; ?>
            <div class="rp-stats">
              <div><p class="label">Total hours</p><p class="num"><?= h($hrs(array_sum($hours))) ?></p><p class="sub"><?= h(strtolower(REPORT_RANGES[$range])) ?></p></div>
              <div><p class="label">Average per <?= $per ?></p><p class="num"><?= $sum['avg'] === null ? '&mdash;' : h($hrs($sum['avg'])) ?></p><p class="sub">complete <?= $per ?>s</p></div>
            </div>
            <h2 class="rp-title rp-gap">Top volunteers</h2>
            <p class="rp-note">Most hours in this range</p>
            <?php if ($topVolunteers === null): ?><p class="rp-note">Your account cannot view donors, so names are hidden.</p><?php else: ?>
            <table><thead><tr><th>Volunteer</th><th class="num-col">Hours</th></tr></thead><tbody>
              <?php foreach ($topVolunteers as $v): ?><tr><td><?= h($v['name']) ?></td><td class="num-col"><?= h($hrs($v['hours'])) ?></td></tr><?php endforeach; ?>
              <?php if (!$topVolunteers): ?><tr><td colspan="2" class="empty">No hours in this range yet.</td></tr><?php endif; ?>
            </tbody></table>
            <?php endif; ?>
        <?php endif; ?>
      </section>

      <section class="tiles rp-tiles">
        <div class="tile"><p class="label">Raised</p><p class="num"><?= $canMoney ? h($money($tiles['raised'])) : '&mdash;' ?></p><p class="sub">cash and non-cash, <?= h(strtolower(REPORT_RANGES[$range])) ?></p></div>
        <div class="tile"><p class="label">Donors who gave</p><p class="num"><?= $canDonors ? h($count($tiles['donors'])) : '&mdash;' ?></p><p class="sub"><?= h(REPORT_RANGES[$range]) ?></p></div>
        <div class="tile"><p class="label">Retention rate</p><p class="num"><?= !$canDonors || $tiles['retention'] === null ? '&mdash;' : round($tiles['retention']) . '%' ?></p><p class="sub">of the donors from the period before who gave again</p></div>
        <div class="tile"><p class="label">Volunteer hours</p><p class="num"><?= h($hrs($tiles['hours'])) ?></p><p class="sub"><?= h(REPORT_RANGES[$range]) ?></p></div>
      </section>
      <?php endif; ?>

<?php fishnet_close(); ?>
