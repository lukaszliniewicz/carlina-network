import { expect, test } from '@playwright/test';
for (const phone of [false, true]) {
  test(`reply attachment warning preserves files and submits text (${phone ? 'phone' : 'desktop'})`, async ({ page }) => {
    if (phone) await page.setViewportSize({ width: 390, height: 844 });
    let attempts = 0;
    let fail = true;
    await page.route('**/wp-json/**', route => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      if (path === '/wp-json/wp/v2/media') return route.fulfill({ json: [{ id: 101, title: { rendered: 'Draft.docx' }, source_url: '/draft.docx', mime_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', media_details: {} }] });
      if (path === '/wp-json/iarf/v1/activity' && request.method() === 'POST') {
        attempts++;
        const data = request.postDataJSON();
        expect(data.type).toBe('activity_comment');
        expect(data.content).toContain('Attached is the draft.');
        expect(data.attachments.map((file: { attachment_id: number }) => file.attachment_id)).toEqual([101]);
        return route.fulfill(fail ? { status: 500, json: { message: 'Temporary test failure. Please retry.' } } : { json: { success: true, id: 201 } });
      }
      return route.fulfill({ json: [] });
    });
    await page.goto('/activity-reply.html');
    await page.getByRole('button', { name: 'Add attachments', exact: true }).click();
    await page.getByTitle('Draft.docx', { exact: true }).click();
    await page.getByRole('button', { name: /Attach Selected/ }).click();
    const reply = page.getByRole('button', { name: 'Reply', exact: true });
    const warning = page.getByRole('status').filter({ hasText: 'Add a short message before replying with attachments.' });
    await expect(warning).toBeVisible();
    await expect(reply).toBeDisabled();
    const editor = page.locator('[contenteditable="true"]').first();
    await editor.fill('   ');
    await expect(reply).toBeDisabled();
    expect(attempts).toBe(0);
    await page.screenshot({ path: `e2e/test-results/reply-warning-${phone ? 'phone' : 'desktop'}.png` });
    await editor.fill('Attached is the draft.');
    await expect(warning).toHaveCount(0);
    await expect(reply).toBeEnabled();
    await reply.click();
    await expect(page.getByText('Temporary test failure. Please retry.', { exact: true })).toBeVisible();
    await expect(editor).toContainText('Attached is the draft.');
    await expect(page.getByRole('button', { name: 'Remove Draft.docx', exact: true })).toBeVisible();
    await expect(page.getByRole('textbox', { name: 'Display name', exact: true })).toHaveValue('Draft.docx');
    fail = false;
    await reply.click();
    await expect(editor).toBeEmpty();
    await expect(page.getByRole('button', { name: 'Remove Draft.docx', exact: true })).toHaveCount(0);
    expect(attempts).toBe(2);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
  });
}
