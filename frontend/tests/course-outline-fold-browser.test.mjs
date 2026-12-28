/**
 * A long course's outline: sessions stand under Past and
 * Upcoming, Past closed while a session is still ahead unless its page is one of them; a
 * self-paced course has no such headings; the phone's sheet is alike; from 1024 px the outline's
 * own box scrolls to the open session and the page does not move; and going on to another
 * session never throws the reader back to the top of the page. The built app against the banner
 * fixture, with sessions added.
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
 * The fixture's course with `extra` sessions held weekly before its own past one, so with it
 * `extra + 1` are held at the start; `type` replaces the course's type.
 */
async function open(
    pathname,
    viewport,
    { now = at(MAIN, -3 * 24 * 60), extra = 4, type = null, undated = true } = {},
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
            course.syllabus = [...added, ...course.syllabus].filter(
                (unit) => undated || unit.start_date,
            );
            if (type) course.type = type;
            await route.fulfill({ response, json: course });
        },
    );
    await page.goto(`${fixture.origin}${pathname}`);
    await page.locator('.course-hero h1').waitFor();
    await page.mouse.move(viewport.width - 5, viewport.height - 5);
    return { context, page, errors };
}

/**
 * With a session open the outline shows its contents (P11); "All sessions" (or "All lessons")
 * brings back the list, which these tests are about.
 */
async function showList(scope) {
    await scope.locator('.course-unit-contents-back').click();
    await scope.locator('.course-outline-list').waitFor();
}

const marks = (scope) =>
    scope
        .locator(
            '.course-outline-list .course-outline-line > .course-outline-row > .course-outline-mark',
        )
        .allInnerTexts();

/** A heading of the outline: its toggle, "Past 5" or "Upcoming 3". */
const heading = (scope, name) =>
    scope.getByRole('button', { name: new RegExp(`^${name}\\s*\\d+$`) });
const count = async (toggle) => Number((await toggle.innerText()).match(/\d+/)[0]);

