import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';

// The catalogue calendar on the real release build, with stubbed REST reads and
// a fixed clock. Set IARF_SCREENSHOT_DIR to keep screenshots of each layout.
const root = path.resolve(import.meta.dirname, '..');
const dist = process.env.IARF_BUILD_DIR || path.join(root, 'dist');
const screenshots = process.env.IARF_SCREENSHOT_DIR || '';
const packagePrefix = '/wp-content/plugins/iarf-network/frontend/dist/';
const NOW = '2026-12-03T09:00:00Z';

const slot = (session, occurrence, start, title, sessionTitle, minutes = 90) => ({
    session_id: session,
    occurrence_id: occurrence,
    title,
    session_title: sessionTitle,
    start_time: start,
    duration_minutes: minutes,
    permalink: `/network/courses/c${session}/content/${occurrence || session}/`,
});
const baseCourse = {
    description: '<p>Fixture description</p>',
    status: 'published',
    access_mode: 'public',
    source_language: 'en',
    available_languages: [],
    syllabus: [],
    organisers: [],
    contributors: [],
    capabilities: {},
    feature_flags: {},
    catalogue_group: 'current',
};
const fixtureCourses = () => [
    {
        ...baseCourse,
        id: 1,
        slug: 'peace-practice',
        title: 'Peace in Practice',
        type: 'live',
        timezone: 'Europe/Warsaw',
        upcoming_occurrences: [
            slot(10, 0, '2026-12-01T10:00:00Z', 'Finished', 'Finished'),
            slot(11, 111, '2026-12-10T10:00:00Z', 'Morning group', 'Listening circles'),
            slot(11, 112, '2026-12-10T15:00:00Z', 'Afternoon group', 'Listening circles'),
            slot(12, 0, '2027-01-14T18:00:00Z', 'Closing reflection', 'Closing reflection'),
        ],
    },
    {
        ...baseCourse,
        id: 2,
        slug: 'faith-climate',
        title: 'Faith and Climate',
        type: 'webinar',
        timezone: 'Europe/London',
        upcoming_occurrences: [
            slot(20, 0, '2026-12-10T12:00:00Z', 'Stewardship', 'Stewardship', 60),
            slot(21, 0, '2027-03-04T12:00:00Z', 'Spring update', 'Spring update', 60),
        ],
    },
    {
        ...baseCourse,
        id: 3,
        slug: 'dialogue-series',
        title: 'Dialogue Evenings',
        type: 'series',
        timezone: 'America/New_York',
        upcoming_occurrences: [
            slot(30, 0, '2026-12-10T08:00:00Z', 'Hospitality', 'Hospitality', 60),
            slot(31, 0, '2026-12-10T20:00:00Z', 'Memory', 'Memory', 60),
        ],
    },
];
const language = {
    code: 'en',
    language_code: 'en',
    english_name: 'English',
    native_name: 'English',
    text_direction: 'ltr',
    enabled: true,
    is_default: true,
    sort_order: 0,
};
let browser, server, origin, manifest, styles, state;

const json = (response, value, status = 200) =>
    response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(value));

