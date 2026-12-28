import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// An address under a group or a member that no page answers ends on the not-found page, with a way
// back to the page above it. The tabs of a group still open their own pages, and a deeper address is
// not taken for a tab. The route lists mirror the ones in App.tsx; the page and its links are the real code.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const entry = `
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Outlet, Route, Routes, useLocation } from 'react-router';
import { GroupNotFoundPage, MemberNotFoundPage } from '@/shared/components/NotFoundPage';

const Page = ({ text }) => <p>{text}</p>;
const Where = () => <span data-testid="where">{useLocation().pathname}</span>;
createRoot(document.getElementById('root')).render(
    <MemoryRouter initialEntries={[window.fixture.path]}>
        <Where />
        <Routes>
            <Route path="/network/groups/:slug/*" element={<Outlet />}>
                <Route index element={<Page text="Discussion" />} />
                <Route path="home" element={<Page text="Discussion" />} />
                <Route path=":tab" element={<Page text="Custom page" />} />
                <Route path="*" element={<GroupNotFoundPage root="/network" />} />
            </Route>
            <Route path="/network/members/:slug" element={<Outlet />}>
                <Route index element={<Page text="Profile" />} />
                <Route path="activity" element={<Page text="Activity" />} />
                <Route path="*" element={<MemberNotFoundPage root="/network" />} />
            </Route>
        </Routes>
    </MemoryRouter>,
);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-not-found-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'not-found-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        loader: { '.css': 'empty' },
    });
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1,user_name:'Test member'};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error?.stack || error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    if (browser) await browser.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function open(address) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.addInitScript(
        (state) => {
            window.fixture = state;
        },
        { path: address },
    );
    await page.goto(`${origin}/`, { timeout: 30000 });
    await page.getByTestId('where').waitFor();
    return { page, errors };
}

test('an address under a group that no page answers says so, with a way back to the group', async () => {
    const { page, errors } = await open('/network/groups/roster-test/x/y');
    await page.getByText('Page not found', { exact: true }).waitFor();
    const back = page.getByRole('link', { name: 'Return to the group', exact: true });
    assert.equal(await back.getAttribute('href'), '/network/groups/roster-test');
    await back.click();
    await page.getByText('Discussion', { exact: true }).waitFor();
    assert.equal(await page.getByText('Page not found', { exact: true }).count(), 0);
    assert.deepEqual(errors, []);
    await page.close();
});

test('a tab of a group opens its own page, and a deeper address is not taken for a tab', async () => {
    const tab = await open('/network/groups/roster-test/tasks');
    await tab.page.getByText('Custom page', { exact: true }).waitFor();
    assert.equal(await tab.page.getByText('Page not found', { exact: true }).count(), 0);
    assert.deepEqual(tab.errors, []);
    await tab.page.close();

    const deeper = await open('/network/groups/roster-test/tasks/extra');
    await deeper.page.getByText('Page not found', { exact: true }).waitFor();
    assert.equal(await deeper.page.getByText('Custom page', { exact: true }).count(), 0);
    await deeper.page.close();
});

test('an address under a member that no page answers says so, with a way back to the profile', async () => {
    const { page, errors } = await open('/network/members/ann/x/y');
    await page.getByText('Page not found', { exact: true }).waitFor();
    const back = page.getByRole('link', { name: 'Return to the profile', exact: true });
    assert.equal(await back.getAttribute('href'), '/network/members/ann');
    assert.deepEqual(errors, []);
    await page.close();

    const known = await open('/network/members/ann/activity');
    await known.page.getByText('Activity', { exact: true }).waitFor();
    assert.equal(await known.page.getByText('Page not found', { exact: true }).count(), 0);
    await known.page.close();
});
