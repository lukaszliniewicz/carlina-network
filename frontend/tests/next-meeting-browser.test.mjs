import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdir, mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import { connectedServices, isSettingsRead } from './helpers/connected-services.mjs';

// The whole meetings page with a real address, because the step from a meeting to the form changes it.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const evidence = path.join(root, 'e2e/test-results/next-meeting');
let directory, server, browser, origin;

const entry = `
import React from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Outlet, Route, Routes } from 'react-router';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { AppearanceProvider } from './src/shared/appearance/AppearanceContext';
import GroupMeetings from './src/features/groups/pages/GroupMeetings';
const group = { id: 42, name: 'Council', slug: 'council', status: 'private', user_status: { is_admin: !location.search.includes('member') } };
const Shell = () => <Outlet context={{ group, accessMode: 'full_group' }} />;
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <AppearanceProvider owner={document.getElementById('owner')}>
            <BrowserRouter useTransitions>
                <Routes><Route element={<Shell />}><Route path="/network/groups/council/meetings/*" element={<GroupMeetings />} /></Route></Routes>
            </BrowserRouter>
        </AppearanceProvider>
    </QueryClientProvider>,
);`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-next-meeting-'));
    await mkdir(evidence, { recursive: true });
    await build({
        stdin: { contents: entry, sourcefile: 'next-meeting.tsx', resolveDir: root, loader: 'tsx' },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const names = (await readdir(path.join(root, 'dist/assets'))).filter((f) => f.endsWith('.css'));
    const styles = await Promise.all(
        names.map((f) => readFile(path.join(root, 'dist/assets', f), 'utf8')),
    );
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            return res.end(await readFile(path.join(directory, 'main.js')));
        }
        if (req.url === '/style.css') {
            res.setHeader('Content-Type', 'text/css');
            return res.end(styles.join('\n'));
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en" data-iarf-mode="light"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/style.css"></head><body><div id="owner" class="iarf-network-scope"><div id="root"></div></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:11,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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

const meeting = {
    id: 31,
    group_id: 42,
    type_id: 0,
    title: 'Trustees, December',
    description: 'Monthly call',
    announcement: '',
    status: 'scheduled',
    start_at: '2026-12-20T15:00:00+00:00',
    ends_at: '2026-12-20T16:30:00+00:00',
    phase: 'past',
    timezone: 'Europe/Warsaw',
    duration_minutes: 90,
    scheduling_poll_id: 0,
    zoom_join_url: 'https://zoom.example/j/123',
    zoom_passcode: 'secret',
    zoom_created: true,
    storage_provider: 'gdrive',
    calendar_category_id: 0,
    export_to_calendar: false,
    calendar_audience: 'network_members',
    share_zoom_with_calendar: true,
    notify_all: false,
    publish_activity: true,
    can_manage: true,
    notification_audience: 'group',
    artifacts: [],
};

async function open({
    phone = false,
    member = false,
    changes = {},
    participantsFail = false,
    address = '/31',
} = {}) {
    const page = await browser.newPage({
        viewport: phone ? { width: 390, height: 844 } : { width: 1280, height: 900 },
        locale: 'en-GB',
        timezoneId: 'Europe/Warsaw',
    });
    page.setDefaultTimeout(10_000);
    await page.clock.setFixedTime(new Date('2026-12-27T18:00:00Z'));
    const state = { created: [], errors: [], participantReads: 0, memberChanged: false };
    page.on('pageerror', (error) => state.errors.push(error.message));
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const { pathname, searchParams } = new URL(request.url());
        const send = (data, status = 200) =>
            route.fulfill({
                status,
                contentType: 'application/json',
                body: JSON.stringify(data),
            });
        const base = '/wp-json/iarf/v1/groups/42';
        if (pathname === `${base}/meeting-drafts` && request.method() === 'POST') {
            const { idempotency_key: _key, ...payload } = request.postDataJSON();
            state.created.push(payload);
            return send(
                {
                    id: 5,
                    draft_id: 5,
                    group_id: 42,
                    revision: 1,
                    state: 'draft',
                    payload,
                    publication_operation_id: null,
                    published_meeting_id: null,
                    updated_at: '2026-12-27T18:00:00+00:00',
                    updated_by: 11,
                },
                201,
            );
        }
        if (pathname === `${base}/meeting-drafts`)
            return send({ items: [], has_more: false, page: 1, per_page: 25 });
        if (pathname === `${base}/meetings/31/participants`) {
            state.participantReads += 1;
            if (participantsFail) return send({ code: 'broken', message: 'Broken.' }, 500);
            return send([
                { user_id: 21, name: 'Ada Member', role: 'participant', status: 'invited' },
                { user_id: 99, name: 'Outside Guest', role: 'participant', status: 'invited' },
            ]);
        }
        if (pathname === `${base}/meetings/31`) return send({ ...meeting, ...changes });
        if (pathname === `${base}/meetings`) return send([]);
        if (pathname === `${base}/meeting-types`) return send([]);
        if (pathname === `${base}/settings`)
            return send({
                gdrive_folders: [{ id: 'root', name: 'Council files' }],
                meeting_gdrive_parent: { id: 'root', name: 'Council files' },
            });
        if (isSettingsRead(pathname)) return send(connectedServices);
        // BuddyPress leaves people who have never been active out of its default list.
        if (
            pathname.endsWith('/buddypress/v1/members') &&
            searchParams.get('type') !== 'alphabetical'
        )
            return send([]);
        if (pathname.endsWith('/buddypress/v1/members'))
            return send([
                { id: 21, name: 'Ada Member', mention_name: 'ada' },
                { id: 99, name: 'Outside Guest', mention_name: 'guest' },
            ]);
        if (pathname.includes('/attendance/'))
            return send({ code: 'attendance_not_found', message: 'Not found.' }, 404);
        if (pathname.endsWith('/categories')) return send([]);
        return send({});
    });
    await page.goto(
        `${origin}/network/groups/council/meetings${address}${member ? '?member' : ''}`,
    );
    return { page, state };
}
const next = (page) => page.getByRole('button', { name: 'Schedule the next one', exact: true });
const form = (page) => page.getByRole('dialog', { name: 'New meeting draft' });
const starts = (page) => page.getByLabel('Meeting date and time', { exact: true });

