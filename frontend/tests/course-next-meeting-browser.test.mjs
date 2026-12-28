import assert from 'node:assert/strict';
import path from 'node:path';
import { before, after, test } from 'node:test';
import { chromium } from 'playwright';
import { course, startCourseFixture } from './helpers/course-timezone-fixture.mjs';

// The next live meeting on the course page and in the catalogue (lessons plan, P1a), on the
// release build with synthetic data. A session held at two named times comes first, then a
// dated session, then one with no date yet. Meeting links point at the fixture server, so
// the join address's forward can be followed.
const MAIN = '2035-01-20T16:00:00Z'; // Sat 20 Jan, 17:00 CET
const JAPAN = '2035-01-21T08:00:00Z'; // Sun 21 Jan, 09:00 CET
const REPEAT = '2035-01-22T18:00:00Z'; // Mon 22 Jan, 19:00 CET, only in the three-times course
const WEEK_TWO = '2035-01-27T16:00:00Z';
const at = (iso, minutes) => new Date(Date.parse(iso) + minutes * 60_000);
const sizes = [
    { width: 1920, height: 1080 },
    { width: 1440, height: 900 },
    { width: 768, height: 1024 },
    { width: 375, height: 812 },
];
const dist = path.resolve(import.meta.dirname, '../dist');
let browser;
const fixtures = {};

const unit = (id, slug, title, start, minutes, link = '', occurrences = []) => ({
    id,
    slug,
    title,
    type: 'live',
    sort_order: id,
    start_date: start,
    duration_minutes: minutes,
    description: '<p>Synthetic session.</p>',
    attachments: [],
    media_tracks: [],
    occurrences,
    zoom_join_url: link,
});

function scenario({ viewer, threeTimes = false }) {
    const state = { origin: '' };
    const link = (name) => `${state.origin}/meeting-fixture/${name}`;
    // The server withholds links from anyone who may not view the content. This read keeps
    // them for the non-viewer too, so the test shows the page never renders one either.
    const read = () => ({
        ...course,
        is_enrolled: viewer,
        capabilities: { ...course.capabilities, can_view_content: viewer, can_enroll: !viewer },
        syllabus: [
            unit(10, 'week-1-opening', 'Week 1: Opening', MAIN, 90, '', [
                unit(11, 'main-session', 'Main session', MAIN, 90, link('main')),
                unit(12, 'japan-friendly', 'Japan-friendly discussion', JAPAN, 60, link('japan')),
                ...(threeTimes
                    ? [unit(13, 'evening-repeat', 'Evening repeat', REPEAT, 60, link('repeat'))]
                    : []),
            ]),
            unit(20, 'week-2-practice', 'Week 2: Practice', WEEK_TWO, 60, link('week-two')),
            unit(30, 'week-3-to-follow', 'Week 3: To follow', null, 60),
        ],
    });
    // The catalogue's list read (scope=all): dates and titles, never a syllabus or a link.
    // upcoming_occurrences keeps a slot until it ends; upcoming_sessions starts after the read.
    const slot = (session_id, occurrence_id, title, start_time, duration_minutes) => ({
        session_id,
        occurrence_id,
        title,
        start_time,
        duration_minutes,
    });
    const listed = () => {
        const { syllabus: _syllabus, ...rest } = read();
        return {
            ...rest,
            upcoming_sessions: [
                slot(10, 11, 'Week 1: Opening', MAIN, 90),
                slot(20, 0, 'Week 2: Practice', WEEK_TWO, 60),
            ],
            upcoming_occurrences: [
                { ...slot(10, 11, 'Main session', MAIN, 90), session_title: 'Week 1: Opening' },
                {
                    ...slot(10, 12, 'Japan-friendly discussion', JAPAN, 60),
                    session_title: 'Week 1: Opening',
                },
                {
                    ...slot(20, 0, 'Week 2: Practice', WEEK_TWO, 60),
                    session_title: 'Week 2: Practice',
                },
            ],
        };
    };
    return { state, read, listed };
}

