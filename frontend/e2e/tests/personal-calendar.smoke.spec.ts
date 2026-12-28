import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.clock.setFixedTime(new Date('2026-08-26T12:00:00Z'));
});

test('renders private, meeting, LMS occurrence, and task sources with a clear private-event flow', async ({ page }) => {
  await page.goto('/personal-calendar.html');

  await expect(page.getByRole('heading', { name: 'Calendar', level: 1 })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Personal 1' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Meetings 1' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Courses 1' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Tasks 1' })).toBeVisible();

  const privateEvent = page.locator('.personal-calendar-event-content').filter({ hasText: 'Quiet planning time' });
  await expect(privateEvent).toContainText('10:30am');
  await expect(privateEvent).toHaveAttribute('title', 'Quiet planning time for the autumn programme');

  await page.getByRole('button', { name: 'Add private event' }).click();
  const dialog = page.getByRole('dialog', { name: 'Add private event' });
  await expect(dialog).toContainText('Only you can see it. It is included in your private calendar link, if you use one.');
  await expect(dialog.getByRole('textbox', { name: 'Title' })).toBeFocused();
  await expect(dialog.getByRole('button', { name: 'Add private event' })).toBeVisible();
});

test('private-event fields keep an even gap and the zone picker only shows for timed events', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 720 });
  await page.goto('/personal-calendar.html');
  await page.getByRole('button', { name: 'Add private event' }).click();
  const dialog = page.getByRole('dialog', { name: 'Add private event' });
  const title = dialog.getByRole('textbox', { name: 'Title' });
  const starts = dialog.getByLabel('Starts');
  const titleBox = await title.boundingBox();
  const startsLabelBox = await dialog.locator('label[for="personal-event-start"]').boundingBox();
  // The field gap is 1rem: the next field starts a full gap below the title field.
  expect(startsLabelBox!.y - (titleBox!.y + titleBox!.height)).toBeGreaterThanOrEqual(15);
  await expect(starts).toBeVisible();
  await expect(dialog.getByRole('combobox', { name: 'Time zone' })).toBeVisible();
  const allDayBox = await dialog.getByRole('checkbox', { name: 'All day' }).boundingBox();
  const zoneLabelBox = await dialog.locator('label[for="personal-event-timezone"]').boundingBox();
  expect(zoneLabelBox!.y - (allDayBox!.y + allDayBox!.height)).toBeGreaterThanOrEqual(15);
  await dialog.getByRole('checkbox', { name: 'All day' }).check();
  await expect(dialog.getByRole('combobox', { name: 'Time zone' })).toHaveCount(0);
  await expect(dialog.getByLabel('End date (included)')).toBeVisible();
  // The footer never covers the last field at 1280 by 720.
  const footer = await dialog.getByRole('button', { name: 'Cancel' }).boundingBox();
  const description = dialog.getByRole('textbox', { name: /Description/ });
  await description.scrollIntoViewIfNeeded();
  const descriptionBox = await description.boundingBox();
  expect(descriptionBox!.y + descriptionBox!.height).toBeLessThanOrEqual(footer!.y);
});

test('uses compact three-line, title-first calendar cells with useful width on mobile', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/personal-calendar.html');

  const privateEvent = page.locator('.personal-calendar-event-content').filter({ hasText: 'Quiet planning time' });
  await expect(privateEvent).toHaveText('Quiet planning time for the autumn programme');
  await expect(privateEvent).not.toContainText('10:30am');

  const metrics = await privateEvent.evaluate((element) => {
    const style = getComputedStyle(element);
    return {
      height: element.getBoundingClientRect().height,
      lineHeight: Number.parseFloat(style.lineHeight),
      width: element.getBoundingClientRect().width,
    };
  });
  expect(metrics.width).toBeGreaterThanOrEqual(38);
  expect(metrics.height).toBeGreaterThan(metrics.lineHeight * 2);
  expect(metrics.height).toBeLessThanOrEqual(metrics.lineHeight * 3 + 1);
});
