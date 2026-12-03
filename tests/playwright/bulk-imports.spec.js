const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { loginAs, testMarker } = require('./support');

function csvCell(value) {
  const text = String(value ?? '');
  return `"${text.replace(/"/g, '""')}"`;
}

function createMightyCauseCsv(filePath, marker) {
  const headers = [
    'Tracking #', 'Type', 'Date', 'Donor First Name', 'Donor Last Name', 'Address', 'City', 'State', 'Zip', 'Email',
    'Payment Method', 'Amount', 'Net Cost', 'Fully Anonymous', 'Platform Rate', 'Fundraiser Tracking ID', 'Net Amount',
    'Refund', 'Source', 'Donation Site', 'Repeats', 'Dedication Type', 'Dedication Name', 'Giving Event Name',
  ];
  const values = [
    `PW-${marker}`, 'Online', '11/20/2026', 'Playwright', 'BulkImport', '12 Main Street', 'Warrenton', 'VA', '20186', `${marker}@example.test`,
    'Credit Card', '27.50', '', 'No', '', '', '27.50', '', '', '', '', '', '', '',
  ];
  const csv = [headers, values].map(row => row.map(csvCell).join(',')).join('\r\n');
  fs.writeFileSync(filePath, `\uFEFF${csv}`, 'utf8');
}

function phpCli(script, input) {
  return execFileSync(process.env.FISHNET_PHP_CLI || 'php', ['-r', script], {
    cwd: process.cwd(),
    input: JSON.stringify(input),
    encoding: 'utf8',
    stdio: ['pipe', 'pipe', 'pipe'],
  });
}

function cleanupBulkImport(bulkId, marker) {
  const script = String.raw`
require 'database/dbinfo.php';
$req = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$con = connect();
$con->begin_transaction();
$run = function ($sql, $types = '', ...$values) use ($con) {
    $stmt = $con->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$values); }
    $stmt->execute();
    $stmt->close();
};
if ($req['bulk_id'] !== '') {
    $run('DELETE FROM import_batches WHERE bulk_id = ?', 's', $req['bulk_id']);
}
$externalId = 'PW-' . $req['marker'];
$run('DELETE FROM donations WHERE external_source = ? AND external_id = ?', 'ss', 'Mighty Cause', $externalId);
$email = $req['marker'] . '@example.test';
$stmt = $con->prepare('SELECT id FROM donors WHERE email = ?');
$stmt->bind_param('s', $email);
$stmt->execute();
$donorIds = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
$stmt->close();
foreach ($donorIds as $donorId) {
    $run('DELETE FROM communications WHERE donor_id = ?', 'i', $donorId);
    $run('DELETE FROM volunteer_hours WHERE donor_id = ?', 'i', $donorId);
    $run('DELETE FROM non_cash_donations WHERE donor_id = ?', 'i', $donorId);
    $run('DELETE FROM donations WHERE donorID = ?', 'i', $donorId);
    $run('DELETE FROM donor_contacts WHERE donor_id = ?', 'i', $donorId);
    $run('DELETE FROM donors WHERE id = ?', 'i', $donorId);
}
$con->commit();
$con->close();
`;
  phpCli(script, { bulk_id: bulkId || '', marker });
}

function readImportedRecords(marker) {
  const script = String.raw`
require 'database/dbinfo.php';
$req = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$con = connect();
$email = $req['marker'] . '@example.test';
$externalId = 'PW-' . $req['marker'];
$stmt = $con->prepare('SELECT COUNT(*) FROM donors WHERE email = ?');
$stmt->bind_param('s', $email);
$stmt->execute();
$donors = (int) $stmt->get_result()->fetch_row()[0];
$stmt->close();
$stmt = $con->prepare('SELECT COUNT(*) FROM donations WHERE external_source = ? AND external_id = ?');
$source = 'Mighty Cause';
$stmt->bind_param('ss', $source, $externalId);
$stmt->execute();
$gifts = (int) $stmt->get_result()->fetch_row()[0];
$stmt->close();
$con->close();
echo json_encode(['donors' => $donors, 'gifts' => $gifts]);
`;
  return JSON.parse(phpCli(script, { marker }));
}

test('bulk import detects a Mighty Cause file, reviews batches, and imports donor and gift rows', async ({ page }) => {
  const marker = testMarker('bulk');
  const filename = `mightycause-${marker}.csv`;
  const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'fishnet-bulk-'));
  const csvPath = path.join(tempDir, filename);
  const bulkIds = [];

  createMightyCauseCsv(csvPath, marker);

  try {
    await loginAs(page);
    await page.goto('/dataImports.php');
    const bulkMode = page.locator('label.mode-choice').filter({
      has: page.locator('#modeBulk')
    });

    await bulkMode.click();
    await expect(page.locator('#modeBulk')).toBeChecked();

    const bulkForm = page.locator('form.mode-bulk');
    await expect(bulkForm).toBeVisible();
    await bulkForm.locator('input[name="files[]"]').setInputFiles(csvPath);

    await Promise.all([
      page.waitForURL(/importBulk\.php\?bulk=[a-f0-9]{16}/),
      bulkForm.getByRole('button', { name: 'Upload & check' }).click(),
    ]);

    let bulkId = new URL(page.url()).searchParams.get('bulk') || '';
    expect(bulkId).toMatch(/^[a-f0-9]{16}$/);
    bulkIds.push(bulkId);

    await expect(page.getByRole('heading', { name: 'Check your bulk import' })).toBeVisible();
    await expect(page.locator('body')).toContainText(filename);
    await expect(page.locator('body')).toContainText('Mighty Cause donations');
    await expect(page.locator('body')).toContainText('2 rows ready to import');
    await expect(page.getByRole('button', { name: 'Import 2 rows' })).toBeVisible();

    await page.getByRole('button', { name: 'Import 2 rows' }).click();
    await page.waitForURL(new RegExp(`importBulk\\.php\\?bulk=${bulkId}.*done=imported`));
    await expect(page.locator('body')).toContainText(`Imported 2 rows from ${filename} (Mighty Cause donations).`);

    const records = readImportedRecords(marker);
    expect(records).toEqual({ donors: 1, gifts: 1 });

    // Upload the same source file again: the donor should be recognized as existing and the gift flagged as duplicate.
    await page.goto('/dataImports.php');

    await bulkMode.click();
    await expect(page.locator('#modeBulk')).toBeChecked();
    const secondBulkForm = page.locator('form.mode-bulk');
    await secondBulkForm.locator('input[name="files[]"]').setInputFiles(csvPath);
    await Promise.all([
      page.waitForURL(/importBulk\.php\?bulk=[a-f0-9]{16}/),
      secondBulkForm.getByRole('button', { name: 'Upload & check' }).click(),
    ]);
    bulkId = new URL(page.url()).searchParams.get('bulk') || '';
    expect(bulkId).toMatch(/^[a-f0-9]{16}$/);
    bulkIds.push(bulkId);

    await expect(page.locator('body')).toContainText('1 need review');
    await expect(page.locator('body')).toContainText(`This gift (Mighty Cause PW-${marker}) was already imported`);
    await expect(page.locator('.issue.dup')).toContainText('Possible duplicate');
    expect(readImportedRecords(marker)).toEqual({ donors: 1, gifts: 1 });
  } finally {
    try {
      for (const bulkId of bulkIds) cleanupBulkImport(bulkId, marker);
    } finally {
      fs.rmSync(tempDir, { recursive: true, force: true });
    }
  }
});
