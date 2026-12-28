import { expect, test } from '@playwright/test';

test('failed telemetry flush waits for a later trigger and preserves queued samples', async ({
    page,
}) => {
    const batches: Record<string, unknown>[][] = [];
    let fail = true;
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/learning-events/batch') {
            batches.push(route.request().postDataJSON().events);
            // Bound the known failure: five requests stops the old recursive
            // drain without allowing an uncontrolled storm during reproduction.
            if (fail && batches.length < 5)
                return route.fulfill({ status: 503, json: { message: 'Temporarily unavailable' } });
            return route.fulfill({ json: { accepted: 20 } });
        }
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.continue();
    });
    await page.goto('/lms.html?workspace=telemetry');
    await page.getByRole('button', { name: 'Record 20 media samples', exact: true }).click();
    await expect.poll(() => batches.length).toBeGreaterThanOrEqual(1);
    await page.waitForTimeout(300);
    expect(batches).toHaveLength(1);
    fail = false;
    await page.getByRole('button', { name: 'Record 20 media samples', exact: true }).click();
    await expect.poll(() => batches.length).toBe(3);
    expect(batches[1]).toEqual(batches[0]);
    expect(batches[2]).toHaveLength(20);
    expect(batches.flatMap((batch) => batch.map((event) => event.sequence_no))).toEqual([
        ...Array.from({ length: 20 }, (_, index) => index + 1),
        ...Array.from({ length: 40 }, (_, index) => index + 1),
    ]);
});
