import { expect, test } from '@playwright/test';

test('inserting a local time does not submit or close the surrounding post editor', async ({ page }) => {
  await page.goto('/local-time.html');

  await page.getByLabel('Date and time').fill('12-12-2026 12:30 UTC');
  await page.getByRole('button', { name: 'Insert time' }).click();

  await expect(page.getByRole('dialog', { name: 'Insert a local time' })).toHaveCount(0);
  await expect(page.getByTestId('post-editor')).toBeVisible();
  await expect(page.getByTestId('composer-state')).toHaveText('Composer open');
  await expect(page.getByTestId('outer-submit-count')).toHaveText('0');
  await expect(page.getByTestId('saved-time')).toHaveText('Inserted 12-12-2026 12:30 UTC');
});
