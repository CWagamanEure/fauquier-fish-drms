<?php
// Fix one import row that had an error, looked like a duplicate or waits in Needs review. When the row's donor
// is missing, the donor can be added at the bottom of the page. ?row=<id>[&back=preview]
require_once 'include/fishnet-layout.php';
require_once 'database/dbImports.php';
require_once 'database/dbDonors.php';
require_once 'include/permissions.php';

$row = import_row_get((int) fish_str($_GET, 'row'));
$batch = $row ? import_batch_get((int) $row['batch_id']) : null;
$okStatus = $row && (in_array($row['status'], ['error', 'duplicate', 'review'], true)
                     || ($row['status'] === 'ready' && $batch && $batch['status'] === 'checked'));
if (!$row || !$batch || !$okStatus
    || ($batch['status'] === 'cancelled' && $row['status'] !== 'review')) {
    header('Location: dataImports.php', true, 303);
    exit;
}
$type = $batch['import_type'];
if (!import_can($type)) {
    http_response_code(403);
    fishnet_open('Fix import row', 'imports', ['donor.css', 'forms.css']);
    echo '<div class="form-errors" role="alert">You do not have access to imports.</div>';
    fishnet_close();
    exit;
}
$backTo = fish_str($_GET, 'back');
$toPreview = $backTo === 'preview';
$toBulk = $backTo === 'bulk' && !empty($batch['bulk_id']);
$cells = import_cells($type, $row['data']);
$inReview = $row['status'] === 'review';
$canSkip = !$inReview && $row['status'] !== 'ready' && $batch['status'] === 'checked';
$savesNow = $inReview || $batch['status'] !== 'checked';
$canAddDonor = import_row_needs_donor($type, $row) && fish_can('donors', 'edit');
$donorForm = ['type' => 'Individual', 'org_name' => '', 'phone' => '', 'street' => '', 'city' => '', 'state' => 'VA', 'zip' => '',
              'email_updates' => 1, 'mail_receipts' => 0, 'do_not_contact' => 0, 'volunteer' => (int) ($type === 'volunteer')]
           + import_row_donor_prefill($type, $row['data']);
$donorErrors = [];
$saved = $_SESSION['import_donor_form'] ?? null;
if ($saved && (int) $saved['row'] === (int) $row['id']) {
    $donorForm = array_merge($donorForm, array_intersect_key($saved['form'], $donorForm));
    $donorErrors = $saved['errors'];
}
unset($_SESSION['import_donor_form']);
$addedId = fish_str($_GET, 'donor_added');
$backQuery = $toPreview ? '<input type="hidden" name="back" value="preview">'
    : ($toBulk ? '<input type="hidden" name="back" value="bulk">' : '');

