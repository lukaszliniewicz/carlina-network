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
let directory, server, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-cover-discard-'));
    await build({
        stdin: {
            contents: `
        import {createRoot} from 'react-dom/client';
        import {QueryClient,QueryClientProvider,useQuery} from '@tanstack/react-query';
        import {BrowserRouter} from 'react-router';
        import CourseCoverSettings from './src/features/lms/components/CourseCoverSettings.tsx';
        import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
        function Panel() {
          const { data: course } = useQuery({
            queryKey: ['lms-course', 42],
            queryFn: () => fetch('/wp-json/iarf-lms/v1/courses/42').then((response) => response.json()),
          });
          if (!course) return null;
          return <CourseCoverSettings course={course} getPreviewAspectRatio={() => 16 / 9} onHeaderPreviewChange={() => {}} />;
        }
        createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><BrowserRouter>
          <Panel />
        </BrowserRouter><FeedbackHost /></QueryClientProvider>);
      `,
            resolveDir: root,
            sourcefile: 'cover-discard-entry.tsx',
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
                    )}<link rel="stylesheet" href="/main.css"></head><body><main class="iarf-network iarf-app--network" style="max-width:720px;margin:auto;padding:16px"><div id="root"></div></main><script>${wpI18nStubScript}window.IARF_Settings={nonce:'fixture',user_id:1,rest_url:location.origin+'/wp-json/'};</script><script type="module" src="/main.js"></script></body></html>`,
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

/**
 * The cover panel of a course, over a scripted course API with the server's revision rule:
 * a save made from a revision other than the course's current one is refused with 409.
 */
async function fixture(browser) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const state = {
        revision: 3,
        course: { header_layout: 'immersive' },
        writes: [],
    };
    const course = () => ({
        id: 42,
        title: 'Intro course',
        slug: 'intro-course',
        type: 'course',
        content_revision: state.revision,
        header_layout: state.course.header_layout,
        header_image_fit: 'contain',
        cover_mode: 'fixed',
        image_url: '',
        image_attachment_id: 0,
        image_position: { x: 50, y: 50 },
        catalogue_image_url: '',
        catalogue_image_position: { x: 50, y: 50 },
        capabilities: { can_manage_course: true, can_publish: false },
    });
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname.endsWith('/iarf-lms/v1/courses/42')) {
            if (request.method() === 'GET') return route.fulfill({ json: course() });
            if (request.method() === 'PUT') {
                const body = request.postDataJSON();
                state.writes.push(body);
                if (body.expected_revision !== state.revision)
                    return route.fulfill({
                        status: 409,
                        json: {
                            code: 'course_revision_conflict',
                            message: 'The course changed after it was read.',
                            data: {
                                status: 409,
                                expected_revision: body.expected_revision,
                                content_revision: state.revision,
                            },
                        },
                    });
                state.revision += 1;
                if (body.header_layout) state.course.header_layout = body.header_layout;
                return route.fulfill({ json: { id: 42, content_revision: state.revision } });
            }
        }
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.continue();
    });
    await page.goto(`${origin}/`);
    return { page, state, errors };
}

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: a save that conflicts says to discard; discarding lets the next save go through`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const { page, state, errors } = await fixture(browser);
            const saveDraft = page.getByRole('button', { name: 'Save Draft', exact: true });
            await saveDraft.waitFor();
            // Somebody else saves the course while this panel is open.
            state.revision = 4;
            await page.getByRole('radio', { name: 'Split', exact: true }).check();
            await saveDraft.click();
            const alert = page.getByRole('alert');
            await alert.getByText('The course changed after it was read.').waitFor();
            assert.match(await alert.innerText(), /Discard changes/);
            await page.getByRole('button', { name: 'Discard changes', exact: true }).click();
            await alert.waitFor({ state: 'detached' });
            assert.equal(await saveDraft.isDisabled(), true, 'nothing is left to save');
            assert.equal(
                await page
                    .getByRole('radio', { name: 'Immersive (default)', exact: true })
                    .isChecked(),
                true,
                'the trial layout is dropped',
            );
            await page.getByRole('radio', { name: 'Split', exact: true }).check();
            await saveDraft.click();
            await page.getByText('Changes saved to draft.').first().waitFor();
            assert.deepEqual(
                state.writes.map((write) => write.expected_revision),
                [3, 4],
                'the second save names the revision the course has now',
            );
            assert.equal(state.course.header_layout, 'split');
            assert.deepEqual(errors, []);
        } finally {
            await browser.close();
        }
    });
}
