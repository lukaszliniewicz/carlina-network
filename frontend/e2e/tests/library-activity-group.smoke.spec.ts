import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.goto('/library-activity-group.html');
  await expect(page.getByTestId('library-daily-summary')).toBeVisible();
});

test('keeps one prominent latest item and 49 compact earlier additions', async ({ page }) => {
  await expect(page.getByText('Daily summary')).toHaveCount(0);
  await expect(page.getByText('added 50 items to the library')).toBeVisible();
  await expect(page.getByText('Latest addition')).toBeVisible();
  await expect(page.getByRole('list', { name: 'Earlier additions to the library from this day' })).toBeVisible();
  await expect(page.getByRole('listitem')).toHaveCount(49);
  await expect(page.getByText('49 more')).toBeVisible();

  const list = page.getByRole('list', { name: 'Earlier additions to the library from this day' });
  const firstItem = list.getByRole('listitem').first();
  await expect(firstItem).toContainText('Resource 49: Interfaith cooperation and democratic resilience');
  await expect(firstItem).not.toContainText('Lukasz');
  await expect(firstItem.getByRole('link')).toHaveAttribute('href', '/library/item/resource-49');
  await expect(list.locator('a[href*="/network/activity/"]')).toHaveCount(0);
  await expect.poll(() => list.evaluate(element => element.scrollHeight > element.clientHeight)).toBe(true);
  await list.focus();
  await expect(list).toBeFocused();
});

test('stays within a narrow mobile viewport', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => page.locator('html').evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
  await expect(page.getByText('added 50 items to the library')).toBeVisible();
  await expect(page.getByRole('list', { name: 'Earlier additions to the library from this day' })).toBeVisible();
});
