const { test, expect } = require('@playwright/test');
const { cleanupTestData, loginAs, testMarker } = require('./support');

function localDate(offsetDays = 0) {
  const date = new Date();
  date.setDate(date.getDate() + offsetDays);
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

test('manager can create a campaign and open its detail page', async ({ page }) => {
  const marker = testMarker('campaign');

  try {
    await loginAs(page);
    await page.goto('/campaigns.php');
    await page.getByRole('link', { name: /New campaign/ }).click();

    await page.locator('#name').fill(marker);
    await page.locator('#cash_goal').fill('750');
    await page.locator('#start_date').fill(localDate());
    await page.locator('#end_date').fill(localDate(30));
    await page.getByRole('button', { name: 'Create campaign' }).click();

    await expect(page).toHaveURL(/campaign\.php\?id=\d+&saved=1/);
    await expect(page.locator('h1')).toContainText(marker);
    await expect(page.locator('h1')).toContainText('Active');
  } finally {
    cleanupTestData(marker);
  }
});