before(async () => {
    manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    styles = collectStaticAssets(manifest, 'index.html').css;
    if (screenshots) await mkdir(screenshots, { recursive: true });
    server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            if (url.pathname.startsWith(packagePrefix)) {
                const name = path.basename(url.pathname);
                const file = url.pathname.includes('/assets/')
                    ? path.join(dist, 'assets', name)
                    : path.join(dist, name);
                response.setHeader(
                    'Content-Type',
                    name.endsWith('.css')
                        ? 'text/css'
                        : name.endsWith('.js')
                          ? 'text/javascript'
                          : 'application/octet-stream',
                );
                response.end(await readFile(file));
                return;
            }
            if (url.pathname.startsWith('/wp-json/')) {
                const method = request.method;
                state.calls.push(`${method} ${url.pathname}${url.search}`);
                if (method === 'POST' && url.pathname.endsWith('/analytics/visit'))
                    return json(response, { success: true });
                if (method !== 'GET') {
                    state.unexpected.push(`${method} ${url.pathname}`);
                    return json(response, { message: 'Read-only fixture' }, 405);
                }
                if (url.pathname === '/wp-json/iarf-lms/v1/courses')
                    return json(response, state.courses);
                if (url.pathname === '/wp-json/iarf-lms/v1/settings')
                    return json(response, { partner_learning_status: 'disabled' });
                if (url.pathname === '/wp-json/iarf-lms/v1/languages')
                    return json(response, [language]);
                if (url.pathname === '/wp-json/iarf/v1/members/me/calendar/preferences')
                    return json(response, { timezone: state.preferredZone, revision: 1 });
                if (url.pathname.endsWith('/partner-learning'))
                    return json(response, { status: 'disabled', items: [] });
                if (url.pathname.endsWith('/sidebar/groups')) return json(response, []);
                if (url.pathname.endsWith('/unread-count')) return json(response, { count: 0 });
                if (url.pathname.endsWith('/work') || url.pathname.endsWith('/learning-record'))
                    return json(response, { items: [] });
                if (url.pathname.endsWith('/capabilities')) return json(response, { actions: {} });
                if (url.pathname.endsWith('/me/course-work'))
                    return json(response, { items: [], grading: [], incomplete: false });
                state.unexpected.push(`${method} ${url.pathname}`);
                return json(response, { message: 'Unspecified fixture request' }, 501);
            }
            const role = url.searchParams.get('fixture_role') || 'anonymous';
            const settings = {
                root: '/wp-json/',
                rest_url: '/wp-json/',
                base_path: '/',
                app_root: '/network',
                user_id: role === 'anonymous' ? 0 : 7,
                user_slug: 'fixture',
                user_name: 'Fixture member',
                approval_status: 'approved',
                is_site_admin: false,
                is_lms_instructor: false,
                locale: 'en',
                initial_groups: [],
                capabilities: { actions: {} },
            };
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="${packagePrefix}${file}">`).join('')}</head><body class="iarf-app-page ${role === 'anonymous' ? '' : 'has-app-sidebar'}"><main class="content-area"><div id="iarf-network-app-root"></div></main><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};</script><script type="module" src="${packagePrefix}${manifest['index.html'].file}"></script></body></html>`,
            );
        } catch (error) {
            state.unexpected.push(String(error));
            response.writeHead(500).end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

async function open({
    role = 'anonymous',
    width = 1440,
    colorScheme = 'light',
    query = '?view=calendar',
    preferredZone = 'Asia/Tokyo',
} = {}) {
    state = { courses: fixtureCourses(), calls: [], unexpected: [], preferredZone };
    const context = await browser.newContext({
        viewport: { width, height: width < 640 ? 844 : 1000 },
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'Europe/London',
        colorScheme,
    });
    await context.route('**/*', (route) =>
        route.request().url().startsWith(`${origin}/`) ? route.continue() : route.abort(),
    );
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    await page.clock.setFixedTime(new Date(NOW));
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const separator = query ? '&' : '?';
    await page.goto(`${origin}/network/courses/${query}${separator}fixture_role=${role}`);
    await page.getByRole('heading', { name: 'E-Learning Platform', exact: true }).waitFor();
    await page.mouse.move(width - 10, 10);
    return { page, context, errors };
}

const calendar = (page) => page.locator('section.catalogue-calendar');
const monthHeading = (page) => calendar(page).getByRole('heading', { level: 2 });

async function shoot(page, name) {
    if (!screenshots) return;
    await page.screenshot({ path: path.join(screenshots, `${name}.png`), fullPage: true });
}

function clean(errors) {
    assert.deepEqual(errors, []);
    assert.deepEqual(state.unexpected, []);
}

for (const colorScheme of ['light', 'dark']) {
    test(`desktop month grid from the address, ${colorScheme}`, async () => {
        const { page, context, errors } = await open({ colorScheme });
        try {
            await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
            const grid = calendar(page).getByRole('table', { name: 'Sessions in December 2026' });
            await grid.waitFor();
            // Two slots of one session on one day are one entry with "+1".
            const listening = grid.getByRole('link', {
                name: /^Peace in Practice: Listening circles, Thursday,? 10 December 2026, .+ \(Europe\/London\)$/,
            });
            assert.equal(await listening.count(), 1);
            assert.match(await listening.innerText(), /\+1/);
            // Four entries on the 10th: three shown and a "1 more session" button.
            const tenth = grid.locator('td', { has: page.locator('time[datetime="2026-12-10"]') });
            assert.equal(await tenth.getByRole('link').count(), 3);
            await tenth.getByRole('button', { name: '1 more session', exact: true }).waitFor();
            // Finished slots stay out, and no other day has entries.
            assert.equal(await grid.getByRole('link', { name: /Finished/ }).count(), 0);
            assert.equal(await grid.getByRole('link').count(), 3);
            // Entries link to the session page.
            assert.equal(await listening.getAttribute('href'), '/network/courses/c11/content/111/');
            assert.equal(
                await calendar(page)
                    .getByRole('button', { name: 'Previous month', exact: true })
                    .isDisabled(),
                true,
            );
            const background = await calendar(page)
                .locator('.catalogue-calendar-grid')
                .evaluate((table) => getComputedStyle(table).backgroundColor);
            const channels = background.match(/\d+/g).slice(0, 3).map(Number);
            const light = channels.reduce((sum, value) => sum + value, 0) / 3 > 128;
            assert.equal(light, colorScheme === 'light', `grid background ${background}`);
            await shoot(page, `desktop-month-${colorScheme}`);
            clean(errors);
        } finally {
            await context.close();
        }
    });
}

test('keyboard: month steps announce, overflow opens the day in the list', async () => {
    const { page, context, errors } = await open();
    try {
        await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
        const next = calendar(page).getByRole('button', { name: 'Next month', exact: true });
        await next.focus();
        await page.keyboard.press('Enter');
        await monthHeading(page).filter({ hasText: 'January 2027' }).waitFor();
        await calendar(page)
            .getByRole('status')
            .filter({ hasText: 'January 2027: 1 session' })
            .waitFor();
        // February is empty and points on to March.
        await page.keyboard.press('Enter');
        await monthHeading(page).filter({ hasText: 'February 2027' }).waitFor();
        await calendar(page)
            .locator('.catalogue-calendar-empty')
            .getByText('No sessions in February 2027.', { exact: true })
            .waitFor();
        const goTo = calendar(page).getByRole('button', { name: 'Go to March 2027' });
        await goTo.focus();
        await page.keyboard.press('Enter');
        await monthHeading(page).filter({ hasText: 'March 2027' }).waitFor();
        await calendar(page)
            .getByRole('button', { name: 'This month', exact: true })
            .press('Enter');
        await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
        const more = calendar(page).getByRole('button', { name: '1 more session', exact: true });
        await more.focus();
        await page.keyboard.press('Shift+Tab');
        const focused = page.locator(':focus');
        assert.equal(await focused.evaluate((element) => element.tagName), 'A');
        const outline = await focused.evaluate((element) => {
            const style = getComputedStyle(element);
            return `${style.outlineStyle} ${style.outlineWidth}`;
        });
        assert.notEqual(outline.split(' ')[0], 'none', `focus outline ${outline}`);
        await shoot(page, 'desktop-keyboard-focus');
        await page.keyboard.press('Tab');
        await page.keyboard.press('Enter');
        const day = calendar(page).getByRole('heading', {
            level: 3,
            name: /^Thursday,? 10 December 2026$/,
        });
        await day.waitFor();
        assert.equal(await day.evaluate((element) => element === document.activeElement), true);
        assert.equal(
            await calendar(page)
                .getByRole('button', { name: 'List', exact: true })
                .getAttribute('aria-pressed'),
            'true',
        );
        await shoot(page, 'desktop-list-light');
        clean(errors);
    } finally {
        await context.close();
    }
});

test('the section bar writes ?view=calendar, and Back returns to it', async () => {
    const { page, context, errors } = await open({ query: '' });
    try {
        const sections = page
            .locator('.iarf-lms-catalog')
            .getByRole('group', { name: 'E-Learning sections', exact: true });
        await sections.getByRole('button', { name: 'Calendar', exact: true }).click();
        await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
        assert.equal(new URL(page.url()).searchParams.get('view'), 'calendar');
        const reads = state.calls.filter((call) =>
            call.startsWith('GET /wp-json/iarf-lms/v1/courses'),
        );
        assert.ok(
            reads.every((call) => /[?&]scope=all(?:&|$)/.test(call)),
            reads.join('\n'),
        );
        await sections.getByRole('button', { name: 'Catalog', exact: true }).click();
        await calendar(page).waitFor({ state: 'detached' });
        assert.equal(new URL(page.url()).searchParams.has('view'), false);
        await page.goBack();
        await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
        assert.equal(new URL(page.url()).searchParams.get('view'), 'calendar');
        clean(errors);
    } finally {
        await context.close();
    }
});

test("a member sees times in their Calendar preference's zone", async () => {
    const { page, context, errors } = await open({ role: 'member' });
    try {
        await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
        // 20:00 UTC on the 10th is 05:00 on the 11th in Tokyo.
        const memory = calendar(page).getByRole('link', {
            name: /^Dialogue Evenings: Memory, Friday,? 11 December 2026, .+ \(Asia\/Tokyo\)$/,
        });
        await memory.waitFor();
        assert.ok(
            state.calls.some((call) => call.includes('/members/me/calendar/preferences')),
            'the preference was read',
        );
        clean(errors);
    } finally {
        await context.close();
    }
});

test('filters that hide every session offer to clear them', async () => {
    const { page, context, errors } = await open();
    try {
        await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
        const search = page.getByPlaceholder('Title, description, or instructor');
        if (!(await search.isVisible()))
            await page.getByRole('button', { name: 'Filters', exact: true }).click();
        await search.fill('no such course');
        await calendar(page)
            .locator('.catalogue-calendar-empty')
            .getByText('No sessions in December 2026.', { exact: true })
            .waitFor();
        await calendar(page).getByRole('button', { name: 'Clear filters', exact: true }).click();
        await calendar(page).getByRole('table', { name: 'Sessions in December 2026' }).waitFor();
        clean(errors);
    } finally {
        await context.close();
    }
});

for (const colorScheme of ['light', 'dark']) {
    test(`phone shows the list with a strip of days, ${colorScheme}`, async () => {
        const { page, context, errors } = await open({ width: 390, colorScheme });
        try {
            await monthHeading(page).filter({ hasText: 'December 2026' }).waitFor();
            assert.equal(await calendar(page).getByRole('table').count(), 0);
            assert.equal(
                await calendar(page).getByRole('group', { name: 'Calendar layout' }).count(),
                0,
            );
            const strip = calendar(page).getByRole('navigation', { name: 'Days with sessions' });
            await strip.waitFor();
            assert.equal(await strip.getByRole('link').count(), 1);
            const card = calendar(page)
                .locator('.catalogue-calendar-card')
                .filter({ hasText: 'Listening circles' });
            assert.equal(await card.locator('time').count(), 2, 'both slots on one card');
            await card.getByText('Morning group', { exact: true }).waitFor();
            const width = await page.evaluate(() => document.documentElement.scrollWidth);
            assert.ok(width <= 390, `no sideways scroll (${width}px)`);
            await strip
                .getByRole('link', { name: /^Show sessions on Thursday,? 10 December 2026$/ })
                .click();
            const day = calendar(page).getByRole('heading', {
                level: 3,
                name: /^Thursday,? 10 December 2026$/,
            });
            assert.equal(await day.evaluate((element) => element === document.activeElement), true);
            await shoot(page, `phone-list-${colorScheme}`);
            clean(errors);
        } finally {
            await context.close();
        }
    });
}

test('My Learning has an address of its own, which a visitor gets as the catalogue', async () => {
    const { page, context, errors } = await open({ role: 'member', query: '?view=mine' });
    try {
        const mine = page
            .locator('.iarf-lms-catalog')
            .getByRole('group', { name: 'E-Learning sections', exact: true })
            .getByRole('button', { name: 'My Learning', exact: true });
        await mine.waitFor();
        assert.equal(await mine.getAttribute('aria-pressed'), 'true');
        assert.ok(state.calls.some((call) => /\/courses\?.*scope=mine/.test(call)));
        clean(errors);
    } finally {
        await context.close();
    }
    const visitor = await open({ query: '?view=mine' });
    try {
        await visitor.page.locator('.iarf-lms-catalog').waitFor();
        await visitor.page.getByText('Dialogue Evenings').first().waitFor();
        assert.ok(!state.calls.some((call) => /scope=mine/.test(call)));
        clean(visitor.errors);
    } finally {
        await visitor.context.close();
    }
});
