<?php
// Item values page (UF2-170): a dollar value per non-cash category, applied to the gifts in that category.
// Every statement is prepared. The category list is DONATION_CATEGORY_LABELS (the ENUM keys of
// non_cash_donations.category); a key from the request is checked against it before any query.
require_once __DIR__ . '/dbinfo.php';
require_once __DIR__ . '/dbDonations.php';   // DONATION_CATEGORY_LABELS, DONATION_NUMBER_PATTERN, DONATION_MONEY_MAX

const ITEM_VALUE_PER = ['item' => 'item', 'lb' => 'lb'];
const ITEM_VALUE_SCOPES = ['blank' => 'Only blank ones', 'all' => 'All items'];
const ITEM_VALUE_COLUMN_MAX = '9999999999.99';   // largest non_cash_donations.estimated_value, DECIMAL(12,2)

// One row per category, in DONATION_CATEGORY_LABELS order:
// [key => ['label', 'items' (gift rows), 'blank' (rows with no estimated value), 'value' (null if never set), 'per']].
function item_values_list() {
    $rows = [];
    foreach (DONATION_CATEGORY_LABELS as $key => $label) {
        $rows[$key] = ['label' => $label, 'items' => 0, 'blank' => 0, 'value' => null, 'per' => 'item'];
    }
    $con = connect();
    $result = $con->query('SELECT category, COUNT(*) AS items, SUM(estimated_value IS NULL) AS blank
                             FROM non_cash_donations GROUP BY category');
    foreach ($result->fetch_all(MYSQLI_ASSOC) as $r) {
        if (isset($rows[$r['category']])) {
            $rows[$r['category']]['items'] = (int) $r['items'];
            $rows[$r['category']]['blank'] = (int) $r['blank'];
        }
    }
    $result = $con->query('SELECT category, value, per FROM non_cash_category_values');
    foreach ($result->fetch_all(MYSQLI_ASSOC) as $r) {
        if (isset($rows[$r['category']])) {
            $rows[$r['category']]['value'] = (float) $r['value'];
            $rows[$r['category']]['per'] = $r['per'];
        }
    }
    mysqli_close($con);
    return $rows;
}

// Check the posted form. Returns [category, value, per, scope] or a short error message string.
function item_values_read_post(array $post) {
    $category = is_string($post['category'] ?? null) ? $post['category'] : '';
    $value = is_string($post['value'] ?? null) ? trim($post['value']) : '';
    $per = is_string($post['per'] ?? null) ? $post['per'] : '';
    $scope = is_string($post['scope'] ?? null) ? $post['scope'] : '';
    if (!isset(DONATION_CATEGORY_LABELS[$category])) { return 'Choose a category from the list.'; }
    if (!preg_match(DONATION_NUMBER_PATTERN, $value) || (float) $value > DONATION_MONEY_MAX) {
        return 'Enter a value like 2.50 (no $ sign, at most two decimals).';
    }
    if (!isset(ITEM_VALUE_PER[$per])) { return 'Choose per item or per lb.'; }
    if (!isset(ITEM_VALUE_SCOPES[$scope])) { return 'Choose which items to apply it to.'; }
    return [$category, $value, $per, $scope];
}

// Save the category's value and write estimated_value = value x quantity (per item) or value x weight_lbs
// (per lb) on its gifts, in one transaction. scope 'blank' only fills gifts with no estimated value yet.
// Gifts with no weight (recorded before UF2-124) are skipped when the value is per lb.
// The value is cast to DECIMAL in SQL so the multiplication and ROUND are exact (a string bind alone would make
// MariaDB multiply in DOUBLE and round some half cents down, e.g. 1.25 x 2.50 = 3.12).
// Returns ['updated' => gifts written (matched, even if the value was already the same), 'skipped' => n],
// or ['too_large' => true] when value x the largest quantity/weight would not fit estimated_value DECIMAL(12,2);
// nothing is saved in that case.
function item_values_apply($category, $value, $per, $scope, $userId) {
    // The column names below are fixed text chosen by $per, which was checked against ITEM_VALUE_PER.
    $measure = $per === 'lb' ? 'weight_lbs' : 'quantity';
    $blankOnly = $scope === 'blank' ? ' AND estimated_value IS NULL' : '';
    $con = connect();
    $con->begin_transaction();
    try {
        $stmt = $con->prepare("SELECT COUNT(*) AS n,
                                      COALESCE(CAST(? AS DECIMAL(12,2)) * MAX($measure) > " . ITEM_VALUE_COLUMN_MAX . ", 0) AS too_large
                                 FROM non_cash_donations
                                WHERE category = ? AND $measure IS NOT NULL$blankOnly");
        $stmt->bind_param('ss', $value, $category);
        $stmt->execute();
        $check = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ((int) $check['too_large'] === 1) {
            $con->rollback();
            mysqli_close($con);
            return ['too_large' => true];
        }
        $updated = (int) $check['n'];

        $stmt = $con->prepare('INSERT INTO non_cash_category_values (category, value, per, updated_by) VALUES (?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE value = ?, per = ?, updated_by = ?');
        $stmt->bind_param('sssssss', $category, $value, $per, $userId, $value, $per, $userId);
        $stmt->execute();
        $stmt->close();

        $stmt = $con->prepare("UPDATE non_cash_donations SET estimated_value = ROUND(CAST(? AS DECIMAL(12,2)) * $measure, 2)
                                WHERE category = ? AND $measure IS NOT NULL$blankOnly");
        $stmt->bind_param('ss', $value, $category);
        $stmt->execute();
        $stmt->close();

        $skipped = 0;
        if ($per === 'lb') {
            $stmt = $con->prepare("SELECT COUNT(*) AS n FROM non_cash_donations
                                    WHERE category = ? AND weight_lbs IS NULL$blankOnly");
            $stmt->bind_param('s', $category);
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
