import { expect, test } from '@playwright/test';

for (const [surface, mobile] of [
    ['app', false],
    ['shell', false],
    ['app', true],
    ['shell', true],
] as const) {
    test(`${surface} ${mobile ? 'mobile' : 'desktop'} warms a bounded first screen of avatars before My Groups opens`, async ({
        page,
    }, testInfo) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const avatars: string[] = [];
        let active = 0;
        let peak = 0;
        let projections = 0;
        await page.route('**/wp-json/**', async (route) => {
            if (route.request().url().includes('/sidebar/groups')) {
                projections++;
                await route.fulfill({
                    json: Array.from({ length: 80 }, (_, i) => ({
                        id: i + 1,
                        name: `Group ${i + 1}`,
                        link: `/network/groups/group-${i + 1}`,
                        avatar: `/avatars/group-${i + 1}.svg`,
                    })),
                });
            } else await route.fulfill({ json: { count: 0 } });
        });
        await page.route('**/avatars/*', async (route) => {
            avatars.push(route.request().url());
            peak = Math.max(peak, ++active);
            await new Promise((resolve) => setTimeout(resolve, 40));
            await route.fulfill({
                contentType: 'image/svg+xml',
                body: '<svg xmlns="http://www.w3.org/2000/svg" width="50" height="50"><rect width="50" height="50" fill="#2476ba"/></svg>',
            });
            active--;
        });
        await page.goto(`/sidebar-performance.html?surface=${surface}`);
        const sidebar = page.getByRole('complementary', { name: 'User navigation' });
        if (mobile) await page.getByRole('button', { name: 'Open sidebar' }).click();
        else await sidebar.hover();
        await expect.poll(() => avatars.length).toBe(12);
        await expect.poll(() => active).toBe(0);
        expect(peak).toBeLessThanOrEqual(2);
        await sidebar.getByRole('button', { name: 'Groups', exact: true }).click();
        await sidebar.getByRole('link', { name: 'My Groups', exact: true }).click();
        await expect(sidebar.getByRole('link', { name: 'Group 1', exact: true })).toBeVisible();
        const images = sidebar.locator('.flyout-list img');
        await expect(images).toHaveCount(80);
        await expect(images.locator('visible=true').first()).toHaveJSProperty('complete', true);
        await expect(sidebar.locator('.flyout-list img[loading="eager"]')).toHaveCount(12);
        await expect(sidebar.locator('.flyout-list img[loading="lazy"]')).toHaveCount(68);
        expect(projections).toBe(1);
        if (testInfo.project.name === 'chromium')
            await page.screenshot({ path: testInfo.outputPath('groups.png') });
    });
}

for (const fail of [false, true]) {
    test(`clear all is immediate and ${fail ? 'restores the list on failure' : 'preserves new arrivals after one bulk request'}`, async ({
        page,
    }) => {
        let notes = Array.from({ length: 120 }, (_, i) => ({
            id: 120 - i,
            is_new: true,
            date_notified: '2026-09-06T12:00:00Z',
            bp_formatted: { text: `Update ${120 - i}`, link: '' },
        }));
        let finish!: () => void;
        const pending = new Promise<void>((resolve) => {
            finish = resolve;
        });
        const writes: string[] = [];
        let listReads = 0;
        await page.route('**/wp-json/**', async (route) => {
            const url = new URL(route.request().url());
            if (url.pathname.endsWith('/notifications/clear')) {
                writes.push(`${route.request().method()} ${url.pathname}`);
                await pending;
                if (!fail)
                    notes = [
                        {
                            id: 121,
                            is_new: true,
                            date_notified: '2026-09-06T12:01:00Z',
                            bp_formatted: { text: 'New arrival', link: '' },
                        },
                    ];
                await route.fulfill({
                    status: fail ? 500 : 200,
                    json: fail ? { message: 'Try again' } : { affected: 120 },
                });
            } else if (url.pathname.endsWith('/notifications/unread-count')) {
                await route.fulfill({ json: { count: notes.length } });
            } else if (url.pathname.endsWith('/buddypress/v1/notifications')) {
                listReads++;
                await route.fulfill({
                    json: notes.slice(0, Number(url.searchParams.get('per_page') || 12)),
                });
            } else if (route.request().method() !== 'GET') {
                writes.push(`${route.request().method()} ${url.pathname}`);
                await route.fulfill({ json: {} });
            } else
                await route.fulfill({
                    json: url.pathname.endsWith('/sidebar/groups') ? [] : { count: 0 },
                });
        });
        await page.goto('/sidebar-performance.html');
        const sidebar = page.getByRole('complementary', { name: 'User navigation' });
        await sidebar.hover();
        await sidebar.getByRole('link', { name: /^Notifications/ }).click();
        await expect(sidebar.getByRole('button', { name: /^Update 120/ })).toBeVisible();
        await expect(sidebar.locator('.counter')).toHaveText('120');
        const initialReads = listReads;
        await sidebar.getByRole('button', { name: 'Clear all notifications' }).click();
        // It asks first, since this cannot be undone.
        await page.getByRole('button', { name: 'Clear all', exact: true }).click();
        await expect(sidebar.locator('.counter')).toHaveCount(0, { timeout: 300 });
        // The panel closed when the pointer went to the question.
        await sidebar.hover();
        await sidebar.getByRole('link', { name: /^Notifications/ }).click();
        await expect(sidebar.getByText('No notifications', { exact: true })).toBeVisible();
        await expect(
            sidebar.getByRole('button', { name: /^Clear(ing| all) notifications/ }),
        ).toBeDisabled();
        await page.evaluate(() => window.dispatchEvent(new Event('visibilitychange')));
        await expect.poll(() => writes.length).toBe(1);
        expect(writes).toEqual(['POST /wp-json/iarf/v1/notifications/clear']);
        expect(listReads).toBe(initialReads);
        finish();
        if (fail) {
            await expect(sidebar.getByRole('button', { name: /^Update 120/ })).toBeVisible();
            await expect(sidebar.locator('.counter')).toHaveText('120');
            await expect(
                page.getByText('Notifications could not be cleared. Please try again.', {
                    exact: true,
                }),
            ).toBeVisible();
        } else {
            await expect(sidebar.getByRole('button', { name: /^New arrival/ })).toBeVisible();
            await expect(sidebar.locator('.counter')).toHaveText('1');
            expect(writes).toHaveLength(1);
        }
    });
}