async function start(name, { viewer, signedIn, threeTimes = false }) {
    const { state, read, listed } = scenario({ viewer, threeTimes });
    const send = (response, type, body) => {
        response.setHeader('Content-Type', type);
        response.end(body);
        return true;
    };
    const fixture = await startCourseFixture(dist, read(), {
        settings: signedIn ? {} : { user_id: 0, user_slug: '', user_name: '' },
        handleRequest: (request, response, url) => {
            if (url.pathname.startsWith('/meeting-fixture/') || url.pathname === '/wp-login.php')
                return send(response, 'text/html', '<!doctype html><title>Outside</title>');
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/1')
                return send(response, 'application/json', JSON.stringify(read()));
            if (url.pathname === '/wp-json/iarf-lms/v1/courses')
                return send(response, 'application/json', JSON.stringify([listed()]));
            return false;
        },
    });
    state.origin = fixture.origin;
    fixtures[name] = fixture;
}

before(async () => {
    await start('viewer', { viewer: true, signedIn: true });
    await start('threeTimes', { viewer: true, signedIn: true, threeTimes: true });
    await start('member', { viewer: false, signedIn: true });
    await start('visitor', { viewer: false, signedIn: false });
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    for (const fixture of Object.values(fixtures)) {
        await fixture.close();
        assert.deepEqual(fixture.violations, []);
    }
});

