import { expect, test, type Page } from '@playwright/test';

async function fixture(page: Page, { canManage = true, failFirstSave = false } = {}) {
  const saves: Record<string, unknown>[] = [];
  let course = {
    id: 42, slug: '42', title: 'A place for every perspective', description: '<p>A course about dialogue.</p>',
    type: 'self-paced', status: 'draft', source_language: 'en', timezone: 'UTC', access_mode: 'public',
    image_url: '/fixtures/cover.svg', image_attachment_id: 901, image_position: { x: 50, y: 50 }, content_revision: 7,
    syllabus: [], contributors: [], organisers: [], course_materials: [],
    capabilities: { can_manage_course: canManage, can_publish: canManage }, feature_flags: { async_publication: true },
  };
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
    if (url.pathname === '/fixtures/cover.svg') return route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="800" viewBox="0 0 1200 800"><rect width="1200" height="800" fill="#d0e1e8"/><path d="M0 510 Q230 70 480 500 T1200 480 V800 H0Z" fill="#5b8788"/><path d="M0 690 Q400 180 700 540 T1200 510 V800 H0Z" fill="#224b54"/><circle cx="840" cy="180" r="100" fill="#f4bc68"/><path d="M0 770 H1200" stroke="#dfa561" stroke-width="60"/></svg>' });
    if (url.pathname === '/wp-json/wp/v2/media') return route.fulfill({ json: [{ id: 901, media_type: 'image', mime_type: 'image/svg+xml', title: { rendered: 'Existing course cover' }, source_url: '/fixtures/cover.svg?size=large', alt_text: 'Existing course cover', media_details: {} }] });
    if (url.pathname === '/wp-json/iarf-lms/v1/courses/42') {
      if (route.request().method() !== 'GET') {
        const payload = route.request().postDataJSON();
        saves.push(payload);
        if (failFirstSave && saves.length === 1) return route.fulfill({ status: 500, json: { message: 'Temporary save failure. Please try again.' } });
        expect(payload.expected_revision).toBe(course.content_revision);
        course = { ...course, ...payload, content_revision: course.content_revision + 1 };
        return route.fulfill({ json: { success: true, content_revision: course.content_revision } });
      }
      return route.fulfill({ json: course });
    }
    if (url.pathname === '/wp-json/iarf-lms/v1/settings') return route.fulfill({ json: { async_publication_enabled: true } });
    if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
    return route.continue();
  });
  return { saves: () => saves, course: () => course };
}

