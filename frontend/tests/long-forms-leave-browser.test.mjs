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

// The longer forms ask before typed text goes: event, meeting poll, new group and group settings.
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const entry = `import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter, Route, Routes, useNavigate } from 'react-router';
import EventModal from '@/features/groups/components/EventModal';
import PollCreateModal from '@/features/polls/components/PollCreateModal';
import GroupCreate from '@/features/groups/pages/GroupCreate';
import GroupManageSettings from '@/features/groups/components/GroupManageSettings';
import { mountFeedbackSystem } from '@/shared/feedback/mountFeedbackSystem';
import { installUnsavedWorkGuard } from '@/shared/unsaved/unsavedWork';
installUnsavedWorkGuard();
mountFeedbackSystem();
const group = { id: 7, slug: 'circle', name: 'Circle', description: 'About us', status: 'private' };
const reminded = { id: 21, title: 'Winter gathering', description: '<p>Music and tea.</p>', start_date: '2027-01-10T10:00:00Z', end_date: '2027-01-10T11:00:00Z', event_timezone: 'UTC', location_type: 'online', online_link: 'https://meet.example.org/a', organiser_type: 'member_group', organiser_detail: 'Circle', category_id: 1, group_reminder_choice: '1440', group_reminder_by_admin: '1' };
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
window.reloadSettings = () => client.invalidateQueries({ queryKey: ['group-settings'] });
function Dialog({ of: Form, ...props }) {
    const [open, setOpen] = useState(true);
    return open ? <Form {...props} onClose={() => setOpen(false)} /> : <p>Closed.</p>;
}
function Start() {
    const navigate = useNavigate();
    return <button onClick={() => navigate('/network/groups/create')}>New group</button>;
}
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={client}><BrowserRouter><Routes>
        <Route path="/network/event" element={<Dialog of={EventModal} group={group} />} />
        <Route path="/network/event/21" element={<Dialog of={EventModal} group={group} event={reminded} />} />
        <Route path="/network/poll" element={<Dialog of={PollCreateModal} groupId={7} />} />
        <Route path="/network/groups/create" element={<GroupCreate />} />
        <Route path="/network/settings" element={<GroupManageSettings group={group} />} />
        <Route path="*" element={<Start />} />
    </Routes></BrowserRouter></QueryClientProvider>,
);`;
const settings = {
    name: 'Circle',
    description: 'About us',
    status: 'private',
    features: [],
    task_settings: { feed_widget_enabled: true, preview_count: 3 },
    hierarchy: { parents: [], incoming_parent_requests: [], subgroups: [] },
};

let directory, server, browser, origin;
const saves = [];
let sent;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-long-forms-'));
    await build({
        stdin: { contents: entry, sourcefile: 'entry.tsx', resolveDir: root, loader: 'tsx' },
        bundle: true,
        format: 'esm',
        splitting: true,
        outdir: directory,
        entryNames: 'main',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        loader: { '.svg': 'dataurl' },
        define: { 'process.env.NODE_ENV': '"production"', 'import.meta.env': '{}' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        const { pathname } = new URL(req.url, 'http://test');
        if (/\.(js|css)$/.test(pathname)) {
            res.setHeader(
                'Content-Type',
                pathname.endsWith('.js') ? 'text/javascript' : 'text/css',
            );
            res.end(await readFile(path.join(directory, path.basename(pathname))));
            return;
        }
        if (pathname.startsWith('/wp-json/')) {
            if (req.method !== 'GET') saves.push(pathname);
            if (req.method !== 'GET') {
                const parts = [];
                for await (const part of req) parts.push(part);
                sent = JSON.parse(Buffer.concat(parts).toString() || 'null');
            }
            res.setHeader('Content-Type', 'application/json');
            const answers = [
                [/groups\/7\/settings/, settings],
                [/iarf-cal\/v1\/categories/, [{ id: 1, category_name: 'Gatherings' }]],
            ];
            res.end(JSON.stringify(answers.find(([route]) => route.test(pathname))?.[1] ?? []));
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',nonce:'x',user_id:3,app_root:'/network'};window.wpApiSettings=window.IARF_Settings;</script><script type="module" src="/main.js"></script></body></html>`,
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

async function open(t, address) {
    saves.length = 0;
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    t.after(async () => {
        await page.close();
        assert.deepEqual(errors, []);
    });
    await page.goto(origin + address);
    return page;
}
const question = (page) => page.getByRole('alertdialog', { name: 'Leave without saving?' });
const answer = (page, name) => question(page).getByRole('button', { name, exact: true }).click();

for (const [form, address] of [
    ['event', '/network/event'],
    ['meeting poll', '/network/poll'],
])
    test(`the ${form} form closes at once when untouched, and asks once text is typed`, async (t) => {
        const page = await open(t, address);
        const title = page.locator('input[name=title]');
        const cancel = page.getByRole('button', { name: 'Cancel', exact: true }).last();
        await title.waitFor();
        await page.waitForTimeout(600);
        await cancel.click();
        await page.getByText('Closed.').waitFor();
        assert.equal(await question(page).count(), 0);

        await page.reload();
        await title.fill('Winter gathering');
        await cancel.click();
        await answer(page, 'Cancel');
        assert.equal(await title.inputValue(), 'Winter gathering');
        await cancel.click();
        await answer(page, 'Leave without saving');
        await page.getByText('Closed.').waitFor();
        assert.deepEqual(saves, []);
    });

test('a group event keeps its reminder rule when something else is edited', async (t) => {
    const page = await open(t, '/network/event/21');
    await page.locator('input[name=title]').fill('Winter gathering, new title');
    await page
        .getByRole('button', { name: /^(Save|Update)/ })
        .last()
        .click();
    await page.getByText('Closed.').waitFor();
    assert.deepEqual(
        [sent.title, sent.group_reminder_choice],
        ['Winter gathering, new title', '1440'],
    );
});

test('the new group form asks once when Cancel goes back', async (t) => {
    const page = await open(t, '/network/');
    const start = page.getByRole('button', { name: 'New group' });
    const name = page.locator('input[name=name]');
    const cancel = page.getByRole('button', { name: 'Cancel', exact: true });
    await start.click();
    await cancel.click();
    await start.click();
    await name.fill('Readers');
    await cancel.click();
    await answer(page, 'Cancel');
    assert.equal(await name.inputValue(), 'Readers');
    await cancel.click();
    await answer(page, 'Leave without saving');
    await start.waitFor();
    await page.waitForTimeout(300);
    assert.equal(await question(page).count(), 0);
});

test('group settings keep typed text when they are read again, and are clean once saved', async (t) => {
    const page = await open(t, '/network/settings');
    const name = page.locator('input[name=name]');
    const asks = () =>
        page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
    await name.waitFor();
    await page.waitForTimeout(400);
    assert.equal(await asks(), false);
    await name.fill('Circle of readers');
    assert.equal(await asks(), true);
    settings.description = 'Changed by somebody else';
    await page.evaluate(() => window.reloadSettings());
    await page.waitForTimeout(400);
    assert.equal(await name.inputValue(), 'Circle of readers');

    settings.name = 'Circle of readers';
    await page.getByRole('button', { name: /^Save/ }).click();
    await page.getByText('Settings updated', { exact: true }).waitFor();
    await page.waitForTimeout(400);
    assert.equal(saves.length, 1);
    assert.equal(await name.inputValue(), 'Circle of readers');
    assert.equal(await asks(), false);
});
