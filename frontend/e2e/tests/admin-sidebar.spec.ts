import { expect, test } from '@playwright/test';

const adminItems = [
    'User Moderation',
    'Documents',
    'Profiles and Registration',
    'Member Types',
    'Group Types',
    'Feed Generator',
    'Zoom Settings',
    'Email Settings',
    'Contacts',
    'Analytics',
    'Redirects',
];

for (const surface of ['app', 'shell']) {
    for (const width of [390, 1280]) {
        test(`${surface} admin menu remains reachable with host-theme styles at ${width}px`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 640 });
            await page.route('**/wp-json/**', (route) =>
                route.fulfill({
                    json: route.request().url().includes('/notifications/unread-count')
                        ? { count: 0 }
                        : [],
                }),
            );
            await page.goto(`/sidebar-performance.html?surface=${surface}&admin`);
            // Reproduce the production theme's legacy animation cap. This harness
            // also loads the complete app stylesheet, including its list spacing.
            await page.addStyleTag({
                content: `.sidebar-nav .submenu { max-height: 0; overflow: hidden; }
                    .sidebar-nav li.open > .submenu { max-height: 20rem; }`,
            });
            const sidebar = page.getByRole('complementary', { name: 'User navigation' });
            if (width < 1024) await page.getByRole('button', { name: 'Open sidebar' }).click();
            else await sidebar.hover();
            const admin = sidebar.getByRole('link', { name: 'Admin', exact: true });
            await admin.click();
            await expect(admin).toHaveAttribute('aria-expanded', 'true');
            const menu = admin.locator('..').locator(':scope > .submenu');
            await expect(menu.getByRole('link')).toHaveText(adminItems);
            expect(
                await menu.evaluate((element) => element.clientHeight >= element.scrollHeight),
            ).toBe(true);

            // Scrolling overflow:hidden content directly would conceal clipping.
            await sidebar.locator('.sidebar-panel-primary').evaluate((panel) => {
                panel.scrollTop = panel.scrollHeight;
            });
            for (const name of ['Analytics', 'Redirects']) {
                const link = sidebar.getByRole('link', { name, exact: true });
                expect(
                    await link.evaluate((element) => {
                        const rect = element.getBoundingClientRect();
                        return element.contains(
                            document.elementFromPoint(
                                rect.x + rect.width / 2,
                                rect.y + rect.height / 2,
                            ),
                        );
                    }),
                ).toBe(true);
            }
            expect(await menu.evaluate((element) => element.scrollTop)).toBe(0);
            await admin.click();
            await expect(admin).toHaveAttribute('aria-expanded', 'false');
            await expect(menu).toBeHidden();
        });
    }
}
