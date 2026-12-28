import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-preview-access-'));
    await build({
        stdin: {
            contents: `
        import React from 'react';
        import {createRoot} from 'react-dom/client';
        import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
        import CoursePreviewAccessPanel from './src/features/lms/components/CoursePreviewAccessPanel.tsx';
        const params = new URLSearchParams(location.search);
        const managed = params.get('managed') !== 'no';
        const course = {id:11,title:'Draft title',capabilities:managed ? {can_manage_preview_access:true} : {}};
        createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}>
          <h1>{course.title}</h1>
          <CoursePreviewAccessPanel course={course} />
        </QueryClientProvider>);
      `,
            resolveDir: root,
            sourcefile: 'preview-access-entry.tsx',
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
            if (pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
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
                    )}</head><body><main class="iarf-network iarf-app--network" style="max-width:1000px;margin:auto;padding:16px"><div id="root"></div></main><script>${wpI18nStubScript}window.IARF_Settings={nonce:'fixture',user_id:1,rest_url:location.origin+'/wp-json/'};</script><script type="module" src="/main.js"></script></body></html>`,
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

async function fixture(browser, { managed = true, width = 1280 } = {}) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    const page = await context.newPage();
    // Deterministic clipboard in both engines without host permissions.
    await page.addInitScript(() => {
        const store = { text: '' };
        Object.defineProperty(window.navigator, 'clipboard', {
            value: {
                readText: () => Promise.resolve(store.text),
                writeText: (text) => {
                    store.text = String(text);
                    return Promise.resolve();
                },
            },
            configurable: true,
        });
    });
    const grants = [],
        revokes = [],
        errors = [];
    let grantRows = [
        {
            course_id: 11,
            user_id: 502,
            display_name: 'Gus Grantee',
            granted_by: 501,
            created_at: '2026-09-15 10:00:00',
            expires_at: '2026-09-22 10:00:00',
            revoked_at: null,
            status: 'active',
        },
    ];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname.endsWith('/iarf-lms/v1/courses/11/preview-access')) {
            if (route.request().method() === 'GET')
                return route.fulfill({ json: { course_id: 11, grants: grantRows } });
            const payload = route.request().postDataJSON();
            grants.push(payload);
            const row = {
                course_id: 11,
                user_id: payload.user_id,
                display_name: 'New Grantee',
                granted_by: 501,
                created_at: '2026-09-16 10:00:00',
                expires_at: '2026-09-23 10:00:00',
                revoked_at: null,
                status: 'active',
            };
            grantRows = [...grantRows, row];
            return route.fulfill({ json: { grant: row } });
        }
        if (/\/iarf-lms\/v1\/courses\/11\/preview-access\/\d+$/.test(url.pathname)) {
            const userId = Number(url.pathname.split('/').pop());
            revokes.push(userId);
            grantRows = grantRows.map((row) =>
                row.user_id === userId
                    ? { ...row, revoked_at: '2026-09-16 10:00:00', status: 'revoked' }
                    : row,
            );
            return route.fulfill({ json: { success: true, course_id: 11, user_id: userId } });
        }
        if (url.pathname.endsWith('/iarf-lms/v1/courses/11/management/staff-candidates')) {
            const search = url.searchParams.get('search') || '';
            const users =
                search.length >= 3
                    ? [
                          {
                              id: 503,
                              display_name: 'Olive Outsider',
                              slug: 'olive',
                          },
                      ]
                    : [];
            return route.fulfill({ json: { users } });
        }
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.continue();
    });
    await page.goto(`${origin}/?managed=${managed ? 'yes' : 'no'}`);
    await page.getByRole('heading', { name: 'Draft title' }).waitFor();
    return { context, page, grants, revokes, errors };
}

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: preview trigger hidden without management permission`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { context, page, errors } = await fixture(browser, { managed: false });
            assert.equal(
                await page.getByRole('button', { name: 'Preview access', exact: true }).count(),
                0,
            );
            assert.deepEqual(errors, []);
            await context.close();
        } finally {
            await browser.close();
        }
    });

    test(`${name}: dialog lists read-only grants and copies the draft link`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { context, page, errors } = await fixture(browser);
            await page.getByRole('button', { name: 'Preview access', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Draft preview access', exact: true });
            await dialog.waitFor();
            assert.match(await dialog.textContent(), /Read-only/);
            assert.match(await dialog.textContent(), /Gus Grantee/);
            assert.match(await dialog.textContent(), /read-only draft preview only/);
            // No edit-permission conflation: the dialog never offers editing.
            assert.equal(await dialog.getByRole('button', { name: /edit/i }).count(), 0);
            const link = await dialog
                .getByLabel('Read-only draft preview link', { exact: true })
                .inputValue();
            assert.match(link, /\/courses\/11\?view=working_draft$/);
            await dialog.getByRole('button', { name: 'Copy link', exact: true }).click();
            assert.equal(await page.evaluate(() => navigator.clipboard.readText()), link);
            assert.equal(
                await dialog.getByRole('button', { name: 'Copied', exact: true }).count(),
                1,
            );
            await dialog.press('Escape');
            await dialog.waitFor({ state: 'hidden' });
            assert.deepEqual(errors, []);
            await context.close();
        } finally {
            await browser.close();
        }
    });

    test(`${name}: search, grant with duration, and revoke refresh the list`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { context, page, grants, revokes, errors } = await fixture(browser, {
                width: 390,
            });
            await page.getByRole('button', { name: 'Preview access', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Draft preview access', exact: true });
            await dialog.waitFor();
            await dialog
                .getByLabel('Find an approved Network account', { exact: true })
                .fill('oli');
            await dialog.getByRole('button', { name: /Olive Outsider/ }).click();
            await dialog.getByRole('button', { name: '30 days', exact: true }).click();
            await dialog
                .getByRole('button', { name: 'Grant read-only preview', exact: true })
                .click();
            await dialog.getByText('New Grantee').waitFor();
            assert.deepEqual(grants, [{ user_id: 503, duration_days: 30 }]);
            assert.equal(
                await dialog
                    .getByLabel('Find an approved Network account', { exact: true })
                    .inputValue(),
                '',
            );
            await dialog.getByRole('button', { name: 'Revoke', exact: true }).first().click();
            await dialog.getByRole('button', { name: 'Confirm revoke', exact: true }).click();
            await dialog.getByText('Revoked · read-only draft preview only').waitFor();
            assert.deepEqual(revokes, [502]);
            assert.match(await dialog.textContent(), /Revoked/);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            assert.deepEqual(errors, []);
            await context.close();
        } finally {
            await browser.close();
        }
    });
}
