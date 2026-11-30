<?php
// Add an expense (UF2-168): one payment FISH made, saved to `expenses` (migration 019) and shown on the
// Treasurer page as money out. Saving needs donations view and edit (fish_can_record_expenses()).
// After saving, the Treasurer page opens on the month of the expense so the new row is in the log.
require_once 'include/fishnet-layout.php';
require_once 'include/permissions.php';
require_once 'database/dbTreasurer.php';

$canSave = fish_can_record_expenses();
$form = treasurer_expense_defaults();
$errors = [];
$campaigns = [];
$loadError = false;

if ($canSave) {
  try {
    $campaigns = treasurer_expense_campaigns();
  } catch (mysqli_sql_exception $e) {
    error_log('addExpense.php campaigns: ' . $e->getMessage());
    $loadError = true;
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!$canSave) {
    http_response_code(403);
  } elseif ($loadError) {
    http_response_code(500);
    $errors[] = 'Could not save the expense. Please try again shortly.';
  } else {
    $form = treasurer_expense_from_post($_POST);
    $errors = treasurer_expense_errors($form, $campaigns);
    if (!$errors) {
      try {
        treasurer_add_expense($form, $fishnetUser->get_id());
        $month = substr($form['expense_date'], 0, 7);   // "2026-11"
        header('Location: treasurer.php?' . http_build_query([
          'from' => $month . '-01', 'to' => date('Y-m-t', strtotime($month . '-01')), 'expense' => 'added']), true, 303);
        exit;
      } catch (mysqli_sql_exception $e) {
        error_log('addExpense.php save: ' . $e->getMessage());
        http_response_code(500);
        $errors[] = 'Could not save the expense. Please try again.';
      }
    } else {
      http_response_code(422);
    }
  }
}

fishnet_open('Add expense', 'treasurer', ['forms.css']);
?>

      <section class="page-head">
        <div>
          <p class="crumbs"><a href="treasurer.php">Treasurer</a> &rsaquo; <strong>Add expense</strong></p>
          <h1>Add expense</h1>
          <p class="lede">Record a payment FISH made</p>
        </div>
      </section>

      <?php if (!$canSave): ?>
      <div class="notice" role="status">Your account cannot record expenses.</div>
      <?php else: ?>
      <div class="split">
        <!-- The button is disabled after the first submit so a double click cannot save the expense twice. -->
        <form class="card form-card" method="post" action="addExpense.php" novalidate onsubmit="this.querySelector('button[type=submit]').disabled = true;">
          <?= auth_csrf_field() ?>
          <?php if ($loadError): ?><div class="notice" role="alert">Could not load the campaign list. Please try again shortly.</div><?php endif; ?>
          <?php if ($errors): ?>
          <div class="form-errors" role="alert">
            <strong>Please fix the following:</strong>
            <ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
          </div>
          <?php endif; ?>

          <div>
            <div class="group-title">Expense</div>
            <div class="grid g-2">
              <div class="field"><label for="expense_date">Date paid *</label>
                <input type="date" id="expense_date" name="expense_date" max="<?= h(date('Y-m-d')) ?>" required value="<?= h($form['expense_date']) ?>"></div>
              <div class="field"><label for="amount">Amount *</label>
                <input type="text" inputmode="decimal" id="amount" name="amount" placeholder="$0.00" required value="<?= h($form['amount']) ?>"></div>
              <div class="field"><label for="payee">Paid to *</label>
                <input type="text" id="payee" name="payee" maxlength="255" required placeholder="e.g. Blue Ridge Food Bank" value="<?= h($form['payee']) ?>"></div>
              <div class="field"><label for="category">Category *</label>
                <select id="category" name="category" required>
                  <option value="">Choose&hellip;</option>
                  <?php foreach (TREASURER_EXPENSE_CATEGORIES as $key => $label): ?>
                  <option value="<?= h($key) ?>"<?= $form['category'] === $key ? ' selected' : '' ?>><?= h($label) ?></option>
                  <?php endforeach; ?>
                </select></div>
              <div class="field"><label for="campaign_id">Campaign / fund</label>
                <select id="campaign_id" name="campaign_id">
                  <option value="">No campaign (General Fund)</option>
                  <?php foreach ($campaigns as $id => $name): ?>
                  <option value="<?= (int) $id ?>"<?= $form['campaign_id'] === (string) $id ? ' selected' : '' ?>><?= h($name) ?></option>
                  <?php endforeach; ?>
                </select></div>
            </div>
            <div class="field" style="margin-top: 16px"><label for="notes">Notes</label>
              <textarea id="notes" name="notes" rows="3" maxlength="2000" placeholder="Check number, invoice number, what it was for"><?= h($form['notes']) ?></textarea></div>
          </div>

          <div class="spacer"></div>
          <div class="form-foot right">
            <div class="foot-btns">
              <a href="treasurer.php" class="btn btn-outline small">Cancel</a>
              <button type="submit" class="btn btn-yellow small">Save expense</button>
            </div>
          </div>
        </form>

        <aside class="side">
          <section class="card panel">
            <h3>Where it shows</h3>
            <p>On the Treasurer page as money out, in the log and the Money Out, Net and Entries cards.</p>
            <p>Pick a campaign to charge it to that campaign&rsquo;s fund. With no campaign it counts toward the General Fund.</p>
          </section>
        </aside>
      </div>
      <?php endif; ?>

<?php fishnet_close(); ?>