for (const phone of [false, true]) {
    test(`a meeting opens the form of the next one, filled in, on a ${phone ? 'phone' : 'desktop'}`, async () => {
        const { page, state } = await open({ phone });
        await page.getByRole('dialog', { name: 'Trustees, December' }).waitFor();
        const name = phone ? 'phone' : 'desktop';
        await page.screenshot({ path: path.join(evidence, `meeting-${name}.png`) });
        await next(page).click();
        await form(page).waitFor();
        assert.equal(await page.getByRole('dialog', { name: 'Trustees, December' }).count(), 0);
        assert.equal(
            await page.evaluate(() => location.pathname),
            '/network/groups/council/meetings',
        );
        await page
            .getByText('Filled in from the meeting of 20 December 2026', { exact: false })
            .waitFor();
        assert.equal(
            await page.getByLabel('Meeting title', { exact: true }).inputValue(),
            'Trustees, December',
        );
        assert.equal(await starts(page).inputValue(), '2027-01-17T16:00');
        await page.getByText('Outside Guest', { exact: true }).waitFor();
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
            true,
        );
        await page.getByRole('group', { name: 'Suggested days' }).scrollIntoViewIfNeeded();
        await page.screenshot({ path: path.join(evidence, `form-${name}.png`) });

        const monthly = page.getByRole('button', { name: /17 January.*monthly/ });
        const fortnightly = page.getByRole('button', { name: /3 January.*every two weeks/ });
        assert.equal(await monthly.getAttribute('aria-pressed'), 'true');
        await starts(page).fill('2027-01-17T18:30');
        await fortnightly.click();
        assert.equal(await starts(page).inputValue(), '2027-01-03T18:30');
        assert.equal(await fortnightly.getAttribute('aria-pressed'), 'true');
        assert.equal(await monthly.getAttribute('aria-pressed'), 'false');

        await page.getByRole('button', { name: 'Save draft', exact: true }).click();
        await page.getByText('Saved · Revision 1', { exact: false }).waitFor();
        assert.equal(state.created.length, 1);
        assert.equal(state.created[0].start_at, '2027-01-03T17:30:00.000Z');
        assert.deepEqual(state.created[0].participant_user_ids, [21, 99]);
        assert.equal(state.created[0].generate_zoom, true);
        assert.equal(state.created[0].zoom_join_url, '');
        assert.deepEqual(state.errors, []);
        await page.close();
    });
}

