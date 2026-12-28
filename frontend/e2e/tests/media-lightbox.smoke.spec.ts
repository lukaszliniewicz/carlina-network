import { expect, test } from '@playwright/test';

test('video attachments open as playable media without image-only controls', async ({ page }) => {
  await page.goto('/media-lightbox.html');

  const dialog = page.getByRole('dialog', { name: 'Video player' });
  await expect(dialog).toBeVisible();
  await expect(dialog.locator('video')).toHaveAttribute('controls', '');
  await expect(dialog.locator('video')).toHaveAttribute('src', /^data:video\/webm;base64,/);
  await expect(dialog.getByTitle('Download video')).toBeVisible();
  await expect(dialog.getByTitle(/Zoom out/)).toHaveCount(0);

  await dialog.getByRole('button', { name: 'Next media' }).click();
  await expect(page.getByRole('dialog', { name: 'Diagram viewer' })).toBeVisible();
  await expect(page.getByTitle(/Zoom out/)).toBeVisible();
});
