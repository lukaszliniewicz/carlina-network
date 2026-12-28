import { createServer } from 'node:http';
import { readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import { createHash } from 'node:crypto';
import { gzipSync } from 'node:zlib';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';
import { collectStaticAssets } from './bundle-report.mjs';

// Actual release chunks with synthetic, inert WordPress data. No live services.
const root = path.resolve(import.meta.dirname, '..');
const args = process.argv.slice(2);
let dist = path.join(root, 'dist');
let output;
let matrix = 'full';
let trialCount = 5;
for (let i = 0; i < args.length; i += 2) {
    if (!args[i + 1]) throw new Error(`Missing value for ${args[i]}`);
    if (args[i] === '--dist') dist = path.resolve(args[i + 1]);
    else if (args[i] === '--report-json') output = path.resolve(args[i + 1]);
    else if (args[i] === '--matrix') matrix = args[i + 1];
    else if (args[i] === '--trials') trialCount = Number(args[i + 1]);
    else throw new Error(`Unknown argument ${args[i]}`);
}
if (!['full', 'compiler-pilot'].includes(matrix)) throw new Error('Invalid matrix');
if (!Number.isInteger(trialCount) || trialCount < 1 || trialCount > 5)
    throw new Error('--trials must be an integer from 1 to 5');
if (!output) throw new Error('--report-json is required; choose a retained evidence path.');
const manifestBytes = await readFile(path.join(dist, '.vite/manifest.json'));
const manifest = JSON.parse(manifestBytes);
const entry = manifest['index.html'];
const styles = collectStaticAssets(manifest, 'index.html').css;
const courses = Array.from({ length: 50 }, (_, index) => ({
    id: index + 1,
    slug: String(index + 1),
    title: `Fixture course ${index + 1}`,
    description: '<p>Synthetic course description.</p>',
    status: 'published',
    type: 'recorded',
    source_language: 'en',
    content_revision: 7,
    published_revision: 7,
    access_mode: 'public',
    image_url: '',
    available_languages: [],
    media_tracks: [],
    organisers: [],
    contributors: [],
    course_materials: [],
    capabilities: { can_manage_course: false, can_translate: false, can_publish: false },
    ...(matrix === 'compiler-pilot'
        ? {
              is_enrolled: true,
              capabilities: {
                  can_manage_course: false,
                  can_translate: false,
                  can_publish: false,
                  can_view_content: true,
                  can_join_discussion: false,
              },
          }
        : {}),
    feature_flags: {},
    syllabus: Array.from({ length: 25 }, (_, session) => ({
        id: session + 1,
        title: `Session ${session + 1}`,
        description: '<p>Synthetic lesson.</p>',
        sort_order: session,
        type: 'recorded',
        attachments: [],
        occurrences: [],
        media_tracks: [],
    })),
}));
const fixtures = (pathname) => {
    if (pathname === '/wp-json/iarf-lms/v1/courses') return courses;
    if (pathname === '/wp-json/iarf-lms/v1/courses/1') return courses[0];
    if (pathname === '/wp-json/iarf-lms/v1/settings')
        return {
            localization_editor_enabled: false,
            async_publication_enabled: false,
            partner_learning_enabled: false,
        };
    if (pathname.endsWith('/content-languages') || pathname === '/wp-json/iarf-lms/v1/languages')
        return [];
    if (pathname.endsWith('/partner-learning')) return { status: 'disabled', items: [] };
    if (pathname.endsWith('/sidebar/groups')) return [];
    if (pathname.endsWith('/unread-count')) return { count: 0 };
    if (pathname.endsWith('/work')) return { items: [] };
    if (pathname.endsWith('/learning-record')) return { items: [] };
    if (pathname.endsWith('/capabilities')) return { actions: {} };
    return null;
};
const unexpectedApi = new Set();
const mutations = new Set();
const server = createServer(async (request, response) => {
    try {
        const url = new URL(request.url, 'http://fixture');
        response.setHeader(
            'Content-Security-Policy',
            "default-src 'self' data: blob:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; frame-src 'none'",
        );
        if (request.method === 'POST' && url.pathname === '/wp-json/iarf/v1/analytics/visit') {
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify({ success: true }));
            return;
        }
        if (request.method !== 'GET') {
            mutations.add(`${request.method} ${url.pathname}`);
            response.writeHead(405).end();
            return;
        }
        if (url.pathname.startsWith('/assets/')) {
            const filename = path.basename(url.pathname);
            const body = await readFile(path.join(dist, 'assets', filename));
            response.setHeader(
                'Content-Type',
                filename.endsWith('.css')
                    ? 'text/css'
                    : filename.endsWith('.js')
                      ? 'text/javascript'
                      : 'application/octet-stream',
            );
            response.setHeader('Cache-Control', 'public, max-age=31536000, immutable');
            response.setHeader('Content-Encoding', 'gzip');
            response.end(gzipSync(body));
            return;
        }
        response.setHeader('Cache-Control', 'no-store');
        if (url.pathname.startsWith('/wp-json/')) {
            const result = fixtures(url.pathname);
            if (result === null) unexpectedApi.add(url.pathname);
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify(result ?? []));
            return;
        }
        if (!url.pathname.startsWith('/network/')) {
            response.writeHead(404).end();
            return;
        }
        const role = url.searchParams.get('fixture_role') || 'anonymous';
        const language = url.searchParams.get('lang') || 'en';
        const settings = {
            root: '/wp-json/',
            rest_url: '/wp-json/',
            base_path: '/',
            app_root: '/network',
            user_id: role === 'member' ? 7 : 0,
            user_slug: 'fixture',
            user_name: 'Fixture member',
            approval_status: 'approved',
            is_site_admin: false,
            is_lms_instructor: false,
            locale: language,
            initial_groups: [],
            capabilities: { actions: {} },
        };
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html lang="${language}"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="/${file}">`).join('')}</head><body class="iarf-app-page"><div id="iarf-network-app-root"></div><script>window.wp={i18n:{__:t=>t,_x:t=>t,_n:(s,p,n)=>n===1?s:p,_nx:(s,p,n)=>n===1?s:p,sprintf:(f,...a)=>{let i=0;return f.replace(/%[sd]/g,()=>String(a[i++]));}}};window.IARF_Settings=${JSON.stringify(settings)};</script><script type="module" src="/${entry.file}"></script></body></html>`,
        );
    } catch (error) {
        response.writeHead(500).end(String(error));
    }
});
let browser;
const results = [];
try {
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    browser = await chromium.launch({ headless: true });
    const origin = `http://127.0.0.1:${server.address().port}`;
    for (const viewport of [
        { width: 1440, height: 1000 },
        { width: 390, height: 844 },
    ]) {
        for (const role of matrix === 'compiler-pilot' ? ['member'] : ['anonymous', 'member']) {
            for (const language of matrix === 'compiler-pilot' ? ['en'] : ['en', 'pl']) {
                for (const route of ['catalogue', 'course-view']) {
                    const trials = [];
                    for (let trial = 0; trial < trialCount; trial++) {
                        const context = await browser.newContext({
                            viewport,
                            serviceWorkers: 'block',
                            locale: language,
                        });
                        const page = await context.newPage();
                        const errors = [];
                        const failedRequests = [];
                        let phase = 'setup';
                        page.on('pageerror', (error) => errors.push(error.message));
                        page.on('requestfailed', (request) =>
                            failedRequests.push({
                                path: new URL(request.url()).pathname,
                                error: request.failure()?.errorText,
                            }),
                        );
                        try {
                            for (const cache of ['cold', 'warm']) {
                                phase = cache;
                                const target =
                                    route === 'catalogue'
                                        ? '/network/courses'
                                        : '/network/courses/1';
                                await page.goto(
                                    `${origin}${target}?fixture_role=${role}&lang=${language}`,
                                    { waitUntil: 'domcontentloaded' },
                                );
                                await page
                                    .getByRole('heading', {
                                        name:
                                            route === 'catalogue'
                                                ? 'E-Learning Platform'
                                                : 'Fixture course 1',
                                        exact: true,
                                    })
                                    .first()
                                    .waitFor({ timeout: 15_000 });
                                if (route === 'catalogue')
                                    await page
                                        .getByText('Fixture course 50', { exact: true })
                                        .first()
                                        .waitFor();
                                await page.evaluate(
                                    () =>
                                        new Promise((resolve) =>
                                            requestAnimationFrame(() =>
                                                requestAnimationFrame(resolve),
                                            ),
                                        ),
                                );
                                const metrics = await page.evaluate(() => ({
                                    readyMs: performance.now(),
                                    renderSamples: window.__IARF_REACT_PROFILES__?.slice() ?? [],
                                    resources: performance
                                        .getEntriesByType('resource')
                                        .map((entry) => {
                                            const resource = entry;
                                            return {
                                                name: new URL(resource.name).pathname,
                                                initiator: resource.initiatorType,
                                                transferBytes: resource.transferSize,
                                                encodedBytes: resource.encodedBodySize,
                                                decodedBytes: resource.decodedBodySize,
                                                durationMs: resource.duration,
                                            };
                                        }),
                                }));
                                let interactions;
                                if (matrix === 'compiler-pilot') {
                                    if (metrics.renderSamples.length === 0)
                                        throw new Error(
                                            'Compiler pilot requires a profiling build',
                                        );
                                    await page.evaluate(() => {
                                        window.__IARF_REACT_PROFILES__ = [];
                                    });
                                    const started = await page.evaluate(() => performance.now());
                                    if (
                                        route === 'catalogue' &&
                                        !(await page
                                            .getByPlaceholder('Title, description, or instructor')
                                            .isVisible())
                                    )
                                        await page
                                            .getByRole('button', {
                                                name: 'Filters & search',
                                                exact: true,
                                            })
                                            .click();
                                    const actions =
                                        route === 'catalogue' ? ['50', '4', ''] : ['1', '2', '1'];
                                    for (const value of actions) {
                                        if (route === 'catalogue') {
                                            await page
                                                .getByPlaceholder(
                                                    'Title, description, or instructor',
                                                )
                                                .fill(value ? `Fixture course ${value}` : '');
                                            await page
                                                .getByText(`Fixture course ${value || '50'}`, {
                                                    exact: true,
                                                })
                                                .first()
                                                .waitFor();
                                        } else {
                                            await page.evaluate((session) => {
                                                history.pushState(
                                                    null,
                                                    '',
                                                    `/network/courses/1/content/${session}`,
                                                );
                                                dispatchEvent(new PopStateEvent('popstate'));
                                            }, value);
                                            await page
                                                .getByRole('heading', {
                                                    name: `Session ${value}`,
                                                    exact: true,
                                                })
                                                .waitFor();
                                        }
                                        await page.evaluate(
                                            () =>
                                                new Promise((resolve) =>
                                                    requestAnimationFrame(() =>
                                                        requestAnimationFrame(resolve),
                                                    ),
                                                ),
                                        );
                                    }
                                    interactions = await page.evaluate(
                                        (start) => ({
                                            elapsedMs: performance.now() - start,
                                            renderSamples: window.__IARF_REACT_PROFILES__.slice(),
                                            requests: performance
                                                .getEntriesByType('resource')
                                                .filter((item) => item.name.includes('/wp-json/'))
                                                .map((item) => new URL(item.name).pathname),
                                        }),
                                        started,
                                    );
                                    if (interactions.renderSamples.length === 0)
                                        throw new Error('No render samples for pilot interactions');
                                }
                                if (errors.length)
                                    throw new Error(`Page errors: ${errors.join('; ')}`);
                                trials.push({ trial: trial + 1, cache, ...metrics, interactions });
                            }
                        } catch (error) {
                            // Keep the failed run invalid, but retain the inert
                            // fixture state needed to distinguish UI/chunk errors
                            // from a readiness timeout. Never retry a timed trial.
                            await writeFile(
                                `${output}.failure.json`,
                                JSON.stringify(
                                    {
                                        schema: 1,
                                        complete: false,
                                        manifestSha256: createHash('sha256')
                                            .update(manifestBytes)
                                            .digest('hex'),
                                        role,
                                        language,
                                        viewport,
                                        route,
                                        trial: trial + 1,
                                        phase,
                                        error: String(error),
                                        errors,
                                        failedRequests,
                                        url: page.url(),
                                        bodyText: (await page.locator('body').innerText()).slice(
                                            0,
                                            12000,
                                        ),
                                        completedScenarios: results,
                                        completedTrialsInScenario: trials,
                                    },
                                    null,
                                    2,
                                ) + '\n',
                            );
                            throw error;
                        } finally {
                            await context.close();
                        }
                    }
                    const medians = Object.fromEntries(
                        ['cold', 'warm'].map((cache) => {
                            const samples = trials
                                .filter((t) => t.cache === cache)
                                .map((t) => t.readyMs)
                                .sort((a, b) => a - b);
                            return [
                                cache,
                                {
                                    medianMs: samples[Math.floor(samples.length / 2)],
                                    minimumMs: samples[0],
                                    maximumMs: samples.at(-1),
                                },
                            ];
                        }),
                    );
                    results.push({ viewport, role, language, route, medians, trials });
                    console.log(
                        `${route} ${role} ${language} ${viewport.width}px cold=${medians.cold.medianMs.toFixed(1)}ms warm=${medians.warm.medianMs.toFixed(1)}ms`,
                    );
                }
            }
        }
    }
    await writeFile(
        output,
        JSON.stringify(
            {
                schema: 1,
                fixtureErrors: { mutations: [...mutations], unspecifiedApis: [...unexpectedApi] },
                sourceCommit: execFileSync('git', ['rev-parse', 'HEAD'], {
                    cwd: root,
                    encoding: 'utf8',
                }).trim(),
                sourceStatus:
                    'worktree may contain edits; build manifest identifies measured assets',
                manifestSha256: createHash('sha256').update(manifestBytes).digest('hex'),
                lockfileSha256: createHash('sha256')
                    .update(await readFile(path.join(root, 'package-lock.json')))
                    .digest('hex'),
                environment: {
                    node: process.version,
                    browser: await browser.version(),
                    platform: os.platform(),
                    release: os.release(),
                    cpu: os.cpus()[0]?.model,
                    cores: os.cpus().length,
                },
                controls: {
                    matrix,
                    trialsPerScenario: trialCount,
                    profiling:
                        matrix === 'compiler-pilot'
                            ? 'Production React Profiler, main App subtree only; CPU/memory overhead included in both modes'
                            : 'Optional; samples included if present',
                    interactions:
                        matrix === 'compiler-pilot'
                            ? 'Catalogue: search 50, 4, clear; course: session routes 1, 2, 1. Two animation frames after each action.'
                            : 'None',
                    compression: 'gzipSync defaults per asset',
                    network: 'local HTTP; no throttling',
                    networkIsolation: process.env.IARF_BENCH_NETWORK_MODE || 'host loopback',
                    cpu: 'no throttling',
                    serviceWorkers: 'blocked',
                    cold: 'fresh context per trial',
                    warm: 'same-context second document navigation; HTTP assets cached, APIs uncached',
                    role: 'synthetic capabilities',
                    translation: 'English fixture host strings, explicit en/pl content preference',
                    fixture: '50 courses, 25 syllabus items per course',
                    readiness: 'expected heading/list visible plus two animation frames',
                    fieldMetrics: false,
                },
                results,
            },
            null,
            2,
        ) + '\n',
    );
    console.log(`Retained ${results.length} scenarios: ${output}`);
    if (mutations.size || unexpectedApi.size)
        throw new Error(
            `Fixture contract incomplete: ${JSON.stringify({ mutations: [...mutations], unspecifiedApis: [...unexpectedApi] })}`,
        );
} finally {
    await browser?.close();
    if (server.listening) await new Promise((resolve) => server.close(resolve));
}
