<?php
// One bulk upload (importBulk.php?bulk=<id>): every file in it was detected, converted and checked on its own, so
// the page is one section per file: what site it came from, the batches (donors, cash, ...) derived from it, the
// columns that were not imported, and at the end of the section the rows that need review (Fix, Import anyway,
// Skip, the same actions as a single import). Import / Cancel work for one file or for all of them. Nothing is
// saved until Import. The batches themselves open in importPreview.php.
require_once 'include/fishnet-layout.php';
require_once 'include/importSources.php';
require_once 'database/dbImportsBulk.php';

if (!fish_can('data_import', 'edit')) {
    http_response_code(403);
    fishnet_open('Bulk import', 'imports', ['donor.css', 'forms.css', 'imports.css']);
    echo '<div class="form-errors" role="alert">You do not have access to imports.</div>';
    fishnet_close();
    exit;
}

$bulkId = fish_str($_GET, 'bulk');
$batches = preg_match('/^[a-f0-9]{16}$/', $bulkId) ? bulk_batches($bulkId) : [];
$batches = array_values(array_filter($batches, function ($batch) { return import_can($batch['import_type']); }));
$results = isset($_SESSION['bulk_results'][$bulkId]) && is_array($_SESSION['bulk_results'][$bulkId]) ? $_SESSION['bulk_results'][$bulkId] : [];
if (!$batches && !$results) { header('Location: dataImports.php', true, 303); exit; }
$done = fish_str($_GET, 'done');
$failed = array_values(array_filter($results, function ($r) { return empty($r['ok']); }));
$noaccess = [];
foreach ($results as $r) { if (!empty($r['noaccess'])) { $noaccess[$r['file']] = $r['noaccess']; } }

// Group the batches by file, in upload order of the first batch of each.
$files = [];
foreach ($batches as $b) {
    $f = (string) $b['source_file'];
    if (!isset($files[$f])) { $files[$f] = ['source' => $b['source'], 'ignored' => (string) $b['ignored_columns'], 'batches' => []]; }
    $counts = import_batch_counts((int) $b['id']);
    $b['counts'] = $counts;
    $files[$f]['batches'][] = $b;
}
$typeLabel = function ($t) { return IMPORT_TYPES[$t]['label'] ?? $t; };
$limit = 200;