test('sessions stand under Past, closed, and Upcoming, open', async () => {
    const { context, page, errors } = await open(SESSION, laptop);
    try {
        const outline = page.locator('.course-session-outline');
        await showList(outline);
        const past = heading(outline, 'Past');
        const upcoming = heading(outline, 'Upcoming');
        assert.equal(await past.getAttribute('aria-expanded'), 'false');
        assert.equal(await upcoming.getAttribute('aria-expanded'), 'true');
        assert.equal(await count(past), 5);
        // The last one has no date yet: a session still to be announced is ahead.
        assert.equal(await count(upcoming), 3);
        assert.deepEqual(await marks(outline), ['6', '7', '8']);
        await past.click();
        assert.deepEqual(await marks(outline), ['1', '2', '3', '4', '5', '6', '7', '8']);
        await past.click();
        assert.deepEqual(await marks(outline), ['6', '7', '8']);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test("a past session's own page opens Past", async () => {
    const { context, page, errors } = await open(
        '/network/courses/1/content/earlier-2/?lang=en',
        laptop,
    );
    try {
        const outline = page.locator('.course-session-outline');
        await showList(outline);
        assert.equal(await heading(outline, 'Past').getAttribute('aria-expanded'), 'true');
        assert.equal(
            (await outline.locator('[aria-current="page"]').innerText()).split('\n')[1].trim(),
            'Earlier session 2',
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a finished course shows its sessions under Past; a self-paced one has no headings', async () => {
    const finished = await open(SESSION, laptop, {
        now: at(WEEK_TWO, 3 * 24 * 60),
        undated: false,
    });
    const selfPaced = await open(SESSION, laptop, { type: 'self-paced' });
    try {
        const outline = finished.page.locator('.course-session-outline');
        await showList(outline);
        assert.equal(await heading(outline, 'Upcoming').count(), 0);
        assert.equal(await heading(outline, 'Past').getAttribute('aria-expanded'), 'true');
        assert.equal((await marks(outline)).length, 7);

        const lessons = selfPaced.page.locator('.course-session-outline');
        await showList(lessons);
        assert.equal(await heading(lessons, 'Past').count(), 0);
        assert.equal(await heading(lessons, 'Upcoming').count(), 0);
        assert.equal((await marks(lessons)).length, 8);
        assert.deepEqual([...finished.errors, ...selfPaced.errors], []);
    } finally {
        await Promise.all([finished.context.close(), selfPaced.context.close()]);
    }
});

test("the phone's Contents sheet has the same headings", async () => {
    const { context, page, errors } = await open(SESSION, phone);
    try {
        await page.locator('.course-contents-button').click();
        const sheet = page.locator('.course-outline-sheet');
        await sheet.waitFor();
        await showList(sheet);
        assert.equal(await heading(sheet, 'Past').getAttribute('aria-expanded'), 'false');
        assert.deepEqual(await marks(sheet), ['6', '7', '8']);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('another session opens where the reader is: at its start, never back at the page top', async () => {
    for (const viewport of [laptop, phone]) {
        const { context, page, errors } = await open(SESSION, viewport);
        try {
            const contentTop = () =>
                page.evaluate(() => {
                    const header = document.querySelector('.course-page-header');
                    const covered = parseFloat(
                        document.documentElement.style.getPropertyValue('--course-covered-top'),
                    );
                    return Math.round(header.getBoundingClientRect().bottom - (covered || 0));
                });
            const go = async (name) => {
                await page.evaluate((title) => {
                    const link = [...document.querySelectorAll('.course-session-content a')].find(
                        (row) => row.textContent.includes(title),
                    );
                    link.click();
                }, name);
                await page.getByRole('heading', { level: 1, name }).waitFor();
            };
            // Read to the end, then on to the next one: its start is just under the bar.
            await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
            await go('Week 2: Practice');
            await page.waitForFunction(() => window.scrollY > 200);
            assert.ok(Math.abs(await contentTop()) <= 2, `content at ${await contentTop()}`);
            // With the banner in view nothing moves.
            await page.evaluate(() => window.scrollTo(0, 40));
            await go('Week 1: Opening');
            assert.equal(await page.evaluate(() => window.scrollY), 40);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
});

test('from 1024 px the outline scrolls in its own box to the open session, not the page', async () => {
    // Fourteen held sessions; the twelfth's page opens the fold, so the list runs long above it.
    const { context, page, errors } = await open(
        '/network/courses/1/content/earlier-12/?lang=en',
        { width: 1280, height: 700 },
        { extra: 13 },
    );
    try {
        const outline = page.locator('.course-session-outline');
        await showList(outline);
        const current = outline.locator('[aria-current="page"]');
        await current.waitFor();
        await page.waitForFunction(() => {
            const box = document.querySelector('.course-session-outline');
            const row = box?.querySelector('[aria-current="page"]');
            if (!box || !row) return false;
            const outer = box.getBoundingClientRect();
            const inner = row.getBoundingClientRect();
            return box.scrollTop > 0 && inner.top >= outer.top && inner.bottom <= outer.bottom;
        });
        assert.equal(await page.evaluate(() => window.scrollY), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

// P11 (11 December 2026): with a session open the outline is its contents, each section a link
// that moves the page and the focus to it, the session's times under Meeting; "All sessions"
// brings the list back with the open session current and focused, until the address changes.
test("a session's page shows its own contents; All sessions brings the list back", async () => {
    const { context, page, errors } = await open(SESSION, laptop, { extra: 0 });
    try {
        const outline = page.locator('.course-session-outline');
        const contents = outline.locator('.course-unit-contents');
        await contents.waitFor();
        assert.equal(await outline.locator('.course-outline-list').count(), 0);
        assert.equal(
            (await contents.locator('.course-unit-contents-back').innerText()).trim(),
            'All sessions',
        );
        assert.equal(
            (await contents.locator('.course-unit-contents-position').innerText()).trim(),
            'Session 2 of 4',
        );
        // The banner's h1 names the session; the contents repeat it as text, not a heading.
        assert.equal(
            await page.getByRole('heading', { name: 'Week 1: Opening', exact: true }).count(),
            1,
        );
        assert.deepEqual(
            (await contents.locator('.course-unit-contents-label').allInnerTexts()).map((t) =>
                t.trim(),
            ),
            ['Meeting', 'About'],
        );
        assert.deepEqual(
            (
                await contents
                    .locator('.course-unit-contents-sub .course-unit-contents-sublink')
                    .allInnerTexts()
            ).map((t) => t.trim()),
            ['Main session', 'Japan-friendly discussion'],
        );
        await contents.getByRole('link', { name: 'About', exact: true }).click();
        await page.waitForFunction(() => document.activeElement?.id === 'session-about');

        await showList(outline);
        const current = outline.locator('.course-outline-list [aria-current="page"]');
        assert.match(await current.innerText(), /Week 1: Opening/);
        await page.waitForFunction(
            () =>
                document.activeElement ===
                document.querySelector('.course-session-outline [aria-current="page"]'),
        );
        // Another session's page drills into its own contents again.
        // The list stays until the new page is there: the old session's contents never flash.
        await page.evaluate(() => {
            const seen = [];
            window.__contentsSeen = seen;
            new MutationObserver(() => {
                const position = document.querySelector(
                    '.course-session-outline .course-unit-contents-position',
                );
                if (position) seen.push(position.textContent.trim());
            }).observe(document.body, { subtree: true, childList: true, characterData: true });
        });
        await outline.locator('.course-outline-list a', { hasText: 'Week 2: Practice' }).click();
        await outline
            .locator('.course-unit-contents-position', { hasText: 'Session 3 of 4' })
            .waitFor();
        assert.equal(await outline.locator('.course-outline-list').count(), 0);
        assert.deepEqual(
            [...new Set(await page.evaluate(() => window.__contentsSeen))],
            ['Session 3 of 4'],
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