test('an untouched form closes without a question, and Back closes it too', async () => {
    const { page, state } = await open();
    await next(page).click();
    await form(page).waitFor();
    await page.getByRole('button', { name: 'Close meeting draft' }).click();
    await form(page).waitFor({ state: 'detached' });
    assert.equal(await page.getByRole('alertdialog').count(), 0);
    // The ordinary button still gives an empty form afterwards.
    await page.getByRole('button', { name: 'New meeting', exact: true }).click();
    await form(page).waitFor();
    assert.equal(await page.getByLabel('Meeting title', { exact: true }).inputValue(), '');
    assert.equal(await page.getByText('Filled in from', { exact: false }).count(), 0);
    await page.goBack();
    await form(page).waitFor({ state: 'detached' });
    assert.equal(await page.evaluate(() => location.pathname), '/network/groups/council/meetings');
    await page.goBack();
    await page.getByRole('dialog', { name: 'Trustees, December' }).waitFor();
    assert.equal(await form(page).count(), 0);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('a second press, with everything already loaded, puts the keyboard into the form', async () => {
    const { page, state } = await open();
    const dialogs = () =>
        page.evaluate(() => {
            window.mostDialogs = 0;
            new MutationObserver(() => {
                const open = document.querySelectorAll('[role="dialog"]').length;
                window.mostDialogs = Math.max(window.mostDialogs, open);
            }).observe(document.body, { childList: true, subtree: true });
        });
    await next(page).click();
    await form(page).waitFor();
    await page.getByRole('button', { name: 'Close meeting draft' }).click();
    await form(page).waitFor({ state: 'detached' });
    await page.goBack();
    await dialogs();
    await next(page).click();
    await form(page).waitFor();
    await page.waitForTimeout(300);
    assert.equal(
        await form(page).evaluate((dialog) => dialog.contains(document.activeElement)),
        true,
    );
    assert.equal(await page.evaluate(() => window.mostDialogs), 1);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('a changed form asks before it closes, and another member finds it empty', async () => {
    const { page, state } = await open();
    await next(page).click();
    await form(page).waitFor();
    await page.getByLabel('Meeting title', { exact: true }).fill('Trustees, January');
    await page.getByRole('button', { name: 'Close meeting draft' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Keep editing' }).click();
    await page.evaluate(() =>
        window.dispatchEvent(
            new CustomEvent('iarf-api-failure', { detail: { memberChanged: true } }),
        ),
    );
    await page.getByText('the text on this page was cleared', { exact: false }).waitFor();
    const text = await form(page).innerText();
    for (const copied of ['Trustees', '20 December', 'Outside Guest'])
        assert.equal(text.includes(copied), false, copied);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('it is offered to those who run the meetings, for a meeting that has a date', async () => {
    const asMember = await open({ member: true });
    await asMember.page.getByRole('dialog', { name: 'Trustees, December' }).waitFor();
    assert.equal(await next(asMember.page).count(), 0);
    await asMember.page.close();
    const polled = await open({
        changes: { start_at: null, status: 'polling', scheduling_poll_id: 12 },
    });
    await polled.page.getByRole('dialog', { name: 'Trustees, December' }).waitFor();
    assert.equal(await next(polled.page).count(), 0);
    await polled.page.close();
});

test('when the people cannot be read the form does not open without them', async () => {
    const { page, state } = await open({ participantsFail: true });
    await next(page).click();
    await page.getByText('The next meeting could not be prepared', { exact: false }).waitFor();
    assert.equal(await form(page).count(), 0);
    assert.deepEqual(state.errors, []);
    await page.close();
});
