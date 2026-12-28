import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

// The reserve the launcher publishes on <html> (N-05), read back the way an
// embedded app would consume it.
async function launcherReserve(page: Page) {
  return page.evaluate(() => {
    const style = window.getComputedStyle(document.documentElement);
    return {
      blockEnd: style.getPropertyValue('--iarf-launcher-reserve-block-end').trim(),
      inlineEnd: style.getPropertyValue('--iarf-launcher-reserve-inline-end').trim(),
    };
  });
}

test('the launcher publishes its reserve at phone and desktop widths', async ({ page }) => {
  await page.goto('/universal-actions.html');
  const messages = page.getByRole('button', { name: 'Messages: 2 unread messages' });
  await expect(messages).toBeVisible();

  // Desktop: 56px button plus the 8px gap on each axis.
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '64px', inlineEnd: '64px' });

  // Phone: the button shrinks to 48px, so the reserve follows it.
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '56px', inlineEnd: '56px' });
});

test('the reserve follows the expanded menu, the open widget, the phone sidebar and unmount', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/universal-actions.html');
  await page.getByTestId('enable-translate').click();

  const launcher = page.getByRole('button', { name: 'Open quick actions, 2 unread messages' });
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '56px', inlineEnd: '56px' });

  // Expanded upward: the block-end reserve reaches the top of the menu and
  // the inline-end reserve covers the menu's full width plus its gap.
  await launcher.click();
  const dialog = page.getByRole('dialog', { name: 'Quick actions' });
  await expect(dialog).toBeVisible();
  const expanded = await launcherReserve(page);
  const dialogBox = await dialog.boundingBox();
  expect(dialogBox).not.toBeNull();
  expect(Math.abs(Number.parseInt(expanded.blockEnd, 10) - (844 - dialogBox!.y))).toBeLessThanOrEqual(2);
  expect(Number.parseInt(expanded.inlineEnd, 10)).toBeGreaterThan(300);
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '56px', inlineEnd: '56px' });

  // Phone sidebar open: the launcher is styled away, so the reserve is 0px.
  await page.evaluate(() => {
    const sidebar = document.createElement('div');
    sidebar.className = 'sidebar';
    sidebar.dataset.testSidebar = 'true';
    document.querySelector('.iarf-network')?.appendChild(sidebar);
  });
  await page.evaluate(() => {
    document.querySelector('[data-test-sidebar="true"]')?.classList.add('mobile-active');
  });
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '0px', inlineEnd: '0px' });
  await page.evaluate(() => {
    document.querySelector('[data-test-sidebar="true"]')?.classList.remove('mobile-active');
    document.querySelector('[data-test-sidebar="true"]')?.remove();
  });
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '56px', inlineEnd: '56px' });

  // Messages widget open: hidden launcher, zero reserve; closing restores it.
  await launcher.click();
  await dialog.getByRole('button', { name: 'Messages: 2 unread messages' }).click();
  await expect(page.getByTestId('messages-state')).toHaveText('open');
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '0px', inlineEnd: '0px' });
  await page.getByTestId('close-widget').click();
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '56px', inlineEnd: '56px' });

  // Unmounted (the messages page never mounts it): the reserve stays 0px.
  await page.getByTestId('toggle-launcher').click();
  await expect.poll(() => launcherReserve(page)).toEqual({ blockEnd: '0px', inlineEnd: '0px' });
});

test('the update toast sits below the header, clear of the launcher and reachable by keyboard', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/universal-actions.html');
  await page.getByTestId('show-update-toast').click();

  const reload = page.getByRole('button', { name: 'Reload', exact: true });
  await expect(reload).toBeVisible();
  await expect(page.getByTestId('update-toast-state')).toHaveText('shown');

  const toastCard = page.locator('.iarf-toast-viewport--top section').first();
  const toastBox = await toastCard.boundingBox();
  const launcherBox = await page.getByRole('button', { name: 'Messages: 2 unread messages' }).boundingBox();
  expect(toastBox).not.toBeNull();
  expect(launcherBox).not.toBeNull();
  // Below the 72px phone header (plus the toast gap), and well above the launcher.
  expect(toastBox!.y).toBeGreaterThanOrEqual(72);
  expect(toastBox!.y + toastBox!.height).toBeLessThan(launcherBox!.y);

  // Announced politely and focusable in tab order.
  await expect(toastCard).toHaveAttribute('aria-live', 'polite');
  await reload.focus();
  await expect(reload).toBeFocused();

  await page.getByRole('button', { name: 'Later', exact: true }).click();
  await expect(page.getByTestId('update-toast-state')).toHaveText('dismissed');
  await expect(reload).toHaveCount(0);
});

