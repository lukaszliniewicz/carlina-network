import { expect, test, type Page } from '@playwright/test';

const variants = [
    'default',
    'primary',
    'soft',
    'ghost',
    'header',
    'selected',
    'liked',
    'warning',
    'danger',
];
async function mode(page: Page, value: 'light' | 'dark') {
    await page
        .getByRole('button', {
            name: `${value === 'light' ? 'Light' : 'Dark'} fixture`,
            exact: true,
        })
        .click();
    await expect(page.locator('#root')).toHaveAttribute('data-iarf-mode', value);
}
async function matchesToken(page: Page, selector: string, property: string, token: string) {
    await expect
        .poll(() =>
            page.locator(selector).evaluate(
                (el, { property, token }) => {
                    const expected = document.createElement('span');
                    expected.style.setProperty(
                        property,
                        getComputedStyle(el).getPropertyValue(token),
                    );
                    el.parentElement!.append(expected);
                    const value = getComputedStyle(expected).getPropertyValue(property);
                    expected.remove();
                    return getComputedStyle(el).getPropertyValue(property) === value;
                },
                { property, token },
            ),
        )
        .toBe(true);
}
for (const theme of [false, true]) {
    test.describe(theme ? 'IARF styles' : 'neutral host', () => {
        test.skip(
            theme && !process.env.IARF_THEME_ROOT,
            'Set IARF_THEME_ROOT for current theme coexistence checks',
        );
        test.beforeEach(async ({ page }) => {
            await page.route('**/wp-json/**', (route) =>
                route.fulfill({
                    json: route.request().url().includes('count') ? { count: 0 } : [],
                }),
            );
        });
        for (const width of [390, 1440]) {
            test(`controls retain their palette and field states at ${width}px`, async ({
                page,
            }) => {
                await page.setViewportSize({ width, height: 900 });
                await page.goto(`/appearance-controls.html?${theme ? 'theme' : ''}`);
                await mode(page, 'dark');
                for (const variant of variants) {
                    const button = page.getByTestId(variant);
                    const token =
                        variant === 'primary'
                            ? 'on-action'
                            : ['soft', 'selected'].includes(variant)
                              ? 'selection-text'
                              : ['liked', 'danger'].includes(variant)
                                ? 'danger'
                                : variant === 'warning'
                                  ? 'warning'
                                  : ['header', 'default'].includes(variant)
                                    ? 'text'
                                    : 'muted';
                    await matchesToken(
                        page,
                        `[data-testid="${variant}"]`,
                        'color',
                        `--iarf-appearance-${token}`,
                    );
                    if (variant === 'default')
                        await expect(button).toHaveCSS('border-top-left-radius', '6px');
                    await button.hover();
                    const bg =
                        variant === 'primary'
                            ? 'action-hover'
                            : ['soft', 'selected'].includes(variant)
                              ? 'selection'
                              : ['liked', 'danger'].includes(variant)
                                ? 'danger-surface'
                                : variant === 'warning'
                                  ? 'warning-surface'
                                  : 'elevated';
                    await matchesToken(
                        page,
                        `[data-testid="${variant}"]`,
                        'background-color',
                        `--iarf-appearance-${bg}`,
                    );
                    await page.mouse.move(width - 2, 880);
                }
                const field = page.getByPlaceholder('Search resources');
                await field.fill('dialogue');
                await matchesToken(
                    page,
                    '.iarf-ui-field',
                    'background-color',
                    '--iarf-appearance-surface',
                );
                await matchesToken(
                    page,
                    '.iarf-ui-field',
                    'border-top-color',
                    '--iarf-appearance-focus',
                );
                await mode(page, 'light');
                await expect(field).toHaveValue('dialogue');
                await mode(page, 'dark');
                await matchesToken(
                    page,
                    '.iarf-ui-field',
                    'border-top-color',
                    '--network-field-border',
                );
                await page.getByTestId('default').focus();
                await page.keyboard.press('Tab');
                await expect(page.getByTestId('primary')).toBeFocused();
                await expect(page.getByTestId('primary')).toHaveCSS('outline-style', 'solid');
                await expect(
                    page.getByRole('button', { name: 'Disabled', exact: true }),
                ).toBeDisabled();
                await expect(page.locator('#neutral-host')).toHaveCSS(
                    'background-color',
                    'rgba(0, 0, 0, 0)',
                );
            });

            test(`rendered Library resource and recommendation cards follow the host at ${width}px`, async ({
                page,
            }) => {
                test.skip(
                    !process.env.IARF_FREE_LIBRARY_ROOT,
                    'Set IARF_FREE_LIBRARY_ROOT for production PHP card rendering',
                );
                await page.setViewportSize({ width, height: 900 });
                await page.goto(`/appearance-controls.html?library${theme ? '&theme' : ''}`);
                await expect(page.locator('.fl-bp-card')).toHaveCount(2);
                for (const value of ['light', 'dark', 'light'] as const) {
                    await mode(page, value);
                    for (const name of ['resource', 'recommendation']) {
                        const root = `[data-testid="${name}"]`;
                        await matchesToken(
                            page,
                            `${root} .fl-bp-card`,
                            'background-color',
                            '--iarf-appearance-surface',
                        );
                        await matchesToken(
                            page,
                            `${root} .fl-bp-card`,
                            'border-top-color',
                            '--iarf-appearance-border',
                        );
                        await matchesToken(
                            page,
                            `${root} .fl-bp-card-link`,
                            'color',
                            '--iarf-appearance-text',
                        );
                        await matchesToken(
                            page,
                            `${root} .fl-bp-card-desc`,
                            'color',
                            '--iarf-appearance-muted',
                        );
                        const card = page.locator(`${root} .fl-bp-card`);
                        await card.hover();
                        await matchesToken(
                            page,
                            `${root} .fl-bp-card`,
                            'border-top-color',
                            '--iarf-appearance-border',
                        );
                        await page.mouse.move(width - 2, 0);

                        expect(
                            await card.evaluate((el) => el.scrollWidth <= el.clientWidth + 1),
                        ).toBe(true);
                        await expect(card).toHaveCSS(
                            'flex-direction',
                            width < 550 ? 'column' : 'row',
                        );
                    }
                    await matchesToken(
                        page,
                        '.fl-bp-card-reason',
                        'border-left-color',
                        '--iarf-appearance-border',
                    );
                }
            });
        }
        for (const shell of [false, true]) {
            test(`${shell ? 'shell' : 'app'} sidebar has consistent mouse and keyboard expansion`, async ({
                page,
            }) => {
                await page.setViewportSize({ width: 1440, height: 1000 });
                await page.goto(
                    `/appearance-controls.html?sidebar${shell ? '&shell' : ''}${theme ? '&theme' : ''}`,
                );
                const sidebar = page.getByRole('complementary', {
                    name: 'User navigation',
                    includeHidden: true,
                });
                const link = sidebar.getByRole('link', { name: 'Members', exact: true });
                await sidebar.hover();
                await expect(sidebar).toHaveCSS('width', '260px');
                await expect(link.locator('.sidebar-text')).toHaveCSS('opacity', '1');
                if (shell) {
                    // Shell links leave the page; verify the retained mouse-focus case before unload.
                    await link.evaluate((el) =>
                        el.addEventListener('click', (event) => event.preventDefault(), {
                            once: true,
                        }),
                    );
                }
                await link.click({ noWaitAfter: true });
                if (!shell) await expect(page.getByTestId('route')).toHaveText('/network/members');
                await page.mouse.move(1200, 800);
                await expect(sidebar).toHaveCSS('width', '84px');
                await expect(link.locator('.sidebar-text')).toHaveCSS('opacity', '0');
                // Tabbing into the rail expands labels and row alignment together.
                await page.keyboard.press('Tab');
                await expect(sidebar).toHaveCSS('width', '260px');
                await expect(link.locator('.sidebar-text')).toHaveCSS('opacity', '1');
                // Chromium 161 reports flex-start as flow-start.
                await expect(link).toHaveCSS('justify-content', /^(flex|flow)-start$/);
                await page.mouse.click(1200, 800);
                await expect(sidebar).toHaveCSS('width', '84px');
            });
        }
        test('shell navigation collapses the rail under a stationary pointer', async ({ page }) => {
            await page.setViewportSize({ width: 1440, height: 1000 });
            await page.goto(`/appearance-controls.html?sidebar&shell${theme ? '&theme' : ''}`);
            const sidebar = page.getByRole('complementary', { name: 'User navigation' });
            const link = sidebar.getByRole('link', { name: 'Members', exact: true });
            await sidebar.hover();
            await expect(sidebar).toHaveCSS('width', '260px');
            const bounds = await link.boundingBox();
            if (!bounds) throw new Error('Members link is not visible');
            const clickPoint = { x: bounds.x + bounds.width / 2, y: bounds.y + bounds.height / 2 };
            await link.evaluate((el) =>
                el.addEventListener('click', (event) => event.preventDefault(), { once: true }),
            );
            await link.click({ noWaitAfter: true });
            await expect(sidebar).toHaveCSS('width', '84px');
            await expect(link.locator('.sidebar-text')).toHaveCSS('opacity', '0');
            await page.reload();
            await expect(sidebar).toHaveCSS('width', '84px');
            await page.evaluate(({ x, y }) => {
                document.dispatchEvent(new PointerEvent('pointermove', { clientX: x, clientY: y }));
            }, clickPoint);
            await expect(sidebar).toHaveCSS('width', '84px');
            await page.mouse.move(1200, 800);
            await sidebar.hover();
            await expect(sidebar).toHaveCSS('width', '260px');
        });
        test('app route navigation collapses the rail without another click', async ({ page }) => {
            await page.setViewportSize({ width: 1440, height: 1000 });
            await page.goto(`/appearance-controls.html?sidebar${theme ? '&theme' : ''}`);
            const sidebar = page.getByRole('complementary', { name: 'User navigation' });
            await sidebar.hover();
            await expect(sidebar).toHaveCSS('width', '260px');
            await sidebar.getByRole('link', { name: 'Members', exact: true }).click();
            await expect(page.getByTestId('route')).toHaveText('/network/members');
            await expect(sidebar).toHaveCSS('width', '84px');
            await page.mouse.move(1200, 800);
            await sidebar.hover();
            await expect(sidebar).toHaveCSS('width', '260px');
        });
        test('mobile app navigation closes the drawer without an outside click', async ({
            page,
        }) => {
            await page.setViewportSize({ width: 390, height: 900 });
            await page.goto(`/appearance-controls.html?sidebar${theme ? '&theme' : ''}`);
            await page.getByRole('button', { name: 'Open sidebar' }).click();
            const sidebar = page.getByRole('complementary', {
                name: 'User navigation',
                includeHidden: true,
            });
            await expect(sidebar).toHaveClass(/mobile-active/);
            await sidebar.getByRole('link', { name: 'Members', exact: true }).click();
            await expect(page.getByTestId('route')).toHaveText('/network/members');
            await expect(sidebar).not.toHaveClass(/mobile-active/);
            await expect(sidebar).toHaveAttribute('aria-hidden', 'true');
        });
    });
}

