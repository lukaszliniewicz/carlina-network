import { expect, test, type Locator, type Page } from '@playwright/test';

const surface = { light: 'rgb(255, 255, 255)', dark: 'rgb(24, 34, 46)' };
const inset = { light: 'oklch(0.985 0.002 247.839)', dark: 'rgb(13, 20, 28)' };
async function assertReadable(elements: Locator) {
    for (const element of await elements.all()) {
        const contrast = await element.evaluate((el) => {
            // Canvas resolves CSS Color 4 values and composites translucent surfaces.
            const canvas = document.createElement('canvas');
            canvas.width = canvas.height = 1;
            const context = canvas.getContext('2d')!;
            const ancestors: Element[] = [];
            for (let node: Element | null = el; node; node = node.parentElement) {
                ancestors.unshift(node);
            }
            context.fillStyle = '#fff';
            context.fillRect(0, 0, 1, 1);
            for (const node of ancestors) {
                context.fillStyle = getComputedStyle(node).backgroundColor;
                context.fillRect(0, 0, 1, 1);
            }
            const luminance = () => {
                const [r, g, b] = [...context.getImageData(0, 0, 1, 1).data]
                    .slice(0, 3)
                    .map((value) => {
                        const c = value / 255;
                        return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
                    });
                return r * 0.2126 + g * 0.7152 + b * 0.0722;
            };
            const background = luminance();
            context.fillStyle = getComputedStyle(el).color;
            context.fillRect(0, 0, 1, 1);
            const foreground = luminance();
            return (
                (Math.max(background, foreground) + 0.05) /
                (Math.min(background, foreground) + 0.05)
            );
        });
        expect(contrast, (await element.textContent()) ?? '').toBeGreaterThanOrEqual(4.5);
    }
}
async function switchMode(page: Page, mode: 'light' | 'dark', background = surface) {
    await page
        .getByRole('button', {
            name: `${mode === 'light' ? 'Light' : 'Dark'} fixture`,
            exact: true,
        })
        .click();
    await expect(page.locator('#root')).toHaveAttribute('data-iarf-mode', mode);
    await expect(page.getByRole('dialog')).toHaveCSS('background-color', background[mode]);
}
async function assertContained(page: Page) {
    expect(
        await page.getByRole('dialog').evaluate((el) => {
            const rect = el.getBoundingClientRect();
            return (
                rect.left >= -1 &&
                rect.right <= innerWidth + 1 &&
                el.scrollWidth <= el.clientWidth + 1
            );
        }),
    ).toBe(true);
}