$allCampaigns = import_all_campaign_names();
fishnet_open('Fix import row', 'imports', ['donor.css', 'forms.css', 'imports.css']);
?>

      <section class="page-head">
        <div>
          <p class="crumbs"><a href="dataImports.php">Data &amp; Imports</a> &rsaquo; <a href="importPreview.php?id=<?= (int) $batch['id'] ?>"><?= h($batch['file_name']) ?></a> &rsaquo; <strong>Row <?= (int) $row['sheet_row'] ?></strong></p>
          <h1>Fix row <?= (int) $row['sheet_row'] ?></h1>
          <p class="lede"><?= h(IMPORT_TYPES[$type]['label']) ?> &middot; <?= h($batch['file_name']) ?></p>
        </div>
      </section>

      <?php if (ctype_digit($addedId)): ?><div class="form-success" role="status">Donor added (Donor ID <?= (int) $addedId ?>) and linked to this row.</div><?php endif; ?>
      <?php if ((string) $row['problem'] !== ''): ?>
        <div class="form-errors" role="alert">
          <?= fish_str($_GET, 'failed') !== '' ? 'Still not saved: ' : '' ?><?= h((string) $row['problem']) ?>
        </div>
        <?php endif; ?>
      <form class="card form-card fix-form" method="post" action="importHandler.php">
        <?= auth_csrf_field() ?>
        <input type="hidden" name="action" value="fix">
        <input type="hidden" name="row" value="<?= (int) $row['id'] ?>">
        <?= $backQuery ?>
        <div class="fix-grid">
          <?php foreach (IMPORT_TYPES[$type]['columns'] as $h => [$required]): $id = 'c' . md5($h); ?>
          <div class="field">
            <label for="<?= $id ?>"><?= h($h) ?><?= $required ? ' *' : '' ?></label>
            <input type="text" id="<?= $id ?>" name="cells[<?= h($h) ?>]" value="<?= h($cells[$h]) ?>"
              <?= $h === 'Campaign' ? 'list="campaignList" autocomplete="off" placeholder="Type to search all campaigns"' : '' ?>>
          </div>
          <datalist id="campaignList">
            <?php foreach ($allCampaigns as $c): ?><option value="<?= h($c['name']) ?>"><?= h($c['status']) ?></option><?php endforeach; ?>
          </datalist>
          <?php endforeach; ?>
        </div>
        <p class="fine">Dates as MM/DD/YYYY. The template's Instructions sheet lists every column's allowed values.</p>
        <div class="preview-actions">
          <button type="submit" class="btn btn-yellow"><?= $savesNow ? 'Save &amp; import' : 'Save &amp; re-check' ?></button>
          <?php if ($canSkip): ?><button type="submit" class="btn btn-outline" form="skipForm">Skip for now</button><?php endif; ?>
          <a class="btn btn-outline" href="<?= $toPreview ? 'importPreview.php?id=' . (int) $batch['id'] : ($toBulk ? 'importBulk.php?bulk=' . urlencode($batch['bulk_id']) : 'dataImports.php') ?>">Cancel</a>
        </div>
        <?php if ($canSkip): ?><p class="fine">Skip for now moves this row to Needs review on Data &amp; Imports so the rest of the file can be imported.</p><?php endif; ?>
      </form>
      <?php if ($canSkip): ?><form id="skipForm" method="post" action="importHandler.php"><?= auth_csrf_field() ?><input type="hidden" name="action" value="skip"><input type="hidden" name="row" value="<?= (int) $row['id'] ?>"><?= $backQuery ?></form><?php endif; ?>

      <?php if ($canAddDonor): ?>
      <section class="card form-card fix-form" id="add-donor">
        <h2 class="section-title">Add this donor</h2>
        <p class="section-note">This donor is not in FISH Net yet. Add them here and the row is linked to the new donor<?= $savesNow ? ' and imported' : ' and checked again' ?>.</p>
        <?php if ($donorErrors): ?><div class="form-errors" role="alert"><?= implode('<br>', array_map('h', $donorErrors)) ?></div><?php endif; ?>
        <form method="post" action="importHandler.php" onsubmit="this.querySelector('button[type=submit]').disabled = true">
          <?= auth_csrf_field() ?>
          <input type="hidden" name="action" value="add_donor">
          <input type="hidden" name="row" value="<?= (int) $row['id'] ?>">
          <?= $backQuery ?>
          <div class="fix-grid">
            <div class="field"><label for="dType">Donor type</label>
              <select id="dType" name="type"><?php foreach (DONOR_TYPE_LABELS as $label): ?><option<?= $donorForm['type'] === $label ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="dFirst">First name</label><input type="text" id="dFirst" name="first" maxlength="100" value="<?= h($donorForm['first']) ?>"></div>
            <div class="field"><label for="dLast">Last name</label><input type="text" id="dLast" name="last" maxlength="100" value="<?= h($donorForm['last']) ?>"></div>
            <div class="field"><label for="dOrg">Organization name</label><input type="text" id="dOrg" name="org_name" maxlength="255" value="<?= h($donorForm['org_name']) ?>"></div>
            <div class="field"><label for="dEmail">Email</label><input type="email" id="dEmail" name="email" maxlength="100" value="<?= h($donorForm['email']) ?>"></div>
            <div class="field"><label for="dPhone">Phone</label><input type="text" id="dPhone" name="phone" value="<?= h($donorForm['phone']) ?>"></div>
            <div class="field"><label for="dStreet">Street</label><input type="text" id="dStreet" name="street" value="<?= h($donorForm['street']) ?>"></div>
            <div class="field"><label for="dCity">City</label><input type="text" id="dCity" name="city" value="<?= h($donorForm['city']) ?>"></div>
            <div class="field"><label for="dState">State</label>
              <select id="dState" name="state"><option value="">&mdash;</option><?php foreach (DONOR_STATES as $st): ?><option<?= $donorForm['state'] === $st ? ' selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="dZip">ZIP</label><input type="text" id="dZip" name="zip" value="<?= h($donorForm['zip']) ?>"></div>
          </div>
          <div class="checks">
            <label><input type="checkbox" name="email_updates"<?= $donorForm['email_updates'] ? ' checked' : '' ?>> Email updates</label>
            <label><input type="checkbox" name="mail_receipts"<?= $donorForm['mail_receipts'] ? ' checked' : '' ?>> Mail receipts</label>
            <label><input type="checkbox" name="do_not_contact"<?= $donorForm['do_not_contact'] ? ' checked' : '' ?>> Do not contact</label>
            <label><input type="checkbox" name="volunteer"<?= $donorForm['volunteer'] ? ' checked' : '' ?>> Volunteer</label>
          </div>
          <div class="preview-actions">
            <button type="submit" class="btn btn-yellow">Add donor &amp; <?= $savesNow ? 'import row' : 're-check row' ?></button>
          </div>
        </form>
      </section>
      <?php endif; ?>

<?php fishnet_close(); ?>