for (const mobile of [false, true]) {
  test(`drag, cancel, save and reload a cover (${mobile ? 'phone' : 'desktop'})`, async ({ page }) => {
    if (mobile) await page.setViewportSize({ width: 390, height: 844 });
    const state = await fixture(page);
    await page.goto('/lms.html?workspace=cover');
    await page.getByText('Cover and thumbnail', { exact: true }).click();
    await page.getByRole('button', { name: 'Reposition', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Reposition page cover', exact: true });
    const crop = dialog.getByRole('group', { name: 'Draggable page cover preview' });
    await expect(dialog.getByRole('button', { name: 'Save Draft' })).toBeEnabled();
    const axisLabel = 'Horizontal position';
    const bounds = (await crop.boundingBox())!;
    await page.mouse.move(bounds.x + bounds.width / 2, bounds.y + bounds.height / 2);
    await page.mouse.down();
    await page.mouse.move(bounds.x + bounds.width / 2 + 35, bounds.y + bounds.height / 2, { steps: 5 });
    await page.mouse.up();
    expect(Number(await dialog.getByRole('slider', { name: axisLabel }).inputValue())).toBeLessThan(50);
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
    expect(state.saves()).toHaveLength(0);
    await expect(page.getByRole('img', { name: 'A place for every perspective course image' }).first()).toHaveCSS('object-position', '50% 50%');

    await page.getByRole('button', { name: 'Reposition', exact: true }).click();
    await crop.focus();
    await crop.press('ArrowRight');
    await expect(dialog.getByRole('slider', { name: axisLabel })).toHaveValue('48');
    await expect(dialog.getByText('Only the course page cover changes.').first()).toBeVisible();
    await page.screenshot({ path: `e2e/test-results/cover-position-${mobile ? 'phone' : 'desktop'}.png` });
    await dialog.getByRole('button', { name: 'Save Draft' }).click();
    await expect(dialog).toHaveCount(0);
    expect(state.saves()).toEqual([{ image_position: { x: 48, y: 50 }, expected_revision: 7 }]);
    for (const img of await page.getByRole('img', { name: 'A place for every perspective course image' }).all()) await expect(img).toHaveCSS('object-position', '48% 50%');
    await page.reload();
    await expect(page.getByRole('img', { name: 'A place for every perspective course image' }).first()).toHaveCSS('object-position', '48% 50%');
  });
}

test('failed save preserves crop, reset and retry are available, and Escape cancels', async ({ page }) => {
  const state = await fixture(page, { failFirstSave: true });
  await page.goto('/lms.html?workspace=cover');
  await page.getByText('Cover and thumbnail', { exact: true }).click();
  await page.getByRole('button', { name: 'Reposition', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Reposition page cover' });
  const horizontal = dialog.getByRole('slider', { name: 'Horizontal position' });
  await horizontal.press('Home');
  await dialog.getByRole('button', { name: 'Save Draft' }).click();
  await expect(dialog.getByRole('alert')).toContainText('Temporary save failure');
  await expect(horizontal).toHaveValue('0');
  await dialog.getByRole('button', { name: 'Save Draft' }).click();
  await expect(dialog).toHaveCount(0);
  expect(state.course().image_position.x).toBe(0);
  await page.getByRole('button', { name: 'Reposition', exact: true }).click();
  await dialog.getByRole('button', { name: 'Reset to centre' }).click();
  await expect(horizontal).toHaveValue('50');
  await dialog.press('Escape');
  await expect(dialog).toHaveCount(0);
  expect(state.saves()).toHaveLength(2);
});

test('course editor position is staged in the form and saved with course details', async ({ page }) => {
  const state = await fixture(page);
  await page.goto('/lms.html?workspace=manage');
  await page.getByRole('button', { name: 'Reposition page cover', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Reposition page cover' });
  await dialog.getByRole('slider', { name: 'Vertical position' }).press('End');
  await dialog.getByRole('button', { name: 'Use this position' }).click();
  expect(state.saves()).toHaveLength(0);
  await expect(page.getByRole('img', { name: 'Selected course page cover' })).toHaveCSS('object-position', '50% 100%');
  await page.getByRole('button', { name: 'Select Image', exact: true }).first().click();
  await page.getByAltText('Existing course cover', { exact: true }).click();
  await page.getByRole('button', { name: 'Use selected image', exact: true }).click();
  await expect(page.getByRole('img', { name: 'Selected course page cover' })).toHaveCSS('object-position', '50% 100%');
  await page.getByRole('button', { name: 'Save details', exact: true }).click();
  await expect.poll(() => state.saves().length).toBe(1);
  expect(state.course().image_position).toEqual({ x: 50, y: 100 });
});

test('read-only course viewers see the crop without editing controls', async ({ page }) => {
  await fixture(page, { canManage: false });
  await page.goto('/lms.html?workspace=cover');
  await expect(page.getByRole('img', { name: 'A place for every perspective course image' }).first()).toBeVisible();
  await expect(page.getByRole('button', { name: 'Reposition', exact: true })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Card image' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Edit card' })).toHaveCount(0);
});

test('touch dragging moves the cover and keeps the dialog keyboard focus contained', async ({ page, browserName }) => {
  test.skip(browserName !== 'chromium', 'Native touch input uses the Chromium test protocol.');
  await page.setViewportSize({ width: 390, height: 844 });
  await fixture(page);
  await page.goto('/lms.html?workspace=cover');
  await page.getByText('Cover and thumbnail', { exact: true }).click();
  await page.getByRole('button', { name: 'Reposition', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Reposition page cover' });
  const crop = dialog.getByRole('group', { name: 'Draggable page cover preview' });
  await expect(dialog.getByRole('button', { name: 'Save Draft' })).toBeEnabled();
  const bounds = (await crop.boundingBox())!;
  const touch = await page.context().newCDPSession(page);
  const x = bounds.x + bounds.width / 2;
  const y = bounds.y + bounds.height / 2;
  await touch.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  await touch.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + 35, y }] });
  await touch.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  expect(Number(await dialog.getByRole('slider', { name: 'Horizontal position' }).inputValue())).toBeLessThan(50);
  await dialog.getByRole('button', { name: 'Publish', exact: true }).focus();
  await page.keyboard.press('Tab');
  await expect(dialog.getByRole('button', { name: 'Close page cover positioning' })).toBeFocused();
});