for (const width of [390, 1440]) {
    for (const initial of ['light', 'dark'] as const) {
        test.describe(`${width}px ${initial}`, () => {
            test.beforeEach(async ({ page }) => {
                await page.setViewportSize({ width, height: 900 });
                // Any unexpected write fails locally; no server data is modified by these tests.
                await page.route('**/wp-json/**', async (route) => {
                    expect(route.request().method()).toBe('GET');
                    await route.continue();
                });
                await page.goto('/appearance-meetings.html');
                await page
                    .getByRole('button', {
                        name: `${initial === 'light' ? 'Light' : 'Dark'} fixture`,
                        exact: true,
                    })
                    .click();
            });

            test('group create keeps opacity surfaces, fields and the portal in sync', async ({
                page,
            }) => {
                await page
                    .getByRole('button', { name: 'Create group meeting', exact: true })
                    .click();
                await expect(page.getByRole('dialog')).toBeVisible();
                for (const mode of [
                    initial,
                    initial === 'dark' ? 'light' : 'dark',
                    initial,
                ] as const) {
                    await switchMode(page, mode, inset);
                    await assertContained(page);
                    await assertReadable(page.getByRole('dialog').getByRole('heading'));
                    const title = page.getByRole('textbox', { name: 'Meeting title', exact: true });
                    await expect(title).toHaveCSS('background-color', surface[mode]);
                    if (mode === 'dark') {
                        const contrast = await title.evaluate((el) => {
                            const style = getComputedStyle(el);
                            const luminance = (colour: string) => {
                                const rgb = colour
                                    .match(/[\d.]+/g)!
                                    .slice(0, 3)
                                    .map(Number);
                                const linear = rgb.map((value) => {
                                    const c = value / (colour.startsWith('rgb') ? 255 : 1);
                                    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
                                });
                                return linear[0] * 0.2126 + linear[1] * 0.7152 + linear[2] * 0.0722;
                            };
                            return (
                                (luminance(style.borderTopColor) + 0.05) /
                                (luminance(style.backgroundColor) + 0.05)
                            );
                        });
                        // Resting outlines are deliberately muted; focus remains strong below.
                        expect(contrast).toBeGreaterThan(1.2);
                        expect(contrast).toBeLessThan(3);
                    }
                    await expect(page.locator('#neutral-host')).toHaveCSS(
                        'color',
                        'rgb(17, 17, 17)',
                    );
                    await expect(page.locator('body')).toHaveCSS(
                        'background-color',
                        'rgb(255, 255, 255)',
                    );
                }
                await page.getByRole('textbox', { name: 'Meeting title', exact: true }).focus();
                await expect(
                    page.getByRole('textbox', { name: 'Meeting title', exact: true }),
                ).toHaveCSS('outline-width', '2px');
            });

            test('group detail tabs and edit controls retain the owned palette', async ({
                page,
            }) => {
                await page.getByRole('button', { name: 'View group meeting', exact: true }).click();
                await switchMode(page, initial);
                const replies = page.getByRole('region', { name: 'Are you coming?' });
                await replies.getByRole('button', { name: 'Show names', exact: true }).click();
                await expect(replies.getByText('Cara Example')).toBeVisible();
                await expect(replies.getByText('New time')).toHaveCount(0);
                await assertReadable(replies.locator('button, p, li'));
                for (const name of [
                    'Overview',
                    'Participants',
                    'Documents',
                    'Scheduling',
                    'Settings',
                ]) {
                    await page.getByRole('tab', { name: new RegExp('^' + name) }).click();
                    await expect(page.getByRole('tabpanel')).toBeVisible();
                    await assertContained(page);
                    await assertReadable(page.getByRole('dialog').getByRole('heading'));
                }
                await page.getByRole('button', { name: 'Edit', exact: true }).click();
                await switchMode(page, initial === 'light' ? 'dark' : 'light');
                await assertContained(page);
                await assertReadable(page.getByRole('dialog').getByRole('heading'));
            });

            test('private create follows the same live preference', async ({ page }) => {
                await page
                    .getByRole('button', { name: 'Create private meeting', exact: true })
                    .click();
                await switchMode(page, initial);
                await assertContained(page);
                await assertReadable(page.getByRole('dialog').getByRole('heading'));
                await switchMode(page, initial === 'light' ? 'dark' : 'light');
                await assertContained(page);
                await assertReadable(page.getByRole('dialog').getByRole('heading'));
                await page
                    .getByRole('button', { name: 'Close private meeting dialog', exact: true })
                    .click();
                await expect(page.getByRole('dialog')).toHaveCount(0);
            });

            test('expanded activity documents remain readable during theme changes and keyboard focus', async ({
                page,
            }) => {
                const card = page.getByRole('region', { name: 'Meeting activity' });
                const toggle = card.getByRole('button', { name: /^Documents/ });
                await toggle.click();
                await expect(toggle).toHaveAttribute('aria-expanded', 'true');
                const panel = page.locator('#' + (await toggle.getAttribute('aria-controls')));
                const links = panel.getByRole('link');
                await expect(links).toHaveCount(3);
                await expect(links.nth(0)).toHaveAttribute(
                    'href',
                    'https://docs.google.com/document/d/synthetic-agenda/edit',
                );
                await expect(links.nth(1)).toHaveAttribute(
                    'href',
                    'https://example.test/background',
                );
                await expect(links.nth(2)).toHaveAttribute(
                    'href',
                    '/wp-json/iarf/v1/synthetic-download/83',
                );
                await expect(panel.getByText('Pending document')).toBeVisible();

                for (const mode of [
                    initial,
                    initial === 'dark' ? 'light' : 'dark',
                    initial,
                ] as const) {
                    await page
                        .getByRole('button', {
                            name: `${mode === 'light' ? 'Light' : 'Dark'} fixture`,
                            exact: true,
                        })
                        .click();
                    await expect(page.locator('#root')).toHaveAttribute('data-iarf-mode', mode);
                    await expect(panel).toBeVisible();
                    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
                    expect(
                        await card.evaluate((el) => {
                            const rect = el.getBoundingClientRect();
                            return (
                                rect.left >= 0 &&
                                rect.right <= innerWidth &&
                                el.scrollWidth <= el.clientWidth
                            );
                        }),
                    ).toBe(true);
                    await expect(card.locator('.meeting-activity-date-panel')).toHaveCSS(
                        'background-color',
                        'rgb(36, 111, 189)',
                    );
                    await expect(card.locator('.meeting-activity-date-link')).toHaveCSS(
                        'color',
                        'rgb(255, 255, 255)',
                    );
                    await expect(card.locator('.meeting-activity-zoom-link')).toHaveCSS(
                        'color',
                        'rgb(255, 255, 255)',
                    );
                    if (mode === 'dark') {
                        await expect(panel).toHaveCSS('background-color', 'rgb(13, 20, 28)');
                        await assertReadable(panel.locator('li span.block'));
                    }
                    await links.first().hover();
                    await expect(links.first()).toHaveCSS(
                        'background-color',
                        mode === 'dark' ? 'rgb(34, 48, 65)' : 'rgb(255, 255, 255)',
                    );
                    if (mode === 'dark') await assertReadable(links.first().locator('span.block'));
                    await page.mouse.move(0, 0);
                    await links.first().focus();
                    await page.keyboard.press('Shift+Tab');
                    await page.keyboard.press('Tab');
                    await expect(links.first()).toBeFocused();
                    await expect(links.first()).toHaveCSS('outline-width', '2px');
                    if (mode === 'dark') {
                        await expect(links.first()).toHaveCSS(
                            'background-color',
                            'rgb(34, 48, 65)',
                        );
                        await assertReadable(links.first().locator('span.block'));
                    }
                }
                await toggle.click();
                await expect(toggle).toHaveAttribute('aria-expanded', 'false');
                await expect(panel).toHaveCount(0);
                await expect(page.locator('#neutral-host')).toHaveCSS('color', 'rgb(17, 17, 17)');
            });
        });
    }
}
