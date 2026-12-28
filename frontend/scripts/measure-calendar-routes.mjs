import assert from 'node:assert/strict';
import { readFile, readdir, writeFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import path from 'node:path';
import { chromium } from 'playwright';
import {
    startCalendarRouteFixture,
    fixtureVersion,
} from '../tests/helpers/calendar-route-fixture.mjs';
const root = path.resolve(import.meta.dirname, '..');
const args = process.argv.slice(2);
let report,
    trials = 3,
    transition = 'run';
for (let i = 0; i < args.length; i += 2) {
    if (!args[i + 1]) throw new Error(`Missing value for ${args[i]}`);
    if (args[i] === '--report-json') report = path.resolve(args[i + 1]);
    else if (args[i] === '--trials') trials = Number(args[i + 1]);
    else if (args[i] === '--transition') transition = args[i + 1];
    else throw new Error(`Unknown argument ${args[i]}`);
}
if (
    !report ||
    !Number.isInteger(trials) ||
    trials < 1 ||
    trials > 3 ||
    !['run', 'skip'].includes(transition)
)
    throw new Error('Use --report-json <path>, --trials 1..3, --transition run|skip');
const calendarBuild = path.resolve(
    root,
    '../wp-content/plugins/iarf-network/inc/modules/events/calendar/build',
);
const fixture = await startCalendarRouteFixture(path.join(root, 'dist'), calendarBuild);
const browser = await chromium.launch({ headless: true });
const results = [];
const nativeEngine = Object.values(fixture.manifest).find(
    (record) => record.name === 'calendar',
)?.file;
assert(nativeEngine, 'Release manifest must contain the native Calendar engine chunk');
const embeddedEngines = [];
for (const file of await readdir(calendarBuild)) {
    if (!/^\d+\.js$/.test(file)) continue;
    const source = await readFile(path.join(calendarBuild, file), 'utf8');
    if (source.includes('dayGridMonth') && source.includes('timeGridWeek'))
        embeddedEngines.push(file);
}
assert.equal(embeddedEngines.length, 1, 'Expected one embedded day/time-grid engine vendor chunk');
const enginePaths = {
    native: `/${nativeEngine}`,
    embedded: `/calendar-assets/${embeddedEngines[0]}`,
};
const assetHashes = {};
async function sample(page) {
    await page.evaluate(
        () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
    return page.evaluate(() => ({
        readyMs: performance.now(),
        resources: performance.getEntriesByType('resource').map((e) => ({
            path: new URL(e.name).pathname,
            transferBytes: e.transferSize,
            encodedBytes: e.encodedBodySize,
            decodedBytes: e.decodedBodySize,
            durationMs: e.duration,
        })),
        longTasks: window.__calendarLongTasks || [],
        visibleEventCount: [
            ...document.querySelectorAll('.personal-calendar-event-content'),
        ].filter(
            (el) =>
                getComputedStyle(el).visibility !== 'hidden' &&
                el.getBoundingClientRect().width > 0,
        ).length,
        nativeGridWidth:
            document.querySelector('.personal-calendar-grid .iarf-fc')?.getBoundingClientRect()
                .width ?? null,
        text: document.body.innerText.slice(0, 2000),
    }));
}
async function nativeReady(page) {
    await page
        .locator('.personal-calendar-event-content')
        .first()
        .waitFor({ state: 'attached', timeout: 15000 });
}
try {
    for (const width of [1280, 390])
        for (let trial = 0; trial < trials; trial++) {
            for (const route of ['native', 'embedded']) {
                const context = await browser.newContext({
                    viewport: { width, height: 900 },
                    timezoneId: 'America/Los_Angeles',
                    serviceWorkers: 'block',
                });
                const page = await context.newPage();
                page.setDefaultTimeout(15000);
                const errors = [];
                page.on('pageerror', (error) => errors.push(error.message));
                page.on('requestfailed', (request) =>
                    errors.push(`${request.url()}: ${request.failure()?.errorText}`),
                );
                page.on('request', (request) => {
                    if (!request.url().startsWith(fixture.origin))
                        errors.push(`External request ${request.url()}`);
                });
                await page.addInitScript(() => {
                    window.__calendarLongTasks = [];
                    new PerformanceObserver((list) => {
                        window.__calendarLongTasks.push(
                            ...list
                                .getEntries()
                                .map((e) => ({ startMs: e.startTime, durationMs: e.duration })),
                        );
                    }).observe({ type: 'longtask', buffered: true });
                });
                try {
                    for (const cache of ['cold', 'warm']) {
                        const offset = fixture.requests.length;
                        await page.goto(
                            fixture.origin +
                                (route === 'native'
                                    ? '/network/calendar'
                                    : '/network/groups/fixture/events'),
                            { waitUntil: 'domcontentloaded' },
                        );
                        if (route === 'native') {
                            await nativeReady(page);
                            const initial = await sample(page);
                            if (transition === 'run') {
                                assert(
                                    initial.visibleEventCount > 0,
                                    'Month must show event labels',
                                );
                                assert(
                                    initial.nativeGridWidth > 200,
                                    'Native grid must retain its width',
                                );
                                const calendarCalls = fixture.requests
                                    .slice(offset)
                                    .filter((r) => r.path.endsWith('/me/calendar'));
                                assert(
                                    calendarCalls.length >= 1 && calendarCalls.length <= 2,
                                    'Initial Calendar only fetches visible ranges, allowing one saved-timezone correction',
                                );
                                assert.equal(
                                    new Set(calendarCalls.map((call) => call.search)).size,
                                    calendarCalls.length,
                                    'Initial Calendar does not duplicate a range request',
                                );
                                for (const call of calendarCalls) {
                                    const range = new URLSearchParams(call.search);
                                    assert(
                                        (Date.parse(range.get('to')) -
                                            Date.parse(range.get('from'))) /
                                            86400000 <=
                                            50,
                                        'Initial grid range is bounded to a month',
                                    );
                                }
                            }
                            assert(initial.resources.some((r) => r.path === enginePaths.native));
                            assert(!initial.resources.some((r) => r.path === enginePaths.embedded));
                            results.push({
                                width,
                                trial,
                                cache,
                                route,
                                phase: 'ready',
                                ...initial,
                                api: fixture.requests.slice(offset),
                            });
                            if (transition === 'run' && trial === 0 && cache === 'cold') {
                                const grid = page.locator('.personal-calendar-grid');
                                const title = grid.locator('.iarf-fc-toolbar-title');
                                const originalTitle = await title.innerText();
                                const navOffset = fixture.requests.length;
                                const monthResponse = page.waitForResponse((r) =>
                                    r.url().includes('/members/me/calendar?'),
                                );
                                await grid.getByRole('button', { name: /next/i }).click();
                                await monthResponse;
                                await page
                                    .getByText('No items in this range.', { exact: false })
                                    .waitFor();
                                assert.notEqual(
                                    await title.innerText(),
                                    originalTitle,
                                    'Loading must not reset the selected month',
                                );
                                assert.equal(
                                    fixture.requests
                                        .slice(navOffset)
                                        .filter((r) => r.path.endsWith('/me/calendar')).length,
                                    1,
                                    'Next month issues one range request',
                                );
                                const listResponse = page.waitForResponse((r) =>
                                    r.url().includes('/members/me/calendar?'),
                                );
                                await page
                                    .getByRole('button', { name: 'List', exact: true })
                                    .first()
                                    .click();
                                await listResponse;
                                await page
                                    .locator('.iarf-personal-calendar article')
                                    .first()
                                    .waitFor();
                                assert.equal(
                                    await page.locator('.iarf-personal-calendar article').count(),
                                    20,
                                    'List retains the wider timeline range',
                                );
                            }
                        } else {
                            await page
                                .locator('.legacy-content-container .iarf-cal-card-title')
                                .first()
                                .waitFor({ timeout: 15000 });
                            const cards = await sample(page);
                            assert(
                                !cards.resources.some((r) =>
                                    Object.values(enginePaths).includes(r.path),
                                ),
                                'Cards must not load a calendar engine',
                            );
                            assert.equal(await page.locator('.iarf-cal-card-title').count(), 20);
                            results.push({
                                width,
                                trial,
                                cache,
                                route,
                                phase: 'cards',
                                ...cards,
                                api: fixture.requests.slice(offset),
                            });
                            const gridStarted = await page.evaluate(() => performance.now());
                            await page
                                .getByRole('button', { name: 'Event calendar', exact: true })
                                .click();
                            await page
                                .locator('#iarf-fullcalendar .iarf-fc-event-title')
                                .first()
                                .waitFor();
                            const grid = await sample(page);
                            const titles = await page
                                .locator('#iarf-fullcalendar .iarf-fc-event-title')
                                .allTextContents();
                            assert(
                                titles.some((title) => title.includes('Session 1')) &&
                                    titles.some((title) => title.includes('Session 2')),
                                'Embedded grid preserves session expansion',
                            );
                            assert(grid.resources.some((r) => r.path === enginePaths.embedded));
                            assert(!grid.resources.some((r) => r.path === enginePaths.native));
                            results.push({
                                width,
                                trial,
                                cache,
                                route,
                                phase: 'grid',
                                interactionMs: grid.readyMs - gridStarted,
                                ...grid,
                                api: fixture.requests.slice(offset),
                            });
                            if (transition === 'run') {
                                const transitionStarted = await page.evaluate(() =>
                                    performance.now(),
                                );
                                await page.evaluate(() => {
                                    history.pushState(
                                        null,
                                        '',
                                        '/network/members/fixture/calendar',
                                    );
                                    dispatchEvent(new PopStateEvent('popstate'));
                                });
                                await nativeReady(page);
                                const native = await sample(page);
                                assert(
                                    native.visibleEventCount > 0,
                                    'Co-loaded engines must retain visible native event labels',
                                );
                                assert(
                                    native.nativeGridWidth > 200,
                                    'Co-loaded native grid must retain its width',
                                );
                                assert(
                                    Object.values(enginePaths).every((p) =>
                                        native.resources.some((r) => r.path === p),
                                    ),
                                    'SPA transition retains both engines',
                                );
                                results.push({
                                    width,
                                    trial,
                                    cache,
                                    route,
                                    phase: 'native-transition',
                                    interactionMs: native.readyMs - transitionStarted,
                                    ...native,
                                    api: fixture.requests.slice(offset),
                                });
                            }
                        }
                        if (
                            transition === 'run' &&
                            trial === 0 &&
                            route === 'embedded' &&
                            cache === 'cold'
                        ) {
                            await page.mouse.move(0, 0);
                            await page.screenshot({
                                path: `${report}.${width}.png`,
                                fullPage: true,
                            });
                        }
                        assert.deepEqual(errors, []);
                        assert.deepEqual(fixture.violations, []);
                    }
                } catch (error) {
                    await page.screenshot({ path: `${report}.failure.png`, fullPage: true });
                    await writeFile(
                        `${report}.failure-dom.json`,
                        JSON.stringify(
                            await page.evaluate(() => {
                                const event = document.querySelector(
                                    '.personal-calendar-event-content',
                                );
                                const ancestors = [];
                                for (
                                    let el = event;
                                    el && ancestors.length < 12;
                                    el = el.parentElement
                                ) {
                                    const style = getComputedStyle(el),
                                        box = el.getBoundingClientRect();
                                    ancestors.push({
                                        tag: el.tagName,
                                        class: el.className,
                                        style: el.getAttribute('style'),
                                        display: style.display,
                                        height: box.height,
                                        width: box.width,
                                        overflow: style.overflow,
                                        visibility: style.visibility,
                                        position: style.position,
                                    });
                                }
                                return {
                                    ancestors,
                                    html: document.querySelector('.iarf-personal-calendar')
                                        ?.outerHTML,
                                    links: [
                                        ...document.querySelectorAll('link[rel="stylesheet"]'),
                                    ].map((el) => el.href),
                                };
                            }),
                            null,
                            2,
                        ),
                    );
                    await writeFile(
                        `${report}.failure.json`,
                        JSON.stringify(
                            {
                                complete: false,
                                error: String(error),
                                errors,
                                violations: fixture.violations,
                                url: page.url(),
                                text: (await page.locator('body').innerText()).slice(0, 10000),
                                requests: fixture.requests,
                                results,
                            },
                            null,
                            2,
                        ),
                    );
                    throw error;
                } finally {
                    await context.close();
                }
            }
        }
    for (const file of new Set(
        results
            .flatMap((r) => r.resources.map((resource) => resource.path))
            .filter((p) => p.endsWith('.js') || p.endsWith('.css')),
    )) {
        const target = file.startsWith('/assets/')
            ? path.join(root, 'dist', file)
            : file.startsWith('/calendar-assets/')
              ? path.join(calendarBuild, path.basename(file))
              : file === '/calendar-tokens.css'
                ? path.resolve(calendarBuild, '../../../../appearance-v1/tokens.css')
                : path.resolve(calendarBuild, '../assets/css/iarf-cal-appearance.css');
        const served = fixture.servedAssets.get(file);
        assert(served, `Measured asset was served by the frozen fixture: ${file}`);
        assetHashes[file] = createHash('sha256').update(served).digest('hex');
        assert.equal(
            createHash('sha256')
                .update(await readFile(target))
                .digest('hex'),
            assetHashes[file],
            `Artifact changed during measurement: ${file}`,
        );
    }
    assert.deepEqual(
        await readFile(path.join(root, 'dist/.vite/manifest.json')),
        fixture.manifestBytes,
        'Manifest changed during measurement',
    );
    await writeFile(
        report,
        JSON.stringify(
            {
                complete: true,
                fixtureVersion,
                fixtureBase: fixture.base,
                enginePaths,
                manifestSha256: createHash('sha256').update(fixture.manifestBytes).digest('hex'),
                assetHashes,
                protocol: {
                    trials,
                    widths: [1280, 390],
                    network: 'local gzip HTTP; no throttling',
                    cpu: 'no throttling',
                    api: 'inert; no business writes',
                    cache: 'fresh context cold, same-context reload warm',
                    serviceWorkers: 'blocked',
                    transition:
                        transition === 'run'
                            ? 'history.pushState/PopStateEvent through actual release router'
                            : 'skipped; baseline CSS collision reproduced separately',
                    fieldMetrics: false,
                },
                results,
            },
            null,
            2,
        ),
    );
    console.log(`Accepted ${results.length} phase samples: ${report}`);
} finally {
    await browser.close();
    await fixture.close();
}
