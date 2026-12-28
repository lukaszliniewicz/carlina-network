import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.goto('/timezone-combobox.html');
});

test('commits only listed timezone values with APG keyboard semantics', async ({ page }) => {
  const combobox = page.getByRole('combobox', { name: 'Meeting timezone' });
  const committed = page.getByTestId('committed-timezone');

  await expect(combobox).toHaveValue('UTC');
  await combobox.focus();
  await expect(combobox).toHaveAttribute('aria-expanded', 'true');
  const listbox = page.locator(`#${await combobox.getAttribute('aria-controls')}`);
  await expect(listbox).toBeVisible();

  await combobox.pressSequentially('new york');
  const newYork = listbox.getByRole('option').filter({ hasText: 'America/New_York' });
  await expect(newYork).toHaveCount(1);
  await expect(newYork).toContainText(/^New York \(UTC[+-]\d+(?::\d+)?\)/);
  const activeDescendant = await combobox.getAttribute('aria-activedescendant');
  expect(activeDescendant).toBeTruthy();
  await expect(page.locator(`#${activeDescendant}`)).toHaveAttribute('role', 'option');

  await combobox.press('Enter');
  await expect(committed).toHaveText('America/New_York');
  await expect(combobox).toHaveAttribute('aria-expanded', 'false');

  await combobox.focus();
  await combobox.press('ControlOrMeta+A');
  await combobox.fill('definitely not a timezone');
  await expect(committed).toHaveText('America/New_York');
  await combobox.press('Tab');
  await expect(combobox).not.toHaveValue('definitely not a timezone');
  await expect(combobox).toHaveAttribute('aria-expanded', 'false');

  await combobox.focus();
  await combobox.press('ControlOrMeta+A');
  await combobox.fill('London');
  await combobox.press('Escape');
  await expect(committed).toHaveText('America/New_York');
  await expect(combobox).not.toHaveValue('London');
});

test('portals beyond clipping ancestors and follows viewport changes', async ({ page }) => {
  const card = page.getByTestId('clipping-card');
  const combobox = page.getByRole('combobox', { name: 'Meeting timezone' });
  await combobox.focus();
  const listbox = page.locator(`#${await combobox.getAttribute('aria-controls')}`);

  const initial = await Promise.all([card.boundingBox(), combobox.boundingBox(), listbox.boundingBox()]);
  expect(initial.every(Boolean)).toBe(true);
  expect(initial[2]!.y + initial[2]!.height).toBeGreaterThan(initial[0]!.y + initial[0]!.height);
  expect(initial[2]!.y).toBeGreaterThanOrEqual(initial[1]!.y + initial[1]!.height);

  await page.evaluate(() => {
    window.scrollTo(0, 40);
    window.visualViewport?.dispatchEvent(new Event('scroll'));
    window.visualViewport?.dispatchEvent(new Event('resize'));
  });
  const movedInput = await combobox.boundingBox();
  const movedListbox = await listbox.boundingBox();
  expect(movedInput).not.toBeNull();
  expect(movedListbox).not.toBeNull();
  expect(Math.abs(movedListbox!.y - (movedInput!.y + movedInput!.height + 4))).toBeLessThanOrEqual(1);
});

test('exposes disabled ownership context through the associated control', async ({ page }) => {
  const locked = page.getByRole('combobox', { name: 'Locked timezone' });
  await expect(locked).toBeDisabled();
  await expect(locked).toHaveAccessibleDescription('The open scheduling poll owns this timezone.');
});
