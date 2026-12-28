import { expect, test } from '@playwright/test';

const ORIGIN = 'http://127.0.0.1:4187';

for (const [route, variant] of [
  ['activity', 'generic'],
  ['messages', 'messages'],
] as const) {
  test(`the complete App tree owns the ${route} query loader`, async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => {
      if (message.type() === 'error') errors.push(message.text());
    });

    // Keep the route query pending so the real page-level loader renders.
    // The app should retain its provider all the way through the default
    // BrowserRouter/Layout/ErrorBoundary/Routes structure.
    await page.route(`${ORIGIN}/wp-json/**`, () => new Promise(() => undefined));
    await page.goto(`/route-loading-app.html?route=${route}`, { waitUntil: 'domcontentloaded' });

    const loader = page.locator(`.iarf-route-loading[data-iarf-loading-variant="${variant}"][data-iarf-loading-stage="query"]`);
    await expect(loader).toBeVisible();
    await expect(page.getByText('Something went wrong')).toHaveCount(0);
    expect(errors).toEqual([]);
  });
}
