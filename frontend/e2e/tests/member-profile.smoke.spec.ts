import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.goto('/member-profile.html');
  await expect(page.getByRole('heading', { name: 'Alex (Al) Example' })).toBeVisible();
});

test('keeps the identity divider, removes desktop tab chrome, and labels contact channels safely', async ({ page }) => {
  const desktopNavigation = page.getByRole('navigation', { name: 'Profile sections' });
  await expect.poll(() => desktopNavigation.evaluate((element) => getComputedStyle(element.parentElement!).borderBottomWidth)).toBe('0px');

  await expect(page.getByRole('link', { name: '+31641744951' })).toHaveAttribute('href', 'tel:+31641744951');
  // Apps are availability labels: plain names beside decorative marks, never links.
  const answers = page.getByRole('definition');
  for (const app of ['WhatsApp', 'Signal', 'Telegram', 'Messenger']) {
    await expect(answers.getByText(app, { exact: true })).toBeVisible();
  }
  await expect(answers.getByRole('link', { name: /WhatsApp|Signal|Telegram|Messenger/ })).toHaveCount(0);
  await expect(page.locator('a[href*="wa.me"], a[href*="t.me"], a[href*="signal.me"], a[href*="m.me"]')).toHaveCount(0);
});

test('is responsive, returns focus from More on Escape, and never exposes a visitor account address', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => page.locator('html').evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);

  const navigation = page.getByRole('navigation', { name: 'Profile sections' });
  const more = navigation.getByRole('button', { name: 'More sections' });
  await more.click();
  await expect(more).toHaveAttribute('aria-expanded', 'true');
  await page.keyboard.press('Escape');
  await expect(more).toBeFocused();

  await page.getByRole('button', { name: 'Show private visitor profile' }).click();
  await expect(page.getByRole('heading', { name: 'Private visitor' })).toBeVisible();
  await expect(page.getByText('private-account@example.test')).toHaveCount(0);
  // The contact block shows only what the visitor may see: the public username, no sign-in address.
  await expect(page.getByRole('heading', { name: 'Contact', exact: true })).toBeVisible();
  await expect(page.getByText('@private-visitor', { exact: true })).toBeVisible();
  await expect(page.getByText('Sign-in email')).toHaveCount(0);
  await expect.poll(() => page.locator('html').evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
});
