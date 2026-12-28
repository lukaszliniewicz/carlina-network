import { expect, test } from '@playwright/test';
import { notificationFixtures } from '../harness/notification-fixtures';

test('renders recovered plugin details, complete fallback labels, and safe destinations in both views', async ({ page }) => {
  const unexpectedImages: string[] = [];
  page.on('request', (request) => {
    if (request.url().includes('unexpected-image')) unexpectedImages.push(request.url());
  });
  await page.goto('/notifications.html');

  for (const surface of [page.getByRole('region', { name: 'Full notifications' }), page.getByRole('complementary', { name: 'Shell preview' })]) {
    await expect(surface.getByRole('link', { name: 'Task deadline: Prepare the annual report' })).toHaveAttribute('href', /\/network\/members\/luke\/tasks\?task=72$/);
    await expect(surface.getByRole('link', { name: 'Ada commented on your item "Freedom & Belief"' })).toHaveAttribute('href', /\/library\/item\/93#comment-72$/);
    await expect(surface.getByRole('link', { name: /Your membership request was accepted/ })).toBeVisible();
    await expect(surface.getByText('Notification details are unavailable.', { exact: true })).toBeVisible();
    await expect(surface.getByText('An update with a safe fallback label', { exact: true })).toBeVisible();
    await expect(surface.locator('a a, script, img, a[href^="javascript:"]')).toHaveCount(0);
  }
  expect(unexpectedImages).toEqual([]);

  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => page.locator('html').evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
  await page.getByRole('region', { name: 'Full notifications' }).getByRole('link', { name: 'Task deadline: Prepare the annual report' }).click();
  await expect(page).toHaveURL(/\/network\/members\/luke\/tasks\?task=72$/);
});

for (const action of ['delete', 'read-all'] as const) {
  test(`${action} updates both notification views before the response and rolls back on failure`, async ({ page }) => {
    const notes = notificationFixtures.map(note => ({ ...note, is_new: true }));
    let finish!: () => void;
    const pending = new Promise<void>(resolve => { finish = resolve; });
    const writes: string[] = [];
    await page.route('**/wp-json/**', async route => {
      if (route.request().method() === 'GET') await route.fulfill({ json: notes });
      else {
        writes.push(`${route.request().method()} ${new URL(route.request().url()).pathname}`);
        await pending;
        await route.fulfill({ status: 500, json: { message: 'Please retry' } });
      }
    });
    await page.goto('/notifications.html');
    const full = page.getByRole('region', { name: 'Full notifications' });
    const preview = page.getByRole('complementary', { name: 'Shell preview' });
    await expect(full.getByRole('button', { name: 'Mark all read', exact: true })).toBeVisible();
    await full.getByRole('button', { name: action === 'delete' ? 'Delete' : 'Mark all read', exact: true }).first().click();
    if (action === 'delete') {
      for (const surface of [full, preview]) {
        await expect(surface.getByRole('link', { name: 'Task deadline: Prepare the annual report' })).toHaveCount(0, { timeout: 300 });
      }
    } else {
      await expect(full.getByRole('button', { name: 'Mark as Read', exact: true })).toHaveCount(0, { timeout: 300 });
      await expect(preview.locator('.sidebar-preview-unread-dot')).toHaveCount(0);
    }
    await expect.poll(() => writes.length).toBe(1);
    expect(writes).toEqual([action === 'delete' ? 'DELETE /wp-json/buddypress/v1/notifications/105' : 'POST /wp-json/iarf/v1/notifications/read-all']);
    finish();
    await expect(full.getByRole('link', { name: 'Task deadline: Prepare the annual report' })).toBeVisible();
    await expect(preview.locator('.sidebar-preview-unread-dot')).toHaveCount(5);
    await expect(full.getByRole('button', { name: 'Mark as Read', exact: true })).toHaveCount(5);
  });
}
