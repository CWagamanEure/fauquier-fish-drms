<?php
// One import batch: after upload it shows what will be imported and what will not (Import / Cancel);
// after import it shows what was added and what still needs review. ?id=<batch>
require_once 'include/fishnet-layout.php';
require_once 'database/dbImports.php';

const PREVIEW_PER_PAGE = 100;

$batch = import_batch_get((int) fish_str($_GET, 'id'));
if (!$batch || $batch['status'] === 'cancelled') {
    // A cancelled segment of a bulk upload goes back to the bulk page while another segment is still waiting.
    if ($batch && !empty($batch['bulk_id']) && bulk_has_open_batches($batch['bulk_id'])) {
        header('Location: importBulk.php?bulk=' . urlencode($batch['bulk_id']), true, 303);
        exit;
    }
    header('Location: dataImports.php', true, 303);
    exit;
}
$type = $batch['import_type'];
if (!import_can($type)) {
    http_response_code(403);
    fishnet_open('Import', 'imports', ['donor.css', 'forms.css', 'imports.css']);
    echo '<div class="form-errors" role="alert">You do not have access to imports.</div>';
    fishnet_close();
    exit;
}

function bulk_has_open_batches($bulkId) {
    $con = connect();
    $stmt = $con->prepare("SELECT COUNT(*) FROM import_batches WHERE bulk_id = ? AND status = 'checked'");
    $stmt->bind_param('s', $bulkId);
    $stmt->execute();
    $n = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    mysqli_close($con);
    return $n > 0;
}

/** URL of this page with one paging parameter changed. */
function pv_url($key, $page) {
    $params = array_filter($_GET, 'is_string');
    unset($params['done'], $params['review'], $params['donor_added']);
    $params[$key] = $page;
    return '?' . http_build_query($params);
}

/** One page of $rows for paging parameter $key: [slice, page, pages, from, to]. */
function pv_page(array $rows, $key) {
    $total = count($rows);
    $pages = max(1, (int) ceil($total / PREVIEW_PER_PAGE));
    $page = min(max(1, (int) fish_str($_GET, $key)), $pages);
    $offset = ($page - 1) * PREVIEW_PER_PAGE;
    return [array_slice($rows, $offset, PREVIEW_PER_PAGE), $page, $pages, $total ? $offset + 1 : 0, min($offset + PREVIEW_PER_PAGE, $total)];
}

function pv_pager($key, $page, $pages, $from, $to, $total) { ?>
        <div class="pager">
          <p>Showing <?= $from ?>&ndash;<?= $to ?> of <?= number_format($total) ?> rows</p>
          <div class="pages">
            <?php if ($page > 1): ?><a href="<?= h(pv_url($key, $page - 1)) ?>" class="pg wide">&lsaquo; Previous</a><?php endif; ?>
            <?php for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++): ?>
              <a href="<?= h(pv_url($key, $p)) ?>" class="pg<?= $p === $page ? ' on' : '' ?>"><?= $p ?></a>
            <?php endfor; ?>
            <?php if ($page < $pages): ?><a href="<?= h(pv_url($key, $page + 1)) ?>" class="pg wide">Next &rsaquo;</a><?php endif; ?>
          </div>
        </div>
<?php }

/** Template headings that hold a value in at least one of the rows, so the table stays narrow. */
function pv_columns($type, array $rows) {
    $cols = [];
    foreach (array_keys(IMPORT_TYPES[$type]['columns']) as $heading) {
        foreach ($rows as $r) {
            if (trim((string) ($r['data'][$heading] ?? '')) !== '') { $cols[] = $heading; break; }
        }
    }
    return $cols;
}

$counts = import_batch_counts((int) $batch['id']);
$checked = $batch['status'] === 'checked';   // 'importing' (in progress or interrupted) shows like a finished import
$problems = import_batch_rows((int) $batch['id'], ['error', 'duplicate', 'review']);
$ready = $checked ? import_batch_rows((int) $batch['id'], ['ready']) : [];
[$problemRows, $pPage, $pPages, $pFrom, $pTo] = pv_page($problems, 'pp');
[$readyRows, $rPage, $rPages, $rFrom, $rTo] = pv_page($ready, 'rp');
$problemCols = pv_columns($type, $problemRows);
$readyCols = pv_columns($type, $readyRows);
$label = IMPORT_TYPES[$type]['label'];
$backUrl = !empty($batch['bulk_id']) ? 'importBulk.php?bulk=' . urlencode($batch['bulk_id']) : 'dataImports.php';

