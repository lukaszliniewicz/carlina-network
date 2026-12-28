import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { course, startCourseFixture, viewports } from './helpers/course-timezone-fixture.mjs';

const fixtureCourse = {
    ...course,
    title: 'Free Religion Colloquium',
    image_url:
        'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="1200" height="600"%3E%3Crect width="1200" height="600" fill="%23246fbd"/%3E%3C/svg%3E',
    syllabus: [],
    course_materials: Array.from({ length: 12 }, (_, index) => ({
        id: 902 + index,
        title: index ? `Additional reading ${index}` : 'Course reading',
        context: 'link',
        url: 'https://example.org/reading',
        download_available: false,
    })),
};
let fixture, browser;
before(async () => {
    fixture = await startCourseFixture(path.resolve(import.meta.dirname, '../dist'), fixtureCourse);
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await fixture?.close();
    assert.deepEqual(fixture?.violations, []);
});

for (const viewport of viewports) {
    test(`Resources keeps the shared course cover and site-wide quick actions at ${viewport.width}px`, async () => {
        const page = await browser.newPage({ viewport, serviceWorkers: 'block' });
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        try {
            await page.goto(`${fixture.origin}/network/courses/1/resources/`);
            await page.getByRole('heading', { name: 'Resources', exact: true }).waitFor();
            const launcher = page.locator('#iarf-universal-action-launcher');
            await page.locator('#iarf-universal-action-button').waitFor();
            const layout = await page.evaluate(() => {
                const hero = document.querySelector('.course-hero');
                const launcher = document.querySelector('#iarf-universal-action-launcher');
                return {
                    compact: hero.classList.contains('course-hero--compact'),
                    heroHeight: hero.getBoundingClientRect().height,
                    media: hero.querySelectorAll('.course-hero-media').length,
                    launcherPosition: getComputedStyle(launcher).position,
                    launcherCount: document.querySelectorAll('#iarf-universal-action-button')
                        .length,
                    dockCount: document.querySelectorAll('#iarf-universal-action-dock').length,
                    launcherInContent: Boolean(launcher.closest('.course-session-content')),
                    overflow: document.documentElement.scrollWidth > window.innerWidth,
                };
            });
            assert.equal(layout.compact, false);
            assert.ok(layout.heroHeight > 0, JSON.stringify(layout));
            assert.equal(layout.media, 1);
            const resourceCover = await page.locator('.course-hero-image').getAttribute('src');
            assert.equal(layout.launcherPosition, 'fixed');
            assert.equal(layout.launcherCount, 1);
            assert.equal(layout.dockCount, 0);
            assert.equal(layout.launcherInContent, false);
            assert.equal(layout.overflow, false);
            const open = page.getByRole('link', { name: 'Course reading Open', exact: true });
            await open.scrollIntoViewIfNeeded();
            const buttonBox = await launcher.boundingBox();
            // A full-width card can pass behind a fixed corner launcher while
            // scrolling. Its activation target must remain unobscured.
            assert.ok(
                await open.evaluate((element) => {
                    const box = element.getBoundingClientRect();
                    const target = document.elementFromPoint(
                        box.x + box.width / 2,
                        box.y + box.height / 2,
                    );
                    return target === element || element.contains(target);
                }),
                'Quick actions must not obscure the resource activation target',
            );
            await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
            assert.ok(await page.evaluate(() => window.scrollY > 0), 'Exercise a scrolled page');
            const scrolledBox = await launcher.boundingBox();
            assert.ok(Math.abs(buttonBox.x - scrolledBox.x) < 1);
            assert.ok(Math.abs(buttonBox.y - scrolledBox.y) < 1);

            // The Library owns translator availability; emulate its published DOM contract.
            await page.evaluate(() => {
                document.documentElement.setAttribute('data-iarf-translate-available', '1');
                document.documentElement.setAttribute('data-iarf-translate-state', 'ready');
            });
            const actions = page.getByRole('button', { name: /^Open quick actions/ });
            await actions.click();
            await page.getByRole('dialog', { name: 'Quick actions' }).waitFor();
            assert.equal(await page.getByRole('button', { name: /^Translate:/ }).isVisible(), true);
            await page.keyboard.press('Escape');
            assert.equal(await actions.getAttribute('aria-expanded'), 'false');
            assert.equal(
                await actions.evaluate((element) => element === document.activeElement),
                true,
            );

            await page.getByRole('link', { name: 'About', exact: true }).click();
            await page.locator('.course-hero-media').waitFor();
            assert.equal(await page.locator('.course-hero--compact').count(), 0);
            assert.equal(
                await page.locator('.course-hero-image').getAttribute('src'),
                resourceCover,
            );
            assert.equal(await page.locator('#iarf-universal-action-dock').count(), 0);
            assert.equal(
                await launcher.evaluate((element) => getComputedStyle(element).position),
                'fixed',
            );
            assert.equal(await page.locator('#iarf-universal-action-button').count(), 1);
            if (!(await page.getByRole('link', { name: 'Resources', exact: true }).isVisible()))
                await page.getByRole('button', { name: 'More sections', exact: true }).click();
            await page.getByRole('link', { name: 'Resources', exact: true }).click();
            await page.getByRole('heading', { name: 'Resources', exact: true }).waitFor();
            assert.equal(
                await launcher.evaluate((element) => getComputedStyle(element).position),
                'fixed',
            );
            assert.equal(await page.locator('#iarf-universal-action-button').count(), 1);
            assert.equal(await page.locator('#iarf-universal-action-dock').count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}
