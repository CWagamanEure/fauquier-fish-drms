<?php
// Reports page and dashboard chart data.
require_once __DIR__ . '/dbinfo.php';
require_once __DIR__ . '/dbDonors.php';   // DONOR_ANONYMOUS_ID

const REPORT_RANGES = ['y10' => 'Last 10 years', 'y5' => 'Last 5 years', 'y3' => 'Last 3 years',
                       'this_year' => 'This year', 'last_year' => 'Last year', 'last_12' => 'Last 12 months'];
const REPORT_STATUSES = ['new' => 'New', 'active' => 'Active', 'lybunt' => 'LYBUNT', 'sybunt' => 'SYBUNT', 'inactive' => 'Inactive'];

// Every gift with its donor and date: cash and non-cash, anonymous donor left out.
const REPORT_GIFTS_SQL = "SELECT donorID AS donor, donation_date AS d FROM donations WHERE donation_date IS NOT NULL AND donorID <> " . DONOR_ANONYMOUS_ID . "
                          UNION ALL
                          SELECT donor_id, date_received FROM non_cash_donations WHERE donor_id <> " . DONOR_ANONYMOUS_ID;

/**
 * The bars for a range: [['key' => '2025' | '2025-03', 'label', 'start' => 'Y-m-d', 'end' => 'Y-m-d' (exclusive),
 * 'complete' => bool]], oldest first, plus 'next' (the label of the period after the last, for the projection)
 * and 'by' ('year' | 'month').
 */
function report_periods($range, $today = null) {
    $today = new DateTimeImmutable($today ?? date('Y-m-d'));
    $y = (int) $today->format('Y');
    $periods = [];
    if ($range[0] === 'y') {
        for ($year = $y - (int) substr($range, 1) + 1; $year <= $y; $year++) {
            $periods[] = ['key' => (string) $year, 'label' => (string) $year, 'start' => "$year-01-01",
                          'end' => ($year + 1) . '-01-01', 'complete' => $year < $y];
        }
        return ['periods' => $periods, 'next' => (string) ($y + 1), 'by' => 'year'];
    }
    $first = ['this_year' => new DateTimeImmutable("$y-01-01"), 'last_year' => new DateTimeImmutable(($y - 1) . '-01-01'),
              'last_12' => $today->modify('first day of this month')->modify('-11 months')][$range];
    $count = $range === 'this_year' ? (int) $today->format('n') : 12;
    $thisMonth = $today->format('Y-m');
    for ($i = 0; $i < $count; $i++) {
        $m = $first->modify("+$i months");
        $periods[] = ['key' => $m->format('Y-m'), 'label' => $m->format($range === 'last_12' ? 'M y' : 'M'),
                      'start' => $m->format('Y-m-d'), 'end' => $m->modify('+1 month')->format('Y-m-d'),
                      'complete' => $m->format('Y-m') < $thisMonth];
    }
    // Last year is over, so its trend is not projected into months that already have real figures.
    $after = $first->modify("+$count months");
    return ['periods' => $periods, 'next' => $range === 'last_year' ? null : $after->format($range === 'last_12' ? 'M y' : 'M'), 'by' => 'month'];
}

function report_query(mysqli $con, $sql, $types = '', ...$values) {
    $stmt = $con->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$values); }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

// Sums per period key for one SELECT that returns (k, v) rows grouped by $keyExpr.
function report_by_period(mysqli $con, $sql, array $p) {
    $out = [];
    foreach (report_query($con, $sql, 'ss', $p['periods'][0]['start'], end($p['periods'])['end']) as $r) {
        $out[$r['k']] = (float) $r['v'];
    }
    return array_map(fn($period) => $out[$period['key']] ?? 0.0, $p['periods']);
}