fishnet_open('Bulk import', 'imports', ['donor.css', 'forms.css', 'imports.css']);
?>

      <section class="page-head">
        <div>
          <p class="crumbs"><a href="dataImports.php">Data &amp; Imports</a> &rsaquo; <strong>Bulk import</strong></p>
          <h1><?= $done === '' ? 'Check your bulk import' : 'Bulk import' ?></h1>
          <p class="lede"><?= count($files) ?> file<?= count($files) === 1 ? '' : 's' ?> checked<?= $failed ? ', ' . count($failed) . ' could not be read' : '' ?></p>
        </div>
      </section>

      <?php foreach ($failed as $r): ?>
      <div class="form-errors" role="alert"><strong><?= h($r['file']) ?>:</strong> <?= h((string) $r['error']) ?><?= !empty($r['label']) ? ' (' . h($r['label']) . ')' : '' ?></div>
      <?php endforeach; ?>
      <?php foreach ($results as $r): foreach (($r['messages'] ?? []) as $msg): ?>
      <div class="form-warning" role="status"><strong><?= h($r['file']) ?>:</strong> <?= h($msg) ?></div>
      <?php endforeach; endforeach; ?>
      <?php foreach ($noaccess as $file => $types): ?>
      <div class="form-warning" role="status"><strong><?= h($file) ?>:</strong> skipped <?= h(implode(', ', array_map($typeLabel, $types))) ?>. Your account cannot import them.</div>
      <?php endforeach; ?>
      <?php if ($done === 'cancelled'): ?><div class="form-success" role="status">Import cancelled. Nothing was saved.</div><?php endif; ?>

      <?php foreach ($files as $file => $info):
        $label = import_source_label($info['source']);
        $ignored = array_values(array_filter(array_map('trim', explode(',', $info['ignored'])), 'strlen'));
        $ready = $imported = $review = 0; $open = false;
        foreach ($info['batches'] as $b) {
          $ready += $b['counts']['ready'];
          $imported += $b['counts']['imported'];
          $review += $b['counts']['error'] + $b['counts']['duplicate'] + $b['counts']['review'];
          if ($b['status'] === 'checked') { $open = true; }
        }
        $problems = [];
        foreach ($info['batches'] as $b) {
          foreach (import_batch_rows((int) $b['id'], ['error', 'duplicate', 'review']) as $row) {
              $row['type'] = $b['import_type'];
              $row['bstatus'] = $b['status'];
              $problems[] = $row;
          }
        }
      ?>
      <?php if ($ignored): ?>
      <div class="form-warning" role="status"><strong><?= h($file) ?>:</strong> <?= count($ignored) ?> column<?= count($ignored) === 1 ? ' was' : 's were' ?> not imported: <?= h(implode(', ', $ignored)) ?>.</div>
      <?php endif; ?>
      <?php if ($done === 'imported' && $imported): ?>
      <div class="form-success" role="status">Imported <?= $imported ?> row<?= $imported === 1 ? '' : 's' ?> from <?= h($file) ?> (<?= h($label) ?>).<?= $review ? ' ' . $review . ' still need review below.' : '' ?></div>
      <?php elseif ($done === '' && $open): ?>
      <div class="form-success" role="status"><?= h($file) ?> (<?= h($label) ?>): <?= $ready ?> row<?= $ready === 1 ? '' : 's' ?> ready to import<?= $review ? ', ' . $review . ' need review' : '' ?>. Nothing is saved until you import.</div>
      <?php endif; ?>

      <section class="card table-card data-section">
        <h2 class="section-title"><?= h($file) ?> <span class="count"><?= h($label) ?></span></h2>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Data</th><th>Rows</th><th><?= $open ? 'Ready' : 'Imported' ?></th><th>Needs review</th><th>Already in FISH Net / skipped</th><th>Status</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($info['batches'] as $b): $c = $b['counts']; ?>
              <tr>
                <td><?= h($typeLabel($b['import_type'])) ?></td>
                <td><?= (int) $b['rows_total'] ?></td>
                <td><?= $b['status'] === 'checked' ? $c['ready'] : $c['imported'] ?></td>
                <td><?= $c['error'] + $c['duplicate'] + $c['review'] ?></td>
                <td><?= $c['skipped'] ?></td>
                <td><?php if ($b['status'] === 'checked'): ?><span class="status pending">Not imported yet</span>
                    <?php elseif ($b['status'] === 'cancelled'): ?><span class="status off">Cancelled</span>
                    <?php else: ?><span class="status active">Imported</span><?php endif; ?></td>
                <td><a class="edit" href="importPreview.php?id=<?= (int) $b['id'] ?>">Details</a></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if ($open): ?>
        <div class="preview-actions">
          <form method="post" action="importHandler.php">
            <?= auth_csrf_field() ?><input type="hidden" name="action" value="bulk_import"><input type="hidden" name="bulk" value="<?= h($bulkId) ?>"><input type="hidden" name="file" value="<?= h($file) ?>">
            <button type="submit" class="btn btn-yellow"<?= $ready ? '' : ' disabled' ?>>Import <?= $ready ?> row<?= $ready === 1 ? '' : 's' ?></button>
          </form>
          <form method="post" action="importHandler.php">
            <?= auth_csrf_field() ?><input type="hidden" name="action" value="bulk_cancel"><input type="hidden" name="bulk" value="<?= h($bulkId) ?>"><input type="hidden" name="file" value="<?= h($file) ?>">
            <button type="submit" class="btn btn-outline">Cancel this file</button>
          </form>
        </div>
        <?php endif; ?>

        <h3 class="section-title">Needs review <span class="count"><?= count($problems) ?></span></h3>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Data</th><th>Row</th><th>Problem</th><th></th></tr></thead>
            <tbody>
              <?php foreach (array_slice($problems, 0, $limit) as $r): $dup = import_row_is_duplicate($r); $later = $r['status'] === 'review'; ?>
              <tr>
                <td><?= h($typeLabel($r['type'])) ?></td>
                <td><?= (int) $r['sheet_row'] ?></td>
                <td class="problem"><span class="issue <?= $dup ? 'dup' : 'error' ?>"><?= $dup ? 'Possible duplicate' : 'Error' ?></span><?php if ($later): ?> <span class="issue later">Skipped for now</span><?php endif; ?>
                    <span class="sub"><?= h(import_row_summary($r['type'], $r['data'])) ?></span><span class="sub"><?= h((string) $r['problem']) ?></span></td>
                <td class="actions">
                  <a class="edit" href="importFix.php?row=<?= (int) $r['id'] ?>&amp;back=bulk">Fix</a>
                  <?php if ($dup): ?>
                  <form method="post" action="importHandler.php" class="inline-form"><?= auth_csrf_field() ?><input type="hidden" name="action" value="force"><input type="hidden" name="row" value="<?= (int) $r['id'] ?>"><input type="hidden" name="back" value="bulk"><button type="submit" class="edit">Import anyway</button></form>
                  <?php endif; ?>
                  <?php if (!$later): ?><form method="post" action="importHandler.php" class="inline-form"><?= auth_csrf_field() ?><input type="hidden" name="action" value="skip"><input type="hidden" name="row" value="<?= (int) $r['id'] ?>"><input type="hidden" name="back" value="bulk"><button type="submit" class="edit">Skip</button></form><?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (!$problems): ?><tr><td colspan="4" class="empty">Every row passed.</td></tr>
              <?php elseif (count($problems) > $limit): ?><tr><td colspan="4" class="empty">and <?= count($problems) - $limit ?> more: open the batch Details above to see them.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
      <?php endforeach; ?>

      <?php if (count($files) > 1 && array_filter($batches, function ($b) { return $b['status'] === 'checked'; })): ?>
      <div class="preview-actions data-section">
        <form method="post" action="importHandler.php">
          <?= auth_csrf_field() ?><input type="hidden" name="action" value="bulk_import"><input type="hidden" name="bulk" value="<?= h($bulkId) ?>">
          <button type="submit" class="btn btn-yellow">Import all files</button>
        </form>
        <form method="post" action="importHandler.php">
          <?= auth_csrf_field() ?><input type="hidden" name="action" value="bulk_cancel"><input type="hidden" name="bulk" value="<?= h($bulkId) ?>">
          <button type="submit" class="btn btn-outline">Cancel all</button>
        </form>
      </div>
      <?php endif; ?>

      <p class="data-section"><a href="dataImports.php" class="btn btn-outline">Back to Data &amp; Imports</a></p>

<?php fishnet_close(); ?>