for (const scale of [1, 2]) {
    test.describe(`directory avatars at ${scale}x`, () => {
        test.use({ deviceScaleFactor: scale });
        test('members select an appropriately sized image and compact groups expose thumbnails', async ({
            page,
        }, testInfo) => {
            await page.route('**/wp-json/**', async (route) => {
                const url = new URL(route.request().url());
                const path = url.pathname;
                const avatar_urls = { thumb: '/avatars/thumb.svg', full: '/avatars/full.svg' };
                if (path.endsWith('/iarf/v1/directory/members')) {
                    const per_page = Number(url.searchParams.get('per_page') || 20);
                    await route.fulfill({
                        json: {
                            items: [
                                {
                                    id: 22,
                                    name: 'Ada Member',
                                    slug: 'ada',
                                    avatar_urls,
                                    member_types_display: [],
                                    directory_details: [],
                                    directory_summary: '',
                                    directory_badges: [],
                                },
                            ],
                            total: 1,
                            page: 1,
                            per_page,
                            total_pages: 1,
                            schema: {
                                schema_version: 1,
                                revision: 'fixture',
                                filters: [],
                                details: [],
                                member_types: [],
                                defaults: { sort: 'active', view: 'grid' },
                            },
                        },
                    });
                } else if (path.endsWith('/buddypress/v1/groups')) {
                    await route.fulfill({
                        json: [
                            {
                                id: 23,
                                name: 'Interfaith Group',
                                slug: 'interfaith',
                                status: 'public',
                                avatar_urls,
                                total_member_count: 20,
                            },
                        ],
                    });
                } else
                    await route.fulfill({
                        json: path.endsWith('/sidebar/groups') ? [] : { count: 0 },
                    });
            });
            await page.route('**/avatars/*', async (route) => {
                const size = route.request().url().includes('thumb') ? 96 : 300;
                await route.fulfill({
                    contentType: 'image/svg+xml',
                    body: `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}"><circle cx="${size / 2}" cy="${size / 2}" r="${size / 2}" fill="#2476ba"/></svg>`,
                });
            });
            await page.goto('/sidebar-performance.html?view=members');
            await page.mouse.move(1200, 700);
            await expect(page.getByRole('complementary', { name: 'User navigation' })).toHaveCSS(
                'width',
                '84px',
            );
            const member = page.getByRole('img', { name: 'Ada Member' });
            await expect(member).toBeVisible();
            await expect
                .poll(() => member.evaluate((image) => (image as HTMLImageElement).currentSrc))
                .toContain(scale === 1 ? '/thumb.svg' : '/full.svg');
            if (scale === 1 && testInfo.project.name === 'chromium')
                await page.screenshot({ path: testInfo.outputPath('members.png') });
            await page.goto('/sidebar-performance.html?view=groups');
            await page.getByRole('button', { name: 'List View' }).click();
            await expect(
                page.getByRole('link', { name: 'Interfaith Group', exact: true }),
            ).toBeVisible();
            await expect(page.locator('main img')).toHaveAttribute('src', '/avatars/thumb.svg');
            if (scale === 1 && testInfo.project.name === 'chromium')
                await page.screenshot({ path: testInfo.outputPath('group-directory.png') });
        });
    });
}
