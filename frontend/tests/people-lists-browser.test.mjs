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

// The lists of people and posts that used to end too early, on their real pages: a member's friends and the requests
// that wait, a member's older posts, a group's members, and the discussions of a theme.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const evidence = path.join(root, 'e2e/test-results/people-lists');
let directory, server, browser, origin;

const entry = `
import React from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Outlet, Route, Routes } from 'react-router';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { AppearanceProvider } from './src/shared/appearance/AppearanceContext';
import { mountFeedbackSystem } from './src/shared/feedback/mountFeedbackSystem';
import { RouteLoadingSessionProvider } from './src/shared/components/RouteLoadingSessionProvider';
import MemberView from './src/features/directory/pages/MemberView';
import { MemberFriends } from './src/features/directory/components/member-tabs/MemberFriends';
import { MemberActivity } from './src/features/directory/components/member-tabs/MemberActivity';
import GroupMembers from './src/features/groups/pages/GroupMembers';
import TopicList from './src/features/activity/components/TopicList';
mountFeedbackSystem();
const group = { id: 42, name: 'Council', slug: 'council', total_member_count: 3, user_status: { is_admin: false } };
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <AppearanceProvider owner={document.getElementById('owner')}>
            <BrowserRouter><RouteLoadingSessionProvider>
                <Routes>
                    <Route path="/network/members/:slug" element={<MemberView />}>
                        <Route index element={<p>About</p>} />
                        <Route path="friends" element={<MemberFriends />} />
                        <Route path="activity" element={<MemberActivity />} />
                    </Route>
                    <Route element={<Outlet context={{ group, accessMode: 'full_group' }} />}>
                        <Route path="/network/groups/council/members" element={<GroupMembers />} />
                    </Route>
                    <Route path="/network/topics" element={<TopicList theme="general" onSelectTopic={() => {}} onNewTopic={() => {}} />} />
                </Routes>
            </RouteLoadingSessionProvider></BrowserRouter>
        </AppearanceProvider>
    </QueryClientProvider>,
);`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-people-lists-'));
    await mkdir(evidence, { recursive: true });
    await build({
        stdin: { contents: entry, sourcefile: 'people-lists.tsx', resolveDir: root, loader: 'tsx' },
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
            `<!doctype html><html lang="en" data-iarf-mode="light"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/style.css"></head><body><div id="owner" class="iarf-network iarf-network-scope"><div id="root"></div></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:11,user_name:'Mary',app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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

const person = (id, name) => ({
    id,
    name,
    slug: `m${id}`,
    mention_name: `m${id}`,
    avatar_urls: {},
});
const ask = (id, name, card = 'Hungary') => ({
    id,
    user_id: 100 + id,
    name,
    slug: `m${100 + id}`,
    avatar: '',
    card: card ? [{ label: card, icon: 'users' }] : [],
    date: '2026-07-04T14:53:19+00:00',
});
const post = (id) => ({
    id,
    user_id: 11,
    user: person(11, 'Mary'),
    component: 'activity',
    type: 'activity_update',
    content: { rendered: `<p>Post number ${id}</p>` },
    date: '2026-07-04T14:53:19',
    date_gmt: '2026-07-04T14:53:19',
    comments: [],
});
const topic = (id) => ({
    title: `Discussion ${id}`,
    group_id: 0,
    post_count: 2,
    last_active_iso: '2026-12-01T10:00:00+00:00',
});
const range = (from, to, make) => Array.from({ length: to - from + 1 }, (_, i) => make(from + i));

async function open(
    address,
    { phone = false, requests = [], friends = [], refuse = false, withdrawn = false } = {},
) {
    const page = await browser.newPage({
        viewport: phone ? { width: 390, height: 844 } : { width: 1280, height: 900 },
        locale: 'en-GB',
        timezoneId: 'Europe/Warsaw',
    });
    page.setDefaultTimeout(10_000);
    const state = {
        sent: [],
        asked: [],
        errors: [],
        requests: [...requests],
        friends: [...friends],
    };
    page.on('pageerror', (error) => state.errors.push(error.message));
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const { pathname, searchParams } = new URL(request.url());
        const send = (data, { status = 200, total } = {}) =>
            route.fulfill({
                status,
                contentType: 'application/json',
                headers: total
                    ? {
                          'x-wp-total': String(total),
                          'x-wp-totalpages': String(
                              Math.ceil(total / Number(searchParams.get('per_page'))),
                          ),
                      }
                    : {},
                body: JSON.stringify(data),
            });
        const paged = (list) => {
            const size = Number(searchParams.get('per_page'));
            const start = (Number(searchParams.get('page') || 1) - 1) * size;
            return send(list.slice(start, start + size), { total: list.length });
        };
        const name = pathname.replace('/wp-json/', '');
        if (/^iarf\/v1\/friends\/(accept|remove)$/.test(name)) {
            const { friend_id: id, request_only: onlyRequest } = request.postDataJSON();
            state.sent.push([name.split('/').pop(), id, ...(onlyRequest ? ['request'] : [])]);
            if (refuse) return send({ code: 'failed', message: '' }, { status: 500 });
            if (withdrawn) {
                state.requests = [];
                return send(
                    { code: 'not_found', message: 'This friend request has been withdrawn.' },
                    { status: 404 },
                );
            }
            const answered = state.requests.find((item) => item.user_id === id);
            state.requests = state.requests.filter((item) => item !== answered);
            if (name.endsWith('accept')) state.friends.push(person(id, answered?.name ?? 'Cy'));
            return send({ success: true });
        }
        if (name === 'iarf/v1/members/me/friend-requests') return send(state.requests);
        if (name === 'iarf/v1/members/me/group-invites') return send([]);
        if (name === 'buddypress/v1/members') {
            // BuddyPress leaves people who have never been active out of its default list.
            if (searchParams.get('type') !== 'alphabetical') return send([]);
            assert.equal(searchParams.get('user_id'), '11');
            return paged(state.friends);
        }
        if (name === 'buddypress/v1/activity') return paged(range(1, 25, post));
        if (name === 'buddypress/v1/groups/42/members') {
            const term = searchParams.get('search');
            state.asked.push(term);
            const size = page.url().includes('small') ? 20 : 45;
            const all = range(1, size, (id) =>
                person(id, id === 44 ? 'Zofia Last' : `Member ${id}`),
            );
            return paged(term ? all.filter((one) => one.name.toLowerCase().includes(term)) : all);
        }
        if (name === 'iarf/v1/activity/topics') return paged(range(1, 53, topic));
        if (name.startsWith('iarf/v1/members/'))
            return send({
                ...person(name.endsWith('mary') ? 11 : 103, name.endsWith('mary') ? 'Mary' : 'Cy'),
                friendship_status: name.endsWith('mary')
                    ? null
                    : state.requests.length
                      ? 'awaiting_response'
                      : 'not_friends',
                xprofile_groups: [],
                extended: {},
            });
        return send({});
    });
    await page.goto(`${origin}/network/${address}`);
    return { page, state };
}
const button = (page, name) => page.getByRole('button', { name, exact: true });
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth);

for (const phone of [false, true]) {
    test(`friend requests can be accepted and declined on a ${phone ? 'phone' : 'desktop'}`, async () => {
        const { page, state } = await open('members/mary/friends', {
            phone,
            requests: [ask(1, 'Ada Member'), ask(2, 'Bea Asker', '')],
            friends: [person(50, 'Dora Friend')],
        });
        await page.getByRole('heading', { name: 'Friend requests' }).waitFor();
        await page.getByText('Sent on 4 July 2026').first().waitFor();
        await page.getByText('Dora Friend').waitFor();
        await page.getByText('2 requests', { exact: true }).first().waitFor({ state: 'attached' });
        assert.equal(await fits(page), true);
        await page.screenshot({
            path: path.join(evidence, `requests-${phone ? 'phone' : 'desktop'}.png`),
        });

        await button(page, 'Accept the request from Ada Member').click();
        await page.getByText('You and Ada Member are now friends.').last().waitFor();
        await button(page, 'Accept the request from Ada Member').waitFor({ state: 'detached' });
        // The new friend joins the list below, and the keyboard is left where the answer was given.
        await page.getByRole('link', { name: 'Ada Member' }).waitFor();
        assert.equal(await page.evaluate(() => document.activeElement?.tagName), 'DIV');

        await button(page, 'Decline the request from Bea Asker').click();
        await page.getByText('Request declined. Bea Asker is not told.').last().waitFor();
        await page.getByRole('heading', { name: 'Friend requests' }).waitFor({ state: 'detached' });
        assert.equal(await page.getByRole('link', { name: 'Bea Asker' }).count(), 0);
        assert.deepEqual(state.sent, [
            ['accept', 101],
            ['remove', 102, 'request'],
        ]);
        assert.deepEqual(state.errors, []);
        await page.close();
    });
}

test('many requests leave room for the friends, and a refused answer keeps the request', async () => {
    const { page, state } = await open('members/mary/friends', {
        requests: range(1, 8, (id) => ask(id, `Asker ${id}`)),
        friends: range(200, 252, (id) => person(id, `Friend ${id}`)),
        refuse: true,
    });
    await page.getByText('Friend 200').waitFor();
    const accepts = page.getByRole('button', { name: /^Accept the request/ });
    assert.equal(await accepts.count(), 5);
    await button(page, 'Show all 8 requests').click();
    assert.equal(await accepts.count(), 8);

    assert.equal(await page.getByText('Friend 252').count(), 0);
    await button(page, 'Load More').click();
    await page.getByText('Friend 252').waitFor();
    assert.equal(await button(page, 'Load More').count(), 0);

    await accepts.first().click();
    await page
        .getByText('This friendship could not be changed. Please try again.')
        .last()
        .waitFor();
    assert.equal(await accepts.count(), 8);
    assert.equal(await accepts.first().isEnabled(), true);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('a request that was withdrawn in the meantime leaves the list', async () => {
    const { page, state } = await open('members/mary/friends', {
        requests: [ask(1, 'Ada Member')],
        withdrawn: true,
    });
    await button(page, 'Accept the request from Ada Member').click();
    await page.getByText('This friend request has been withdrawn.').last().waitFor();
    await page.getByRole('heading', { name: 'Friend requests' }).waitFor({ state: 'detached' });
    assert.deepEqual(state.errors, []);
    await page.close();
});

test('a request can be declined on the profile of the person who sent it', async () => {
    const { page, state } = await open('members/cy', { requests: [ask(3, 'Cy')] });
    await button(page, 'Accept friend request').waitFor();
    await page.screenshot({ path: path.join(evidence, 'profile.png') });
    await button(page, 'Decline friend request').click();
    await button(page, 'Add Friend').waitFor();
    assert.deepEqual(state.sent, [['remove', 103, 'request']]);
    assert.deepEqual(state.errors, []);
    await page.close();
});

test("a member's older posts can be loaded", async () => {
    const { page, state } = await open('members/mary/activity');
    await page.getByText('Post number 20', { exact: true }).waitFor();
    assert.equal(await page.getByText('Post number 21', { exact: true }).count(), 0);
    await button(page, 'Load More').click();
    await page.getByText('Post number 25', { exact: true }).waitFor();
    assert.equal(await button(page, 'Load More').count(), 0);
    assert.deepEqual(state.errors, []);
    await page.close();
});

for (const phone of [false, true]) {
    test(`a group's members can be searched on a ${phone ? 'phone' : 'desktop'}`, async () => {
        const { page, state } = await open('groups/council/members', { phone });
        const field = page.getByRole('searchbox', { name: "Search this group's members" });
        await page.getByRole('heading', { name: 'Member 20', exact: true }).waitFor();
        await field.pressSequentially('zofia', { delay: 20 });
        await page.getByText('1 member found').waitFor();
        await page.getByRole('heading', { name: 'Zofia Last' }).waitFor();
        assert.equal(await page.getByRole('heading', { name: 'Member 20' }).count(), 0);
        assert.equal(await field.evaluate((input) => input === document.activeElement), true);
        assert.deepEqual(state.asked, [null, 'zofia'], 'one request for the whole word');
        // Letters may come as fast as the keyboard sends them, and in the middle of the text.
        await field.press('Home');
        await page.keyboard.type('Dr X and ');
        assert.equal(await field.inputValue(), 'Dr X and zofia');
        await page.getByText('0 members found').waitFor();
        await field.fill('zofia');
        await page.getByText('1 member found').waitFor();
        assert.equal(await fits(page), true);
        await page.screenshot({
            path: path.join(evidence, `members-${phone ? 'phone' : 'desktop'}.png`),
        });

        // The way back from a profile leads to the people that were found.
        await page.getByRole('link', { name: 'View Profile' }).click();
        await page.goBack();
        await page.getByText('1 member found').waitFor();
        assert.equal(await field.inputValue(), 'zofia');

        await field.fill('nobody');
        await page.getByText('0 members found').waitFor();
        await field.fill('');
        await page.getByRole('heading', { name: 'Member 20', exact: true }).waitFor();
        assert.equal(await page.evaluate(() => location.search), '');
        assert.deepEqual(state.errors, []);
        await page.close();
    });
}

test('a group that fits on one page has no search field', async () => {
    const { page } = await open('groups/council/members?small');
    await page.getByRole('heading', { name: 'Member 20', exact: true }).waitFor();
    await page.waitForTimeout(200);
    assert.equal(await page.getByRole('searchbox').count(), 0);
    await page.close();
});

test('a theme with more than fifty discussions can be read to its end', async () => {
    const { page, state } = await open('topics');
    await page.getByText('The 50 latest discussions').waitFor();
    assert.equal(await page.getByText('Discussion 53', { exact: true }).count(), 0);
    await button(page, 'Load More').click();
    await page.getByText('Discussion 53', { exact: true }).waitFor();
    await page.getByText('53 Discussions').waitFor();
    assert.equal(await button(page, 'Load More').count(), 0);
    assert.deepEqual(state.errors, []);
    await page.close();
});
