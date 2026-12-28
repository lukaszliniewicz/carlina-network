import assert from 'node:assert/strict';
import path from 'node:path';
import { before, after, test } from 'node:test';
import { chromium } from 'playwright';
import {
    viewports,
    startCourseFixture,
    ready,
    settle,
    openPicker,
    assertDates,
} from './helpers/course-timezone-fixture.mjs';

let fixture, browser;
before(async () => {
    fixture = await startCourseFixture(
        process.env.IARF_BUILD_DIR || path.resolve(import.meta.dirname, '../dist'),
    );
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await fixture?.close();
    assert.deepEqual(fixture?.violations, []);
});

for (const viewport of viewports) {
    test(`Course display timezone validates selection, cancellation and popup placement at ${viewport.width}px`, async () => {
        const context = await browser.newContext({
            viewport,
            serviceWorkers: 'block',
            locale: 'en-US',
            timezoneId: 'UTC',
        });
        await context.addInitScript(() => {
            window.__fixtureOffsetFormats = 0;
            Intl.DateTimeFormat = new Proxy(Intl.DateTimeFormat, {
                construct(target, args, newTarget) {
                    if (args[1]?.timeZoneName === 'shortOffset') window.__fixtureOffsetFormats++;
                    return Reflect.construct(target, args, newTarget);
                },
            });
            const original = Date.prototype.toLocaleString;
            window.__fixtureDateFormats = 0;
            Date.prototype.toLocaleString = function (...args) {
                if (this.getTime() === Date.parse('2035-01-15T12:00:00Z'))
                    window.__fixtureDateFormats++;
                return original.apply(this, args);
            };
        });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        try {
            await page.goto(`${fixture.origin}/network/courses/1?lang=en`);
            await ready(page);
            await assertDates(page, 'UTC');
            assert.ok(
                await page.evaluate(() => window.__fixtureOffsetFormats <= 1),
                'Closed selector must not format the full timezone list',
            );
            const input = await openPicker(page, 'shared');
            await settle(page);
            assert.ok(
                await page.evaluate(() => window.__fixtureOffsetFormats > 1),
                'Opening must prepare timezone choices',
            );
            const listbox = page.getByRole('listbox', { name: 'Timezone options' });
            assert.ok(
                (await listbox.getByRole('option').count()) <= 16,
                'Only the visible window and active option should be mounted',
            );
            await input.press('ArrowUp');
            await settle(page);
            const lastActive = page.locator(
                `[id="${await input.getAttribute('aria-activedescendant')}"]`,
            );
            assert.equal(
                await lastActive.getAttribute('aria-posinset'),
                await lastActive.getAttribute('aria-setsize'),
                'Up from the first option must wrap to the full list end',
            );
            const lastBox = await lastActive.boundingBox();
            const listBox = await listbox.boundingBox();
            assert.ok(
                lastBox &&
                    listBox &&
                    lastBox.y >= listBox.y &&
                    lastBox.y + lastBox.height <= listBox.y + listBox.height,
                'Keyboard navigation must reveal an option outside the original window',
            );
            await input.press('ArrowDown');
            await settle(page);
            const firstActive = page.locator(
                `[id="${await input.getAttribute('aria-activedescendant')}"]`,
            );
            assert.equal(await firstActive.getAttribute('aria-posinset'), '1');
            await assertDates(page, 'UTC');
            await page.evaluate(() => {
                window.__fixtureDateFormats = 0;
            });
            const offsetsAfterOpen = await page.evaluate(() => window.__fixtureOffsetFormats);
            for (const query of ['new', 'new york']) {
                await input.fill(query);
                await settle(page);
            }
            assert.equal(
                await page.evaluate(() => window.__fixtureDateFormats),
                0,
                'Filtering must not repeat CourseView date formatting',
            );
            const options = page.getByRole('listbox', { name: 'Timezone options' });
            const option = options.getByRole('option', { name: /New York/ });
            assert.equal(await option.count(), 1);
            assert.equal(
                await input.getAttribute('aria-activedescendant'),
                await option.getAttribute('id'),
            );
            const popup = await options.boundingBox();
            const anchor = await input.boundingBox();
            assert.ok(popup && anchor);
            assert.ok(popup.x >= 0 && popup.x + popup.width <= viewport.width);
            assert.ok(popup.y >= 0 && popup.y + popup.height <= viewport.height);
            assert.ok(
                Math.min(
                    Math.abs(popup.y - anchor.y - anchor.height),
                    Math.abs(anchor.y - popup.y - popup.height),
                ) < 10,
                'Popup must follow its input',
            );
            assert.ok(
                await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
                'No horizontal overflow',
            );
            if (process.env.IARF_SCREENSHOT_DIR) {
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_SCREENSHOT_DIR,
                        `course-timezone-open-${viewport.width}px.png`,
                    ),
                });
            }
            await input.press('Enter');
            await settle(page);
            assert.equal(await input.getAttribute('aria-expanded'), 'false');
            assert.match(await input.inputValue(), /New York/);
            await assertDates(page, 'America/New_York');
            assert.ok(
                (await page.evaluate(() => window.__fixtureOffsetFormats)) - offsetsAfterOpen <= 2,
                'Selection must reuse timezone labels',
            );

            await input.click();
            await input.fill('London');
            await input.press('Escape');
            assert.match(await input.inputValue(), /New York/);
            await assertDates(page, 'America/New_York');
            await input.click();
            await input.fill('not a timezone');
            await input.press('Tab');
            await settle(page);
            assert.match(await input.inputValue(), /New York/);
            await assertDates(page, 'America/New_York');

            await input.click();
            await input.fill('UTC');
            await page.getByRole('option', { name: /^UTC(?:\s|$)/ }).click();
            await settle(page);
            await assertDates(page, 'UTC');
            assert.equal(await input.inputValue(), 'UTC');
            await page.evaluate(() => {
                document.documentElement.style.fontSize = '20px';
            });
            await input.click();
            await settle(page);
            const size = await listbox.getByRole('option').first().getAttribute('aria-setsize');
            await listbox.evaluate((element) => {
                element.scrollTop = element.scrollHeight;
            });
            await settle(page);
            assert.ok((await listbox.getByRole('option').count()) <= 16);
            const last = listbox.locator(`[aria-posinset="${size}"]`);
            const zone = (await last.innerText())
                .split('\n')
                .map((text) => text.trim())
                .find((text) => text.includes('/'));
            assert.ok(zone);
            const scaledRow = await last.boundingBox();
            const scaledList = await listbox.boundingBox();
            assert.ok(scaledRow && scaledList && Math.abs(scaledRow.height - 65) < 1);
            assert.ok(
                scaledRow.y >= scaledList.y &&
                    scaledRow.y + scaledRow.height <= scaledList.y + scaledList.height,
                'Larger text must preserve scroll-window geometry',
            );
            await last.click();
            await settle(page);
            await assertDates(page, zone);
            assert.deepEqual(errors, []);
            assert.deepEqual(fixture.violations, []);
            assert.ok(
                fixture.requests.every(
                    (request) =>
                        request.startsWith('GET ') ||
                        request === 'POST /wp-json/iarf/v1/analytics/visit',
                ),
                'Only inert analytics POST is allowed',
            );
        } finally {
            await context.close();
        }
    });
}