test('member picker keeps its header, spacing and action states in dark mode', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    // The picker reads the directory schema and a page of directory members, in the shapes the
    // Network sends.
    await page.route('**/wp-json/**', (route) => {
        const url = route.request().url();
        if (url.includes('/iarf/v1/directory/schema'))
            return route.fulfill({
                json: {
                    schema_version: 1,
                    filters: [],
                    details: [],
                    member_types: [],
                    defaults: { sort: 'active', view: 'grid' },
                },
            });
        if (url.includes('/iarf/v1/directory/members'))
            return route.fulfill({
                json: {
                    items: [
                        {
                            id: 1,
                            name: 'Sample One',
                            slug: 'sample-one',
                            mention_name: 'sample-one',
                            member_types_display: [],
                            directory_details: [],
                            directory_summary: '',
                            directory_badges: [],
                        },
                        {
                            id: 2,
                            name: 'Sample Two',
                            slug: 'sample-two',
                            mention_name: 'sample-two',
                            member_types_display: [],
                            directory_details: [],
                            directory_summary: '',
                            directory_badges: [],
                        },
                    ],
                    total: 2,
                    page: 1,
                    per_page: 20,
                    total_pages: 1,
                },
            });
        return route.fulfill({ json: {} });
    });
    await page.goto('/appearance-controls.html?members=1');
    const heading = page.getByRole('heading', { name: 'Select Members' });
    await expect(heading).toBeVisible();
    const background = await heading.evaluate(
        (el) => getComputedStyle(el.closest('.iarf-ui-header-row')!).backgroundColor,
    );
    expect(background).toBe('rgb(34, 48, 65)');
    const first = page.getByRole('button', { name: 'Sample One @sample-one' });
    const second = page.getByRole('button', { name: 'Sample Two @sample-two' });
    await expect(first).toBeVisible();
    const a = await first.boundingBox();
    const b = await second.boundingBox();
    expect(b!.y - a!.y - a!.height).toBeGreaterThanOrEqual(7);
    const proceed = page.getByRole('button', { name: 'Continue', exact: true });
    await expect(proceed).toBeDisabled();
    await first.click();
    await expect(proceed).toBeEnabled();
    await expect(proceed).toHaveClass(/iarf-ui-button--primary/);
});

