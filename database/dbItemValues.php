<?php
// Item values per category and fiscal year (UF2-170). The fiscal year is the calendar year; the oldest listed year
// also covers every earlier year. Every statement is prepared, and a category or year from the request is checked
// against DONATION_CATEGORY_LABELS / item_value_years before any query.
require_once __DIR__ . '/dbinfo.php';
require_once __DIR__ . '/dbDonations.php';

const ITEM_VALUE_PER = ['item' => 'item', 'lb' => 'lb'];
const ITEM_VALUE_SCOPES = ['blank' => 'Only blank ones', 'all' => 'All items'];
const ITEM_VALUE_COLUMN_MAX = '9999999999.99';

function item_values_years() {
    $con = connect();
    $years = array_map('intval', array_column(
        $con->query('SELECT fiscal_year FROM item_value_years ORDER BY fiscal_year')->fetch_all(MYSQLI_ASSOC), 'fiscal_year'));
    mysqli_close($con);
    return $years;
}

function item_values_year_label(array $years, $year) {
    return $years && $year === $years[0] ? $year . ' and earlier' : (string) $year;
}

function item_values_year_range(array $years, $year) {
    $i = array_search($year, $years, true);
    return ['after' => $i > 0 ? $years[$i - 1] . '-12-31' : null, 'through' => $year . '-12-31'];
}

function item_values_range_sql(array $range) {
    return $range['after'] === null
        ? [' AND date_received <= ?', 's', [$range['through']]]
        : [' AND date_received > ? AND date_received <= ?', 'ss', [$range['after'], $range['through']]];
}

function item_values_pick_year(array $years, $requested) {
    if (is_string($requested) && ctype_digit($requested) && in_array((int) $requested, $years, true)) {
        return (int) $requested;
    }
    $now = (int) date('Y');
    foreach ($years as $y) {
        if ($now <= $y) { return $y; }
    }
    return $years ? end($years) : null;
}

function item_values_all_rates() {
    $con = connect();
    $rows = $con->query('SELECT fiscal_year, category, value, per FROM item_value_year_rates')->fetch_all(MYSQLI_ASSOC);
    mysqli_close($con);
    $rates = [];
    foreach ($rows as $r) {
        $rates[(int) $r['fiscal_year']][$r['category']] = ['value' => (float) $r['value'], 'per' => $r['per']];
    }
    return $rates;
}

function item_values_list(array $years, $year) {
    $rows = [];
    foreach (DONATION_CATEGORY_LABELS as $key => $label) {
        $rows[$key] = ['label' => $label, 'items' => 0, 'blank' => 0, 'value' => null, 'per' => 'item'];
    }
    [$where, $types, $params] = item_values_range_sql(item_values_year_range($years, $year));
    $con = connect();
    $stmt = $con->prepare("SELECT category, COUNT(*) AS items, SUM(estimated_value IS NULL) AS blank
                             FROM non_cash_donations WHERE 1 = 1$where GROUP BY category");
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if (isset($rows[$r['category']])) {
            $rows[$r['category']]['items'] = (int) $r['items'];
            $rows[$r['category']]['blank'] = (int) $r['blank'];
        }
    }
    $stmt->close();
    $stmt = $con->prepare('SELECT category, value, per FROM item_value_year_rates WHERE fiscal_year = ?');
    $stmt->bind_param('i', $year);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if (isset($rows[$r['category']])) {
            $rows[$r['category']]['value'] = (float) $r['value'];
            $rows[$r['category']]['per'] = $r['per'];
        }
    }
    $stmt->close();
    mysqli_close($con);
    return $rows;
}

function item_values_read_post(array $post, array $years) {
    $year = is_string($post['year'] ?? null) && ctype_digit($post['year']) ? (int) $post['year'] : 0;
    $category = is_string($post['category'] ?? null) ? $post['category'] : '';
    $value = is_string($post['value'] ?? null) ? trim($post['value']) : '';
    $per = is_string($post['per'] ?? null) ? $post['per'] : '';
    $scope = is_string($post['scope'] ?? null) ? $post['scope'] : '';
    if (!in_array($year, $years, true)) { return 'Choose a year from the list.'; }
    if (!isset(DONATION_CATEGORY_LABELS[$category])) { return 'Choose a category from the list.'; }
    if (!preg_match(DONATION_NUMBER_PATTERN, $value) || (float) $value > DONATION_MONEY_MAX) {
        return 'Enter a value like 2.50 (no $ sign, at most two decimals).';
    }
    if (!isset(ITEM_VALUE_PER[$per])) { return 'Choose per item or per lb.'; }
    if (!isset(ITEM_VALUE_SCOPES[$scope])) { return 'Choose which items to apply it to.'; }
    return [$year, $category, $value, $per, $scope];
}

