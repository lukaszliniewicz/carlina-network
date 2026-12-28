import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { chromium } from 'playwright';
import { startParticipationFixture } from './helpers/participation-fixture.mjs';

let browser;
before(async () => {
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
});

for (const mode of ['light', 'dark']) {
    for (const width of [1440, 390]) {
        test(`messages keep readable lists, links and empty state in ${mode} at ${width}px`, async () => {
            const fixture = await startParticipationFixture(
                path.resolve(import.meta.dirname, '../dist'),
            );
            const page = await browser.newPage({
                viewport: { width, height: 1000 },
                colorScheme: mode,
                serviceWorkers: 'block',
            });
            const errors = [];
            page.on('pageerror', (error) => errors.push(error.message));
            try {
                if (width === 1440) {
                    await page.goto(`${fixture.origin}/network/messages`);
                    await page.locator('.chat-empty-state').waitFor();
                    const palette = await page.locator('.chat-empty-state').evaluate((element) => ({
                        color: getComputedStyle(element).color,
                        background: getComputedStyle(element).backgroundColor,
                    }));
                    assert.notEqual(palette.background, 'rgba(0, 0, 0, 0)');
                    assert.notEqual(palette.color, palette.background);
                    if (mode === 'dark')
                        assert.ok(Number(palette.background.match(/\d+/)[0]) < 100);
                }
                await page.goto(`${fixture.origin}/network/messages?thread_id=101`);
                await page.locator('.iarf-message-bubble').first().waitFor();
                const measurements = await page
                    .locator('.iarf-message-bubble')
                    .evaluateAll((bubbles) => {
                        const rgb = (color) =>
                            (color.match(/[\d.]+/g) || []).slice(0, 3).map(Number);
                        const luminance = (color) =>
                            rgb(color)
                                .map((v) => v / 255)
                                .map((v) =>
                                    v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4,
                                )
                                .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
                        const contrast = (a, b) => {
                            const values = [luminance(a), luminance(b)].sort((x, y) => y - x);
                            return (values[0] + 0.05) / (values[1] + 0.05);
                        };
                        return bubbles.map((bubble) => {
                            const background = getComputedStyle(bubble).backgroundColor;
                            const body = bubble.querySelector('.iarf-message-content');
                            return {
                                sent: bubble.classList.contains('iarf-sent-message-bubble'),
                                fits: body.scrollWidth <= body.clientWidth + 1,
                                text: [...body.querySelectorAll('li,strong,a')].map((element) =>
                                    contrast(getComputedStyle(element).color, background),
                                ),
                                markers: [...body.querySelectorAll('li')].map((element) =>
                                    contrast(
                                        getComputedStyle(element, '::marker').color,
                                        background,
                                    ),
                                ),
                                links: [...body.querySelectorAll('a')].map((element) => ({
                                    underline: getComputedStyle(element).textDecorationLine,
                                    wrapping: getComputedStyle(element).whiteSpace,
                                })),
                            };
                        });
                    });
                assert.equal(measurements.length, 2);
                for (const measurement of measurements) {
                    assert.equal(measurement.fits, true);
                    assert.ok(
                        measurement.text.every((value) => value >= 4.5),
                        JSON.stringify(measurement),
                    );
                    assert.ok(
                        measurement.markers.every((value) => value >= 3),
                        JSON.stringify(measurement),
                    );
                    for (const link of measurement.links) {
                        assert.match(link.underline, /underline/);
                        assert.equal(link.wrapping, 'normal');
                    }
                }
                assert.deepEqual(errors, []);
                assert.deepEqual(fixture.violations, []);
            } finally {
                await page.close();
                await fixture.close();
            }
        });
    }
}

test('the colour a theme gives bare links stays outside the app, and a class still decides inside', async () => {
    const fixture = await startParticipationFixture(path.resolve(import.meta.dirname, '../dist'));
    const page = await browser.newPage({ colorScheme: 'dark', serviceWorkers: 'block' });
    try {
        await page.goto(`${fixture.origin}/network/messages`);
        await page.locator('.chat-empty-state').waitFor();
        // As WordPress prints a theme's link colour: after the app's styles and in no layer.
        await page.addStyleTag({
            content: 'a:where(:not(.wp-element-button)) { color: #111111; }',
        });
        const colours = await page.locator('.chat-empty-state').evaluate((surface) => {
            const colour = (className, parent) => {
                const link = document.createElement('a');
                link.href = '#';
                link.className = className;
                parent.append(link);
                return getComputedStyle(link).color;
            };
            return {
                bare: colour('', surface),
                white: colour('text-white', surface),
                outside: colour('', document.body),
            };
        });
        assert.equal(colours.outside, 'rgb(17, 17, 17)', 'the theme decides on its own pages');
        const channels = colours.bare.match(/\d+/g).slice(0, 3).map(Number);
        assert.ok(
            Math.max(...channels) > 200,
            `a link on the dark surface is light: ${colours.bare}`,
        );
        assert.equal(colours.white, 'rgb(255, 255, 255)');
    } finally {
        await page.close();
        await fixture.close();
    }
});