test('rich tables, reaction rims and isolated pages follow explicit appearance', async ({
    page,
}) => {
    await page.goto('/appearance-controls.html?content');
    const frame = page.frameLocator('iframe[title="Custom page preview"]');
    await expect(frame.getByRole('heading', { name: 'Work area' })).toBeVisible({ timeout: 20000 });
    await expect(page.locator('.iarf-mermaid-rendered svg')).toBeVisible();
    for (const value of ['dark', 'light', 'dark'] as const) {
        await mode(page, value);
        await matchesToken(page, '.tableWrapper', 'background-color', '--iarf-appearance-surface');
        await matchesToken(
            page,
            '.tableWrapper th:first-child',
            'background-color',
            '--iarf-appearance-sunken',
        );
        await matchesToken(page, '.tableWrapper th:first-child', 'color', '--iarf-appearance-text');
        await expect(frame.locator('html')).toHaveAttribute('data-iarf-mode', value);
        const colors = await frame.locator('section').evaluate((el) => ({
            background: getComputedStyle(el).backgroundColor,
            text: getComputedStyle(el).color,
        }));
        expect(colors.background).not.toBe(colors.text);
        if (value === 'dark') expect(colors.background).not.toBe('rgb(248, 250, 252)');
        // The stage takes the theme's surface, so it follows the appearance mode.
        await matchesToken(
            page,
            '.iarf-mermaid-stage',
            'background-color',
            '--iarf-appearance-surface',
        );
    }
    await expect(page.locator('iframe')).toHaveAttribute(
        'sandbox',
        'allow-scripts allow-popups allow-popups-to-escape-sandbox allow-downloads',
    );
    await expect(page.locator('svg.lucide-heart')).toHaveAttribute('fill', 'currentColor');
    await page.screenshot({ path: 'e2e/test-results/appearance/content-dark.png', fullPage: true });
});

