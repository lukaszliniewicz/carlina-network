import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readdir, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const TOKEN = 'abcdefghijklm-_p0123456789abcdef0123456789abcdef';
let directory, server, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-share-result-'));
    await build({
        stdin: {
            contents: `
        import {createRoot} from 'react-dom/client';
        import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
        import {BrowserRouter} from 'react-router';
        import CourseShareDialog from './src/features/lms/share/CourseShareDialog.tsx';
        import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
        const course = {id:42,title:'Intro course',slug:'intro-course',type:'course',syllabus:[],capabilities:{share_links:{whole:true,units:[],live:false,manage:true}}};
        createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><BrowserRouter>
          <CourseShareDialog course={course} page={null} onClose={() => {}} />
        </BrowserRouter><FeedbackHost /></QueryClientProvider>);
      `,
            resolveDir: root,
            sourcefile: 'share-result-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            const pathname = new URL(req.url, 'http://localhost').pathname;
            if (pathname === '/main.js' || pathname === '/main.css') {
                res.setHeader(
                    'Content-Type',
                    pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
                );
                res.end(
                    await readFile(path.join(directory, path.basename(pathname))).catch(() => ''),
                );
                return;
            }
            if (pathname.startsWith('/css/') && names.includes(path.basename(pathname))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(pathname))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css'))
                    .map((n) => `<link rel="stylesheet" href="/css/${n}">`)
                    .join(
                        '',
                    )}<link rel="stylesheet" href="/main.css"></head><body><main class="iarf-network iarf-app--network" style="max-width:1000px;margin:auto;padding:16px"><div id="root"></div></main><script>${wpI18nStubScript}window.IARF_Settings={nonce:'fixture',user_id:1,rest_url:location.origin+'/wp-json/'};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
});
after(async () => {
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

/** Whether the element is the one a person would hit at its centre, so nothing is drawn over it. */
async function shownOnTop(locator) {
    await locator.scrollIntoViewIfNeeded();
    return locator.evaluate((element) => {
        const box = element.getBoundingClientRect();
        const hit = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
        return element.contains(hit);
    });
}

/** The share window open on a course, with the course's links answered as the server answers them. */
async function fixture(browser, { endFails = false } = {}) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const links = [];
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        const shareLinks = /\/iarf-lms\/v1\/courses\/42\/share-links(?:\/(\d+))?$/.exec(
            url.pathname,
        );
        if (shareLinks) {
            if (request.method() === 'GET') return route.fulfill({ json: links });
            if (request.method() === 'DELETE') {
                if (endFails)
                    return route.fulfill({
                        status: 404,
                        json: {
                            code: 'share_link_not_found',
                            message: 'That link is no longer active.',
                            data: { status: 404 },
                        },
                    });
                const id = Number(shareLinks[1]);
                links.splice(0, links.length, ...links.filter((link) => link.id !== id));
                return route.fulfill({ json: { id, ended: true } });
            }
            const wanted = request.postDataJSON();
            const link = {
                id: links.length + 1,
                token: TOKEN,
                unit_id: wanted.unit_id,
                include_live: wanted.include_live,
                note: wanted.note,
                created_by: 'Fixture member',
                own: true,
                works: true,
                created_at: '2035-01-17T16:00:00Z',
                expires_at: '2035-02-16T10:00:00Z',
                open_count: 0,
                last_opened_at: null,
            };
            links.unshift(link);
            return route.fulfill({ json: link });
        }
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.continue();
    });
    await page.goto(`${origin}/`);
    return { page, errors };
}

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: a link made or ended in the share window is reported where it can be read`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { page, errors } = await fixture(browser);
            const share = page.getByRole('dialog', { name: 'Share', exact: true });
            await share.waitFor();
            await share
                .getByLabel('Who it is for (optional)', { exact: true })
                .fill('Sangha in Lisbon');
            await share.getByRole('button', { name: 'Make a link', exact: true }).click();
            const made = share.locator('[role="status"]', { hasText: 'The link is ready' });
            await made.waitFor();
            assert.equal(await shownOnTop(made), true);
            const row = share.getByRole('listitem').filter({ hasText: 'Sangha in Lisbon' });
            await row.getByRole('button', { name: 'End link', exact: true }).click();
            await row.getByRole('button', { name: 'Yes, end it', exact: true }).click();
            const ended = share.locator('[role="status"]', { hasText: 'The link has ended.' });
            await ended.waitFor();
            assert.equal(await shownOnTop(ended), true);
            // An ended link leaves the list, so its result cannot live in its row.
            await row.waitFor({ state: 'detached' });
            assert.deepEqual(errors, []);
        } finally {
            await browser.close();
        }
    });
    test(`${name}: a link that cannot be ended says why in the share window`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { page, errors } = await fixture(browser, { endFails: true });
            const share = page.getByRole('dialog', { name: 'Share', exact: true });
            await share.waitFor();
            await share
                .getByLabel('Who it is for (optional)', { exact: true })
                .fill('Sangha in Lisbon');
            await share.getByRole('button', { name: 'Make a link', exact: true }).click();
            const row = share.getByRole('listitem').filter({ hasText: 'Sangha in Lisbon' });
            await row.waitFor();
            await row.getByRole('button', { name: 'End link', exact: true }).click();
            await row.getByRole('button', { name: 'Yes, end it', exact: true }).click();
            const failure = share.locator('[role="alert"]', {
                hasText: 'That link is no longer active.',
            });
            await failure.waitFor();
            assert.equal(await shownOnTop(failure), true);
            await row.waitFor();
            assert.deepEqual(errors, []);
        } finally {
            await browser.close();
        }
    });
}
