<?php
// Bulk import data layer (importHandler.php bulk_* actions, importBulk.php). A bulk file is read into a workbook,
// matched to a source (include/importSources.php), converted to the template rows of the single-template
// importer and stored as one import_batches row per type (migration 024 adds the bulk columns). Rows are checked
// with the same import_check_full() as a single import, so the review, Fix, Import anyway, Skip and save steps
// are shared. On top of that this file adds what a whole dump needs:
//   * donor matching on name, email, phone and address (bulk_match_donor): the same person is reused, a person
//     who matches on some details and differs on others goes to review, and a new person is created;
//   * gifts, hours and contacts whose donor is created by the same file are "ready" instead of errors
//     (they are re-checked when saved, and donors are always imported first).
// Every statement is prepared.
require_once __DIR__ . '/dbImports.php';
require_once __DIR__ . '/../include/importSources.php';

// ---------- donor matching ----------

function bulk_person_name($isOrg, $first, $last, $org) {
    $name = $isOrg ? (string) $org : trim((string) $first . ' ' . (string) $last);
    return strtolower(preg_replace('/\s+/', ' ', trim($name)));
}

/**
 * Compares a checked donors form with the donors already in FISH Net. Returns
 * ['kind' => 'none'|'exact'|'conflict', 'id' => donor id|null, 'why' => message].
 * A donor is a candidate when email, name or phone matches. Of the details both sides have (email, name,
 * phone, street or else ZIP): all equal is "exact" (reuse, add nothing); any different is "conflict" (review).
 */
function bulk_match_donor(array $form) {
    $isOrg = in_array($form['type'], DONOR_CONTACT_TYPES, true);
    $email = strtolower((string) $form['email']);
    $name  = bulk_person_name($isOrg, $form['first'], $form['last'], $form['org_name']);
    $pname = $isOrg ? '' : $name;
    $oname = $isOrg ? $name : '';
    $phone = donor_phone_digits($form['phone']);
    $street = strtolower(trim((string) $form['street']));
    $zip = substr(trim((string) $form['zip']), 0, 5);

    $con = connect();

    $stmt = $con->prepare("SELECT id, donor_type, `first`, `last`, org_name, email, phone, street, zip FROM donor_summary
        WHERE is_active = 1 AND is_anonymous = 0 AND id <> ? AND (
              (? <> '' AND LOWER(COALESCE(email, '')) = ?)
           OR (? <> '' AND LOWER(TRIM(CONCAT_WS(' ', `first`, `last`))) = ?)
           OR (? <> '' AND LOWER(COALESCE(org_name, '')) = ?)
           OR (? <> '' AND REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '') = ?))
        ORDER BY id LIMIT 25");
    $anon = DONOR_ANONYMOUS_ID;
    $stmt->bind_param('issssssss', $anon, $email, $email, $pname, $pname, $oname, $oname, $phone, $phone);
    $stmt->execute();
    $candidates = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    mysqli_close($con);

    $best = null;
    foreach ($candidates as $c) {
        $cOrg = in_array($c['donor_type'], ['organization', 'foundation'], true);
        $cmp = function ($a, $b) { return ($a === '' || $b === '') ? null : $a === $b; };
        $cStreet = strtolower(trim((string) $c['street']));
        $addr = ($street !== '' && $cStreet !== '') ? $street === $cStreet : $cmp($zip, substr(trim((string) $c['zip']), 0, 5));
        $checks = [
            'email' => $cmp($email, strtolower((string) $c['email'])),
            'name' => $cmp($name, bulk_person_name($cOrg, $c['first'], $c['last'], $c['org_name'])),
            'phone' => $cmp($phone, donor_phone_digits($c['phone'])),
            'address' => $addr,
        ];
        $same = array_keys(array_filter($checks, function ($v) { return $v === true; }));
        $diff = array_keys(array_filter($checks, function ($v) { return $v === false; }));
        if (!array_intersect($same, ['email', 'name', 'phone'])) { continue; }   // a street alone is not a person
        $score = count($same) - 2 * count($diff);
        if ($best === null || $score > $best['score']) {
            $best = ['score' => $score, 'id' => (int) $c['id'], 'same' => $same, 'diff' => $diff];
        }
    }
    if ($best === null) { return ['kind' => 'none', 'id' => null, 'why' => '']; }
    if (!$best['diff']) {
        return ['kind' => 'exact', 'id' => $best['id'], 'why' => 'Already in FISH Net (donor #' . $best['id'] . '); not added again.'];
    }
    return ['kind' => 'conflict', 'id' => $best['id'],
            'why' => 'Looks like donor #' . $best['id'] . ' (same ' . implode(', ', $best['same']) . ') but the ' . implode(', ', $best['diff'])
                   . ' differ. Use Fix to correct the row, Import anyway to add it as a new donor, or Skip.'];
}