test('analytics settings save extended retention and show meaningful paged logs', async ({
    page,
}) => {
    let retention = 90;
    await page.route('**/wp-json/**', async (route) => {
        const url = new URL(route.request().url());
        const path = url.pathname;
        let json: unknown = [];
        if (path.endsWith('/admin/stats/settings')) {
            if (route.request().method() === 'POST')
                retention = route.request().postDataJSON().raw_retention_days;
            json = {
                raw_retention_days: retention,
                min_raw_retention_days: 30,
                max_raw_retention_days: 3650,
            };
        } else if (path.endsWith('/admin/stats/overview')) {
            json = {
                totals: { total_registered: 10, active_users: 3, visit: 18 },
                chart: [],
                top_searches: [],
            };
        } else if (path.endsWith('/admin/stats/activity')) {
            const pageNumber = Number(url.searchParams.get('page') ?? 1);
            json = {
                has_more: pageNumber === 1,
                items:
                    pageNumber === 2
                        ? []
                        : Array.from({ length: 50 }, (_, id) => ({
                              id,
                              user_name: 'Test member',
                              user_avatar:
                                  'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="20" height="20"/%3E',
                              event_type: 'course_enrollment',
                              reference_id: 17,
                              reference_label: 'Introduction to religious freedom',
                              created_at: '2026-09-27 12:00:00',
                              meta: null,
                          })),
            };
        }
        await route.fulfill({ json });
    });
    await page.goto('/appearance-controls.html?analytics');
    await page.getByRole('button', { name: 'Settings', exact: true }).click();
    const retentionForm = page.locator('form').filter({
        has: page.getByRole('heading', { name: 'How long the log is kept', exact: true }),
    });
    await page.getByLabel('Days', { exact: true }).fill('730');
    await retentionForm.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.poll(() => retention).toBe(730);
    await page.getByRole('button', { name: 'Log', exact: true }).click();
    await expect(page.getByText('Entries are kept for 730 days.', { exact: true })).toBeVisible();
    await expect(
        page.getByText('Introduction to religious freedom', { exact: true }).first(),
    ).toBeVisible();
    await page
        .getByRole('navigation', { name: 'Activity log pages' })
        .getByRole('button', { name: 'Next', exact: true })
        .click();
    await expect(page.getByText('Page 2', { exact: true })).toBeVisible();
    await expect(page.getByText('No recent activity.', { exact: true })).toBeVisible();
});

