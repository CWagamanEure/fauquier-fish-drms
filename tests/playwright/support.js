const { execFileSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const { expect } = require('@playwright/test');

function testMarker(prefix) {
  return `pw-${prefix}-${Date.now()}-${randomBytes(3).toString('hex')}`;
}

async function loginAs(page, role = 'editor') {
  const username = role === 'viewer'
    ? process.env.FISHNET_VIEWER_USERNAME
    : (process.env.FISHNET_TEST_USERNAME || 'vmsroot');
  const password = role === 'viewer'
    ? process.env.FISHNET_VIEWER_PASSWORD
    : (process.env.FISHNET_TEST_PASSWORD || 'vmsroot');

  if (!username || !password) {
    throw new Error(
      role === 'viewer'
        ? 'Set FISHNET_VIEWER_USERNAME and FISHNET_VIEWER_PASSWORD to a viewer account.'
        : 'Set FISHNET_TEST_USERNAME and FISHNET_TEST_PASSWORD, or use the default local test account vmsroot / vmsroot.'
    );
  }

  await page.goto('/login.php');
  await page.locator('#username').fill(username);
  await page.getByRole('button', { name: /Next/ }).click();
  await expect(page.locator('#password')).toBeVisible();
  await page.locator('#password').fill(password);
  await page.getByRole('button', { name: /Login/ }).click();
  await expect(page).toHaveURL(/dashboard\.php/);
}

// Browser-created test records are removed with the same PHP/MariaDB configuration
// used by the application's existing integration tests. The marker is unique per test.
function cleanupTestData(marker) {
  const php = String.raw`
require 'database/dbinfo.php';
$req = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$marker = $req['marker'];
$con = connect();
$con->begin_transaction();
$run = function ($sql, $types = '', ...$values) use ($con) {
    $stmt = $con->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$values); }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : null;
    $stmt->close();
    return $rows;
};

// Outreach has no donor relationship; channels and file rows cascade from outreach.
foreach ($run('SELECT id FROM outreach WHERE caption = ?', 's', $marker) as $row) {
    $run('DELETE FROM outreach WHERE id = ?', 'i', (int) $row['id']);
}

// Campaign activity is removed before its campaign row.
foreach ($run('SELECT id FROM dbevents WHERE name = ?', 's', $marker) as $row) {
    $id = (int) $row['id'];
    $run('DELETE FROM outreach WHERE campaign_id = ?', 'i', $id);
    $run('DELETE FROM communications WHERE campaign_id = ?', 'i', $id);
    $run('DELETE FROM volunteer_hours WHERE campaign_id = ?', 'i', $id);
    $run('DELETE FROM non_cash_donations WHERE campaign_id = ?', 'i', $id);
    $run('DELETE FROM donations WHERE eventID = ?', 'i', $id);
    $run('DELETE FROM dbevents WHERE id = ?', 'i', $id);
}

// Donor activity and contact rows are removed before the donor.
$email = $marker . '@example.test';
foreach ($run('SELECT id FROM donors WHERE email = ?', 's', $email) as $row) {
    $id = (int) $row['id'];
    $run('DELETE FROM communications WHERE donor_id = ?', 'i', $id);
    $run('DELETE FROM volunteer_hours WHERE donor_id = ?', 'i', $id);
    $run('DELETE FROM non_cash_donations WHERE donor_id = ?', 'i', $id);
    $run('DELETE FROM donations WHERE donorID = ?', 'i', $id);
    $run('DELETE FROM donor_contacts WHERE donor_id = ?', 'i', $id);
    $run('DELETE FROM donors WHERE id = ?', 'i', $id);
}
$con->commit();
$con->close();
`;

  execFileSync(process.env.FISHNET_PHP_CLI || 'php', ['-r', php], {
    cwd: process.cwd(),
    input: JSON.stringify({ marker }),
    encoding: 'utf8',
    stdio: ['pipe', 'pipe', 'pipe'],
  });
}

module.exports = { cleanupTestData, loginAs, testMarker };
