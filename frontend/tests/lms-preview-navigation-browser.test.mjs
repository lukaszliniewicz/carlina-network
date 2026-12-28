import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-preview-navigation-'));
    await build({
        stdin: {
            contents: `
    import React from 'react';import {createRoot} from 'react-dom/client';
    import {BrowserRouter,Routes,Route,Link,useLocation} from 'react-router';
    import {QueryClient,QueryClientProvider,useQueryClient} from '@tanstack/react-query';
    import {CourseProvider} from './src/features/lms/pages/CourseView/CourseContext.tsx';
    import {useCourseContext} from './src/features/lms/pages/CourseView/courseContextState.ts';
    import {preserveCourseContentLanguage} from './src/features/lms/pages/CourseView/contentLanguagePreference.ts';
    const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
    function Content(){const c=useCourseContext();const location=useLocation();const qc=useQueryClient();return <>
      <p data-testid="course">{c.isLoading?'Loading':c.course?.title||'Unavailable'}</p>
      <output data-testid="rights">{JSON.stringify({enrolled:c.isEnrolled,manage:c.canManageCourse,content:c.hasFullAccess,discussion:c.canJoinDiscussion,participants:c.canViewParticipants,notifications:c.canManageNotifications,enroll:c.canEnroll})}</output>
      <Link to="/network/courses/42?lang=en">Published</Link>
      <Link to="/network/courses/42?view=working_draft&lang=en">Preview</Link>
      <Link to={preserveCourseContentLanguage('/network/courses/42/content#session',location.search)}>Content</Link>
      <button onClick={()=>qc.invalidateQueries({queryKey:['lms-course']})}>Check access</button>
    </>;}
    createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><BrowserRouter><Routes><Route path="/network/courses/:id/:tab?" element={<CourseProvider><Content/></CourseProvider>}/></Routes></BrowserRouter></QueryClientProvider>);
    `,
            resolveDir: root,
            sourcefile: 'preview-navigation-entry.tsx',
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
    server = createServer(async (req, res) => {
        if (new URL(req.url, 'http://localhost').pathname === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            '<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div><script>' +
                wpI18nStubScript +
                'window.IARF_Settings={nonce:"fixture",user_id:1,rest_url:location.origin+"/wp-json/"};</script><script type="module" src="/main.js"></script></body></html>',
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
});
after(async () => {
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: explicit preview survives navigation, is read-only, and cannot pollute published cache`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const page = await browser.newPage();
            let revoked = false;
            const reads = [],
                errors = [];
            page.on('pageerror', (e) => errors.push(String(e)));
            await page.route('**/*', async (route) => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) return route.abort();
                if (url.pathname.endsWith('/iarf-lms/v1/courses/42')) {
                    assert.equal(route.request().method(), 'GET');
                    reads.push(Object.fromEntries(url.searchParams));
                    const preview = url.searchParams.get('view') === 'working_draft';
                    if (preview && revoked)
                        return route.fulfill({
                            status: 403,
                            json: { message: 'Preview access revoked' },
                        });
                    return route.fulfill({
                        json: {
                            id: 42,
                            title: preview ? 'Unpublished draft' : 'Published title',
                            source_language: 'en',
                            resolved_language: 'en',
                            is_draft_preview: preview,
                            read_only_preview: preview,
                            is_enrolled: true,
                            is_instructor: false,
                            capabilities: {
                                can_view_content: true,
                                can_manage_course: false,
                                can_join_discussion: true,
                                can_view_participants: true,
                                can_manage_notifications: true,
                                can_enroll: true,
                            },
                        },
                    });
                }
                if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
                return route.continue();
            });
            await page.goto(`${origin}/network/courses/42?lang=en`);
            await page.getByText('Published title', { exact: true }).waitFor();
            await page.getByRole('link', { name: 'Preview', exact: true }).click();
            await page.getByText('Unpublished draft', { exact: true }).waitFor();
            assert.deepEqual(JSON.parse(await page.getByTestId('rights').textContent()), {
                enrolled: false,
                manage: false,
                content: true,
                discussion: false,
                participants: false,
                notifications: false,
                enroll: false,
            });
            const href = await page
                .getByRole('link', { name: 'Content', exact: true })
                .getAttribute('href');
            const nav = new URL(href, origin);
            assert.equal(nav.searchParams.get('view'), 'working_draft');
            assert.equal(nav.searchParams.get('lang'), 'en');
            assert.equal(nav.hash, '#session');
            await page.getByRole('link', { name: 'Content', exact: true }).click();
            await page.getByText('Unpublished draft', { exact: true }).waitFor();
            await page.getByRole('link', { name: 'Published', exact: true }).click();
            await page.getByText('Published title', { exact: true }).waitFor();
            assert.equal(await page.getByText('Unpublished draft', { exact: true }).count(), 0);
            await page.getByRole('link', { name: 'Preview', exact: true }).click();
            await page.getByText('Unpublished draft', { exact: true }).waitFor();
            revoked = true;
            await page.getByRole('button', { name: 'Check access' }).click();
            await page.getByText('Unavailable', { exact: true }).waitFor();
            assert.equal(await page.getByText('Unpublished draft', { exact: true }).count(), 0);
            assert.ok(reads.some((r) => r.view === 'working_draft'));
            assert.ok(reads.some((r) => r.view === undefined));
            assert.deepEqual(errors, []);
        } finally {
            await browser.close();
        }
    });
}
