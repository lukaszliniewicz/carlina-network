import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { writeFile } from 'node:fs/promises';
import { gzipSync } from 'node:zlib';
import path from 'node:path';
import os from 'node:os';
import { chromium } from 'playwright';
import {
    fixtureVersion,
    course,
    viewports,
    startCourseFixture,
    ready,
    settle,
    searchAndChoose,
} from '../tests/helpers/course-timezone-fixture.mjs';

const args = Object.fromEntries(
    Array.from({ length: process.argv.slice(2).length / 2 }, (_, index) =>
        process.argv.slice(2 + index * 2, 4 + index * 2),
    ),
);
assert.deepEqual(Object.keys(args).sort(), ['--control', '--dist', '--report-json']);
assert.ok(['legacy', 'shared'].includes(args['--control']));
const dist = path.resolve(args['--dist']);
const output = path.resolve(args['--report-json']);
const hash = (bytes) => createHash('sha256').update(bytes).digest('hex');
const fixture = await startCourseFixture(dist);
const browser = await chromium.launch({ headless: true });
const report = {
    schema: 1,
    complete: false,
    fixtureVersion,
    fixtureSha256: hash(JSON.stringify(course)),
    manifestSha256: hash(fixture.manifestBytes),
    control: args['--control'],
    environment: {
        node: process.version,
        browser: await browser.version(),
        cpu: os.cpus()[0]?.model,
        platform: os.platform(),
        release: os.release(),
    },
    protocol: {
        role: 'member',
        locale: 'en-US',
        timezone: 'UTC',
        trials: 5,
        warmupsPerViewport: 1,
        cold: 'fresh context',
        warm: 'same-context second navigation; immutable assets cached, APIs no-store',
        network: 'loopback HTTP, gzip, CSP connect-src self; no external services',
        cpu: 'unthrottled',
        serviceWorkers: 'blocked',
        profile:
            'Production profiling runtime; only non-overlapping network-app Profiler actualDuration',
        interactions:
            'Open, ten progressive Europe/Warsaw queries, select Warsaw; two animation frames per action',
        browserTrace: 'CDP devtools.timeline for first measured cold interaction per viewport',
        dateFormatCounter:
            'Counts toLocaleString calls on the first synthetic session date; identical instrumentation in both modes',
        fieldMetrics: false,
    },
    results: [],
    errors: [],
    fixtureViolations: fixture.violations,
};

async function captureTrace(client, run) {
    await client.send('Tracing.start', {
        categories: 'devtools.timeline',
        transferMode: 'ReturnAsStream',
    });
    try {
        return await run();
    } finally {
        const ended = new Promise((resolve) => client.once('Tracing.tracingComplete', resolve));
        await client.send('Tracing.end');
        const { stream } = await ended;
        let contents = '';
        for (;;) {
            const chunk = await client.send('IO.read', { handle: stream });
            contents += chunk.data;
            if (chunk.eof) break;
        }
        await client.send('IO.close', { handle: stream });
        await writeFile(`${output}.${run.viewportWidth}px.trace.json.gz`, gzipSync(contents));
    }
}
try {
    for (const viewport of viewports) {
        const samples = [];
        for (let trial = 0; trial <= 5; trial++) {
            const context = await browser.newContext({
                viewport,
                serviceWorkers: 'block',
                locale: 'en-US',
                timezoneId: 'UTC',
            });
            await context.addInitScript(() => {
                const original = Date.prototype.toLocaleString;
                window.__fixtureDateFormats = 0;
                Date.prototype.toLocaleString = function (...args) {
                    if (this.getTime() === Date.parse('2035-01-15T12:00:00Z'))
                        window.__fixtureDateFormats++;
                    return original.apply(this, args);
                };
            });
            const page = await context.newPage();
            page.on('pageerror', (error) => report.errors.push(String(error)));
            const client = await context.newCDPSession(page);
            await client.send('Performance.enable');
            try {
                for (const cache of trial === 0 ? ['warmup'] : ['cold', 'warm']) {
                    await page.goto(`${fixture.origin}/network/courses/1?lang=en`, {
                        waitUntil: 'domcontentloaded',
                    });
                    await ready(page);
                    const navigation = await page.evaluate(() => ({
                        readyMs: performance.now(),
                        resources: performance.getEntriesByType('resource').map((entry) => ({
                            path: new URL(entry.name).pathname,
                            transferBytes: entry.transferSize,
                            encodedBytes: entry.encodedBodySize,
                        })),
                    }));
                    assert.ok(
                        await page.evaluate(() => window.__IARF_REACT_PROFILES__?.length > 0),
                        'Requires a production profiling build',
                    );
                    await page.evaluate(() => {
                        window.__IARF_REACT_PROFILES__ = [];
                        window.__fixtureDateFormats = 0;
                    });
                    const requestStart = fixture.requests.length;
                    const before = Object.fromEntries(
                        (await client.send('Performance.getMetrics')).metrics.map((item) => [
                            item.name,
                            item.value,
                        ]),
                    );
                    const run = async () => {
                        await searchAndChoose(page, args['--control']);
                        return page.evaluate(() => ({
                            renders: window.__IARF_REACT_PROFILES__,
                            firstSessionFormatCalls: window.__fixtureDateFormats,
                        }));
                    };
                    run.viewportWidth = viewport.width;
                    const interaction =
                        trial === 1 && cache === 'cold'
                            ? await captureTrace(client, run)
                            : await run();
                    const after = Object.fromEntries(
                        (await client.send('Performance.getMetrics')).metrics.map((item) => [
                            item.name,
                            item.value,
                        ]),
                    );
                    assert.deepEqual(report.errors, []);
                    assert.deepEqual(fixture.violations, []);
                    const browserWorkMs = Object.fromEntries(
                        ['ScriptDuration', 'LayoutDuration', 'TaskDuration'].map((key) => [
                            key,
                            (after[key] - before[key]) * 1000,
                        ]),
                    );
                    // assertDates itself performs one date format for expected output before and after selection.
                    interaction.firstSessionFormatCalls -= 2;
                    if (trial > 0)
                        samples.push({
                            trial,
                            cache,
                            navigation,
                            interaction: {
                                ...interaction,
                                renderActualMs: interaction.renders.reduce(
                                    (sum, item) => sum + item.actualDuration,
                                    0,
                                ),
                                browserWorkMs,
                                requests: fixture.requests.slice(requestStart),
                            },
                        });
                    if (trial === 1 && cache === 'cold')
                        await page.screenshot({
                            path: `${output}.${viewport.width}px.png`,
                            fullPage: true,
                        });
                    await settle(page);
                }
            } catch (error) {
                report.failure = {
                    error: String(error),
                    trial,
                    viewport,
                    url: page.url(),
                    body: (await page.locator('body').innerText()).slice(0, 12000),
                    requests: fixture.requests,
                };
                await page.screenshot({ path: `${output}.failure.png`, fullPage: true });
                throw error;
            } finally {
                await context.close();
            }
        }
        report.results.push({ viewport, samples });
        console.log(`${args['--control']} ${viewport.width}px: ${samples.length} measured traces`);
    }
    report.complete = true;
} finally {
    await writeFile(output, JSON.stringify(report, null, 2) + '\n');
    await browser.close();
    await fixture.close();
}
