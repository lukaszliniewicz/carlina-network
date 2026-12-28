import { createServer } from 'node:http';
import { mkdtemp, readFile, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { createHash } from 'node:crypto';
import { build } from 'esbuild';
import { chromium } from '@playwright/test';

const root = path.resolve(import.meta.dirname, '..');
const output = process.env.IARF_REGISTRATION_PERFORMANCE_OUTPUT;
const imported = process.env.IARF_REGISTRATION_PERFORMANCE_SCHEMA;
if (!output || !imported) throw new Error('Set private output and accepted imported-schema paths.');
const importedBytes = await readFile(imported);
const importedSchema = JSON.parse(importedBytes.toString());
if (![1, 2].includes(importedSchema.schema_version) || !Array.isArray(importedSchema.sections)) {
    throw new Error('A compiled imported schema is required.');
}
const item = (id, kind, key, overrides = {}) => ({
    id,
    kind,
    key,
    label: id,
    value_kind: 'text',
    widget: 'text',
    help: '',
    required: false,
    native_required: false,
    when: null,
    required_when: null,
    choices: [],
    constraints: {},
    ...overrides,
});
const accounts = [
    item('username', 'account', 'username', { required: true }),
    item('email', 'account', 'email', { value_kind: 'email', widget: 'email', required: true }),
    item('password', 'account', 'password', {
        value_kind: 'password',
        widget: 'password',
        required: true,
        constraints: { min_length: 6 },
    }),
    item('confirmation', 'account', 'confirm_password', {
        value_kind: 'password',
        widget: 'password',
        required: true,
    }),
];
function synthetic(count) {
    return {
        schema_version: 2,
        form_key: 'main',
        title: 'Performance fixture',
        description: '',
        revision: 'a'.repeat(64),
        catalogue_revision: 'b'.repeat(64),
        sections: [
            { id: 'account', title: 'Account', description: '', items: accounts },
            {
                id: 'profile',
                title: 'Profile',
                description: '',
                items: Array.from({ length: count }, (_, index) =>
                    item(`profile-${index}`, 'profile', `fixture.field${index}`, {
                        required: index % 2 === 0,
                    }),
                ),
            },
        ],
    };
}
const cases = {
    fields10: synthetic(10),
    fields40: synthetic(40),
    fields100: synthetic(100),
    iarf: importedSchema,
};
const directory = await mkdtemp(path.join(tmpdir(), 'iarf-registration-performance-'));
let server, browser;
try {
    await build({
        stdin: {
            contents:
                "import React from 'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import Register from './src/features/directory/pages/Register';const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><Register/></QueryClientProvider>);",
            sourcefile: 'registration-performance.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        minify: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const script = await readFile(path.join(directory, 'main.js'));
    const dist = path.join(root, 'dist');
    const manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    const visited = new Set(),
        cssFiles = [];
    function collectCss(key) {
        if (visited.has(key)) return;
        visited.add(key);
        if (!manifest[key]) throw new Error(`Missing built manifest dependency: ${key}`);
        for (const dependency of manifest[key].imports ?? []) collectCss(dependency);
        for (const file of manifest[key].css ?? [])
            if (!cssFiles.includes(file)) cssFiles.push(file);
    }
    collectCss('index.html');
    if (cssFiles.length === 0) throw new Error('The built application CSS is required.');
    const css = Buffer.concat(
        await Promise.all(
            cssFiles.map(async (file) => {
                const resolved = path.resolve(dist, file);
                if (!resolved.startsWith(dist + path.sep))
                    throw new Error('Unsafe built CSS path.');
                return Buffer.concat([await readFile(resolved), Buffer.from('\n')]);
            }),
        ),
    );
    let writes = 0,
        reads = 0;
    server = createServer((request, response) => {
        const url = new URL(request.url, 'http://fixture');
        if (request.method !== 'GET') {
            ++writes;
            response.writeHead(405).end();
        } else if (url.pathname.endsWith('/iarf/v1/registration-schema')) {
            ++reads;
            const name = new URL(request.headers.referer).searchParams.get('case');
            response.writeHead(200, {
                'Content-Type': 'application/json',
                'Cache-Control': 'no-store',
            });
            response.end(JSON.stringify(cases[name]));
        } else if (url.pathname === '/main.js' || url.pathname === '/style.css') {
            response.writeHead(200, {
                'Content-Type': url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css',
                'Cache-Control': 'private, max-age=3600',
            });
            response.end(url.pathname.endsWith('.js') ? script : css);
        } else {
            response.writeHead(200, { 'Content-Type': 'text/html', 'Cache-Control': 'no-store' });
            response.end(
                '<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/style.css"></head><body class="iarf-app-page"><div class="iarf-network iarf-app iarf-app--network" data-iarf-app="network"><main id="root" class="iarf-app-content" data-iarf-product="network" data-iarf-appearance="v1" data-iarf-slot="primary-content"></main></div><script>window.IARF_Settings={user_id:0,root:"/wp-json/",app_root:"/network"};</script><script type="module" src="/main.js"></script></body></html>',
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
    const results = {};
    const errors = [];
    for (const [name, schema] of Object.entries(cases)) {
        const cold = [],
            warm = [],
            interactions = [];
        for (let index = 0; index < 5; ++index) {
            const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
            const page = await context.newPage();
            page.on('pageerror', (error) => errors.push(error.message));
            await page.addInitScript(() => {
                const observer = new MutationObserver(() => {
                    if (!document.querySelector('input[autocomplete="username"]')) return;
                    observer.disconnect();
                    requestAnimationFrame(() =>
                        requestAnimationFrame(() => {
                            window.fixtureReadyTime = performance.now();
                        }),
                    );
                });
                observer.observe(document, { childList: true, subtree: true });
            });
            for (const [cache, samples] of [
                ['cold', cold],
                ['warm', warm],
            ]) {
                await page.goto(`${origin}/register?case=${name}`, {
                    waitUntil: 'domcontentloaded',
                });
                await page.waitForFunction(() => typeof window.fixtureReadyTime === 'number');
                const elapsed = await page.evaluate(() => window.fixtureReadyTime);
                samples.push(elapsed);
                if (cache === 'warm' && index === 0) {
                    await page.locator('input[autocomplete="username"]').fill('warmup');
                    for (let interaction = 0; interaction < 5; ++interaction) {
                        const sample = await page.evaluate(async (value) => {
                            const input = document.querySelector('input[autocomplete="username"]');
                            const start = performance.now();
                            Object.getOwnPropertyDescriptor(
                                HTMLInputElement.prototype,
                                'value',
                            ).set.call(input, value);
                            input.dispatchEvent(new Event('input', { bubbles: true }));
                            await new Promise((resolve) =>
                                requestAnimationFrame(() => requestAnimationFrame(resolve)),
                            );
                            if (input.value !== value)
                                throw new Error('Interaction did not render the new value.');
                            return performance.now() - start;
                        }, `sample${interaction}`);
                        interactions.push(sample);
                    }
                }
            }
            await context.close();
        }
        const summarize = (samples) => ({
            samples_ms: samples,
            median_ms: [...samples].sort((a, b) => a - b)[2],
            max_ms: Math.max(...samples),
        });
        results[name] = {
            field_items: schema.sections
                .flatMap((section) => section.items)
                .filter((field) => field.kind !== 'account').length,
            cold: summarize(cold),
            warm: summarize(warm),
            interaction: summarize(interactions),
        };
    }
    const regressions = [];
    for (const metric of ['cold', 'warm', 'interaction']) {
        const baseline = results.fields10[metric].median_ms;
        const delta = results.fields40[metric].median_ms - baseline;
        if (delta > (metric === 'interaction' ? 5 : 50) && delta > baseline * 0.1)
            regressions.push({ metric, delta_ms: delta, comparison: '40 fields versus 10 fields' });
    }
    const report = {
        scope: 'Local production-mode Register component with actual built CSS and compiled imported schema; deterministic local HTTP fixture, no live server timing.',
        schema_sha256: createHash('sha256').update(importedBytes).digest('hex'),
        css_files: cssFiles,
        css_sha256: createHash('sha256').update(css).digest('hex'),
        browser: browser.version(),
        viewport: { width: 1440, height: 1000 },
        repetitions: 5,
        interaction_warmups: 1,
        schema_reads: reads,
        writes,
        errors,
        results,
        regressions,
    };
    await writeFile(output, JSON.stringify(report, null, 2) + '\n', { flag: 'wx', mode: 0o600 });
    console.log(
        JSON.stringify({
            output,
            schema_reads: reads,
            writes,
            error_count: errors.length,
            regressions,
            medians: Object.fromEntries(
                Object.entries(results).map(([name, result]) => [
                    name,
                    {
                        cold_ms: result.cold.median_ms,
                        warm_ms: result.warm.median_ms,
                        interaction_ms: result.interaction.median_ms,
                    },
                ]),
            ),
        }),
    );
    if (errors.length || writes || reads !== Object.keys(cases).length * 10 || regressions.length)
        process.exitCode = 1;
} finally {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    await rm(directory, { recursive: true, force: true });
}
