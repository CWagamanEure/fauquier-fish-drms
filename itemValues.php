<?php
// Item values: set a dollar value for each non-cash donation category and apply it to the items in that
// category (UF2-170). Reading needs donations view; Apply needs donations view and edit, like every other
// donation write (fish_can_record_donations()): Apply rewrites non_cash_donations.estimated_value, so it is gated
// on the donations area rather than data_import, even though the page sits under Data & Imports. Adding a category is still
// front end only: categories are the ENUM on non_cash_donations.category, so a new one needs a categories
// table and changes to every page that lists categories (left for a later ticket).
require_once 'include/fishnet-layout.php';
require_once 'include/permissions.php';
require_once 'database/dbItemValues.php';

$canView = fish_can('donations', 'view');
$canEdit = $canView && fish_can('donations', 'edit');   // edit without view must not write values it cannot see

// ---------- Apply (POST, then redirect back so a refresh does not apply it twice) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!$canEdit) {
    http_response_code(403);
    $error = 'Your account cannot change donation values.';
  } else {
    $input = item_values_read_post($_POST);
    if (is_string($input)) {
      http_response_code(422);
      $error = $input;
    } else {
      [$category, $value, $per, $scope] = $input;
      try {
        $done = item_values_apply($category, $value, $per, $scope, $fishnetUser->get_id());
        if (!empty($done['too_large'])) {
          http_response_code(422);
          $error = 'That value is too large: value times an item\'s count or weight would be over $9,999,999,999.99. Nothing was changed.';
        } else {
          header('Location: itemValues.php?' . http_build_query(['applied' => $category, 'n' => $done['updated'], 'skipped' => $done['skipped']]), true, 303);
          exit;
        }
      } catch (mysqli_sql_exception $e) {
        error_log('itemValues.php apply: ' . $e->getMessage());
        http_response_code(500);
        $error = 'Could not save the value. Nothing was changed. Please try again shortly.';
      }
    }
  }
}

// ---------- Rows for the table ----------
$categories = [];
$loadError = false;
if ($canView) {
  try {
    $categories = item_values_list();
  } catch (mysqli_sql_exception $e) {
    error_log('itemValues.php list: ' . $e->getMessage());
    $loadError = true;
  }
}

// Message after a successful Apply, e.g. "Canned food: 12 items updated."
$applied = is_string($_GET['applied'] ?? null) && isset(DONATION_CATEGORY_LABELS[$_GET['applied']]) ? $_GET['applied'] : null;
$appliedCount = (int) ($_GET['n'] ?? 0);
$skippedCount = (int) ($_GET['skipped'] ?? 0);

function iv_money($n) { return '$' . number_format((float) $n, 2); }

fishnet_open('Item values', 'imports', ['donor.css', 'forms.css', 'itemValues.css']);
?>

      <section class="page-head">
        <div>
          <p class="crumbs"><a href="dataImports.php">Data &amp; Imports</a> &rsaquo; <strong>Item values</strong></p>
          <h1>Item values</h1>
          <p class="lede">Set a value for a category and apply it to every non-cash item in it</p>
        </div>
      </section>

      <?php if (!$canView): ?>
      <div class="notice" role="alert">Your account cannot view donations, so item values are hidden.</div>
      <?php else: ?>
      <?php if ($loadError): ?><div class="notice" role="alert">Could not load the categories. Please try again shortly.</div><?php endif; ?>
      <?php if (!empty($error)): ?><div class="notice" role="alert"><?= h($error) ?></div><?php endif; ?>
      <?php if ($applied): ?>
      <div class="notice" role="status"><?= h(DONATION_CATEGORY_LABELS[$applied]) ?>: value saved, <?= number_format($appliedCount) ?> item<?= $appliedCount === 1 ? '' : 's' ?> updated.<?php
        if ($skippedCount): ?> <?= number_format($skippedCount) ?> skipped because they have no weight recorded.<?php endif; ?></div>
      <?php endif; ?>

      <div class="iv-cols">
        <!-- ===== Category values ===== -->
        <section class="card table-card">
          <h2 class="iv-title">Categories</h2>
          <p class="iv-note">The value is multiplied by each gift&rsquo;s item count (per item) or weight (per lb) to fill in its estimated value. &ldquo;Only blank ones&rdquo; leaves values staff already entered alone.</p>
          <div class="table-wrap">
            <table class="iv-table">
              <thead><tr><th>Category</th><th>Items</th><th>Value</th><th>Per</th><th>Apply to</th><th></th></tr></thead>
              <tbody>
                <?php foreach ($categories as $key => $c): $label = $c['label']; ?>
                <tr>
                  <td><strong><?= h($label) ?></strong>
                    <span class="sub">Current: <?= $c['value'] === null ? '&mdash;' : h(iv_money($c['value']) . ' per ' . $c['per']) ?></span></td>
                  <td><?= number_format($c['items']) ?><?php if ($c['blank']): ?><span class="sub"><?= number_format($c['blank']) ?> blank</span><?php endif; ?></td>
                  <?php if ($canEdit): ?>
                  <td><label class="money"><span>$</span><input type="number" form="iv-<?= h($key) ?>" name="value" min="0" step="0.01" placeholder="0.00" required value="<?= $c['value'] === null ? '' : h(number_format($c['value'], 2, '.', '')) ?>" aria-label="<?= h($label) ?> value"></label></td>
                  <td><select form="iv-<?= h($key) ?>" name="per" aria-label="<?= h($label) ?> per">
                    <?php foreach (ITEM_VALUE_PER as $p => $pLabel): ?><option value="<?= $p ?>"<?= $c['per'] === $p ? ' selected' : '' ?>><?= $pLabel ?></option><?php endforeach; ?>
                  </select></td>
                  <td><select form="iv-<?= h($key) ?>" name="scope" aria-label="<?= h($label) ?> apply to">
                    <?php foreach (ITEM_VALUE_SCOPES as $sc => $scLabel): ?><option value="<?= $sc ?>"><?= $scLabel ?></option><?php endforeach; ?>
                  </select></td>
                  <td>
                    <form id="iv-<?= h($key) ?>" method="post" action="itemValues.php">
                      <?= auth_csrf_field() ?>
                      <input type="hidden" name="category" value="<?= h($key) ?>">
                      <button type="submit" class="btn btn-outline iv-btn">Apply</button>
                    </form>
                  </td>
                  <?php else: ?>
                  <td colspan="4" class="sub">View only</td>
                  <?php endif; ?>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- ===== Add category ===== -->
        <aside class="card panel iv-add">
          <h3>Add a category</h3>
          <!-- Not connected yet: categories are a fixed list in the database (see the note at the top). -->
          <form method="post" action="#">
            <fieldset class="plain" disabled>
            <div class="field"><label for="newName">Category name *</label>
              <input type="text" id="newName" name="name" maxlength="60" required placeholder="e.g. Baby supplies"></div>
            <div class="field"><label for="newValue">Value (optional)</label>
              <div class="iv-row">
                <label class="money"><span>$</span><input type="number" id="newValue" name="value" min="0" step="0.01" placeholder="0.00"></label>
                <select name="per" aria-label="Per"><option value="item">per item</option><option value="lb">per lb</option></select>
              </div>
            </div>
            <button type="submit" class="btn btn-yellow iv-add-btn">+ Add category (coming soon)</button>
            </fieldset>
          </form>
          <p class="iv-fine">Adding categories is coming in a later update. For now, use &ldquo;Other&rdquo; and describe the item.</p>
        </aside>
      </div>
      <?php endif; ?>

<?php fishnet_close(); ?>
