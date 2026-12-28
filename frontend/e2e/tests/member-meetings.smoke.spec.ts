import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.goto('/member-meetings.html');
});

test('shows one planned-meetings workspace and opens private details on demand', async ({ page }) => {
  await expect(page.getByRole('heading', { name: 'Meetings' })).toBeVisible();
  await expect(page.getByText('Regional coordinators working meeting')).toBeVisible();
  await expect(page.getByText('Interfaith programme planning')).toBeVisible();
  await expect(page.getByText('Education committee monthly meeting')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Choose time' })).toHaveAttribute('href', '/network/groups/european-chapters/meetings/72/scheduling');

  await page.getByRole('button', { name: 'View details' }).click();
  const dialog = page.getByRole('dialog', { name: 'Interfaith programme planning' });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByText('Prepare the autumn programme')).toBeVisible();
  await expect(dialog.getByRole('link', { name: 'Join meeting' })).toHaveAttribute('href', 'https://zoom.example.test/j/52');
});

test('private meeting creation is labelled, responsive, and uses the real member picker', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => page.locator('html').evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
  await page.getByRole('button', { name: 'Add private meeting' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'Add private meeting' });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByLabel('Title *')).toBeVisible();
  await expect(dialog.getByLabel('Date and time *')).toBeVisible();
  await expect(dialog.getByRole('combobox', { name: 'Timezone' })).toBeVisible();
  await expect.poll(() => dialog.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);

  await dialog.getByRole('button', { name: 'Select people' }).click();
  await expect(page.getByText('Select meeting participants')).toBeVisible();
  await expect(page.getByText('Daniel Okafor with an intentionally long display name')).toBeVisible();
});