for (const width of [390, 1440]) {
    test(`LMS settings follow explicit appearance at ${width}px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/appearance-controls.html?lms&panel=settings');
        const partner = 'section[aria-labelledby="partner-learning-settings-heading"]';
        await expect(
            page.getByRole('heading', { name: 'Partner Learning', exact: true }),
        ).toBeVisible({ timeout: 20_000 });
        for (const appearance of ['dark', 'light', 'dark'] as const) {
            await mode(page, appearance);
            await matchesToken(page, partner, 'background-color', '--iarf-appearance-surface');
            await matchesToken(
                page,
                `${partner} > div:first-child`,
                'background-color',
                '--iarf-appearance-sunken',
            );
            await matchesToken(
                page,
                '#partner-learning-collection-id',
                'color',
                '--iarf-appearance-text',
            );
            await matchesToken(
                page,
                `${partner} [role="alert"]`,
                'background-color',
                '--iarf-appearance-warning-surface',
            );
            await matchesToken(
                page,
                `${partner} [role="alert"]`,
                'color',
                '--iarf-appearance-warning',
            );
            const grouping = page.locator('section').filter({
                has: page.getByRole('heading', { name: 'Catalogue grouping', exact: true }),
            });
            await expect(grouping.locator('select')).toBeVisible();
            await matchesToken(
                page,
                '.iarf-lms-catalog select',
                'background-color',
                '--iarf-appearance-surface',
            );
            await expect(
                page.getByRole('checkbox', { name: /^Translation workspace/ }),
            ).toBeDisabled();
            expect(
                await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
            ).toBe(true);
        }
    });
}

test('the row above the feed follows appearance on a phone and opens the themes', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/appearance-controls.html?browse');
    // Its name goes on with what is shown now, such as "Browse All Activity".
    const browse = page.getByRole('button', { name: /^Browse/ });
    await expect(browse).toBeVisible({ timeout: 20_000 });
    for (const appearance of ['dark', 'light', 'dark'] as const) {
        await mode(page, appearance);
        await matchesToken(
            page,
            '.feed-phone-bar__button >> nth=0',
            'background-color',
            '--iarf-appearance-surface',
        );
    }
    await browse.click();
    await expect(page.locator('.forum-sidebar')).toHaveClass(/translate-x-0/);
    await expect(page.getByRole('heading', { name: 'Forums', exact: true })).toBeVisible();
});

test('analytics period tables, demographics and profile headers follow the theme', async ({
    page,
}) => {
    test.setTimeout(90_000);
    await page.setViewportSize({ width: 1573, height: 897 });
    await page.goto('/appearance-controls.html?analytics');
    await page.getByRole('button', { name: 'Dark fixture' }).click();
    const summary = page.getByRole('region', { name: 'Activity summary table' });
    await expect(summary.getByRole('row')).toHaveCount(6);
    await page.getByRole('button', { name: 'Monthly', exact: true }).click();
    await expect(summary.getByRole('row')).toHaveCount(3);
    await expect(summary).toContainText('710');
    const headingGap = await page.locator('#analytics-search-title').evaluate((el) => {
        const table = el.parentElement!.querySelector('table')!;
        return table.getBoundingClientRect().top - el.getBoundingClientRect().bottom;
    });
    expect(headingGap).toBeGreaterThanOrEqual(20);
    await page.screenshot({
        path: 'e2e/test-results/appearance/analytics-overview-dark.png',
        fullPage: true,
    });
    await page.getByRole('button', { name: 'Demographics', exact: true }).click();
    const countryLabel = '.member-demographics li:has-text("Japan") > span:first-child';
    await expect(page.locator(countryLabel)).toBeVisible();
    await matchesToken(page, countryLabel, 'color', '--iarf-appearance-text');
    await page.screenshot({
        path: 'e2e/test-results/appearance/analytics-demographics-dark.png',
        fullPage: true,
    });
    await page.getByRole('button', { name: 'Overview', exact: true }).click();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
        390,
    );
    await page.screenshot({
        path: 'e2e/test-results/appearance/analytics-overview-mobile.png',
        fullPage: true,
    });
    await page.goto('/appearance-controls.html?profile');
    await page.getByRole('button', { name: 'Dark fixture' }).click();
    // Profile section headings take the theme's text colour.
    const heading = '.profile-about h2:has-text("Contact")';
    await expect(page.locator(heading)).toBeVisible();
    await matchesToken(page, heading, 'color', '--iarf-appearance-text');
    await page.screenshot({
        path: 'e2e/test-results/appearance/profile-headers-dark.png',
        fullPage: true,
    });
});

test('profile overflow menu remains visible and opens the Library workspace', async ({ page }) => {
    await page.setViewportSize({ width: 1573, height: 897 });
    await page.goto('/appearance-controls.html?fullprofile');
    await page.getByRole('button', { name: 'Dark fixture' }).click();
    const more = page.getByRole('button', { name: 'More sections', exact: true });
    await more.click();
    const library = page.getByRole('link', { name: 'My Library', exact: true });
    await expect(library).toBeVisible();
    await expect(library).toHaveAttribute('href', 'http://127.0.0.1:4188/library/my-library');
    const visible = await library.evaluate((el) => {
        const rect = el.getBoundingClientRect();
        return el.contains(
            document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2),
        );
    });
    expect(visible).toBe(true);
    await page.screenshot({
        path: 'e2e/test-results/appearance/profile-menu-dark.png',
        fullPage: true,
    });
    await page.keyboard.press('Escape');
    await expect(more).toBeFocused();
    await page.setViewportSize({ width: 390, height: 844 });
    await more.click();
    await expect(library).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
        390,
    );
    await page.screenshot({
        path: 'e2e/test-results/appearance/profile-menu-mobile.png',
        fullPage: true,
    });
});

test('coming up hover and catalogue filters use semantic dark controls', async ({ page }) => {
    await page.goto('/appearance-controls.html?lms');
    await page.getByRole('button', { name: 'Dark fixture' }).click();
    const session = page.getByRole('region', { name: 'Coming up' }).getByRole('link').first();
    await expect(session).toBeVisible();
    await session.hover();
    await matchesToken(
        page,
        '.upcoming-sessions-ribbon a',
        'background-color',
        '--iarf-appearance-sunken',
    );
    const filters = page.getByRole('button', { name: 'Hide filters', exact: true });
    await expect(filters).toHaveClass(/iarf-ui-button--selected/);
    await filters.click();
    await expect(page.getByRole('button', { name: 'Filters', exact: true })).toHaveClass(
        /iarf-ui-button--default/,
    );
    await page.screenshot({
        path: 'e2e/test-results/appearance/lms-controls-dark.png',
        fullPage: true,
    });
});
