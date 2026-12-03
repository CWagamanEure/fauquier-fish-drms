<?php
// Data & Imports actions (POST only; the layout checks login and the CSRF token on every POST):
//   action=upload  type + file      -> read and check every row, store the batch, go to importPreview.php
//   action=import  batch            -> create the records for the ready rows; the rest wait in Needs review
//   action=cancel  batch            -> drop a checked batch without importing anything
//   action=skip    row              -> the row waits in Needs review so the rest of the file can be imported
//   action=discard row              -> a Needs review row is dropped (nothing is created)
//   action=add_donor row + donor    -> creates the donor the row could not find, then re-checks the row
//   action=force   row              -> a duplicate is imported anyway
//   action=fix     row + cells[...] -> the row's cells are replaced, re-checked and imported if they pass
//   action=bulk_upload files[]      -> each file is detected, converted and checked on its own, then importBulk.php
//   action=bulk_import bulk [file]  -> imports the checked batches of one bulk upload (one file, or all), donors first
//   action=bulk_cancel bulk [file]  -> drops the checked batches of one bulk upload (one file, or all)
// Every action checks import_can() for the batch's type.
require_once 'include/fishnet-layout.php';
require_once 'include/importReader.php';
require_once 'include/importBulkReader.php';
require_once 'database/dbImports.php';
require_once 'database/dbImportsBulk.php';
require_once 'database/dbDonors.php';
require_once 'include/permissions.php';
ini_set('display_errors', '0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

function import_back($page, array $query = [], $fragment = '') {
    header('Location: ' . $page . ($query ? '?' . http_build_query($query) : '') . $fragment, true, 303);
    exit;
}

function import_forbidden() {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'You do not have access to imports.';
    exit;
}

/** The files of a multi-file input as a list of ['name', 'extension', 'tmp', 'error', 'size'], leaving out empty slots. */
function bulk_uploaded_files($f) {
    if (!is_array($f) || !isset($f['name']) || !is_array($f['name'])) { return []; }
    $out = [];
    foreach ($f['name'] as $i => $name) {
        $err = (int) ($f['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) { continue; }
        $name = basename((string) $name);
        $out[] = ['name' => $name, 'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
                  'tmp' => (string) ($f['tmp_name'][$i] ?? ''), 'error' => $err, 'size' => (int) ($f['size'][$i] ?? 0)];
    }
    return $out;
}

/** One uploaded file, on its own: size and type checks, read, detect, convert, check, store. Returns bulk_process_file()'s result shape. */
function bulk_handle_upload(array $f, $bulkId, $user) {
    $fail = function ($message) use ($f) {
        return ['file' => $f['name'], 'ok' => false, 'source' => null, 'label' => '', 'error' => $message, 'ignored' => [], 'messages' => [], 'batches' => [], 'noaccess' => []];
    };
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > IMPORT_BULK_MAX_BYTES) {
        return $fail('The file is too big (' . (int) (IMPORT_BULK_MAX_BYTES / 1048576) . ' MB at most).');
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp'])) { return $fail('The file could not be uploaded. Choose it again.'); }
    $workbook = import_read_workbook($f['tmp'], $f['extension'], $f['name']);
    @unlink($f['tmp']);   // the file itself is never kept; only the checked rows are stored
    if ($workbook['error'] !== null) { return $fail($workbook['error']); }
    return bulk_process_file($workbook, $f['name'], $bulkId, $user);
}

$action = fish_str($_POST, 'action');
$user = auth_current_user()->get_id();

try {
    if ($action === 'bulk_import' || $action === 'bulk_cancel') {
        $bulkId = fish_str($_POST, 'bulk');
        if (!fish_can('data_import', 'edit')) { import_forbidden(); }
        if ($bulkId === '') { import_back('dataImports.php'); }
        if (!preg_match('/^[a-f0-9]{16}$/', $bulkId)) { import_forbidden(); }

        $batches = bulk_batches($bulkId, fish_str($_POST, 'file'), ['checked']);
        if (!$batches) { import_back('importBulk.php', ['bulk' => $bulkId]); }
        set_time_limit(900);
        ini_set('memory_limit', '1024M');
        foreach ($batches as $b) {   // donors come first in every file, so gifts, hours and contacts find them
            if (!import_can($b['import_type'])) { continue; }
            if ($action === 'bulk_cancel') { import_batch_cancel((int) $b['id']); }
            else { bulk_run_batch($b, $user); }
        }
        import_back('importBulk.php', ['bulk' => $bulkId, 'done' => $action === 'bulk_cancel' ? 'cancelled' : 'imported']);
    }

    if ($action === 'bulk_upload') {
        if (!fish_can('data_import', 'edit')) { import_forbidden(); }
        $files = bulk_uploaded_files($_FILES['files'] ?? null);
        if (!$files) { import_back('dataImports.php', ['import_error' => 'nofile']); }
        if (count($files) > IMPORT_BULK_MAX_FILES) { import_back('dataImports.php', ['import_error' => 'bulk_count']); }

        set_time_limit(900);
        ini_set('memory_limit', '1024M');
        $bulkId = bin2hex(random_bytes(8));
        $results = [];
        $names = [];
        foreach ($files as $f) {
            $base = $f['name'];
            for ($k = 2; isset($names[$f['name']]); $k++) { $f['name'] = $base . ' (' . $k . ')'; }
            $names[$f['name']] = true;
            $results[] = bulk_handle_upload($f, $bulkId, $user);
        }
        $_SESSION['bulk_results'] = [$bulkId => $results];
        import_back('importBulk.php', ['bulk' => $bulkId]);
    }

    if ($action === 'upload') {
        $type = fish_str($_POST, 'type');
        if (!isset(IMPORT_TYPES[$type])) { import_back('dataImports.php', ['import_error' => 'type']); }
        if (!import_can($type)) { import_forbidden(); }
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || !isset($f['error']) || is_array($f['error']) || $f['error'] === UPLOAD_ERR_NO_FILE) {
            import_back('dataImports.php', ['import_error' => 'nofile']);
        }
        if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > IMPORT_MAX_BYTES) {
            import_back('dataImports.php', ['import_error' => 'size']);
        }
        if (!is_uploaded_file($f['tmp_name'])) { import_back('dataImports.php', ['import_error' => 'nofile']); }
        $name = basename((string) $f['name']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $parsed = import_read_file($f['tmp_name'], $ext);
        @unlink($f['tmp_name']);   // the file itself is never kept; only the checked rows are stored
        if ($parsed['error'] !== null) {
            $_SESSION['import_message'] = $parsed['error'];
            import_back('dataImports.php', ['import_error' => 'file']);
        }
        $missing = import_missing_headers($type, $parsed['headers']);
        if ($missing) {
            $_SESSION['import_message'] = 'This does not look like the ' . IMPORT_TYPES[$type]['label']
                . ' template. Missing columns: ' . implode(', ', $missing) . '.';
            import_back('dataImports.php', ['import_error' => 'file']);
        }
        if (!$parsed['rows']) {
            $_SESSION['import_message'] = 'The file has no rows to import below the headings.';
            import_back('dataImports.php', ['import_error' => 'file']);
        }
        $batchId = import_batch_create($type, $name, $parsed['rows'], $user);
        if (!$batchId) { import_back('dataImports.php', ['import_error' => 'failed']); }
        import_back('importPreview.php', ['id' => $batchId]);
    }

    if ($action === 'import' || $action === 'cancel') {
        $batch = import_batch_get((int) fish_str($_POST, 'batch'));
        if (!$batch) { import_back('dataImports.php'); }
        if (!import_can($batch['import_type'])) { import_forbidden(); }
        if ($batch['status'] !== 'checked') { import_back('importPreview.php', ['id' => $batch['id']]); }
        if ($action === 'cancel') {
            if (!import_batch_cancel((int) $batch['id'])) { import_back('importPreview.php', ['id' => $batch['id']]); }
            $counts = import_batch_counts((int) $batch['id']);
            if (!empty($batch['bulk_id']) && count(bulk_batches($batch['bulk_id'], '', ['checked'])) > 0) {
                import_back('importBulk.php', ['bulk' => $batch['bulk_id']]);
            }
            import_back('dataImports.php', ['import_done' => 'cancelled', 'kept' => $counts['imported'], 'waiting' => $counts['review']]);

        }
        // Claim the batch so a double-clicked Import (or a resubmit) cannot run the rows twice. The session
        // stays open while the rows are saved (2000 rows at most), so a sign-out waits for it to finish.
        if (!import_batch_claim((int) $batch['id'])) { import_back('importPreview.php', ['id' => $batch['id']]); }
        set_time_limit(300);
        try {
            foreach (import_batch_rows((int) $batch['id'], ['ready']) as $row) {
                // A row that fails now (e.g. the donor was removed) moves to review; "Import anyway" rows skip the
                // duplicate check. One row's database error must not stop the rest of the file.
                try {
                    import_row_save($batch, $row, $user, $row['problem'] === IMPORT_FORCED);
                } catch (Throwable $e) {
                    error_log('import row ' . $row['id'] . ' failed: ' . $e->getMessage());
                    try { import_row_mark((int) $row['id'], 'error', 'Could not be checked or saved. Fix it (save without changes) to try again.', null, $user, null, $row['dup_key']); }
                    catch (Throwable $ignored) {}
                }
            }
        } finally {
            import_batch_set_status((int) $batch['id'], 'imported');
        }
        import_back('importPreview.php', ['id' => $batch['id'], 'done' => 1]);
    }

    if (in_array($action, ['skip', 'discard', 'force', 'fix', 'add_donor'], true)) {
        $row = import_row_get((int) fish_str($_POST, 'row'));
        $batch = $row ? import_batch_get((int) $row['batch_id']) : null;
        if (!$row || !$batch) { import_back('dataImports.php'); }
        if (!import_can($batch['import_type'])) { import_forbidden(); }
        $backTo = fish_str($_POST, 'back');
        $back = $backTo === 'preview' ? ['importPreview.php', ['id' => $batch['id']]]
              : ($backTo === 'bulk' && !empty($batch['bulk_id']) ? ['importBulk.php', ['bulk' => $batch['bulk_id']]] : ['dataImports.php', []]);
        $isReadyFix = $row['status'] === 'ready' && $action === 'fix' && $batch['status'] === 'checked';
        if (!$isReadyFix && !in_array($row['status'], ['error', 'duplicate', 'review'], true)) { import_back(...$back); }
        $fixPage = ['row' => $row['id']] + ($back[0] === 'importPreview.php' ? ['back' => 'preview'] : ($back[0] === 'importBulk.php' ? ['back' => 'bulk'] : []));
        // Skip and Discard only change a row still in the status this request read, so a row imported meanwhile stays imported.
        if ($action === 'skip') {
            $ok = $row['status'] === 'review' || import_row_move((int) $row['id'], $row['status'], 'review', $user, $row['status']);
            import_back($back[0], $back[1] + ['review' => $ok ? 'later' : 'failed']);
        }
        if ($action === 'discard') {
            $ok = import_row_move((int) $row['id'], $row['status'], 'skipped', $user);
            import_back($back[0], $back[1] + ['review' => $ok ? 'skipped' : 'failed']);
        }
        if ($action === 'force' && !import_row_is_duplicate($row)) { import_back(...$back); }
        if ($action === 'add_donor') {
            if (!fish_can('donors', 'edit') || !import_row_needs_donor($batch['import_type'], $row)) { import_back('importFix.php', $fixPage); }
            $form = donor_form_from_post($_POST, ['type' => 'Individual']);
            $errors = donor_form_validate($form);
            $same = $errors ? null : import_donor_by_email($form['email']);
            if ($same) {
                $errors[] = 'Donor ID ' . (int) $same['id'] . ' already uses this email' . ((int) $same['is_active'] ? '' : ' (deactivated: reactivate it on the donor profile)')
                          . '. Put that Donor ID in the row above instead of adding a new donor.';
            }
            // Claim the row first so a double-clicked submit cannot add the donor twice.
            $claimed = !$errors && import_row_move((int) $row['id'], $row['status'], 'saving', $user);
            $donorId = $claimed ? donor_create($form, $user) : false;
            if (!$donorId) {
                if ($claimed) { import_row_move((int) $row['id'], 'saving', $row['status'], $user, $row['review_kind']); }
                $_SESSION['import_donor_form'] = ['row' => (int) $row['id'], 'form' => $form,
                    'errors' => $errors ?: [$claimed ? 'The donor could not be saved. Please try again.' : 'This row was already being saved. Reload the page.']];
                import_back('importFix.php', $fixPage + ['donor' => 'failed'], '#add-donor');
            }
            $cells = import_cells($batch['import_type'], $row['data']);
            $cells['Donor ID'] = (string) $donorId;
            $row['data'] = import_row_set_data((int) $row['id'], $batch['import_type'], $cells);
            import_row_move((int) $row['id'], 'saving', $row['status'], $user, $row['review_kind']);
            $back[1] += ['donor_added' => $donorId];
        }
        if ($action === 'fix') {
            $cells = isset($_POST['cells']) && is_array($_POST['cells']) ? $_POST['cells'] : [];
            $row['data'] = import_row_set_data((int) $row['id'], $batch['import_type'], array_map(fn($v) => is_string($v) ? $v : '', $cells));
        }
        if ($batch['status'] === 'checked' && $row['status'] !== 'review') {
            // Still at the preview step: re-check only (same checks as the upload, including the other rows of
            // the file); Import creates the record with the rest.
            $seen = import_batch_keys((int) $batch['id'], (int) $row['id']);
            $r = import_check_full($batch['import_type'], import_cells($batch['import_type'], $row['data']), $seen, (int) $row['sheet_row']);
            $status = $action === 'force' && $r['status'] !== 'error' ? 'ready' : $r['status'];
            $note = $status === 'ready' ? ($action === 'force' ? IMPORT_FORCED : null) : implode('; ', $r['errors']);
            import_row_mark((int) $row['id'], $status, $note, null, $user, $r['match'], $r['key']);
            // If Import claimed the batch meanwhile, a row made ready here would never be imported: send it to review.
            $now = import_batch_get((int) $batch['id']);
            if ($now && $now['status'] !== 'checked' && $status === 'ready') {
                import_row_mark((int) $row['id'], $action === 'force' ? 'duplicate' : 'error', 'The file was imported while this row was being changed. Use Fix or Import anyway again.', null, $user, $r['match'], $r['key']);
            }
            if ($action === 'add_donor' && $status !== 'ready') {
                import_back('importFix.php', $fixPage + ['failed' => 1, 'donor_added' => $back[1]['donor_added']]);
            }
            import_back(...$back);
        }
        $result = import_row_save($batch, $row, $user, $action === 'force');
        if ($result['ok']) { import_back($back[0], $back[1] + ['review' => 'imported']); }
        if ($action === 'fix' || $action === 'add_donor') {
            import_back('importFix.php', $fixPage + ['failed' => 1] + array_intersect_key($back[1], ['donor_added' => 1]));
        }
        import_back($back[0], $back[1] + ['review' => 'failed']);
    }
} catch (mysqli_sql_exception $e) {
    error_log('importHandler ' . $action . ' failed: ' . $e->getMessage());
    import_back('dataImports.php', ['import_error' => 'failed']);
}

http_response_code(400);
echo 'Unknown action.';
