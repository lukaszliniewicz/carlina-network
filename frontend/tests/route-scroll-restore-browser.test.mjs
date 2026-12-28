import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// A step back returns to the place the reader left on a page, once that page is tall enough again.
// The page is the real route-scroll hook under a router with transitions, as in the app shell.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const entry = `
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Link, Route, Routes, useLocation } from 'react-router';
import { useRouteScrollPosition } from '@/shared/navigation/useRouteScrollPosition';

function Shell({ children }) {
    useRouteScrollPosition('/network', true);
    const [dialog, setDialog] = useState(false);
    useEffect(() => {
        window.fixture.setDialog = setDialog;
    }, []);
    return (
        <>
            {children}
            {dialog && (
                <div role="dialog" aria-modal="true" style={{ position: 'fixed', inset: 0, background: 'rgba(0, 0, 0, 0.4)' }}>
                    Dialog
                </div>
            )}
        </>
    );
}

function PageA() {
    return (
        <main>
            <nav>
                <Link to="/network/b">Open B</Link> <Link to="/network/c">Open C</Link>{' '}
                <Link to="/network/b#target">Anchor</Link>
            </nav>
            <div style={{ height: 2600 }} />
        </main>
    );
}

function PageB() {
    const location = useLocation();
    const [stage, setStage] = useState(0);
    useEffect(() => {
        const first = setTimeout(() => setStage(1), window.fixture.delay);
        const second = setTimeout(() => setStage(2), window.fixture.delay + 400);
        return () => {
            clearTimeout(first);
            clearTimeout(second);
        };
    }, []);
    useEffect(() => {
        if (stage >= 1 && location.hash) {
            document.getElementById(location.hash.slice(1))?.scrollIntoView();
        }
    }, [stage, location.hash]);
    if (stage === 0) return <p>Loading</p>;
    return (
        <main>
            <nav>
                <Link to="/network/a">Open A</Link> <Link to="/network/c">Open C</Link>
            </nav>
            <h2 id="target" style={{ marginTop: 1500 }}>Target</h2>
            <div style={{ height: stage === 2 ? 3500 : 2500 }} />
        </main>
    );
}

function PageC() {
    return (
        <main>
            <nav>
                <Link to="/network/b">Open B</Link>
            </nav>
            <p>Short page</p>
        </main>
    );
}

createRoot(document.getElementById('root')).render(
    <BrowserRouter useTransitions>
        <Shell>
            <Routes>
                <Route path="/network/a" element={<PageA />} />
                <Route path="/network/b" element={<PageB />} />
                <Route path="/network/c" element={<PageC />} />
            </Routes>
        </Shell>
    </BrowserRouter>,
);
`;

const fixtureHtml = (script) =>
    `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div><script type="module" src="/${script}"></script></body></html>`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-route-scroll-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'route-scroll-entry.tsx',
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
            res.end(fixtureHtml('main.js'));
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

async function visit(pathname, delay = 300) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    page.setDefaultTimeout(5000);
    await page.addInitScript((value) => {
        window.fixture = { delay: value };
    }, delay);
    await page.goto(`${origin}${pathname}`, { timeout: 30000 });
    return page;
}

const scrollY = (page) => page.evaluate(() => Math.round(window.scrollY));
const scrollTo = (page, y) => page.evaluate((top) => window.scrollTo(0, top), y);
const pause = (page, ms) => page.waitForTimeout(ms);
// A DOM click leaves the scroll position alone; a locator click would first bring the link into view.
const follow = (page, name) =>
    page.evaluate((text) => {
        const anchor = [...document.querySelectorAll('a')].find(
            (el) => el.textContent.trim() === text,
        );
        anchor.click();
    }, name);

test('a step back returns to the place on a page that loads its content later', async () => {
    const page = await visit('/network/b');
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await scrollTo(page, 1200);
    await pause(page, 150);
    await follow(page, 'Open A');
    await page.getByRole('link', { name: 'Open B', exact: true }).waitFor();
    await page.goBack();
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 500);
    assert.equal(await scrollY(page), 1200);
    await page.close();
});

test('a new page and a step forward start at the top, and a page already drawn restores at once', async () => {
    const page = await visit('/network/a');
    await scrollTo(page, 800);
    await pause(page, 150);
    await follow(page, 'Open B');
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 150);
    assert.equal(await scrollY(page), 0);

    await scrollTo(page, 600);
    await pause(page, 150);
    await page.goBack();
    await page.getByRole('link', { name: 'Open B', exact: true }).waitFor();
    await pause(page, 100);
    assert.equal(await scrollY(page), 800);

    await page.goForward();
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 500);
    assert.equal(await scrollY(page), 0);
    await page.close();
});

test('a step back to an address with an anchor keeps the anchor, not the remembered place', async () => {
    const page = await visit('/network/a');
    await scrollTo(page, 900);
    await pause(page, 150);
    await follow(page, 'Anchor');
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 300);
    const anchored = await scrollY(page);
    assert.ok(anchored > 1000, `the anchor scrolled the target into view: ${anchored}`);

    await scrollTo(page, 300);
    await pause(page, 150);
    await follow(page, 'Open C');
    await page.getByText('Short page').waitFor();
    await page.goBack();
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 400);
    assert.equal(await scrollY(page), anchored);
    await page.close();
});

test('a dialog that is open when the content arrives stops the restore', async () => {
    const page = await visit('/network/b');
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await scrollTo(page, 1200);
    await pause(page, 150);
    await follow(page, 'Open C');
    await page.getByText('Short page').waitFor();
    await page.evaluate(() => {
        window.fixture.delay = 800;
    });
    await page.goBack();
    await page.evaluate(() => window.fixture.setDialog(true));
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 500);
    assert.ok((await scrollY(page)) < 100, 'the place was not restored under the dialog');
    await page.close();
});

test('the reader scrolling while the content loads stops the restore', async () => {
    const page = await visit('/network/b');
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await scrollTo(page, 1200);
    await pause(page, 150);
    await follow(page, 'Open C');
    await page.getByText('Short page').waitFor();
    await page.evaluate(() => {
        window.fixture.delay = 800;
    });
    await page.goBack();
    await page.mouse.wheel(0, 200);
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 500);
    assert.ok((await scrollY(page)) < 100, 'the place was not restored after the reader scrolled');
    await page.close();
});

test('the place is restored once, so a later change of the page does not move the reader', async () => {
    const page = await visit('/network/b');
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await scrollTo(page, 1200);
    await pause(page, 150);
    await follow(page, 'Open C');
    await page.getByText('Short page').waitFor();
    await page.goBack();
    await page.getByRole('heading', { name: 'Target' }).waitFor();
    await pause(page, 200);
    assert.equal(await scrollY(page), 1200);

    await scrollTo(page, 400);
    await pause(page, 1000);
    assert.equal(await scrollY(page), 400);
    await page.close();
});