async function open(name, now, pathname, viewport = sizes[1]) {
    const context = await browser.newContext({
        viewport,
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'Europe/Berlin',
    });
    await context.clock.install({ time: now });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${fixtures[name].origin}${pathname}`);
    return { context, page, errors };
}

const meetingHrefs = (page) =>
    page.$$eval('a[href]', (links) =>
        links.map((link) => link.getAttribute('href')).filter((href) => href.includes('/meeting-')),
    );

/**
 * A line as it reads on screen: items separated by "·", which CSS draws between them
 * (`course-dot-list`), or the element's text where it has no such items.
 */
const readLine = (page, selector) =>
    page.locator(selector).evaluate((element) => {
        const items = [...element.querySelectorAll(':scope > .course-dot-item')];
        const read = (node) => node.innerText.replace(/\s+/g, ' ').trim();
        return items.length ? items.map(read).join(' · ') : read(element);
    });

/** Waits until a line reads as expected (the route may still be changing), then returns it. */
async function settledLine(page, selector, expected) {
    try {
        await page.waitForFunction(
            ([sel, want]) => {
                const element = document.querySelector(sel);
                if (!element) return false;
                const items = [...element.querySelectorAll(':scope > .course-dot-item')];
                const read = (node) => node.innerText.replace(/\s+/g, ' ').trim();
                return (items.length ? items.map(read).join(' · ') : read(element)) === want;
            },
            [selector, expected],
            { timeout: 5000 },
        );
    } catch {
        // Fall through: the assertion reports what the line says.
    }
    return readLine(page, selector);
}

async function assertInView(locator, viewport, label) {
    const box = await locator.boundingBox();
    assert.ok(box, `${label} is rendered`);
    assert.ok(box.y >= 0 && box.y + box.height <= viewport.height, `${label} is in view`);
    assert.ok(box.x >= 0 && box.x + box.width <= viewport.width, `${label} fits the width`);
}

for (const viewport of sizes) {
    test(`a viewer can join the next meeting from every tab without scrolling at ${viewport.width}x${viewport.height}`, async () => {
        const { context, page, errors } = await open(
            'viewer',
            at(MAIN, -3 * 24 * 60),
            '/network/courses/1/?lang=en',
            viewport,
        );
        try {
            // A session's page leads with its own times (lessons plan 6.2, P1b). The next
            // session is held at two times, so the header names it and lists both; its own
            // page lists them under its title; another session's page says the course's next
            // meeting on a quiet line under its own.
            const firstTime =
                '.course-next-session-times > li:first-child .course-next-session-time-row';
            for (const [pathname, lineSelector, lineText, when] of [
                [
                    '/network/courses/1/?lang=en',
                    '.course-next-session',
                    '.course-next-session .course-next-session-when',
                    'Next session: Week 1: Opening',
                ],
                [
                    '/network/courses/1/content/?lang=en',
                    '.course-next-session',
                    firstTime,
                    'Sat 20 Jan, 17:00 CET · Main session · Join',
                ],
                [
                    '/network/courses/1/content/week-2-practice/?lang=en',
                    '.course-unit-next',
                    '.course-unit-next',
                    'Next: Sat 20 Jan, 17:00 CET · Join',
                ],
            ]) {
                if (!page.url().endsWith(pathname))
                    await page.goto(fixtures.viewer.origin + pathname);
                // Course Content opens the next session's page.
                if (pathname.endsWith('/content/?lang=en'))
                    await page.waitForURL(/\/content\/week-1-opening\//);
                const line = page.locator(lineSelector);
                await line.waitFor();
                assert.equal(await settledLine(page, lineText, when), when, pathname);
                const join = line.getByRole('link', { name: 'Join: Main session', exact: true });
                assert.equal(
                    await join.getAttribute('href'),
                    `${fixtures.viewer.origin}/meeting-fixture/main`,
                );
                assert.equal(await join.getAttribute('target'), '_blank');
                assert.equal(
                    await page.evaluate(() => window.scrollY),
                    0,
                    `${pathname} opens at the top`,
                );
                await assertInView(join, viewport, `Join on ${pathname}`);
            }
            // Week 2's page: its own time with a quiet Join, which its row under the tabs repeats
            // with the passcode; a session's page has no filled Join (9 December).
            assert.equal(
                await page.locator('.course-hero .course-join-quiet').getAttribute('aria-label'),
                'Join: Week 2: Practice',
            );
            assert.equal(await page.locator('.course-join-button').count(), 0);
            assert.equal(
                await page
                    .getByRole('region', { name: 'Meeting', exact: true })
                    .getByRole('link', { name: 'Join: Week 2: Practice', exact: true })
                    .count(),
                1,
            );

            await page.goto(`${fixtures.viewer.origin}/network/courses/1/?lang=en`);
            await page.locator('.course-next-session').waitFor();

            // The session's two times are a numbered list, alike: the time, the slot's name and
            // the same quiet Join, so neither looks like the main one; no button to open it, no
            // panel, and no filled Join in the view.
            const times = page.locator('.course-next-session-times > li');
            assert.equal(await times.count(), 2);
            // Numbered by the list's markers, and on a phone by a counter that puts the numbers
            // in line with the title.
            assert.deepEqual(
                await page.locator('.course-next-session-times').evaluate((list) => {
                    const numbers = [...list.children].map((item) =>
                        getComputedStyle(list).listStyleType === 'decimal'
                            ? 'marker'
                            : getComputedStyle(item, '::before').content,
                    );
                    const edge = (element) => Math.round(element.getBoundingClientRect().left);
                    return [
                        list.tagName,
                        numbers,
                        innerWidth < 768
                            ? edge(list.firstElementChild) ===
                              edge(document.querySelector('.course-hero-title'))
                            : edge(list.firstElementChild) >
                              edge(document.querySelector('.course-hero-title')),
                    ];
                }),
                [
                    'OL',
                    viewport.width < 768
                        ? ['counter(course-time) "."', 'counter(course-time) "."']
                        : ['marker', 'marker'],
                    true,
                ],
            );
            assert.equal(
                await readLine(page, firstTime),
                'Sat 20 Jan, 17:00 CET · Main session · Join',
            );
            assert.equal(
                await readLine(
                    page,
                    '.course-next-session-times > li:nth-child(2) .course-next-session-time-row',
                ),
                'Sun 21 Jan, 09:00 CET · Japan-friendly discussion · Join',
            );
            const typography = (index) =>
                times.nth(index).evaluate((item) => {
                    const style = getComputedStyle(item);
                    return [style.fontSize, style.fontWeight, style.lineHeight, style.color];
                });
            assert.deepEqual(await typography(1), await typography(0), 'the times look alike');
            for (const [index, name, meeting] of [
                [0, 'Main session', 'main'],
                [1, 'Japan-friendly discussion', 'japan'],
            ]) {
                const quietJoin = times
                    .nth(index)
                    .getByRole('link', { name: `Join: ${name}`, exact: true });
                assert.equal(await quietJoin.getAttribute('class'), 'course-join-link');
                assert.equal(
                    await quietJoin.getAttribute('href'),
                    `${fixtures.viewer.origin}/meeting-fixture/${meeting}`,
                );
                await assertInView(quietJoin, viewport, `${name} and its Join`);
            }
            assert.equal(await page.getByRole('button', { name: /more time/ }).count(), 0);
            assert.equal(await page.locator('.course-join-button').count(), 0);

            // About: the header's line is the one place that says what is next. No card
            // repeats it above the description.
            await page.goto(`${fixtures.viewer.origin}/network/courses/1/?lang=en`);
            await page.locator('.course-overview').waitFor();
            await page.locator('.course-next-session').waitFor();
            assert.equal(await page.locator('.course-next-card').count(), 0);
            assert.equal(await page.getByRole('region', { name: 'Next session' }).count(), 0);
            assert.equal(await page.locator('.course-join-button').count(), 0);
            assert.deepEqual(new Set(await meetingHrefs(page)).size, 2);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

    test(`someone who may not view the content sees the time and no link at ${viewport.width}x${viewport.height}`, async () => {
        for (const [name, action] of [
            ['member', 'Enrol now'],
            ['visitor', 'Log In'],
        ]) {
            const { context, page, errors } = await open(
                name,
                at(MAIN, -5),
                '/network/courses/1/?lang=en',
                viewport,
            );
            try {
                const line = page.locator('.course-next-session');
                await line.waitFor();
                // Live from ten minutes before: the time stays, Join does not appear.
                assert.match(await line.innerText(), /Live now/);
                assert.match(await line.innerText(), /Sat 20 Jan, 17:00 CET/);
                assert.match(await line.innerText(), /Japan-friendly discussion/);
                // The way in is the box under the header, as before the header gained its line.
                const overview = page.locator('.course-overview');
                await overview.waitFor();
                assert.equal(await page.locator('.course-next-card').count(), 0);
                assert.equal(await overview.getByText(action, { exact: true }).count(), 1, name);
                assert.deepEqual(await meetingHrefs(page), [], `${name} is shown no meeting link`);
                assert.equal(await page.getByRole('link', { name: /^Join\b/ }).count(), 0);
                assert.equal(await page.getByRole('button', { name: /^Join\b/ }).count(), 0);
                if (name === 'visitor') {
                    const signIn = new URL(
                        await overview.getByRole('link', { name: action }).getAttribute('href'),
                    );
                    assert.equal(
                        signIn.searchParams.get('redirect_to'),
                        `${fixtures.visitor.origin}/network/courses/1/?lang=en`,
                    );
                }
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        }
    });
}

test('the header turns to Live now ten minutes before the start and drops the line when nothing is ahead', async () => {
    let { context, page } = await open('viewer', at(MAIN, -11), '/network/courses/1/?lang=en');
    try {
        const line = page.locator('.course-next-session');
        await line.waitFor();
        assert.match(await line.innerText(), /^Next session: Week 1: Opening\n/);
        await context.clock.fastForward('02:00');
        await page.getByText('Live now', { exact: true }).first().waitFor();
        // The live time says so in its own row; its Join stays the quiet one.
        const first = line.locator('.course-next-session-times > li').first();
        assert.equal(await first.getByText('Live now', { exact: true }).count(), 1);
        assert.equal(await line.getByRole('link', { name: 'Join: Main session' }).count(), 1);
        assert.equal(await line.locator('.course-join-button').count(), 0);
        assert.equal(await page.locator('.course-next-card').count(), 0);
    } finally {
        await context.close();
    }
    ({ context, page } = await open('viewer', at(WEEK_TWO, 61), '/network/courses/1/?lang=en'));
    try {
        await page.getByRole('heading', { name: course.title, exact: true }).first().waitFor();
        await page.locator('.course-overview').waitFor();
        assert.equal(await page.locator('.course-next-session').count(), 0);
        assert.equal(await page.locator('.course-next-card').count(), 0);
    } finally {
        await context.close();
    }
});

test('a session held at three times lists two and keeps the third behind a text button', async () => {
    const { context, page, errors } = await open(
        'threeTimes',
        at(MAIN, -3 * 24 * 60),
        '/network/courses/1/?lang=en',
    );
    try {
        const times = page.locator('.course-next-session-times > li');
        const more = page.getByRole('button', { name: '+1 more time', exact: true });
        await more.waitFor();
        assert.equal(await more.getAttribute('aria-expanded'), 'false');
        assert.equal(await times.count(), 2, 'the first two times and the button');
        assert.match(await times.nth(1).innerText(), /Japan-friendly discussion/);
        const line = page.locator('.course-next-session');
        assert.equal(await line.getByText('Evening repeat', { exact: true }).count(), 0);
        // The pointer starts over the app's sidebar, which opens over the header while hovered.
        await page.mouse.move(1200, 700);
        await page
            .locator('#iarf-network-sidebar .sidebar-text')
            .first()
            .waitFor({ state: 'hidden' });
        await more.click();
        assert.equal(await more.getAttribute('aria-expanded'), 'true');
        assert.equal(await times.count(), 3);
        assert.equal(
            await readLine(
                page,
                '.course-next-session-times > li:nth-child(3) .course-next-session-time-row',
            ),
            'Mon 22 Jan, 19:00 CET · Evening repeat · Join',
        );
        assert.equal(
            await times
                .nth(2)
                .getByRole('link', { name: 'Join: Evening repeat', exact: true })
                .getAttribute('href'),
            `${fixtures.threeTimes.origin}/meeting-fixture/repeat`,
        );
        assert.equal(await page.locator('.course-next-session .course-join-button').count(), 0);
        await more.click();
        assert.equal(await times.count(), 2);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('signing in from a unit a visitor may not view returns to that unit', async () => {
    const unitPath = '/network/courses/1/content/week-2-practice/?lang=en';
    const { context, page, errors } = await open('visitor', at(MAIN, -5), unitPath);
    try {
        const signIn = page.locator('.course-tab-body').getByRole('link', { name: 'Sign in' });
        await signIn.waitFor();
        assert.equal(
            new URL(await signIn.getAttribute('href')).searchParams.get('redirect_to'),
            `${fixtures.visitor.origin}${unitPath}`,
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the join address forwards to the meeting, the session page, the course page or sign-in', async () => {
    const cases = [
        ['viewer', at(MAIN, -30), (url) => url.pathname === '/meeting-fixture/main'],
        ['viewer', at(MAIN, 30), (url) => url.pathname === '/meeting-fixture/main'],
        [
            'viewer',
            at(MAIN, -3 * 60),
            (url) => /\/courses\/1\/content\/week-1-opening\/?$/.test(url.pathname),
        ],
        ['member', at(MAIN, -5), (url) => /^\/network\/courses\/1\/?$/.test(url.pathname)],
        [
            'visitor',
            at(MAIN, -5),
            (url) =>
                url.pathname === '/wp-login.php' &&
                url.searchParams.get('redirect_to') ===
                    `${fixtures.visitor.origin}/network/courses/1/join/`,
        ],
    ];
    for (const [name, now, expected] of cases) {
        const { context, page } = await open(name, now, '/network/courses/1/join');
        try {
            await page.waitForURL((url) => expected(url), { timeout: 15_000 });
        } finally {
            await context.close();
        }
    }
});

test('the catalogue offers Join from thirty minutes before, to viewers, through the join address', async () => {
    for (const [name, now, joins] of [
        ['viewer', at(MAIN, -40), 0],
        ['viewer', at(MAIN, -20), 2],
        ['viewer', at(MAIN, 80), 2],
        ['member', at(MAIN, -20), 0],
    ]) {
        const { context, page, errors } = await open(name, now, '/network/courses');
        try {
            const ribbon = page.getByRole('region', { name: 'Coming up', exact: true });
            await ribbon.waitFor();
            await page
                .getByRole('link', { name: /View Course/ })
                .first()
                .waitFor();
            const links = page.getByRole('link', { name: /^Join\b/ });
            assert.equal(await links.count(), joins, `${name} at ${now.toISOString()}`);
            for (const href of await links.evaluateAll((all) =>
                all.map((link) => link.getAttribute('href')),
            ))
                assert.equal(href, '/network/courses/1/join/');
            assert.equal(await ribbon.getByText('Live now').count(), now >= at(MAIN, -10) ? 1 : 0);
            assert.deepEqual(await meetingHrefs(page), []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
});
