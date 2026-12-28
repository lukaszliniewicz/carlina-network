import assert from 'node:assert/strict';
import path from 'node:path';
import { before, after, test } from 'node:test';
import { chromium } from 'playwright';
import { at, JAPAN, MAIN, startBannerFixture } from './helpers/course-banner-fixture.mjs';

// The course banner's other states (lessons plan 6.2, P1b step 1, review round): a meeting of
// another session live now, readers who may not view the content, lessons, a course of one
// session, pages after their meetings, the headings under the banner, the tour, what the site's
// header and the row cover, and lines that wrap. Release build, invented data.
const laptop = { width: 1440, height: 900 };
const tablet = { width: 768, height: 1024 };
const phone = { width: 375, height: 812 };
const narrow = { width: 320, height: 640 };
const dist = path.resolve(import.meta.dirname, '../dist');
const SESSION = '/network/courses/1/content/week-1-opening/?lang=en';
const SLOT = '/network/courses/1/content/japan-friendly/?lang=en';
const PAST_SESSION = '/network/courses/1/content/opening-circle/?lang=en';
const DATED = '/network/courses/1/content/week-2-practice/?lang=en';
const BEFORE = at(MAIN, -3 * 24 * 60);
const LIVE = at(MAIN, -5);
const AFTER_WEEK_ONE = at(JAPAN, 120);
let browser;
const fixtures = {};

before(async () => {
    const variants = {
        viewer: {},
        split: { layout: 'split' },
        visitor: { viewer: false },
        lessons: { kind: 'lessons' },
        mixed: { kind: 'mixed' },
        single: { single: true },
        german: { unitLanguage: 'de' },
    };
    for (const [name, variant] of Object.entries(variants))
        fixtures[name] = await startBannerFixture(dist, variant);
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    for (const fixture of Object.values(fixtures)) {
        await fixture.close();
        assert.deepEqual(fixture.violations, []);
    }
});

async function open(
    pathname,
    viewport = laptop,
    { fixture = 'viewer', now = BEFORE, reducedMotion = 'reduce', header = 0 } = {},
) {
    const context = await browser.newContext({
        viewport,
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'Europe/Berlin',
        reducedMotion,
    });
    await context.clock.install({ time: now });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${fixtures[fixture].origin}${pathname}`);
    await page.locator('.course-hero h1').waitFor();
    // The pointer starts over the app's sidebar, which opens over the page while hovered.
    await page.mouse.move(viewport.width - 5, viewport.height - 5);
    if (header) {
        // The theme's sticky header, as on the site, and no margin above it.
        await page.evaluate((height) => {
            document.body.style.margin = '0';
            const element = document.createElement('header');
            element.id = 'masthead';
            element.style.cssText = `position:sticky;top:0;height:${height}px;z-index:100;background:#ddd`;
            document.body.prepend(element);
            window.dispatchEvent(new Event('resize'));
        }, header);
        await page.waitForFunction(
            (covered) =>
                document.documentElement.style.getPropertyValue('--course-covered-top') ===
                `${covered}px`,
            header + (viewport.width < 768 ? 48 : 56),
        );
    }
    return { context, page, errors };
}

const text = async (locator) => (await locator.innerText()).replace(/\s+/g, ' ').trim();

/** A line of items separated by "·" (drawn by CSS), read as it shows. */
const dotted = (locator) =>
    locator.evaluate((element) =>
        [...element.querySelectorAll(':scope > .course-dot-item')]
            .map((item) => item.innerText.replace(/\s+/g, ' ').trim())
            .join(' · '),
    );

/** Links and buttons drawn filled in the banner and the row, within the viewport. */
const filledInView = (page, pattern = /^\s*Join\b/) =>
    page.$$eval(
        ':is(.course-hero, .course-sticky-row) :is(a, button)',
        (elements, source) =>
            elements.filter((element) => {
                const name = element.getAttribute('aria-label') || element.textContent || '';
                const box = element.getBoundingClientRect();
                const background = getComputedStyle(element).backgroundColor;
                return (
                    new RegExp(source).test(name) &&
                    box.width > 0 &&
                    box.bottom > 0 &&
                    box.top < window.innerHeight &&
                    background !== 'transparent' &&
                    background !== 'rgba(0, 0, 0, 0)'
                );
            }).length,
        pattern.source,
    );

/** Scrolls the banner away and waits for the row to settle. */
async function showRow(page) {
    const bottom = await page
        .locator('.course-hero')
        .evaluate((hero) => hero.getBoundingClientRect().bottom + window.scrollY);
    await page.evaluate((y) => window.scrollTo(0, y), bottom + 40);
    const row = page.locator('.course-sticky-row');
    await row.waitFor();
    await row.evaluate((element) =>
        Promise.all(element.getAnimations().map((animation) => animation.finished)),
    );
    return row;
}

