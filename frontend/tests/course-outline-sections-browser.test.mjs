/**
 * Sections in the learner's outline (lessons plan P7, section 3 rule 1 and 6.2): a heading over
 * each run of units, collapsible, numbers continuous across sections; a split section shows its
 * heading for each run; with the earlier sessions folded, a section's heading still stands above
 * its first unit shown; the phone's sheet shows the same headings. The built app against the
 * banner fixture, with sessions and sections added to the course read.
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { at, MAIN, PAST, WEEK_TWO, startBannerFixture } from './helpers/course-banner-fixture.mjs';

const dist = process.env.IARF_LMS_TEST_DIST || path.resolve(import.meta.dirname, '../dist');
const laptop = { width: 1440, height: 900 };
const phone = { width: 375, height: 812 };
const SESSION = '/network/courses/1/content/week-1-opening/?lang=en';
let browser;
let fixture;

before(async () => {
    fixture = await startBannerFixture(dist, { layout: 'immersive' });
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    await fixture?.close();
    assert.deepEqual(fixture?.violations ?? [], []);
});

/**
 * The fixture's course with `extra` sessions held weekly before its own, and sections made by
 * `sections(ids)` from the units' ids in course order.
 */
async function open(
    pathname,
    viewport,
    { now = at(WEEK_TWO, 3 * 24 * 60), extra = 0, sections = () => [], done = () => null } = {},
) {
    const context = await browser.newContext({
        viewport,
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'Europe/Berlin',
        reducedMotion: 'reduce',
    });
    await context.clock.install({ time: now });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route(
        (url) => url.pathname === '/wp-json/iarf-lms/v1/courses/1',
        async (route) => {
            const response = await route.fetch();
            const course = await response.json();
            const template = course.syllabus[0];
            const added = Array.from({ length: extra }, (_, index) => ({
                ...template,
                id: 100 + index + 1,
                sort_order: 100 + index + 1,
                slug: `earlier-${index + 1}`,
                title: `Earlier session ${index + 1}`,
                start_date: new Date(
                    Date.parse(PAST) - (extra - index) * 7 * 24 * 3600 * 1000,
                ).toISOString(),
                media_tracks: [],
            }));
            course.syllabus = [...added, ...course.syllabus];
            const ids = course.syllabus.map((unit) => Number(unit.id));
            const finished = done(ids);
            if (finished) course.user_progress = finished;
            course.structure = {
                ...(course.structure ?? { pages: [] }),
                sections: sections(ids),
                no_meeting: [],
            };
            await route.fulfill({ response, json: course });
        },
    );
    await page.goto(`${fixture.origin}${pathname}`);
    await page.locator('.course-hero h1').waitFor();
    await page.mouse.move(viewport.width - 5, viewport.height - 5);
    return { context, page, errors };
}

const section = (id, title, unit_ids) => ({ id, title, description: '', unit_ids });

/**
 * The outline read top to bottom: headings as `# title`, units by their mark. With a session open
 * the outline first shows its contents (P11): "All sessions" brings the list back.
 */
async function outlineRows(scope) {
    const back = scope.locator('.course-unit-contents-back');
    if (await back.count()) await back.click();
    return scope
        .locator('.course-outline-list')
        .evaluate((list) =>
            [...list.querySelectorAll('.course-outline-section-title, .course-outline-item')].map(
                (node) =>
                    node.classList.contains('course-outline-section-title')
                        ? `# ${node.textContent.trim()}`
                        : node
                              .querySelector('.course-outline-row .course-outline-mark')
                              .textContent.trim(),
            ),
        );
}