/** Cash and non-cash (estimated value) per period. */
function report_giving(array $p) {
    $k = $p['by'] === 'year' ? '%Y' : '%Y-%m';
    $con = connect();
    $cash = report_by_period($con, "SELECT DATE_FORMAT(donation_date, '$k') AS k, SUM(amount) AS v FROM donations
                                    WHERE donation_date >= ? AND donation_date < ? GROUP BY k", $p);
    $noncash = report_by_period($con, "SELECT DATE_FORMAT(date_received, '$k') AS k, SUM(COALESCE(estimated_value, 0)) AS v
                                       FROM non_cash_donations WHERE date_received >= ? AND date_received < ? GROUP BY k", $p);
    mysqli_close($con);
    return ['cash' => $cash, 'noncash' => $noncash];
}

/** Volunteer hours per period. */
function report_hours(array $p) {
    $k = $p['by'] === 'year' ? '%Y' : '%Y-%m';
    $con = connect();
    $hours = report_by_period($con, "SELECT DATE_FORMAT(activity_date, '$k') AS k, SUM(hours) AS v FROM volunteer_hours
                                     WHERE activity_date >= ? AND activity_date < ? GROUP BY k", $p);
    mysqli_close($con);
    return $hours;
}

/**
 * Donors by giving status at the end of each period (or today for the current one). Only donors who had given by
 * then are counted. new: first gift in the period; active: last gift in the 12 months before; lybunt: 12-24 months;
 * sybunt: 24-36 months; inactive: longer ago.
 */
function report_donor_status(array $p) {
    $out = array_fill_keys(array_keys(REPORT_STATUSES), []);
    $con = connect();
    foreach ($p['periods'] as $period) {
        $asOf = min((new DateTimeImmutable($period['end']))->modify('-1 day')->format('Y-m-d'), date('Y-m-d'));
        $r = report_query($con, "SELECT
                SUM(first_d >= ?) AS new,
                SUM(first_d < ? AND last_d > ? - INTERVAL 12 MONTH) AS active,
                SUM(first_d < ? AND last_d <= ? - INTERVAL 12 MONTH AND last_d > ? - INTERVAL 24 MONTH) AS lybunt,
                SUM(first_d < ? AND last_d <= ? - INTERVAL 24 MONTH AND last_d > ? - INTERVAL 36 MONTH) AS sybunt,
                SUM(first_d < ? AND last_d <= ? - INTERVAL 36 MONTH) AS inactive
              FROM (SELECT donor, MIN(d) AS first_d, MAX(d) AS last_d FROM (" . REPORT_GIFTS_SQL . ") g WHERE d <= ? GROUP BY donor) x",
            'ssssssssssss', $period['start'], $period['start'], $asOf, $period['start'], $asOf, $asOf,
            $period['start'], $asOf, $asOf, $period['start'], $asOf, $asOf)[0];
        foreach ($out as $status => $_) { $out[$status][] = (int) $r[$status]; }
    }
    mysqli_close($con);
    return $out;
}

/** The four tiles: raised, donors who gave, retention (% of the previous window's donors who gave again), hours. */
function report_tiles(array $p) {
    $start = $p['periods'][0]['start'];
    $end = end($p['periods'])['end'];
    $len = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end));
    $prevStart = (new DateTimeImmutable($start))->sub($len)->format('Y-m-d');
    $con = connect();
    $raised = report_query($con, "SELECT (SELECT COALESCE(SUM(amount), 0) FROM donations WHERE donation_date >= ? AND donation_date < ?)
                                       + (SELECT COALESCE(SUM(estimated_value), 0) FROM non_cash_donations WHERE date_received >= ? AND date_received < ?) AS v",
                           'ssss', $start, $end, $start, $end)[0]['v'];
    $donors = report_query($con, "SELECT COUNT(DISTINCT donor) AS n FROM (" . REPORT_GIFTS_SQL . ") g WHERE d >= ? AND d < ?", 'ss', $start, $end)[0]['n'];
    $ret = report_query($con, "SELECT COUNT(*) AS before_n, SUM(again) AS again_n FROM (
                                 SELECT donor, MAX(d >= ?) AS again FROM (" . REPORT_GIFTS_SQL . ") g
                                 WHERE d < ? GROUP BY donor HAVING SUM(d >= ? AND d < ?) > 0) x",
                        'ssss', $start, $end, $prevStart, $start)[0];
    $hours = report_query($con, "SELECT COALESCE(SUM(hours), 0) AS v FROM volunteer_hours WHERE activity_date >= ? AND activity_date < ?", 'ss', $start, $end)[0]['v'];
    mysqli_close($con);
    return ['raised' => (float) $raised, 'donors' => (int) $donors, 'hours' => (float) $hours,
            'retention' => (int) $ret['before_n'] > 0 ? (int) $ret['again_n'] / (int) $ret['before_n'] * 100 : null];
}

/** Donors with the most volunteer hours in the range. */
function report_top_volunteers(array $p, $limit = 10) {
    $con = connect();
    $rows = report_query($con, "SELECT d.display_name AS name, SUM(v.hours) AS hours
                                FROM volunteer_hours v JOIN donor_summary d ON d.id = v.donor_id
                                WHERE v.activity_date >= ? AND v.activity_date < ?
                                GROUP BY v.donor_id ORDER BY hours DESC, name LIMIT ?",
                         'ssi', $p['periods'][0]['start'], end($p['periods'])['end'], $limit);
    mysqli_close($con);
    return $rows;
}

/** Campaigns for the Campaigns tab select, newest first: [id => name]. */
function report_campaigns() {
    $con = connect();
    $rows = report_query($con, "SELECT id, name FROM dbevents ORDER BY COALESCE(startDate, date) DESC, name");
    mysqli_close($con);
    $out = [];
    foreach ($rows as $r) { $out[(int) $r['id']] = (string) $r['name']; }
    return $out;
}

// A campaign name without its year, to find the same campaign in another year ("Giving Tuesday 2025" -> "giving tuesday").
function report_campaign_base($name) {
    return trim(preg_replace('/\s+/', ' ', preg_replace('/\b(19|20)\d{2}\b/', '', strtolower((string) $name))));
}

