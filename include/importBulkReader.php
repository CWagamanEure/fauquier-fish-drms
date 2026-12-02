<?php
// Reads an uploaded bulk-import file into a workbook: every sheet of an .xlsx (or the one sheet of a .csv) as
// headings plus rows. Same cell handling as importReader.php, with the larger bulk limits. Prints nothing on load.
require_once __DIR__ . '/importReader.php';
require_once __DIR__ . '/importSources.php';

/** 0 -> A, 25 -> Z, 26 -> AA. */
function import_column_letter($i) {
    $s = '';
    for ($i = (int) $i; $i >= 0; $i = intdiv($i, 26) - 1) { $s = chr(65 + $i % 26) . $s; }
    return $s;
}

/** One grid (list of rows of cells) -> ['headers' => [...], 'rows' => [rowNumber => [heading => text]], 'error' => null|string]. */
function import_grid_to_rows(array $grid, $maxRows) {
    if (!$grid) { return ['headers' => [], 'rows' => [], 'error' => null]; }
    $headers = array_map(function ($h) {
        $h = trim((string) $h);
        return preg_replace('/^\xEF\xBB\xBF/', '', $h);
    }, array_shift($grid));
    // A column with data but no heading (a report's group label, a type column) is kept as "Column B" and so on;
    // an empty one stays unnamed and is ignored.
    foreach ($headers as $i => $h) {
        if ($h !== '') { continue; }
        foreach ($grid as $cells) {
            if (trim((string) ($cells[$i] ?? '')) !== '') { $headers[$i] = 'Column ' . import_column_letter($i); break; }
        }
    }
    $rows = [];
    $n = 1;
    foreach ($grid as $cells) {
        $n++;
        $row = [];
        foreach ($headers as $i => $h) {
            if ($h === '') { continue; }
            $v = trim((string) ($cells[$i] ?? ''));
            if (!isset($row[$h]) || $row[$h] === '') { $row[$h] = $v; }   // a heading used twice keeps its first non-empty value
        }
        if (implode('', $row) === '') { continue; }
        if (count($rows) >= $maxRows) { return ['headers' => $headers, 'rows' => [], 'error' => 'has more than ' . $maxRows . ' rows']; }
        $rows[$n] = $row;
    }
    return ['headers' => $headers, 'rows' => $rows, 'error' => null];
}

/** ['file' => name, 'sheets' => [name => ['headers', 'rows']], 'error' => null|string]. Empty sheets are left out. */
function import_read_workbook($path, $ext, $fileName = '') {
    $fail = function ($message) use ($fileName) { return ['file' => $fileName, 'sheets' => [], 'error' => $message]; };
    $grids = [];
    if ($ext === 'csv') {
        $grid = import_read_csv($path);
        if ($grid === null) { return $fail('The file could not be read.'); }
        $grids['Sheet1'] = $grid;
    } elseif ($ext === 'xlsx') {
        if (!class_exists('ZipArchive')) { return $fail('This server cannot read .xlsx files. Save the file as .csv and upload that instead.'); }
        foreach (import_xlsx_sheet_names($path) as $i => $name) {
            $grid = import_read_xlsx($path, $i, IMPORT_BULK_MAX_ROWS, IMPORT_BULK_MAX_PART_BYTES);
            if ($grid === false) { return $fail('The file is too large (sheet "' . $name . '" is over the limits).'); }
            if ($grid === null) {
                if ($i === 0) { return $fail('The file could not be read.'); }
                continue;   // an unreadable later sheet (a chart sheet, say) does not stop the others
            }
            $grids[$name] = $grid;
        }
    } else {
        return $fail('Upload a .csv or .xlsx file.');
    }
    $sheets = [];
    foreach ($grids as $name => $grid) {
        $parsed = import_grid_to_rows($grid, IMPORT_BULK_MAX_ROWS);
        if ($parsed['error'] !== null) { return $fail('Sheet "' . $name . '" ' . $parsed['error'] . '.'); }
        if ($parsed['headers'] && $parsed['rows']) { $sheets[$name] = ['headers' => $parsed['headers'], 'rows' => $parsed['rows']]; }
    }
    if (!$sheets) { return $fail('The file has no rows to import below the headings.'); }
    return ['file' => $fileName, 'sheets' => $sheets, 'error' => null];
}
