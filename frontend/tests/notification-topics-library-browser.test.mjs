import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The notification settings list the Library sharing row only where the server lists its stream,
// which it does only where the Library is installed. The coursework row saves each switch by itself and shows a
// one-click unsubscribe from its mail.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { NotificationTopics } from './src/features/directory/components/member-tabs/NotificationTopics.tsx';
const query = new URLSearchParams(location.search);
const withLibrary = query.has('library');
const stream = (label) => ({
    label,
    description: '',
    optional: true,
    configurable: true,
    enabled: true,
    source: 'preference',
    reason: '',
    preference_key: '',
    manage_url: '',
});
const streams = {
    scheduling_poll: stream('Scheduling polls'),
    ...(withLibrary ? { library_share: stream('Library sharing') } : {}),
    ...(query.has('coursework')
        ? {
              coursework: query.has('unsubscribed')
                  ? { ...stream('Coursework'), enabled: false, reason: 'unsubscribe' }
                  : stream('Coursework'),
          }
        : {}),
};
const preferences = {
    email_frequency: query.has('nomail') ? 'none' : 'daily',
    push_enabled: true,
    in_app_enabled: true,
    library_sharing: { email_enabled: true, push_enabled: true, in_app_enabled: true },
    email_subscriptions: {
        schema_version: 1,
        suppression_available: true,
        global_optional: { enabled: true },
        streams,
    },
};
window.saved = [];
const command = { mutate: (change) => window.saved.push(change), status: 'idle', isPending: false, error: null };
createRoot(document.getElementById('root')).render(
    createElement(NotificationTopics, { preferences, command, groups: [], courses: [] }),
);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-notification-topics-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'notification-topics-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'css' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url?.startsWith('/main.js')) {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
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

const open = async (query) => {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (failure) => errors.push(failure.message));
    page.setDefaultTimeout(5000);
    await page.goto(`${origin}/${query}`);
    await page
        .locator('#root')
        .getByText('Scheduling polls you organise', { exact: false })
        .first()
        .waitFor();
    return { page, errors };
};

test('without the Library the Library sharing row is not offered', async () => {
    const { page, errors } = await open('');
    try {
        assert.equal(
            await page.getByText('Library items shared with you', { exact: true }).count(),
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('with the Library the Library sharing row is offered', async () => {
    const { page, errors } = await open('?library');
    try {
        await page.getByText('Library items shared with you', { exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

const courseworkSwitches = (page) =>
    page.getByRole('group', { name: 'Coursework', exact: true }).getByRole('switch');

test('the coursework row saves each switch by itself, with push off until it is chosen', async () => {
    const { page, errors } = await open('?coursework');
    try {
        const switches = courseworkSwitches(page);
        assert.deepEqual(
            await switches.evaluateAll((rows) =>
                rows.map((row) => row.getAttribute('aria-checked') ?? String(row.checked)),
            ),
            ['true', 'false', 'true'],
        );
        for (const index of [0, 1, 2]) await switches.nth(index).click();
        assert.deepEqual(await page.evaluate(() => window.saved), [
            { coursework: { email_enabled: false } },
            { coursework: { push_enabled: true } },
            { coursework: { in_app_enabled: false } },
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a one-click unsubscribe shows the coursework mail off, and it can be switched on again', async () => {
    const { page, errors } = await open('?coursework&unsubscribed');
    try {
        const email = courseworkSwitches(page).first();
        assert.equal(await email.getAttribute('aria-checked'), 'false');
        await page
            .getByText('Paused from the unsubscribe link in an email.', { exact: true })
            .waitFor();
        await email.click();
        assert.deepEqual(await page.evaluate(() => window.saved), [
            { coursework: { email_enabled: true } },
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('with all mail off the coursework switch keeps its own choice and cannot be changed', async () => {
    const { page } = await open('?coursework&nomail');
    try {
        const email = courseworkSwitches(page).first();
        assert.equal(await email.getAttribute('aria-checked'), 'true');
        assert.equal(await email.isDisabled(), true);
    } finally {
        await page.close();
    }
});