// Totals, gift count and hours for a set of campaign ids.
function report_campaign_totals(mysqli $con, array $ids) {
    if (!$ids) { return ['total' => 0.0, 'gifts' => 0, 'hours' => 0.0]; }
    $in = implode(',', array_map('intval', $ids));
    $r = report_query($con, "SELECT
            (SELECT COALESCE(SUM(amount), 0) FROM donations WHERE eventID IN ($in))
          + (SELECT COALESCE(SUM(estimated_value), 0) FROM non_cash_donations WHERE campaign_id IN ($in)) AS total,
            (SELECT COUNT(*) FROM donations WHERE eventID IN ($in)) + (SELECT COUNT(*) FROM non_cash_donations WHERE campaign_id IN ($in)) AS gifts,
            (SELECT COALESCE(SUM(hours), 0) FROM volunteer_hours WHERE campaign_id IN ($in)) AS hours")[0];
    return ['total' => (float) $r['total'], 'gifts' => (int) $r['gifts'], 'hours' => (float) $r['hours']];
}

/**
 * This year against last year. For one campaign, last year is the campaign with the same name (years left out)
 * that started the year before. For all campaigns, it is every campaign that started in each year.
 * Returns ['this' => [...], 'last' => [...] | null, 'this_label', 'last_label'].
 */
function report_campaign_compare($campaignId) {
    $y = (int) date('Y');
    $con = connect();
    $all = report_query($con, "SELECT id, name, YEAR(COALESCE(startDate, date)) AS yr FROM dbevents");
    if ($campaignId === 0) {
        $ids = fn($year) => array_map(fn($c) => (int) $c['id'], array_filter($all, fn($c) => (int) $c['yr'] === $year));
        $out = ['this' => report_campaign_totals($con, $ids($y)), 'last' => report_campaign_totals($con, $ids($y - 1)),
                'this_label' => "Campaigns started in $y", 'last_label' => 'Campaigns started in ' . ($y - 1), 'year' => $y];
    } else {
        $chosen = current(array_filter($all, fn($c) => (int) $c['id'] === $campaignId));
        $base = report_campaign_base($chosen['name']);
        $year = (int) $chosen['yr'];
        // Every campaign of that name from the year before counts (a campaign entered twice is summed, not picked at random).
        $prev = array_values(array_filter($all, fn($c) => (int) $c['id'] !== $campaignId && (int) $c['yr'] === $year - 1
                                                          && report_campaign_base($c['name']) === $base));
        $out = ['this' => report_campaign_totals($con, [$campaignId]),
                'last' => $prev ? report_campaign_totals($con, array_map(fn($c) => (int) $c['id'], $prev)) : null,
                'this_label' => $chosen['name'], 'last_label' => implode(' + ', array_column($prev, 'name')), 'year' => $year];
    }
    mysqli_close($con);
    return $out;
}

/** Least-squares line through the complete periods' values; null with fewer than two. Returns fn(index) => value. */
function report_trend(array $values, array $complete) {
    $pts = [];
    foreach ($values as $i => $v) { if ($complete[$i]) { $pts[] = [$i, (float) $v]; } }
    $n = count($pts);
    if ($n < 2) { return null; }
    $sx = array_sum(array_column($pts, 0)); $sy = array_sum(array_column($pts, 1));
    $sxx = array_sum(array_map(fn($q) => $q[0] * $q[0], $pts)); $sxy = array_sum(array_map(fn($q) => $q[0] * $q[1], $pts));
    $den = $n * $sxx - $sx * $sx;
    $slope = $den ? ($n * $sxy - $sx * $sy) / $den : 0.0;
    $icept = ($sy - $slope * $sx) / $n;
    return fn($i) => max(0.0, $icept + $slope * $i);
}

/** Dashboard Giving Trends: the last three months and the same months a year earlier, oldest first. */
function report_dashboard_months() {
    $first = (new DateTimeImmutable('first day of this month'))->modify('-2 months');
    $months = [];
    for ($i = 0; $i < 3; $i++) {
        $m = $first->modify("+$i months");
        $months[] = $m->modify('-1 year');
        $months[] = $m;
    }
    $con = connect();
    $out = [];
    foreach ($months as $m) {
        $s = $m->format('Y-m-d'); $e = $m->modify('+1 month')->format('Y-m-d');
        $r = report_query($con, "SELECT (SELECT COALESCE(SUM(amount), 0) FROM donations WHERE donation_date >= ? AND donation_date < ?) AS cash,
                                        (SELECT COALESCE(SUM(estimated_value), 0) FROM non_cash_donations WHERE date_received >= ? AND date_received < ?) AS noncash",
                          'ssss', $s, $e, $s, $e)[0];
        $out[] = ['label' => $m->format('M Y') . ($m->format('Y-m') === date('Y-m') ? '*' : ''), 'cash' => (float) $r['cash'], 'noncash' => (float) $r['noncash']];
    }
    mysqli_close($con);
    return $out;
}