// Saves the rate and sets estimated_value = rate x quantity (per item) or x weight_lbs (per lb) on the year's gifts
// in one transaction; 'blank' only fills gifts with no value. The rate is CAST to DECIMAL so the multiply and ROUND
// are exact (a plain string bind multiplies in DOUBLE and rounds some half cents down, e.g. 1.25 x 2.50 = 3.12).
// Returns ['updated', 'skipped' (per lb gifts with no weight)] or ['too_large' => true], saving nothing then.
function item_values_apply(array $years, $year, $category, $value, $per, $scope, $userId) {
    $measure = $per === 'lb' ? 'weight_lbs' : 'quantity';
    $blankOnly = $scope === 'blank' ? ' AND estimated_value IS NULL' : '';
    [$inYear, $rangeTypes, $rangeParams] = item_values_range_sql(item_values_year_range($years, $year));
    $con = connect();
    $con->begin_transaction();
    try {
        $stmt = $con->prepare("SELECT COUNT(*) AS n,
                                      COALESCE(CAST(? AS DECIMAL(12,2)) * MAX($measure) > " . ITEM_VALUE_COLUMN_MAX . ", 0) AS too_large
                                 FROM non_cash_donations
                                WHERE category = ? AND $measure IS NOT NULL$blankOnly$inYear");
        $stmt->bind_param('ss' . $rangeTypes, $value, $category, ...$rangeParams);
        $stmt->execute();
        $check = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ((int) $check['too_large'] === 1) {
            $con->rollback();
            mysqli_close($con);
            return ['too_large' => true];
        }
        $updated = (int) $check['n'];

        $stmt = $con->prepare('INSERT INTO item_value_year_rates (fiscal_year, category, value, per, updated_by) VALUES (?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE value = ?, per = ?, updated_by = ?');
        $stmt->bind_param('isssssss', $year, $category, $value, $per, $userId, $value, $per, $userId);
        $stmt->execute();
        $stmt->close();

        $stmt = $con->prepare("UPDATE non_cash_donations SET estimated_value = ROUND(CAST(? AS DECIMAL(12,2)) * $measure, 2)
                                WHERE category = ? AND $measure IS NOT NULL$blankOnly$inYear");
        $stmt->bind_param('ss' . $rangeTypes, $value, $category, ...$rangeParams);
        $stmt->execute();
        $stmt->close();

        $skipped = 0;
        if ($per === 'lb') {
            $stmt = $con->prepare("SELECT COUNT(*) AS n FROM non_cash_donations
                                    WHERE category = ? AND weight_lbs IS NULL$blankOnly$inYear");
            $stmt->bind_param('s' . $rangeTypes, $category, ...$rangeParams);
            $stmt->execute();
            $skipped = (int) $stmt->get_result()->fetch_assoc()['n'];
            $stmt->close();
        }
        $con->commit();
    } catch (mysqli_sql_exception $e) {
        $con->rollback();
        mysqli_close($con);
        throw $e;
    }
    mysqli_close($con);
    return ['updated' => $updated, 'skipped' => $skipped];
}

function item_values_next_year(array $years) {
    return $years ? end($years) + 1 : (int) date('Y');
}

function item_values_can_add_year(array $years) {
    return item_values_next_year($years) <= (int) date('Y') + 1;
}

function item_values_add_year($userId) {
    $con = connect();
    $con->begin_transaction();
    try {
        $max = $con->query('SELECT MAX(fiscal_year) AS y FROM item_value_years FOR UPDATE')->fetch_assoc()['y'];
        $next = $max === null ? (int) date('Y') : (int) $max + 1;
        if ($next > (int) date('Y') + 1) {
            $con->rollback();
            mysqli_close($con);
            return null;
        }
        $stmt = $con->prepare('INSERT IGNORE INTO item_value_years (fiscal_year, created_by) VALUES (?, ?)');
        $stmt->bind_param('is', $next, $userId);
        $stmt->execute();
        $stmt->close();
        $con->commit();
    } catch (mysqli_sql_exception $e) {
        $con->rollback();
        mysqli_close($con);
        throw $e;
    }
    mysqli_close($con);
    return $next;
}