test('the universal launcher upgrades from one direct action to an accessible translator palette', async ({ page }) => {
  await page.goto('/universal-actions.html');

  const directMessages = page.getByRole('button', { name: 'Messages: 2 unread messages' });
  await expect(directMessages).toBeVisible();
  await directMessages.click();
  await expect(page.getByTestId('messages-state')).toHaveText('open');

  await page.getByTestId('reset-actions').click();
  await page.getByTestId('enable-translate').click();

  const launcher = page.getByRole('button', { name: 'Open quick actions, 2 unread messages' });
  await expect(launcher).toBeVisible();
  await launcher.click();

  const dialog = page.getByRole('dialog', { name: 'Quick actions' });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole('button', { name: 'Close quick actions' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(launcher).toBeFocused();

  await launcher.click();
  await dialog.getByRole('button', { name: 'Translate: Choose a language for this page' }).click();
  await expect(page.getByTestId('translate-request')).toHaveText(
    '{"version":1,"action":"open","source":"universal-launcher"}',
  );
  await expect(page.getByTestId('messages-state')).toHaveText('idle');
});

test('a cold message widget keeps the launcher usable through pending, failure, and retry states', async ({ page }) => {
  await page.goto('/universal-actions.html');

  const messages = page.getByRole('button', { name: 'Messages: 2 unread messages' });
  await page.getByTestId('set-pending-widget').click();
  await messages.click();

  await expect(page.getByTestId('messages-state')).toHaveText('loading');
  await expect(messages).toBeVisible();
  await expect(messages).toBeDisabled();
  await expect(messages).toHaveAttribute('aria-busy', 'true');

  await page.getByTestId('reset-actions').click();
  await page.getByTestId('set-failing-widget').click();
  await messages.click();

  await expect(page.getByTestId('messages-state')).toHaveText('idle');
  await expect(messages).toBeVisible();
  await expect(messages).toBeEnabled();
  await expect(messages).not.toHaveAttribute('aria-busy');

  await page.getByTestId('set-ready-widget').click();
  await messages.click();
  await expect(page.getByTestId('widget-committed')).toHaveText('ready');
  await expect(page.getByTestId('messages-state')).toHaveText('open');
  await expect(messages).toBeHidden();
  await page.getByTestId('close-widget').click();
  await expect(messages).toBeVisible();
  await expect(messages).toBeFocused();
});

test('a guarded same-URL widget chunk failure requires an explicit refresh before it can load again', async ({ page }) => {
  const widgetRequests: string[] = [];
  await page.route('**/assets/**', async (route) => {
    const requestUrl = route.request().url();
    const normalizedUrl = requestUrl.toLowerCase();
    if (!requestUrl.endsWith('.js') || !normalizedUrl.includes('chunk-retry-widget')) {
      await route.continue();
      return;
    }

    widgetRequests.push(requestUrl);
    if (widgetRequests.length <= 2) {
      await route.abort('failed');
      return;
    }
    await route.continue();
  });

  await page.goto('/universal-actions.html?chunk-retry=1');
  const messages = page.getByRole('button', { name: 'Messages: 2 unread messages' });
  await messages.click();

  await page.waitForURL((url) => url.searchParams.has('_iarf_chunk_recovery'));
  const firstRecoveryAt = new URL(page.url()).searchParams.get('_iarf_chunk_recovery');
  await expect(page.getByTestId('messages-state')).toHaveText('idle');

  await messages.click();
  const reloadMessages = page.getByRole('button', {
    name: 'Reload to restore messages: Refresh this page to restore messages',
  });
  await expect(page.getByTestId('messages-recovery-state')).toHaveText('required');
  await expect(reloadMessages).toBeVisible();

  await Promise.all([
    page.waitForURL((url) => (
      url.searchParams.get('_iarf_chunk_recovery') !== firstRecoveryAt
    )),
    reloadMessages.click(),
  ]);
  await expect(page.getByTestId('messages-recovery-state')).toHaveText('not-required');

  await messages.click();
  await expect(page.getByTestId('widget-committed')).toHaveText('ready');
  await expect(widgetRequests).toHaveLength(3);
  expect(new Set(widgetRequests).size).toBe(1);
});
