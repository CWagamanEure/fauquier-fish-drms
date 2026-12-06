const { test, expect } = require('@playwright/test');
const { cleanupTestData, loginAs, testMarker } = require('./support');

function localDate() {
  const date = new Date();
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

test('staff member can submit outreach to multiple channels', async ({ page }) => {
  const marker = testMarker('outreach');

  try {
    await loginAs(page);
    await page.goto('/addCommunication.php?kind=outreach');
    await expect(page.locator('#kindOut')).toBeChecked();

    await page.getByText('Facebook', { exact: true }).click();
    await page.getByText('LinkedIn', { exact: true }).click();

    await expect(page.locator('input[name="channel[]"][value="facebook"]')).toBeChecked();
    await expect(page.locator('input[name="channel[]"][value="linkedin"]')).toBeChecked();
    await page.locator('#posted_on').fill(localDate());
    await page.locator('#caption').fill(marker);
    await page.locator('#reach').fill('1250');
    await page.getByRole('button', { name: /Save outreach/ }).click();

    await expect(page).toHaveURL(/communications\.php\?tab=outreach&saved=1/);
    await expect(page.getByText(marker, { exact: true })).toBeVisible();
  } finally {
    cleanupTestData(marker);
  }
});
