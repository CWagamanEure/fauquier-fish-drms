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

test('donor can be created, found, edited, and saved', async ({ page }) => {
  const marker = testMarker('donor');
  const email = `${marker}@example.test`;

  try {
    await loginAs(page);
    await page.goto('/addDonor.php');

    await page.locator('#first').fill('Playwright');
    await page.locator('#last').fill(marker);
    await page.locator('#email').fill(email);
    await page.getByRole('button', { name: 'Save donor' }).click();

    await expect(page).toHaveURL(/donorProfile\.php\?id=\d+&saved=1/);
    await expect(page.locator('.profile-head h1')).toContainText(marker);
    await expect(page.locator('.profile-head')).toContainText(email);

    await page.getByRole('link', { name: /Update profile/ }).click();
    await page.locator('#phone').fill('540-555-0199');
    await page.getByRole('button', { name: 'Save changes' }).click();

    await expect(page).toHaveURL(/donorProfile\.php\?id=\d+&saved=1/);
    await expect(page.locator('.profile-head')).toContainText('555-0199');
  } finally {
    cleanupTestData(marker);
  }
});
