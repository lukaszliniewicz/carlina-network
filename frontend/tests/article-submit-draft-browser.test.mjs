import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The article form in a real browser. The API and the rich text editor are small stand-ins; the
// draft store is the real one. A text in progress stays on the device, comes back after a reload
// with its notice, is discarded on request, and is forgotten only when the server has taken it.
const root = path.resolve(import.meta.dirname, '..');
const DRAFT_KEY = 'iarf-draft:1:8:article:new';
const TITLE = 'Placeholder: a descriptive title';
let directory, server, browser, origin;

const standIns = {
    api: `
        export const submitArticle = (data) => {
            window.submitted.push(data);
            if (window.refuseNextSubmit) {
                window.refuseNextSubmit = false;
                return Promise.reject(new Error('The server was not reached.'));
            }
            return Promise.resolve({ id: window.submitted.length });
        };
    `,
    richText: `
        export default function RichTextEditor({ value, onChange }) {
            return <textarea aria-label="Article content" value={value ?? ''} onChange={(event) => onChange(event.target.value)} />;
        }
    `,
    mediaLibrary: 'export default function MediaLibraryModal() { return null; }',
};
const standInFor = {
    '@/api': 'api',
    '@/shared/components/RichTextEditor': 'richText',
    '@/shared/components/MediaLibraryModal': 'mediaLibrary',
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-article-draft-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import SubmitArticle from './src/features/directory/pages/SubmitArticle.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}><SubmitArticle /><FeedbackHost /></QueryClientProvider>
                );
            `,
            resolveDir: root,
            sourcefile: 'article-draft-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'article-draft-stand-ins',
                setup(b) {
                    b.onResolve(
                        {
                            filter: /^@\/(api|shared\/components\/(RichTextEditor|MediaLibraryModal))$/,
                        },
                        (args) => ({
                            path: standInFor[args.path],
                            namespace: 'fixture',
                        }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, (args) => ({
                        contents: standIns[args.path],
                        loader: 'tsx',
                        resolveDir: root,
                    }));
                },
            },
        ],
    });
    const page = `<!doctype html><html lang="en-GB"><head><meta charset="utf-8"></head><body><div id="root"></div><script>window.IARF_Settings={user_id:8};window.submitted=[];${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`;
    server = createServer(async (request, response) => {
        if (new URL(request.url, 'http://localhost').pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(page);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    await new Promise((resolve) => server.close(resolve));
    await rm(directory, { recursive: true, force: true });
});

async function openForm() {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto(`${origin}/network/submit-article`);
    await page.getByPlaceholder('Enter a descriptive title').waitFor();
    return { context, page };
}

const storedDraft = (page) => page.evaluate((key) => window.localStorage.getItem(key), DRAFT_KEY);

async function writeArticle(page, title, content) {
    await page.getByPlaceholder('Enter a descriptive title').fill(title);
    await page.getByLabel('Article content').fill(content);
    await page.waitForFunction((key) => window.localStorage.getItem(key) !== null, DRAFT_KEY, {
        timeout: 5000,
    });
}

test('an article in progress survives a reload until it is discarded', async () => {
    const { context, page } = await openForm();
    await writeArticle(page, TITLE, 'The first paragraph.');

    await page.reload();
    await page.getByPlaceholder('Enter a descriptive title').waitFor();
    assert.equal(await page.getByPlaceholder('Enter a descriptive title').inputValue(), TITLE);
    assert.equal(await page.getByLabel('Article content').inputValue(), 'The first paragraph.');
    await page.getByText('Kept on this device').waitFor({ timeout: 5000 });

    await page.getByRole('button', { name: 'Discard draft' }).click();
    assert.equal(await page.getByPlaceholder('Enter a descriptive title').inputValue(), '');
    assert.equal(await storedDraft(page), null);
    await context.close();
});

test('the thanks for a long article is in view, and has the focus', async () => {
    const { context, page } = await openForm();
    // A long article above a long page: with the form gone, nothing brings the reader back up.
    await page.addStyleTag({
        content: 'textarea { height: 2400px } body { padding-bottom: 3000px }',
    });
    await writeArticle(page, TITLE, 'A very long text.');
    await page.getByRole('button', { name: 'Submit for Review' }).click();
    const thanks = page.getByRole('heading', { name: 'Article Submitted!', level: 1 });
    await thanks.waitFor({ timeout: 5000 });
    const { y } = await thanks.boundingBox();
    assert.ok(y > 0 && y < page.viewportSize().height, `the thanks stand at ${y}`);
    assert.equal(await thanks.evaluate((node) => node === document.activeElement), true);
    await context.close();
});

test('a sent article is forgotten, and a refused one stays on the device', async () => {
    const { context, page } = await openForm();
    await writeArticle(page, TITLE, 'Text that is sent.');
    await page.getByRole('button', { name: 'Submit for Review' }).click();
    await page.getByText('Article Submitted!').waitFor({ timeout: 5000 });
    assert.equal(await page.evaluate(() => window.submitted.length), 1);
    assert.equal(await storedDraft(page), null, 'a sent article leaves no draft');

    await page.getByRole('button', { name: 'Submit another article' }).click();
    await page.evaluate(() => {
        window.refuseNextSubmit = true;
    });
    await writeArticle(page, 'A second article', 'Text the server refused.');
    await page.getByRole('button', { name: 'Submit for Review' }).click();
    await page.waitForFunction(() => window.submitted.length === 2, null, { timeout: 5000 });
    await page.waitForFunction(() => !document.querySelector('button[type=submit]').disabled);
    const kept = JSON.parse(await storedDraft(page));
    assert.equal(kept.value.title, 'A second article');
    assert.equal(kept.value.content, 'Text the server refused.');
    await context.close();
});

test('an article brought back from the device and sent leaves an empty form', async () => {
    const { context, page } = await openForm();
    await writeArticle(page, TITLE, 'Restored, then sent.');
    await page.reload();
    await page.getByPlaceholder('Enter a descriptive title').waitFor();
    await page.getByRole('button', { name: 'Submit for Review' }).click();
    await page.getByText('Article Submitted!').waitFor({ timeout: 5000 });
    await page.getByRole('button', { name: 'Submit another article' }).click();
    assert.equal(await page.getByPlaceholder('Enter a descriptive title').inputValue(), '');
    assert.equal(await page.getByLabel('Article content').inputValue(), '');
    assert.equal(await storedDraft(page), null);
    await context.close();
});
