<?php
// Bulk import sources: the sites whose data dumps FISH NET can read. Prints nothing on load.
//
// A source is an array with:
//   key     short id stored in import_batches.source
//   label   name shown to the user
//   detect  fn(array $workbook): int   confidence 0-100 that the file came from this site
//   convert fn(array $workbook): array ['rows' => [type => [rowNumber => [template heading => text]]],
//                                       'ignored' => [column names that were not imported]]
//           type is one of IMPORT_TYPES (donors, cash, noncash, volunteer, comms); the rows must use the
//           headings of that type's template so the existing checks, previews and saves work unchanged.
//
// $workbook is ['file' => name, 'sheets' => [sheet name => ['headers' => [...], 'rows' => [n => [heading => text]]]]]
// (a .csv is one sheet called "Sheet1"). Register a source with import_source_register().

const IMPORT_SOURCE_MIN_SCORE = 50;   // detect() must reach this for a source to count as a match

// Everything bulk-specific that limits a file (the single-template importer keeps its own, smaller limits).
const IMPORT_BULK_MAX_FILES = 10;
const IMPORT_BULK_MAX_BYTES = 15 * 1024 * 1024;       // per file
const IMPORT_BULK_MAX_ROWS = 20000;                   // per sheet
const IMPORT_BULK_MAX_PART_BYTES = 100 * 1024 * 1024; // one unzipped part of an .xlsx
const IMPORT_BULK_TYPE_ORDER = ['donors', 'cash', 'noncash', 'volunteer', 'comms'];   // donors first: the rest point at them

/** The registered sources, key => source. Pass a source to add it. */
function import_sources(?array $add = null) {
    static $sources = null;
    if ($sources === null) {
        $sources = [
            // PLACEHOLDER until sample dumps arrive: never matches, so every file is reported as not recognized.
            'placeholder' => [
                'key' => 'placeholder',
                'label' => 'Placeholder source',
                'detect' => function (array $workbook) { return 0; },
                'convert' => function (array $workbook) { return ['rows' => [], 'ignored' => []]; },
            ],
        ];
    }
    if ($add !== null) { $sources[$add['key']] = $add; }
    return $sources;
}

function import_source_register(array $source) {
    import_sources($source);
}

/** Registered at load: one file per supported site. */
require_once __DIR__ . '/importSources/mightycause_donations.php';
require_once __DIR__ . '/importSources/treasurer.php';
require_once __DIR__ . '/importSources/mightycause_donors.php';
require_once __DIR__ . '/importSources/benevity.php';

function import_source_label($key) {
    return import_sources()[$key]['label'] ?? (string) $key;
}

/** [source|null, error|null]: the single best source for a workbook, or why none could be chosen. */
function import_detect_source(array $workbook) {
    $scores = [];
    foreach (import_sources() as $key => $source) {
        $score = (int) $source['detect']($workbook);
        if ($score >= IMPORT_SOURCE_MIN_SCORE) { $scores[$key] = $score; }
    }
    if (!$scores) {
        return [null, 'This file was not recognized as a data dump from any supported site, so nothing was imported.'];
    }
    arsort($scores);
    $keys = array_keys($scores);
    if (count($keys) > 1 && $scores[$keys[0]] === $scores[$keys[1]]) {
        return [null, 'This file matches more than one site (' . implode(', ', array_map('import_source_label', array_slice($keys, 0, 3)))
                    . '), so nothing was imported.'];
    }
    return [import_sources()[$keys[0]], null];
}