test('each run of units sits under its heading, numbered on through the course', async () => {
    const { context, page, errors } = await open(SESSION, laptop, {
        sections: (ids) => [
            section(1, 'Module 1: Foundations', ids.slice(0, 2)),
            section(2, 'Module 2: Practice', ids.slice(2)),
        ],
        done: (ids) => [ids[0]],
    });
    try {
        const outline = page.locator('.course-session-outline');
        const rows = await outlineRows(outline);
        assert.deepEqual(rows, [
            '# Module 1: Foundations',
            'Completed',
            '2',
            '# Module 2: Practice',
            '3',
            '4',
        ]);
        const headings = outline.getByRole('heading', { level: 3 });
        assert.equal(await headings.count(), 2);
        // The banner names the open unit's section between the course and its position.
        assert.equal(
            (await page.locator('.course-hero-context .course-hero-section').innerText()).trim(),
            'Module 1: Foundations',
        );
        // An enrolled learner sees how far each section has got.
        assert.deepEqual(
            await outline
                .locator('.course-outline-section-count > [aria-hidden="true"]')
                .allInnerTexts(),
            ['1 of 2', '0 of 2'],
        );
        const second = outline.getByRole('button', { name: /Module 2: Practice/ });
        assert.equal(await second.getAttribute('aria-expanded'), 'true');
        const controlled = await second.getAttribute('aria-controls');
        assert.equal(await page.locator(`[id="${controlled}"] .course-outline-item`).count(), 2);
        await second.click();
        assert.equal(await second.getAttribute('aria-expanded'), 'false');
        assert.deepEqual(await outlineRows(outline), [
            '# Module 1: Foundations',
            'Completed',
            '2',
            '# Module 2: Practice',
        ]);
        await second.click();
        assert.equal((await outlineRows(outline)).length, 6);
        // The heading reads as a heading: bolder than a unit's name, never wider than the box.
        const fits = await outline
            .locator('.course-outline-section-toggle')
            .first()
            .evaluate(
                (button) =>
                    button.getBoundingClientRect().right <=
                    button.closest('.course-outline-list').getBoundingClientRect().right + 0.5,
            );
        assert.ok(fits);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a split section shows its heading once for each of its runs', async () => {
    const { context, page, errors } = await open(SESSION, laptop, {
        sections: (ids) => [
            { ...section(1, 'Readings', [ids[0], ids[2], ids[3]]), split: true },
            section(2, 'Workshop', [ids[1]]),
        ],
    });
    try {
        assert.deepEqual(await outlineRows(page.locator('.course-session-outline')), [
            '# Readings',
            '1',
            '# Workshop',
            '2',
            '# Readings',
            '3',
            '4',
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('units before the first heading stand on their own', async () => {
    const { context, page, errors } = await open(SESSION, laptop, {
        sections: (ids) => [section(5, 'Part two', ids.slice(2))],
    });
    try {
        assert.deepEqual(await outlineRows(page.locator('.course-session-outline')), [
            '1',
            '2',
            '# Part two',
            '3',
            '4',
        ]);
        // The open unit (2) is in no section, so the banner names none.
        assert.equal(await page.locator('.course-hero-section').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test("with the earlier sessions folded, a section's heading stands above its first unit shown", async () => {
    const { context, page, errors } = await open(SESSION, laptop, {
        now: at(MAIN, -3 * 24 * 60),
        extra: 4,
        sections: (ids) => [
            section(1, 'Term one', ids.slice(0, 6)),
            section(2, 'Term two', ids.slice(6)),
        ],
    });
    try {
        const outline = page.locator('.course-session-outline');
        assert.deepEqual(await outlineRows(outline), [
            '# Term one',
            '5',
            '6',
            '# Term two',
            '7',
            '8',
        ]);
        await outline.locator('.course-outline-earlier').click();
        assert.deepEqual(await outlineRows(outline), [
            '# Term one',
            '1',
            '2',
            '3',
            '4',
            '5',
            '6',
            '# Term two',
            '7',
            '8',
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test("the phone's sheet shows the same headings", async () => {
    const { context, page, errors } = await open(SESSION, phone, {
        sections: (ids) => [
            section(1, 'Module 1', ids.slice(0, 2)),
            section(2, 'Module 2', ids.slice(2)),
        ],
    });
    try {
        await page.getByRole('button', { name: 'Contents' }).first().click();
        const sheet = page.locator('.course-outline-sheet[open]');
        await sheet.waitFor();
        assert.deepEqual(await outlineRows(sheet), [
            '# Module 1',
            '1',
            '2',
            '# Module 2',
            '3',
            '4',
        ]);
        assert.ok(
            await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
