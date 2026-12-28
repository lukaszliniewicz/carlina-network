import { expect, test } from '@playwright/test';

test('YouTube upload metadata fields are legible and editable at desktop and mobile widths', async ({ page }) => {
  await page.goto('/lms-youtube-metadata.html', { waitUntil: 'domcontentloaded' });

  const metadata = page.getByTestId('lms-youtube-metadata');
  const title = metadata.getByLabel('Title');
  const description = metadata.getByLabel('Description');
  await expect(metadata.getByText('YouTube details')).toBeVisible();
  await expect(title).toHaveValue('Freedom of conscience — 30 August 2026');
  await expect(description).toHaveValue('A session with Ada Example on the Eightfold Path.');
  await expect(metadata.getByText('Applied to the new unlisted YouTube upload.')).toBeVisible();

  await title.fill('Eightfold Path — Morning session');
  await description.fill('Recorded on 30 August 2026.');
  await expect(title).toHaveValue('Eightfold Path — Morning session');
  await expect(description).toHaveValue('Recorded on 30 August 2026.');

  await page.setViewportSize({ width: 390, height: 844 });
  await expect(metadata).toBeVisible();
  await expect(title).toBeVisible();
  await expect(description).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
});