/** Applies the donor matching rule to one checked donors row. $new collects the people this file will create. */
function bulk_apply_donor_rule(array $r, array &$new) {
    if ($r['status'] === 'error') { return $r; }
    $fileDuplicate = $r['status'] === 'duplicate' && $r['match'] === null;
    $m = bulk_match_donor($r['form']);
    if ($fileDuplicate && $m['kind'] === 'none') { return $r; }
    if ($m['kind'] === 'exact') {
        $r['status'] = 'skipped'; $r['errors'] = [$m['why']]; $r['match'] = $m['id'];
    } elseif ($m['kind'] === 'conflict') {
        $r['status'] = 'duplicate'; $r['errors'] = [$m['why']]; $r['match'] = $m['id'];
    } else {
        $r['status'] = 'ready'; $r['errors'] = []; $r['match'] = null;
        $f = $r['form'];
        $isOrg = in_array($f['type'], DONOR_CONTACT_TYPES, true);
        if ($f['email'] !== '') { $new['email'][strtolower($f['email'])] = true; }
        $name = bulk_person_name($isOrg, $f['first'], $f['last'], $f['org_name']);
        if ($name !== '') { $new['name'][$name] = true; }
    }
    return $r;
}

/**
 * A gift, shift or contact whose only problem is that its donor is not in FISH Net yet, but whose donor is a new
 * person in this same file, is ready: donors are imported first and the row is checked again when it is saved.
 */
function bulk_pending_donor_rule($type, array $cells, array $r, array $pending) {
    if ($r['status'] !== 'error') { return $r; }
    $notFound = array_values(array_filter($r['errors'], function ($e) { return strpos($e, 'No active donor found for') === 0; }));
    if (!$notFound || array_diff($r['errors'], $notFound)) { return $r; }
    if ($cells['Donor ID'] !== '') { return $r; }
    $cols = ['cash' => ['Donor email', 'Donor first name', 'Donor last name'], 'noncash' => ['Donor email', 'Donor first name', 'Donor last name'],
             'volunteer' => ['Volunteer email', 'First name', 'Last name'], 'comms' => ['Donor email', 'First name', 'Last name']][$type] ?? null;
    if ($cols === null) { return $r; }
    $email = strtolower($cells[$cols[0]]);
    $name = bulk_person_name(false, $cells[$cols[1]], $cells[$cols[2]], '');
    $org = $type === 'cash' ? bulk_person_name(true, '', '', $cells['Donor organization']) : '';
    $hit = $email !== '' ? isset($pending['email'][$email]) : ($org !== '' ? isset($pending['name'][$org]) : ($name !== '' && isset($pending['name'][$name])));
    if (!$hit) { return $r; }
    $r['status'] = 'ready'; $r['errors'] = [];
    return $r;
}

// ---------- checking and storing one file ----------

/** Checks every row of one type; returns [rowNumber => [cells, result]] and the updated $pending donors. */
function bulk_check_type($type, array $rows, array $pending) {
    $seen = [];
    $checked = [];
    foreach ($rows as $n => $row) {
        $cells = import_cells($type, $row);
        if (import_is_example($type, $cells)) { continue; }
        $r = import_check_full($type, $cells, $seen, $n);
        $r = $type === 'donors' ? bulk_apply_donor_rule($r, $pending) : bulk_pending_donor_rule($type, $cells, $r, $pending);
        $checked[$n] = [$cells, $r];
    }
    return [$checked, $pending];
}

