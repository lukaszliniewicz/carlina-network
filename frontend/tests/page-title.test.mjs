import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const windows = [];
after(() => windows.forEach((window) => window.close()));

const bundle = (
    await build({
        stdin: {
            contents: `
import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { flushSync } from 'react-dom';
import PageTitle from './src/shared/navigation/PageTitle';
import { pageName, usePageTitle } from './src/shared/navigation/usePageTitle';
function Record({ names }) { usePageTitle(...names); return null; }
function App() {
    const [page, setPage] = useState({ path: window.startPath, names: null });
    window.go = (path, names = null) => flushSync(() => setPage({ path, names }));
    window.pageName = pageName;
    return <><PageTitle path={page.path} />{page.names && <Record names={page.names} />}</>;
}
flushSync(() => createRoot(document.getElementById('root')).render(<App />));`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'iife',
        write: false,
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    })
).outputFiles[0].text;

async function open(startPath, title) {
    const dom = new JSDOM(
        `<!doctype html><html><head><title>${title}</title></head><body><div id="root"></div></body></html>`,
        {
            runScripts: 'outside-only',
            url: 'https://network.invalid/',
        },
    );
    windows.push(dom.window);
    dom.window.startPath = startPath;
    dom.window.eval(wpI18nStubScript);
    dom.window.eval(bundle);
    const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
    await settle();
    return {
        title: () => dom.window.document.title,
        said: () => dom.window.document.querySelector('[aria-live]').textContent,
        pageName: () => dom.window.pageName(),
        go: async (...where) => {
            dom.window.go(...where);
            await settle();
        },
    };
}

test('the title follows the page, a record by its own name', async () => {
    const page = await open('/groups', 'Example Site');
    assert.equal(page.title(), 'Groups – Example Site');
    await page.go('/groups/readers/', [null, undefined]);
    assert.equal(page.title(), 'Groups – Example Site', 'the section, while the record loads');
    await page.go('/groups/readers/', [false, 'Readers & Writers']);
    assert.equal(page.title(), 'Readers & Writers – Example Site');
    await page.go('/groups/readers/events', ['Events', 'Readers & Writers']);
    assert.equal(page.title(), 'Events – Readers & Writers – Example Site');
    assert.equal(page.said(), 'Events – Readers & Writers');
    assert.equal(page.pageName(), 'Events – Readers & Writers', 'as a bookmark is called');
    await page.go('/admin/users');
    assert.equal(page.title(), 'User management – Example Site');
});

test('a name the server wrote stays until the page has one of its own', async () => {
    const page = await open('/courses/7', 'Kindness – Example Site');
    assert.equal(page.title(), 'Kindness – Example Site');
    await page.go('/courses/7', ['Session 1', 'Kindness']);
    assert.equal(page.title(), 'Session 1 – Kindness – Example Site');
    await page.go('/courses');
    assert.equal(page.title(), 'E-Learning Platform – Example Site');
    await page.go('/courses/7');
    assert.equal(page.title(), 'E-Learning Platform – Example Site', 'no old name on a later page');
});

test('pages of the website around the app keep their own title', async () => {
    const page = await open(null, 'About us – Example Site');
    assert.equal(page.title(), 'About us – Example Site');
    assert.equal(page.said(), '');
});
