import assert from 'node:assert/strict';
import path from 'node:path';
import { before, after, test } from 'node:test';
import { chromium } from 'playwright';
import { at, LONG_TITLE, MAIN, startBannerFixture } from './helpers/course-banner-fixture.mjs';

// The course banner in its session-first form (lessons plan 6.2, P1b step 1), on the release
// build with invented data: the unit's title leads on its page, the banner keeps one height on
// every tab, and one row takes its place after scrolling.
const sizes = [
    { width: 1920, height: 1080 },
    { width: 1440, height: 900 },
    { width: 768, height: 1024 },
    { width: 375, height: 812 },
];
const laptop = sizes[1];
const phone = sizes[3];
const dist = path.resolve(import.meta.dirname, '../dist');
const SESSION = '/network/courses/1/content/week-1-opening/?lang=en';
const SLOT = '/network/courses/1/content/japan-friendly/?lang=en';
const PAST_SESSION = '/network/courses/1/content/opening-circle/?lang=en';
const DATED = '/network/courses/1/content/week-2-practice/?lang=en';
const ABOUT = '/network/courses/1/?lang=en';
let browser;
const fixtures = {};

before(async () => {
    fixtures.immersive = await startBannerFixture(dist, { layout: 'immersive' });
    fixtures.split = await startBannerFixture(dist, { layout: 'split' });
    fixtures.long = await startBannerFixture(dist, { layout: 'immersive', longTitle: true });
    fixtures.longCourse = await startBannerFixture(dist, {
        layout: 'split',
        courseTitle: LONG_TITLE,
    });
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
    { fixture = 'immersive', reducedMotion, now = at(MAIN, -3 * 24 * 60) } = {},
) {
    const context = await browser.newContext({
        viewport,
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'Europe/Berlin',
        ...(reducedMotion ? { reducedMotion } : {}),
    });
    await context.clock.install({ time: now });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${fixtures[fixture].origin}${pathname}`);
    await page.locator('.course-hero h1').waitFor();
    // The pointer starts over the app's sidebar, which opens over the page while hovered.
    await page.mouse.move(viewport.width - 5, viewport.height - 5);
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

/** Links and buttons named "Join…" drawn as a filled button, visible anywhere on the page. */
const filledJoins = (page) =>
    page.$$eval(
        'a, button',
        (elements) =>
            elements.filter((element) => {
                const name = element.getAttribute('aria-label') || element.textContent || '';
                const box = element.getBoundingClientRect();
                const background = getComputedStyle(element).backgroundColor;
                return (
                    /^\s*Join\b/.test(name) &&
                    box.width > 0 &&
                    box.height > 0 &&
                    background !== 'transparent' &&
                    background !== 'rgba(0, 0, 0, 0)'
                );
            }).length,
    );

async function assertInView(locator, viewport, label) {
    const box = await locator.boundingBox();
    assert.ok(box, `${label} is rendered`);
    assert.ok(box.y >= 0 && box.y + box.height <= viewport.height, `${label} is in view`);
    assert.ok(box.x >= 0 && box.x + box.width <= viewport.width, `${label} fits the width`);
}

const heroBox = (page) =>
    page.locator('.course-hero').evaluate((hero) => {
        const box = hero.getBoundingClientRect();
        return { height: box.height, bottom: box.bottom + window.scrollY };
    });

for (const viewport of sizes) {
    test(`a session's page leads with the session at ${viewport.width}x${viewport.height}`, async () => {
        const { context, page, errors } = await open(SESSION, viewport);
        try {
            const headings = page.locator('h1');
            assert.equal(await headings.count(), 1);
            assert.equal(await text(headings), 'Week 1: Opening');
            // Said once: the column no longer repeats the title as a heading.
            assert.equal(
                await page.getByRole('heading', { name: 'Week 1: Opening', exact: true }).count(),
                1,
            );
            const context_ = page.locator('.course-hero-context');
            assert.equal(await dotted(context_), 'Fixture course 1 · Session 2 of 4');
            const about = context_.getByRole('link', { name: 'Fixture course 1', exact: true });
            assert.equal(
                new URL(await about.getAttribute('href'), page.url()).pathname,
                '/network/courses/1/',
            );
            // Held at two times: both listed under the title, numbered and alike, each with
            // the same quiet Join, and no filled Join on the page.
            const times = page.locator(
                '.course-hero .course-next-session-times > li .course-next-session-time-row',
            );
            assert.equal(await times.count(), 2);
            assert.equal(await dotted(times.nth(0)), 'Sat 20 Jan, 17:00 CET · Main session · Join');
            assert.equal(
                await dotted(times.nth(1)),
                'Sun 21 Jan, 09:00 CET · Japan-friendly discussion · Join',
            );
            assert.equal(await page.locator('.course-hero .course-next-session-when').count(), 0);
            for (const name of ['Main session', 'Japan-friendly discussion']) {
                const join = page
                    .locator('.course-hero')
                    .getByRole('link', { name: `Join: ${name}`, exact: true });
                assert.equal(await join.getAttribute('class'), 'course-join-link');
                await assertInView(join, viewport, `${name}: Join`);
            }
            assert.equal(await page.evaluate(() => window.scrollY), 0);
            assert.equal(await filledJoins(page), 0);
            assert.equal(await page.locator('.course-hero-caption').count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}

test("while a session's slot is live its page says so, with the slot's name and Join", async () => {
    const { context, page, errors } = await open(SESSION, laptop, { now: at(MAIN, -5) });
    try {
        // The live time says so in its row; the list keeps its one kind of Join.
        assert.equal(
            await dotted(
                page.locator(
                    '.course-hero .course-next-session-times > li:first-child .course-next-session-time-row',
                ),
            ),
            'Live now · Sat 20 Jan, 17:00 CET · Main session · Join',
        );
        const join = page
            .locator('.course-hero')
            .getByRole('link', { name: 'Join: Main session', exact: true });
        assert.equal(await join.getAttribute('class'), 'course-join-link');
        assert.equal(await filledJoins(page), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

for (const fixture of ['immersive', 'split'])
    for (const viewport of [laptop, phone])
        test(`a time slot's page names its session, then the slot and its time (${fixture}, ${viewport.width}px)`, async () => {
            const { context, page, errors } = await open(SLOT, viewport, { fixture });
            try {
                assert.equal(await text(page.locator('h1')), 'Week 1: Opening');
                assert.equal(
                    await dotted(page.locator('.course-hero-context')),
                    'Fixture course 1 · Session 2 of 4',
                );
                assert.equal(
                    await dotted(page.locator('.course-hero .course-next-session-when')),
                    'Japan-friendly discussion · Sun 21 Jan, 09:00 CET',
                );
                const own = page.locator('.course-hero').getByRole('link', {
                    name: 'Join: Japan-friendly discussion',
                    exact: true,
                });
                // Quiet on the slot's own page; its row under the tabs has it again (9 December).
                assert.equal(await own.getAttribute('class'), 'course-join-quiet');
                await assertInView(own, viewport, "the slot's Join");
                // The course meets sooner at the other time: said quietly, Join a text link.
                const quiet = page.locator('.course-unit-next');
                assert.equal(await dotted(quiet), 'Next: Sat 20 Jan, 17:00 CET · Join');
                assert.equal(
                    await quiet
                        .getByRole('link', { name: 'Join: Main session', exact: true })
                        .getAttribute('class'),
                    'course-join-link',
                );
                // A session's own page has no filled Join (9 December).
                assert.equal(await filledJoins(page), 0);
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        });

for (const viewport of [laptop, phone])
    test(`a past session says when it was held and leads to its recording at ${viewport.width}px`, async () => {
        const { context, page, errors } = await open(PAST_SESSION, viewport, {
            reducedMotion: 'reduce',
        });
        try {
            assert.equal(await text(page.locator('h1')), 'Opening circle');
            assert.equal(
                await dotted(page.locator('.course-hero-context')),
                'Fixture course 1 · Session 1 of 4',
            );
            assert.equal(
                await dotted(page.locator('.course-unit-held')),
                'Held on 13 January 2035',
            );
            assert.equal(await page.locator('.course-hero .course-next-session').count(), 0);
            const quiet = page.locator('.course-unit-next');
            assert.equal(await dotted(quiet), 'Next: Sat 20 Jan, 17:00 CET · Join');
            assert.equal(await filledJoins(page), 0);
            // The recording is the page's one filled button.
            const watch = page.getByRole('button', { name: 'Watch the recording', exact: true });
            await assertInView(watch, viewport, 'Watch the recording');
            assert.equal(await page.locator('.course-watch-button').count(), 1);
            await watch.click();
            await page.waitForFunction(() => document.activeElement?.id === 'recording');
            const recording = await page.locator('#recording').boundingBox();
            assert.ok(
                recording.y >= 0 && recording.y < viewport.height / 2,
                `the recording is brought into view (${recording.y})`,
            );
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

for (const fixture of ['immersive', 'split'])
    for (const viewport of [laptop, sizes[2], phone])
        test(`every tab keeps About's banner (${fixture}, ${viewport.width}px)`, async () => {
            const { context, page } = await open(ABOUT, viewport, { fixture });
            try {
                await page.locator('.course-hero-media img').waitFor();
                const measure = () =>
                    page.locator('.course-hero').evaluate((hero) => ({
                        height: Math.round(hero.getBoundingClientRect().height),
                        floor: getComputedStyle(hero).minHeight,
                        padding: (({ paddingTop, paddingBottom }) =>
                            `${paddingTop} ${paddingBottom}`)(
                            getComputedStyle(hero.querySelector('.course-hero-content')),
                        ),
                        media: Math.round(
                            hero.querySelector('.course-hero-media').getBoundingClientRect().height,
                        ),
                    }));
                const about = await measure();
                // The least heights of courseView.css: from 1024 px 23.5rem + 5vw, at most 29.5rem.
                const floor = `${
                    viewport.width >= 1024
                        ? Math.min(376 + viewport.width / 20, 472)
                        : viewport.width >= 768
                          ? 384
                          : fixture === 'split'
                            ? 608
                            : 448
                }px`;
                assert.equal(about.floor, floor);
                assert.equal(await page.locator('.course-hero--short').count(), 0);
                for (const pathname of [DATED, '/network/courses/1/resources/?lang=en']) {
                    await page.goto(`${fixtures[fixture].origin}${pathname}`);
                    await page.locator('.course-hero--short').waitFor();
                    const tab = await measure();
                    assert.equal(tab.floor, floor, pathname);
                    assert.equal(tab.padding, about.padding, pathname);
                    // The banner holds either page's text, so the tabs do not move.
                    assert.equal(tab.height, about.height, `${pathname} against About`);
                    // On a phone the split layout stacks its image, at least 10rem, under the
                    // text, and the image takes what the text leaves.
                    if (fixture === 'split' && viewport.width < 768) {
                        assert.ok(tab.media >= 160, `${pathname}: ${tab.media}`);
                        assert.ok(about.media >= 160, `About: ${about.media}`);
                    }
                }
            } finally {
                await context.close();
            }
        });

test('a course name that wraps above the title keeps every line whole', async () => {
    // Seen on dev, 9 December: the dot list pulls each item into the gap for its dot, and a
    // wrapped item's second line started inside the clipped strip ("ification").
    for (const viewport of [laptop, sizes[2], phone]) {
        const { context, page, errors } = await open(SESSION, viewport, { fixture: 'longCourse' });
        try {
            const lines = await page.evaluate(() => {
                const list = document.querySelector('.course-hero-context');
                const left = list.getBoundingClientRect().left;
                const link = list.querySelector('.course-hero-course-link');
                const range = document.createRange();
                range.selectNodeContents(link);
                return { left, starts: [...range.getClientRects()].map((rect) => rect.left) };
            });
            assert.ok(lines.starts.length > 1, `the course name wraps (${lines.starts.length})`);
            for (const start of lines.starts)
                assert.ok(
                    start >= lines.left - 0.5,
                    `a line starts at ${start}, the list at ${lines.left}`,
                );
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
});

test('a long session title is clamped to three lines from 768 px, and the banner grows for it', async () => {
    for (const viewport of [laptop, sizes[2], phone]) {
        const { context, page, errors } = await open(SESSION, viewport, { fixture: 'long' });
        try {
            const title = page.locator('h1');
            assert.equal(await title.textContent(), LONG_TITLE);
            const lines = await title.evaluate((element) => {
                const lineHeight = parseFloat(getComputedStyle(element).lineHeight);
                return {
                    shown: element.clientHeight / lineHeight,
                    clamped: element.scrollHeight > element.clientHeight + 1,
                };
            });
            if (viewport.width >= 768) {
                assert.ok(lines.shown <= 3.05, `at most three lines (${lines.shown})`);
                assert.equal(lines.clamped, true);
                // The whole title, where it is cut.
                await page.waitForFunction(
                    (whole) => document.querySelector('h1')?.title === whole,
                    LONG_TITLE,
                );
            } else {
                // On a phone nothing is cut: the banner grows.
                assert.ok(lines.shown > 3, `all of it (${lines.shown} lines)`);
                assert.equal(lines.clamped, false);
                assert.equal(await title.getAttribute('title'), null);
            }
            const hero = await heroBox(page);
            assert.ok(hero.height >= (viewport.width >= 1024 ? 320 : 256));
            await assertInView(
                page
                    .locator('.course-hero')
                    .getByRole('link', { name: 'Join: Main session', exact: true }),
                viewport,
                'Join under a long title',
            );
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
});

for (const viewport of [laptop, phone])
    test(`one row takes the banner's place after scrolling, under the site's header, at ${viewport.width}px`, async () => {
        const { context, page, errors } = await open(DATED, viewport);
        try {
            // The theme's sticky header, as on the site: the row sits under it.
            await page.evaluate(() => {
                const header = document.createElement('header');
                header.id = 'masthead';
                header.style.cssText =
                    'position:sticky;top:0;height:80px;z-index:100;background:#ddd';
                document.body.prepend(header);
            });
            const row = page.locator('.course-sticky-row');
            assert.equal(await row.count(), 0, 'no row while the banner is in view');
            const hero = await heroBox(page);
            await page.evaluate((y) => window.scrollTo(0, y), hero.bottom - 80 - 40);
            await page.waitForTimeout(100);
            assert.equal(await row.count(), 0, 'no row while part of the banner shows');
            await page.evaluate((y) => window.scrollTo(0, y), hero.bottom - 80 + 40);
            await row.waitFor();
            // Its entrance moves it a few pixels; measure where it settles.
            await row.evaluate((element) =>
                Promise.all(element.getAnimations().map((animation) => animation.finished)),
            );
            const placement = await page.evaluate(() => {
                const box = document.querySelector('.course-sticky-row').getBoundingClientRect();
                const shell = document
                    .querySelector('.iarf-course-view-shell')
                    .getBoundingClientRect();
                const header = document.querySelector('#masthead').getBoundingClientRect();
                const middle = document.elementFromPoint(
                    header.left + header.width / 2,
                    header.bottom - 10,
                );
                return {
                    top: box.top,
                    height: box.height,
                    left: box.left - shell.left,
                    width: box.width - shell.width,
                    headerBottom: header.bottom,
                    headerShows: middle?.id === 'masthead',
                    scrollWidth: document.documentElement.scrollWidth,
                };
            });
            assert.equal(placement.top, placement.headerBottom);
            assert.equal(placement.headerShows, true, "the row does not cover the site's header");
            assert.ok(
                placement.height <= (viewport.width < 768 ? 48 : 56),
                `${placement.height}px high`,
            );
            assert.equal(placement.left, 0, 'over the course column only');
            assert.equal(placement.width, 0, 'over the course column only');
            assert.ok(placement.scrollWidth <= viewport.width);
            assert.equal(
                await row.getByRole('link', { name: 'Back to E-Learning Platform' }).count(),
                1,
            );
            assert.equal(await text(row.locator('.course-sticky-title')), 'Week 2: Practice');
            // The page's own meeting in the quiet form: Join a text link.
            const join = row.getByRole('link', { name: 'Join: Week 2: Practice', exact: true });
            assert.equal(await join.getAttribute('class'), 'course-join-link');
            await assertInView(join, viewport, "the row's Join");
            assert.equal(
                await row.evaluate((element) => getComputedStyle(element).animationName),
                'course-sticky-in',
            );
            await page.evaluate(() => window.scrollTo(0, 0));
            await row.waitFor({ state: 'detached' });
            // About: the course's title and next meeting.
            await page.getByRole('link', { name: 'About', exact: true }).first().click();
            await page.locator('.course-overview').waitFor();
            const about = await heroBox(page);
            await page.evaluate((y) => window.scrollTo(0, y), about.bottom);
            await row.waitFor();
            assert.equal(await text(row.locator('.course-sticky-title')), 'Fixture course 1');
            assert.match(await text(row), /Next: Sat 20 Jan, 17:00 CET Join$|20 Jan, 17:00 Join$/);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

test('the row appears without motion when reduced motion is asked for', async () => {
    const { context, page } = await open(DATED, laptop, { reducedMotion: 'reduce' });
    try {
        const hero = await heroBox(page);
        await page.evaluate((y) => window.scrollTo(0, y), hero.bottom + 40);
        const row = page.locator('.course-sticky-row');
        await row.waitFor();
        assert.equal(
            await row.evaluate((element) => getComputedStyle(element).animationName),
            'none',
        );
    } finally {
        await context.close();
    }
});

test('on a phone the row above the banner is one row', async () => {
    for (const viewport of [phone, { width: 320, height: 640 }]) {
        const { context, page } = await open(SESSION, viewport);
        try {
            const toolbar = page.locator('.course-page-toolbar');
            const rows = await toolbar.evaluate((element) => {
                const items = [
                    element.querySelector('.course-back-link'),
                    element.querySelector('.course-timezone-input'),
                    ...element.querySelectorAll('.course-page-utilities > *'),
                ].map((item) => item.getBoundingClientRect());
                return {
                    height: element.getBoundingClientRect().height,
                    middles: items.map((box) => Math.round(box.top + box.height / 2)),
                    targets: items.map((box) => Math.round(Math.min(box.width, box.height))),
                    right: Math.max(...items.map((box) => box.right)),
                };
            });
            assert.ok(rows.height <= 60, `one row (${rows.height}px)`);
            assert.ok(
                Math.max(...rows.middles) - Math.min(...rows.middles) <= 2,
                JSON.stringify(rows.middles),
            );
            assert.ok(
                rows.targets.every((size) => size >= 44),
                JSON.stringify(rows.targets),
            );
            assert.ok(rows.right <= viewport.width);
            // The zone keeps its name for assistive technology.
            assert.equal(
                await page
                    .getByRole('combobox', { name: 'Times converted to your timezone:' })
                    .count(),
                1,
            );
        } finally {
            await context.close();
        }
    }
});

test('nothing scrolls sideways at 320 px', async () => {
    const viewport = { width: 320, height: 640 };
    for (const fixture of ['immersive', 'split'])
        for (const pathname of [ABOUT, SESSION, SLOT, PAST_SESSION]) {
            const { context, page, errors } = await open(pathname, viewport, { fixture });
            try {
                const widths = await page.evaluate(() => ({
                    page: document.documentElement.scrollWidth,
                    view: document.documentElement.clientWidth,
                }));
                assert.ok(widths.page <= widths.view, `${fixture} ${pathname}: ${widths.page}`);
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        }
});

test('"Leave this course" is a quiet text link beside "Registered"', async () => {
    const { context, page } = await open(SESSION, laptop);
    try {
        const meta = page.locator('.course-hero-meta');
        const leave = meta.getByRole('button', { name: 'Leave Fixture course 1', exact: true });
        assert.equal(await text(leave), 'Leave this course');
        const look = () =>
            leave.evaluate((element) => {
                const style = getComputedStyle(element);
                return {
                    border: style.borderTopWidth,
                    background: style.backgroundColor,
                    underline: style.textDecorationLine,
                    thickness: style.textDecorationThickness,
                    height: element.getBoundingClientRect().height,
                    icons: element.querySelectorAll('svg, .iarf-icon').length,
                };
            });
        const quiet = await look();
        assert.equal(quiet.border, '0px');
        assert.equal(quiet.background, 'rgba(0, 0, 0, 0)');
        // A thin underline at rest, like the text Join; thicker on hover.
        assert.equal(quiet.underline, 'underline');
        assert.equal(quiet.thickness, '1px');
        assert.equal(quiet.icons, 0);
        assert.ok(quiet.height >= 44);
        assert.match(await text(meta), /^Registered Leave this course/);
        await leave.hover();
        assert.equal((await look()).thickness, '2px');
        // The confirmation is as it was.
        await leave.click();
        await page.locator('dialog.course-leave-dialog[open]').waitFor();
    } finally {
        await context.close();
    }
});