fishnet_open('Import ' . $label, 'imports', ['donor.css', 'forms.css', 'imports.css']);
?>

      <section class="page-head">
        <div>
          <p class="crumbs"><a href="dataImports.php">Data &amp; Imports</a> &rsaquo; <strong><?= h($batch['file_name']) ?></strong></p>
          <h1><?= $checked ? 'Check your import' : 'Import finished' ?></h1>
          <p class="lede"><?= h($label) ?> &middot; <?= h($batch['file_name']) ?> &middot; <?= (int) $batch['rows_total'] ?> rows</p>
        </div>
      </section>

      <section class="tiles">
        <?php if ($checked): ?>
        <div class="tile"><p class="label">Ready to import</p><p class="num"><?= $counts['ready'] ?></p><p class="sub">passed every check</p></div>
        <?php else: ?>
        <div class="tile"><p class="label">Imported</p><p class="num"><?= $counts['imported'] ?></p><p class="sub">records added</p></div>
        <?php endif; ?>
        <div class="tile<?= $counts['error'] ? ' warn' : '' ?>"><p class="label">Errors</p><p class="num"><?= $counts['error'] ?></p><p class="sub">need fixing</p></div>
        <div class="tile<?= $counts['duplicate'] ? ' warn' : '' ?>"><p class="label">Possible duplicates</p><p class="num"><?= $counts['duplicate'] ?></p><p class="sub">already in FISH Net</p></div>
        <div class="tile"><p class="label">Skipped for now</p><p class="num"><?= $counts['review'] ?></p><p class="sub">waiting in Needs review</p></div>
      </section>

      <?php if (fish_str($_GET, 'review') === 'later'): ?>
      <div class="form-success" role="status">Row moved to Needs review. You can import the rest now and fix it later from Data &amp; Imports.</div>
      <?php elseif (ctype_digit(fish_str($_GET, 'donor_added'))): ?>
      <div class="form-success" role="status">Donor added and linked to the row.</div>
      <?php endif; ?>
      <?php if (fish_str($_GET, 'done') !== ''): ?>
      <div class="form-success" role="status">Imported <?= $counts['imported'] ?> <?= $counts['imported'] === 1 ? 'row' : 'rows' ?>.<?= $counts['error'] + $counts['duplicate'] + $counts['review'] ? ' The rest are in Needs review below and on Data &amp; Imports.' : '' ?></div>
      <?php endif; ?>

      <?php if ($checked): ?>
      <section class="card table-card data-section">
        <h2 class="section-title">Nothing is saved yet</h2>
        <p class="section-note">Import adds the <?= $counts['ready'] ?> ready <?= $counts['ready'] === 1 ? 'row' : 'rows' ?>. Rows with errors or possible duplicates are not added. Fix them below now, or Skip them to fix later from Needs review on Data &amp; Imports.</p>
        <div class="preview-actions">
          <form method="post" action="importHandler.php">
            <?= auth_csrf_field() ?><input type="hidden" name="action" value="import"><input type="hidden" name="batch" value="<?= (int) $batch['id'] ?>">
            <button type="submit" class="btn btn-yellow"<?= $counts['ready'] ? '' : ' disabled' ?>>Import <?= $counts['ready'] ?> <?= $counts['ready'] === 1 ? 'row' : 'rows' ?></button>
          </form>
          <form method="post" action="importHandler.php">
            <?= auth_csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="batch" value="<?= (int) $batch['id'] ?>">
            <button type="submit" class="btn btn-outline">Cancel import</button>
          </form>
        </div>
      </section>
      <?php endif; ?>

      <section class="card table-card data-section">
        <h2 class="section-title">Needs review <span class="count"><?= count($problems) ?></span></h2>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Row</th><?php foreach ($problemCols as $c): ?><th><?= h($c) ?></th><?php endforeach; ?><th>Problem</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($problemRows as $r): $dup = import_row_is_duplicate($r); $later = $r['status'] === 'review'; $cells = import_cells($type, $r['data']); ?>
              <tr>
                <td><?= (int) $r['sheet_row'] ?></td>
                <?php foreach ($problemCols as $c): ?><td><?= h($cells[$c]) ?></td><?php endforeach; ?>
                <td class="problem"><span class="issue <?= $dup ? 'dup' : 'error' ?>"><?= $dup ? 'Possible duplicate' : 'Error' ?></span><?php if ($later): ?> <span class="issue later">Skipped for now</span><?php endif; ?><span class="sub"><?= h((string) $r['problem']) ?></span></td>
                <td class="actions">
                  <a class="edit" href="importFix.php?row=<?= (int) $r['id'] ?>&amp;back=preview">Fix</a>
                  <?php if ($dup): ?>
                  <form method="post" action="importHandler.php" class="inline-form"><?= auth_csrf_field() ?><input type="hidden" name="action" value="force"><input type="hidden" name="row" value="<?= (int) $r['id'] ?>"><input type="hidden" name="back" value="preview"><button type="submit" class="edit">Import anyway</button></form>
                  <?php endif; ?>
                  <?php if (!$later): ?>
                  <form method="post" action="importHandler.php" class="inline-form"><?= auth_csrf_field() ?><input type="hidden" name="action" value="skip"><input type="hidden" name="row" value="<?= (int) $r['id'] ?>"><input type="hidden" name="back" value="preview"><button type="submit" class="edit">Skip</button></form>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (!$problems): ?><tr><td colspan="<?= count($problemCols) + 3 ?>" class="empty">Every row passed.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php if ($problems) { pv_pager('pp', $pPage, $pPages, $pFrom, $pTo, count($problems)); } ?>
      </section>

      <?php if ($ready): ?>
      <section class="card table-card data-section">
        <h2 class="section-title">Ready to import <span class="count"><?= count($ready) ?></span></h2>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Row</th><?php foreach ($readyCols as $c): ?><th><?= h($c) ?></th><?php endforeach; ?><th></th></tr></thead>
            <tbody>
              <?php foreach ($readyRows as $r): $cells = import_cells($type, $r['data']); ?>
              <tr>
                <td><?= (int) $r['sheet_row'] ?></td>
                <?php foreach ($readyCols as $c): ?><td><?= h($cells[$c]) ?></td><?php endforeach; ?>
                <td class="actions"><a class="edit" href="importFix.php?row=<?= (int) $r['id'] ?>&amp;back=preview">Edit</a></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php pv_pager('rp', $rPage, $rPages, $rFrom, $rTo, count($ready)); ?>
      </section>
      <?php endif; ?>

      <p class="data-section"><a href="<?= h($backUrl) ?>" class="btn btn-outline">Back to <?= !empty($batch['bulk_id']) ? 'bulk import' : 'Data &amp; Imports' ?></a></p>

<?php fishnet_close(); ?>