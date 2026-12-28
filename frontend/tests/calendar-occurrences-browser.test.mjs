import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const calendar = path.resolve(
    frontend,
    '../wp-content/plugins/iarf-network/inc/modules/events/calendar',
);
const view = path.join(calendar, 'src/js/modules/views/calendar.js');
let directory, server, browser, origin;
const measurements = [];
const fixture = [
    {
        id: 1,
        title: 'Timed &amp; clear',
        start_date: '2026-10-10 12:00:00',
        end_date: '2026-10-10 13:00:00',
        event_timezone: 'Asia/Tokyo',
        event_url: '/events/1',
    },
    {
        id: 2,
        title: 'All-day east',
        start_date: '2026-10-09 15:00:00',
        end_date: '2026-10-11 15:00:00',
        all_day: '1',
        event_timezone: 'Asia/Tokyo',
        event_url: '/events/2',
    },
    {
        id: 3,
        title: 'One day west',
        start_date: '2026-10-10 07:00:00',
        end_date: '2026-10-10 07:00:00',
        all_day: true,
        event_timezone: 'America/Los_Angeles',
        event_url: '/events/3',
    },
    {
        id: 4,
        title: 'Parent &amp; sessions',
        event_type: 'parent',
        event_url: '/events/4',
        use_override_link: '1',
        override_link: 'https://example.org/event',
        sessions: [
            {
                id: 41,
                title: 'Morning',
                start_date: '2026-10-10 08:00:00',
                end_date: '2026-10-10 09:00:00',
                event_timezone: 'Europe/Warsaw',
            },
            {
                id: 42,
                title: '',
                start_date: '2026-10-10 15:00:00',
                end_date: '2026-10-10 15:00:00',
                all_day: 1,
                event_timezone: 'Asia/Tokyo',
            },
            { id: 43, title: 'Missing date' },
        ],
    },
    { id: 5, title: 'Missing date' },
    ...Array.from({ length: 95 }, (_, index) => ({
        id: 100 + index,
        title: `Event ${index}`,
        start_date: `2026-10-${String(1 + (index % 28)).padStart(2, '0')} 12:00:00`,
        event_timezone: 'UTC',
        event_url: '/events/fixture',
    })),
];
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-calendar-occurrences-'));
    const bundle = await build({
        stdin: {
            contents: `import { render } from ${JSON.stringify(view)}; window.renderCalendar=render; render();`,
            resolveDir: frontend,
            sourcefile: 'calendar-fixture.js',
        },
        outfile: path.join(directory, 'fixture.js'),
        bundle: true,
        format: 'esm',
        logLevel: 'silent',
        metafile: true,
        nodePaths: [path.join(frontend, 'node_modules')],
        plugins: [
            {
                name: 'inert-calendar-boundaries',
                setup(builder) {
                    // CI installs frontend dependencies only. Resolve the actual vanilla engine there.
                    builder.onResolve(
                        { filter: /^(fullcalendar(?:\/.*)?|date-fns-tz)$/ },
                        async (args) => {
                            if (args.pluginData?.frontendResolved) return;
                            return builder.resolve(args.path, {
                                resolveDir: frontend,
                                kind: args.kind,
                                pluginData: { frontendResolved: true },
                            });
                        },
                    );
                    builder.onLoad({ filter: /\/views\/calendar\.js$/ }, async () => {
                        let contents = await readFile(
                            process.env.IARF_CALENDAR_VIEW_SOURCE || view,
                            'utf8',
                        );
                        contents = contents
                            .replace(
                                'calendarInstance = new Calendar',
                                'calendarInstance = window.actualCalendar = new Calendar',
                            )
                            .replace(
                                'state.events = events;',
                                'const mappingStarted = performance.now(); state.events = events;',
                            )
                            .replace(
                                'successCallback( fcEvents );',
                                'window.mappedOccurrences = fcEvents; window.mappingMs = performance.now() - mappingStarted; successCallback( fcEvents );',
                            );
                        return { contents, loader: 'js', resolveDir: path.dirname(view) };
                    });
                    builder.onResolve(
                        { filter: /^\.\.\/(state|api|ui|event-details)$/ },
                        ({ path: target, importer }) =>
                            importer === view
                                ? { path: target.slice(3), namespace: 'calendar-fixture' }
                                : undefined,
                    );
                    builder.onLoad(
                        { filter: /.*/, namespace: 'calendar-fixture' },
                        ({ path: target }) => ({
                            loader: 'js',
                            contents: {
                                state: `export default { container: document.querySelector('.iarf-calendar-app'), displayTimezone: window.displayMode, currentView: 'calendar', currentMonth: new Date('2026-10-10T12:00:00Z'), designOptions: {}, filters: {}, embedded: window.worshipEmbed, preset: window.worshipEmbed ? 'worship' : '', worship: { truncated: false } };`,
                                api: 'export async function getEvents(filters) { window.calendarRequests.push(filters); return filters.page > 1 ? [] : window.calendarFixture; }',
                                ui: 'export function showToast(message) { throw new Error(message); } export function setEmbeddedStatus() {}',
                                'event-details':
                                    'export async function show(id) { window.openedParent=id; }',
                            }[target],
                        }),
                    );
                },
            },
        ],
    });
    assert.equal(
        Object.keys(bundle.metafile.inputs).some((file) => file.includes('calendar/node_modules/')),
        false,
        'Fixture must use only frontend-installed dependencies',
    );
    server = createServer(async (request, response) => {
        const files = {
            '/fixture.js': [path.join(directory, 'fixture.js'), 'text/javascript'],
            '/fixture.css': [path.join(directory, 'fixture.css'), 'text/css'],
            '/calendar.css': [path.join(calendar, 'build/index.css'), 'text/css'],
            '/tokens.css': [
                path.resolve(calendar, '../../../appearance-v1/tokens.css'),
                'text/css',
            ],
            '/appearance.css': [
                path.join(calendar, 'assets/css/iarf-cal-appearance.css'),
                'text/css',
            ],
        };
        if (files[request.url]) {
            const [file, type] = files[request.url];
            response.setHeader('Content-Type', type);
            response.end(await readFile(file));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html><head><link rel="stylesheet" href="/fixture.css"><link rel="stylesheet" href="/tokens.css"><link rel="stylesheet" href="/calendar.css"><link rel="stylesheet" href="/appearance.css"></head><body><div class="iarf-calendar-app iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar" data-iarf-product="calendar" data-iarf-appearance="v1" data-iarf-theme="light"><div class="iarf-cal-content"></div><div class="iarf-cal-loading"></div></div><script>${wpI18nStubScript}</script><script>window.displayMode=new URLSearchParams(location.search).get('mode'); window.worshipEmbed=new URLSearchParams(location.search).has('worship'); window.calendarFixture=${JSON.stringify(fixture)}; window.calendarRequests=[];</script><script type="module" src="/fixture.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (process.env.IARF_CALENDAR_MEASUREMENT_REPORT)
        await writeFile(
            process.env.IARF_CALENDAR_MEASUREMENT_REPORT,
            JSON.stringify(
                {
                    kind: 'inert Chromium source-bundle render; not release loading or device latency',
                    measurements,
                },
                null,
                2,
            ),
        );
    if (directory) await rm(directory, { recursive: true, force: true });
});
for (const width of [1280, 390])
    for (const mode of ['UTC', 'event_local']) {
        test(`actual calendar ${width}/${mode}: dates, session identity and month update`, async () => {
            const trials = [];
            for (
                let trial = 0;
                trial < (process.env.IARF_CALENDAR_MEASUREMENT_REPORT ? 3 : 1);
                trial++
            ) {
                const page = await browser.newPage({
                    viewport: { width, height: 900 },
                    timezoneId: 'America/Los_Angeles',
                });
                const errors = [];
                page.on('pageerror', (error) => errors.push(error.message));
                page.on('request', (request) => {
                    if (!request.url().startsWith(origin))
                        errors.push(`External request: ${request.url()}`);
                });
                try {
                    const started = performance.now();
                    await page.goto(`${origin}?mode=${mode}`);
                    await page.locator('.iarf-fc-event-title').first().waitFor();
                    const renderMs = performance.now() - started;
                    const mapped = await page.evaluate(() => ({
                        rows: window.mappedOccurrences,
                        mappingMs: window.mappingMs,
                        count: window.actualCalendar.getEvents().length,
                    }));
                    assert.equal(mapped.count, 100);
                    assert.deepEqual(
                        mapped.rows.slice(0, 5).map((event) => [event.id, event.start, event.end]),
                        [
                            [
                                1,
                                mode === 'UTC' ? '2026-10-10T12:00:00Z' : '2026-10-10T21:00:00',
                                mode === 'UTC' ? '2026-10-10T13:00:00Z' : '2026-10-10T22:00:00',
                            ],
                            [2, '2026-10-10', '2026-10-13'],
                            [3, '2026-10-10', null],
                            [
                                41,
                                mode === 'UTC' ? '2026-10-10T08:00:00Z' : '2026-10-10T10:00:00',
                                mode === 'UTC' ? '2026-10-10T09:00:00Z' : '2026-10-10T11:00:00',
                            ],
                            [42, '2026-10-11', null],
                        ],
                    );
                    assert.equal(mapped.rows[0].title, 'Timed & clear');
                    assert.equal(mapped.rows[3].title, 'Parent & sessions: Morning');
                    assert.equal(mapped.rows[4].title, 'Parent & sessions');
                    assert.equal(mapped.rows[3].url, '/events/4');
                    assert.equal(mapped.rows[3].extendedProps.parentId, 4);
                    assert.equal(
                        mapped.rows[3].extendedProps.overrideLink,
                        'https://example.org/event',
                    );
                    assert.equal(
                        mapped.rows[3].extendedProps.isOverrideLink,
                        'https://example.org/event',
                    );
                    assert.equal(mapped.rows[3].extendedProps.isSession, true);
                    const interactionStarted = performance.now();
                    const requestsBeforeMonthChange = await page.evaluate(
                        () => window.calendarRequests.length,
                    );
                    await page.evaluate(() => window.actualCalendar.next());
                    await page.waitForFunction(
                        (expected) =>
                            window.calendarRequests.length === expected &&
                            !document
                                .querySelector('.iarf-cal-loading')
                                .classList.contains('active'),
                        // A full page 1 is followed by one round of four
                        // pages (paginateEvents); page 2 is empty and ends it.
                        requestsBeforeMonthChange + 5,
                    );
                    trials.push({
                        renderMs,
                        mappingMs: mapped.mappingMs,
                        monthUpdateMs: performance.now() - interactionStarted,
                    });
                    assert.deepEqual(errors, []);
                    if (process.env.IARF_CALENDAR_SCREENSHOT_DIR && trial === 0 && mode === 'UTC') {
                        await page.evaluate(() => window.actualCalendar.prev());
                        await page.screenshot({
                            path: path.join(
                                process.env.IARF_CALENDAR_SCREENSHOT_DIR,
                                `calendar-${width}.png`,
                            ),
                        });
                    }
                } finally {
                    await page.close();
                }
            }
            measurements.push({ width, mode, inputs: 100, occurrences: 100, trials });
        });
    }

test('worship grid: "+N more" opens the list from that day, not a popover', async () => {
    const page = await browser.newPage({
        viewport: { width: 1280, height: 900 },
        timezoneId: 'America/Los_Angeles',
    });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    try {
        await page.goto(`${origin}?mode=UTC&worship=1`);
        await page.locator('.iarf-fc-event-title').first().waitFor();
        await page.evaluate(() => {
            window.openedDays = [];
            document.addEventListener('iarf-cal-open-day-list', (event) =>
                window.openedDays.push(event.detail.date),
            );
        });
        const more = page.locator('.iarf-fc-more-link').first();
        await more.waitFor();
        const cellDate = await more.evaluate(
            (link) => link.closest('[data-date]')?.getAttribute('data-date') ?? '',
        );
        assert.match(cellDate, /^2026-10-\d{2}$/);
        await more.click();
        await page.waitForFunction(() => window.openedDays.length > 0);
        assert.deepEqual(await page.evaluate(() => window.openedDays), [cellDate]);
        assert.equal(await page.locator('[role="dialog"]').count(), 0);
        // The lean worship grid asks for 500 a page: the 100-item
        // fixture fits in the first page, so no follow-up pages run.
        // (The general calendar above stays at 100 a page.)
        const requests = await page.evaluate(() => window.calendarRequests);
        assert.equal(requests.length, 1);
        assert.equal(requests[0].page, 1);
        assert.equal(requests[0].per_page, 500);
        assert.match(requests[0]._fields, /(^|,)sessions(,|$)/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
