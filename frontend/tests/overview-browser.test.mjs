import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The overview of the course workspace, from source, with a seven-day period in which two days
// had activity, the newest of them today, and a learning record last changed on a fixed date.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-overview-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import OverviewModule from './src/features/lms/pages/CourseManagementWorkspace/modules/OverviewModule.tsx';
                import { formatDateTime } from './src/features/lms/pages/CourseManagementWorkspace/components/workspaceFormatters.ts';
                const day = (daysAgo) => new Date(Date.now() - daysAgo * 86400000).toISOString().slice(0, 10);
                const freshAt = '2026-12-20T10:00:00Z';
                window.expectedFresh = formatDateTime(freshAt);
                const summary = {
                    course: { id: 101, slug: '101', title: 'Fixture course', type: 'course', status: 'published', content_revision: 91, publication_state: 'published' },
                    profile: {},
                    metrics: { enrolled: 3, active_learners: 2, average_progress: 40, awaiting_grading: 0, completed: 0, credential_ready: 0, video_active_seconds: 0, video_unique_seconds: 0 },
                    modules: { progress: true },
                    trends: [{ rollup_date: day(0), active_learners: 2 }, { rollup_date: day(3), active_learners: 1 }],
                    capabilities: {},
                    data_fresh_at: freshAt,
                    period_days: 7,
                };
                const course = { id: 101, slug: '101', title: 'Fixture course' };
                createRoot(document.getElementById('root')).render(
                    <div className="p-6">
                        <OverviewModule course={course} summary={summary} loading={false} />
                    </div>,
                );
            `,
            resolveDir: root,
            sourcefile: 'overview-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html><head></head><body><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function open() {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(origin);
    await page.getByRole('heading', { name: 'Active participants each day' }).waitFor();
    return { page, errors };
}

test('the active participants chart has a row for every day of the period', async () => {
    const { page, errors } = await open();
    try {
        assert.equal(await page.locator('table tbody tr').count(), 7);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the last updated card shows the date of the newest change, not that it is current', async () => {
    const { page, errors } = await open();
    try {
        await page.getByText('Last updated', { exact: true }).waitFor();
        assert.equal(await page.getByText('Current', { exact: true }).count(), 0);
        const expected = await page.evaluate(() => window.expectedFresh);
        assert.equal(await page.getByText(expected, { exact: true }).count(), 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