/** Makes a page that is short for this reader tall enough for the row. */
const lengthen = (page) =>
    page.evaluate(() => {
        const spacer = document.createElement('div');
        spacer.style.height = '2000px';
        document.querySelector('.iarf-course-view-shell').append(spacer);
    });

/** Every visible heading in the course page, in order, as its level. */
const headingLevels = (page) =>
    page.$$eval('.iarf-course-view-shell :is(h1, h2, h3, h4, h5, h6)', (headings) =>
        headings
            .filter((heading) => heading.getBoundingClientRect().height > 0)
            .map((heading) => ({
                level: Number(heading.tagName.slice(1)),
                text: heading.textContent.trim().slice(0, 40),
            })),
    );

function assertHeadingOrder(levels) {
    assert.equal(levels[0]?.level, 1, JSON.stringify(levels));
    assert.equal(levels.filter((heading) => heading.level === 1).length, 1);
    for (let index = 1; index < levels.length; index += 1)
        assert.ok(
            levels[index].level <= levels[index - 1].level + 1,
            `no level skipped: ${JSON.stringify(levels.slice(0, index + 1))}`,
        );
}

// A. A meeting live now wins.

for (const viewport of [laptop, phone])
    test(`while another session is live, its meeting takes the filled Join at ${viewport.width}px`, async () => {
        const { context, page, errors } = await open(DATED, viewport, { now: LIVE });
        try {
            const hero = page.locator('.course-hero');
            assert.equal(
                await dotted(hero.locator('.course-next-session-when')),
                'Live now · Week 1: Opening',
            );
            const live = hero.getByRole('link', { name: 'Join: Main session', exact: true });
            assert.equal(await live.getAttribute('class'), 'course-join-button');
            // The page's own time steps back: its time and Join as a text link, no "Next:".
            const own = hero.locator('.course-unit-next');
            assert.equal(await dotted(own), 'Sat 27 Jan, 17:00 CET · Join');
            assert.equal(
                await own
                    .getByRole('link', { name: 'Join: Week 2: Practice', exact: true })
                    .getAttribute('class'),
                'course-join-link',
            );
            assert.equal(await filledInView(page), 1);
            // The row shows the live meeting, not next week's.
            const row = await showRow(page);
            const rowJoin = row.getByRole('link', { name: 'Join: Main session', exact: true });
            assert.equal(await rowJoin.getAttribute('class'), 'course-join-button');
            assert.equal(await row.getByRole('link', { name: /Week 2/ }).count(), 0);
            assert.equal(await filledInView(page), 1);
            assert.equal(await page.locator('h1').count(), 1);
            // Its filled Join keeps its 36 px look with a 44 px target.
            const target = await rowJoin.evaluate((element) => {
                const box = element.getBoundingClientRect();
                const middle = box.left + box.width / 2;
                const hits = (y) => element.contains(document.elementFromPoint(middle, y));
                return {
                    height: box.height,
                    above: hits(box.top - 3),
                    below: hits(box.bottom + 3),
                };
            });
            assert.equal(target.height, 36);
            assert.deepEqual([target.above, target.below], [true, true]);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

test("while another session is live, a past session's recording is a text link", async () => {
    const { context, page, errors } = await open(PAST_SESSION, laptop, { now: LIVE });
    try {
        const hero = page.locator('.course-hero');
        assert.equal(await dotted(hero.locator('.course-unit-held')), 'Held on 13 January 2035');
        assert.equal(
            await hero
                .getByRole('link', { name: 'Join: Main session', exact: true })
                .getAttribute('class'),
            'course-join-button',
        );
        const watch = hero.getByRole('button', { name: 'Watch the recording', exact: true });
        assert.equal(await watch.getAttribute('class'), 'course-watch-link');
        assert.equal(await page.locator('.course-watch-button').count(), 0);
        assert.equal(await filledInView(page, /./), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('someone who may not view the content sees the live meeting without a way in', async () => {
    const { context, page, errors } = await open(DATED, laptop, {
        fixture: 'visitor',
        now: LIVE,
    });
    try {
        const hero = page.locator('.course-hero');
        assert.equal(
            await dotted(hero.locator('.course-next-session-when')),
            'Live now · Week 1: Opening · Sat 20 Jan, 17:00 CET',
        );
        await lengthen(page);
        const row = await showRow(page);
        // On another session's page the row names the one that is live.
        assert.match(await text(row), /Live now Week 1: Opening Sat 20 Jan, 17:00 CET$/);
        for (const part of [hero, row]) {
            assert.equal(await part.getByRole('link', { name: /^Join/ }).count(), 0);
            assert.doesNotMatch(await part.innerHTML(), /meeting-fixture/);
        }
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

// K. Readers who may not view the content: no Join and no meeting address anywhere.

for (const pathname of [SESSION, PAST_SESSION, SLOT])
    test(`no Join and no meeting address for a visitor on ${pathname.split('/')[5]}`, async () => {
        const { context, page, errors } = await open(pathname, laptop, { fixture: 'visitor' });
        try {
            await lengthen(page);
            const hero = page.locator('.course-hero');
            assert.equal(await page.locator('h1').count(), 1);
            const row = await showRow(page);
            for (const part of [hero, row]) {
                assert.equal(await part.getByRole('link', { name: /^Join/ }).count(), 0);
                assert.doesNotMatch(await part.innerHTML(), /meeting-fixture/);
            }
            assert.equal(await page.locator('.course-unit-next a').count(), 0);
            assert.equal(await page.locator('.course-watch-button, .course-watch-link').count(), 0);
            assert.equal(await page.locator('h1').count(), 1);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

// K. Pages after their meetings, the row on them, lessons and a course of one session.

test("the row on a past session's page names it and the course's next meeting", async () => {
    const { context, page, errors } = await open(PAST_SESSION, laptop);
    try {
        const row = await showRow(page);
        assert.equal(await text(row.locator('.course-sticky-title')), 'Opening circle');
        assert.equal(
            await text(row.locator('.course-next-session')),
            'Next: Sat 20 Jan, 17:00 CET Join',
        );
        assert.equal(await page.locator('h1').count(), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test("a time slot's page after it was held names the slot and the day", async () => {
    const { context, page, errors } = await open(SLOT, laptop, { now: AFTER_WEEK_ONE });
    try {
        assert.equal(
            await dotted(page.locator('.course-unit-held')),
            'Japan-friendly discussion · Held on 21 January 2035',
        );
        assert.equal(
            await dotted(page.locator('.course-unit-next')),
            'Next: Sat 27 Jan, 17:00 CET · Join',
        );
        assert.equal(await page.locator('.course-watch-button, .course-watch-link').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a past session with nothing to watch has no button and no recording section', async () => {
    const { context, page, errors } = await open(SESSION, laptop, { now: AFTER_WEEK_ONE });
    try {
        // Its two time slots fell on different days in Berlin.
        assert.equal(
            await dotted(page.locator('.course-unit-held')),
            'Held on 20 – 21 January 2035',
        );
        assert.equal(await page.locator('.course-watch-button, .course-watch-link').count(), 0);
        assert.equal(await page.locator('#recording').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a course of lessons says "Lesson n of m", and one with both "Part n of m"', async () => {
    {
        const { context, page, errors } = await open(DATED, laptop, { fixture: 'lessons' });
        try {
            assert.equal(
                await dotted(page.locator('.course-hero-context')),
                'Fixture course 1 · Lesson 3 of 4',
            );
            assert.equal(
                await page
                    .locator('.course-hero')
                    .locator('.course-next-session, .course-unit-held, .course-unit-next')
                    .count(),
                0,
            );
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
    const { context, page, errors } = await open(SESSION, laptop, { fixture: 'mixed' });
    try {
        assert.equal(
            await dotted(page.locator('.course-hero-context')),
            'Fixture course 1 · Part 2 of 4',
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a one-session webinar that shares its title says it once, and its headings follow the h1', async () => {
    const { context, page, errors } = await open(
        '/network/courses/1/content/fixture-course-1/?lang=en',
        laptop,
        { fixture: 'single' },
    );
    try {
        assert.equal(await dotted(page.locator('.course-hero-context')), 'Webinar');
        assert.equal(await text(page.locator('h1')), 'Fixture course 1');
        assert.equal(
            await page
                .locator('.iarf-app-content')
                .getByText('Fixture course 1', { exact: true })
                .count(),
            1,
        );
        const levels = await headingLevels(page);
        assertHeadingOrder(levels);
        assert.equal(levels[1]?.level, 2, JSON.stringify(levels));
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

// C. The column's sections are h2 under the banner's h1.

test("a session's page goes h1, then h2 for the outline and each section", async () => {
    const { context, page, errors } = await open(SESSION, laptop);
    try {
        const levels = await headingLevels(page);
        assertHeadingOrder(levels);
        // With the session open the aside is its contents, under a heading for screen readers
        // (P11); the sections follow, each an h2.
        for (const name of ['Contents', 'Meeting', 'About this session'])
            assert.equal(
                await page.getByRole('heading', { name, exact: true, level: 2 }).count(),
                1,
                name,
            );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
    const past = await open(PAST_SESSION, laptop);
    try {
        assertHeadingOrder(await headingLevels(past.page));
        assert.equal(
            await past.page.getByRole('heading', { name: 'Recording', level: 2 }).count(),
            1,
        );
    } finally {
        await past.context.close();
    }
});

// B. The tour's step for the Course Content tab is in view.

for (const viewport of [laptop, phone])
    test(`the tour's Course Content step stays on screen at ${viewport.width}px`, async () => {
        const { context, page, errors } = await open(SESSION, viewport);
        try {
            await page.getByRole('button', { name: 'Take a tour' }).click();
            const tooltip = page.locator('.react-joyride__tooltip');
            const seen = [];
            for (let step = 0; step < 6; step += 1) {
                // Under a loaded gate this has timed out twice (9 December) and never alone:
                // say which step it was waiting for and what the page held.
                await tooltip.waitFor().catch(async (error) => {
                    const state = await page.evaluate(() => ({
                        url: location.pathname,
                        sidebar: document.querySelectorAll('.tour-content-sidebar').length,
                        main: document.querySelectorAll('.tour-content-main-header').length,
                        joyride: document.querySelectorAll('[id^="react-joyride"]').length,
                    }));
                    throw new Error(
                        `no tour tooltip at step ${step} after ${JSON.stringify(seen)}; ${JSON.stringify(state)}: ${error.message}`,
                    );
                });
                seen.push((await text(tooltip)).slice(0, 40));
                if ((await text(tooltip)).includes('The selected session opens here')) break;
                await tooltip.getByRole('button', { name: /^Next/ }).click();
                await page.waitForTimeout(700);
            }
            assert.match(await text(tooltip), /The selected session opens here/);
            await page.waitForTimeout(500);
            const box = await tooltip.boundingBox();
            assert.ok(
                box.y >= 0 && box.y + box.height <= viewport.height,
                `inside the viewport: ${JSON.stringify(box)}`,
            );
            assert.ok(box.x >= 0 && box.x + box.width <= viewport.width);
            const anchor = await page.locator('.tour-content-main-header').boundingBox();
            assert.ok(anchor.height < 300, `a short anchor (${anchor.height}px)`);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

// D. What the site's header and the row cover.

for (const viewport of [laptop, phone])
    test(`"Watch the recording" lands below the site's header and the row at ${viewport.width}px`, async () => {
        const { context, page, errors } = await open(PAST_SESSION, viewport, { header: 120 });
        try {
            await page.getByRole('button', { name: 'Watch the recording', exact: true }).click();
            await page.waitForFunction(() => document.activeElement?.id === 'recording');
            const row = page.locator('.course-sticky-row');
            await row.waitFor();
            const placed = await page.evaluate(() => ({
                heading: document.querySelector('#recording h2').getBoundingClientRect().toJSON(),
                row: document.querySelector('.course-sticky-row').getBoundingClientRect().bottom,
            }));
            assert.ok(
                placed.heading.top >= placed.row,
                `the heading (${placed.heading.top}) is below the row (${placed.row})`,
            );
            assert.ok(placed.heading.bottom <= viewport.height);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

test('a control reached with Shift+Tab is not left under the row', async () => {
    const { context, page, errors } = await open(PAST_SESSION, laptop, { header: 120 });
    try {
        await page.evaluate(() => {
            const column = document.querySelector('.course-session-content');
            const control = (id) => {
                const button = document.createElement('button');
                button.id = id;
                button.textContent = id;
                return button;
            };
            const gap = (height) => {
                const spacer = document.createElement('div');
                spacer.style.height = `${height}px`;
                return spacer;
            };
            column.append(control('probe-a'), gap(200), control('probe-b'), gap(1500));
        });
        await showRow(page);
        // The first control sits under the row; the next one has the focus.
        await page.evaluate(() => {
            const first = document.getElementById('probe-a');
            window.scrollBy(0, first.getBoundingClientRect().top - 130);
            document.getElementById('probe-b').focus({ preventScroll: true });
        });
        await page.keyboard.press('Shift+Tab');
        await page.waitForFunction(() => document.activeElement?.id === 'probe-a');
        const placed = await page.evaluate(() => ({
            control: document.getElementById('probe-a').getBoundingClientRect().top,
            row: document.querySelector('.course-sticky-row').getBoundingClientRect().bottom,
        }));
        assert.ok(placed.control >= placed.row, JSON.stringify(placed));
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

// E. The row leaves when the banner grows back, and never from under the focus.

test('the row leaves when the banner grows back into view', async () => {
    const { context, page, errors } = await open(DATED, laptop);
    try {
        const bottom = await page
            .locator('.course-hero')
            .evaluate((hero) => hero.getBoundingClientRect().bottom + window.scrollY);
        await page.evaluate((y) => window.scrollTo(0, y), bottom + 10);
        const row = page.locator('.course-sticky-row');
        await row.waitFor();
        // Without scroll anchoring, as in Safari, nothing holds the page still when the banner
        // grows; Chromium would scroll by the same amount and keep the banner out of view.
        await page.evaluate(() => {
            document.documentElement.style.overflowAnchor = 'none';
        });
        // A notice above the title, as the language notice does.
        await page.evaluate(() => {
            const notice = document.createElement('p');
            notice.style.height = '200px';
            document.querySelector('.course-hero-content').prepend(notice);
        });
        await row.waitFor({ state: 'detached' });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the row stays while it holds the focus', async () => {
    const { context, page, errors } = await open(DATED, laptop);
    try {
        const row = await showRow(page);
        await row.getByRole('link', { name: 'Back to E-Learning Platform' }).focus();
        await page.evaluate(() => window.scrollTo(0, 0));
        await page.waitForTimeout(200);
        assert.equal(await row.count(), 1, 'kept under the focus');
        await page.locator('h1').evaluate((title) => {
            title.tabIndex = -1;
            title.focus();
        });
        await row.waitFor({ state: 'detached' });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

// I. A line that wraps never begins or ends with "·".

test('separators never begin or end a wrapped line', async () => {
    let wrapped = 0;
    for (const viewport of [narrow, phone, tablet])
        for (const [pathname, now, fixture] of [
            [SESSION, BEFORE, 'viewer'],
            [SLOT, AFTER_WEEK_ONE, 'viewer'],
            [PAST_SESSION, BEFORE, 'split'],
            [DATED, LIVE, 'viewer'],
        ]) {
            const { context, page } = await open(pathname, viewport, { fixture, now });
            try {
                const lines = await page.$$eval('.course-hero .course-dot-list', (lists) =>
                    lists.map((list) => {
                        const edge = list.getBoundingClientRect().left;
                        const items = [...list.querySelectorAll(':scope > .course-dot-item')];
                        // Items of one line share its centre (align-items: center), not their
                        // top: a Join link is taller than the text beside it.
                        const boxes = items.map((item) => {
                            const box = item.getBoundingClientRect();
                            const space = parseFloat(getComputedStyle(item).fontSize) * 1.25;
                            return {
                                top: Math.round(box.top + box.height / 2),
                                left: box.left,
                                space,
                            };
                        });
                        const tops = new Set(boxes.map((box) => box.top));
                        // The first item of each line: its dot lies wholly outside the clip.
                        const starts = [...tops].map((top) =>
                            boxes
                                .filter((box) => box.top === top)
                                .reduce((first, box) => (box.left < first.left ? box : first)),
                        );
                        return {
                            lines: tops.size,
                            clip: getComputedStyle(list).clipPath,
                            hidden: starts.every((box) => box.left + box.space <= edge + 0.5),
                        };
                    }),
                );
                for (const line of lines) {
                    assert.match(line.clip, /^inset\(/);
                    assert.equal(line.hidden, true, `${viewport.width} ${pathname}`);
                    if (line.lines > 1) wrapped += 1;
                }
            } finally {
                await context.close();
            }
        }
    assert.ok(wrapped > 0, 'some line wraps at these widths');
});

// J. Each title carries its own language.

test("a session's own language is on its title, its time slots' and the row's", async () => {
    const { context, page, errors } = await open(SESSION, laptop, { fixture: 'german' });
    try {
        assert.equal(await page.locator('h1').getAttribute('lang'), 'de');
        const items = page.locator('.course-hero .course-next-session-times .course-dot-item');
        for (const name of ['Main session', 'Japan-friendly discussion'])
            assert.equal(
                await items.filter({ hasText: name }).getAttribute('lang'),
                'de',
                `${name} is marked German`,
            );
        // The course's own name stays in the course's language.
        assert.equal(await page.locator('.course-hero-course-link').getAttribute('lang'), null);
        const row = await showRow(page);
        assert.equal(await row.locator('.course-sticky-title').getAttribute('lang'), 'de');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