/** Stores all batches of one file in a single transaction. Returns [type => batch id], or false on a database error. */
function bulk_insert_batches(array $sets, $fileName, $bulkId, $sourceKey, array $ignored, $user) {
    $con = null;
    try {
        $con = connect();
        $con->begin_transaction();
        $ids = [];
        $name = mb_substr($fileName, 0, 255, 'UTF-8');
        $ignoredText = $ignored ? mb_substr(implode(', ', $ignored), 0, 5000, 'UTF-8') : null;
        foreach ($sets as $type => $checked) {
            $stmt = $con->prepare('INSERT INTO import_batches (import_type, file_name, rows_total, uploaded_by, bulk_id, source, source_file, ignored_columns)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $total = count($checked);
            $stmt->bind_param('ssisssss', $type, $name, $total, $user, $bulkId, $sourceKey, $name, $ignoredText);
            $stmt->execute();
            $batchId = (int) $con->insert_id;
            $stmt->close();
            $stmt = $con->prepare('INSERT INTO import_rows (batch_id, sheet_row, data, status, problem, match_id, dup_key) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($checked as $n => [$cells, $r]) {
                $json = json_encode($cells, JSON_UNESCAPED_UNICODE);
                $problem = $r['errors'] ? implode('; ', $r['errors']) : null;
                $match = $r['match'];
                $key = $r['key'] === null ? null : mb_substr($r['key'], 0, 512, 'UTF-8');
                $stmt->bind_param('iisssis', $batchId, $n, $json, $r['status'], $problem, $match, $key);
                $stmt->execute();
            }
            $stmt->close();
            $ids[$type] = $batchId;
        }
        $con->commit();
        mysqli_close($con);
        return $ids;
    } catch (mysqli_sql_exception $e) {
        error_log('bulk_insert_batches failed: ' . $e->getMessage());
        if ($con instanceof mysqli) { try { $con->rollback(); } catch (Throwable $ignore) {} }
        return false;
    }
}

/**
 * One file, start to finish: detect the source, convert, check, store. Never throws and never touches another
 * file. Returns ['file', 'ok', 'source', 'label', 'error', 'ignored' => [...], 'batches' => [type => id], 'noaccess' => [types]].
 */
function bulk_process_file(array $workbook, $fileName, $bulkId, $user) {
    $out = ['file' => $fileName, 'ok' => false, 'source' => null, 'label' => '', 'error' => null, 'ignored' => [], 'messages' => [], 'batches' => [], 'noaccess' => []];
    try {
        [$source, $error] = import_detect_source($workbook);
        if (!$source) { $out['error'] = $error; return $out; }
        $out['source'] = $source['key'];
        $out['label'] = $source['label'];
        $conv = $source['convert']($workbook);
        $out['ignored'] = array_values(array_unique(array_map('strval', $conv['ignored'] ?? [])));
        $out['messages'] = array_values(array_map('strval', $conv['messages'] ?? []));
        $rowsByType = [];
        foreach (($conv['rows'] ?? []) as $type => $rows) {
            if (!isset(IMPORT_TYPES[$type]) || !is_array($rows) || !$rows) { continue; }
            if (!import_can($type)) { $out['noaccess'][] = $type; continue; }
            $rowsByType[$type] = $rows;
        }
        if (!$rowsByType) {
            $out['error'] = $out['noaccess'] ? 'Your account cannot import the kinds of data in this file.' : 'No rows could be read from this file.';
            return $out;
        }
        $sets = [];
        $pending = ['email' => [], 'name' => []];
        foreach (IMPORT_BULK_TYPE_ORDER as $type) {
            if (!isset($rowsByType[$type])) { continue; }
            [$checked, $pending] = bulk_check_type($type, $rowsByType[$type], $pending);
            if ($checked) { $sets[$type] = $checked; }
        }
        if (!$sets) { $out['error'] = 'The file only holds the template example rows.'; return $out; }
        $ids = bulk_insert_batches($sets, $fileName, $bulkId, $source['key'], $out['ignored'], $user);
        if ($ids === false) { $out['error'] = 'The file could not be saved. Try again.'; return $out; }
        $out['batches'] = $ids;
        $out['ok'] = true;
    } catch (Throwable $e) {
        error_log('bulk_process_file ' . $fileName . ' failed: ' . $e->getMessage());
        $out['error'] = 'The file could not be checked. Try again.';
    }
    return $out;
}

// ---------- reading and importing batches ----------

/** Batches of one bulk upload (optionally one file, optionally some statuses), donors first. */
function bulk_batches($bulkId, $file = '', array $statuses = []) {
    $sql = 'SELECT * FROM import_batches WHERE bulk_id = ?';
    $types = 's';
    $values = [$bulkId];
    if ($file !== '') { $sql .= ' AND source_file = ?'; $types .= 's'; $values[] = $file; }
    if ($statuses) {
        $sql .= ' AND status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        $types .= str_repeat('s', count($statuses));
        $values = array_merge($values, $statuses);
    }
    $sql .= " ORDER BY source_file, FIELD(import_type, 'donors', 'cash', 'noncash', 'volunteer', 'comms'), id";
    $con = connect();
    $stmt = $con->prepare($sql);
    $stmt->bind_param($types, ...$values);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    mysqli_close($con);
    return $rows;
}

/** Imports one checked batch the way importHandler.php does for a single import (claim, save ready rows, close). */
function bulk_run_batch(array $batch, $user) {
    if (!import_batch_claim((int) $batch['id'])) { return; }
    try {
        foreach (import_batch_rows((int) $batch['id'], ['ready']) as $row) {
            try {
                import_row_save($batch, $row, $user, $row['problem'] === IMPORT_FORCED);
            } catch (Throwable $e) {
                error_log('bulk import row ' . $row['id'] . ' failed: ' . $e->getMessage());
                try { import_row_mark((int) $row['id'], 'error', 'Could not be checked or saved. Fix it (save without changes) to try again.', null, $user, null, $row['dup_key']); }
                catch (Throwable $ignored) {}
            }
        }
    } finally {
        import_batch_set_status((int) $batch['id'], 'imported');
    }
}
