const { test, expect } = require('@playwright/test');
const { loginAs } = require('./support');

test('viewer cannot access donor, campaign, or outreach editing controls', async ({ page }) => {
  await loginAs(page, 'viewer');

  await page.goto('/addDonor.php');
  await expect(page.locator('#first')).toBeDisabled();
  await expect(page.getByText('Your account can view donors but not change them.')).toBeVisible();

  await page.goto('/campaigns.php');
  await expect(page.getByRole('link', { name: /New campaign/ })).toHaveCount(0);

  await page.goto('/communications.php?tab=outreach');
  await expect(page.getByRole('link', { name: /Log communication/ })).toHaveCount(0);

  await page.goto('/addCommunication.php?kind=outreach');
  const channelInput = page.locator('input[name="channel[]"]').first();
  if (await channelInput.count()) {
    await expect(channelInput).toBeDisabled();
    await expect(page.getByText('Your account can view communications but cannot log them.')).toBeVisible();
  } else {
    await expect(page.getByText('Your account cannot view communications.')).toBeVisible();
  }
});
