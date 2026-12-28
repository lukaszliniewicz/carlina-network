import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The menu beside every page, as the app and as the rest of the site show it. Both are one
// component, and everything here runs on both.
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const surfaces = ['app', 'shell'];
let directory;
let server;
let browser;
let origin;
let requests = [];

const groups = ['Alpha', 'Beta', 'Gamma'].map((name, index) => ({
    id: index + 11,
    name,
    link: `/community/groups/${name.toLowerCase()}`,
}));
const answers = {
    'GET iarf/v1/messages/unread-count': { count: 3 },
    'GET iarf/v1/notifications/unread-count': { count: 1 },
    'GET iarf/v1/sidebar/groups': groups,
    'GET iarf/v1/bookmarks': [
        { id: 5, title: 'A saved page', url: '/community/groups/beta', created: 1780000000 },
    ],
    'GET buddypress/v1/notifications': [
        {
            id: 91,
            is_new: true,
            date_notified: '2026-12-20T10:00:00Z',
            bp_formatted: { text: 'Ann replied to you', link: '/community/groups/alpha' },
        },
    ],
    'GET community-tour/v1/users/me/tours': [],
    'POST iarf/v1/members/me/group-order': { success: true },
};

before(async () => {
    directory = await mkdtemp(path.join(os.tmpdir(), 'iarf-sidebar-'));
    const mocks = {
        '@/shared/hooks/usePushSubscription': `export const usePushSubscription=()=>({isSubscribed:false,loading:false,subscribeToPush:async()=>{}});`,
        '@/shared/feedback': `export const toast={message:()=>{},error:()=>{},success:()=>{}};export const confirmDialog=async()=>true;`,
    };
    await build({
        stdin: {
            contents: `import React from 'react';import{createRoot}from'react-dom/client';import{BrowserRouter,Routes,Route}from'react-router';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import Sidebar from './src/shared/components/Sidebar';import ShellSidebar from './src/shared/components/ShellSidebar';import{useSidebarDrawer}from'./src/shared/components/sidebar/useSidebarDrawer';import{useSidebarCounts}from'./src/shared/components/sidebar/useSidebarCounts';
function App(){return <Sidebar drawer={useSidebarDrawer()}/>}
function Shell(){return <ShellSidebar drawer={useSidebarDrawer()} counts={useSidebarCounts({messages:true,notifications:true})}/>}
const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}>{window.surface==='shell'?<Shell/>:<BrowserRouter><App/></BrowserRouter>}</QueryClientProvider>);`,
            resolveDir: root,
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
                name: 'sidebar-service-fixtures',
                setup(builder) {
                    builder.onResolve({ filter: /^@\// }, ({ path: name }) =>
                        Object.hasOwn(mocks, name)
                            ? { path: name, namespace: 'fixture' }
                            : undefined,
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: mocks[name],
                    }));
                },
            },
        ],
    });
    server = createServer(async (request, response) => {
        const url = new URL(request.url, 'http://fixture');
        if (url.pathname.startsWith('/wp-json/')) {
            let body = '';
            for await (const part of request) body += part;
            const key = `${request.method} ${url.pathname.slice('/wp-json/'.length)}`;
            requests.push({ key, body: body && JSON.parse(body) });
            response.statusCode = Object.hasOwn(answers, key) ? 200 : 404;
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify(answers[key] ?? {}));
        } else if (url.pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (url.pathname === '/style.css') {
            response.setHeader('Content-Type', 'text/css');
            response.end(await readFile(path.join(root, 'src/styles/network-shell-chrome.css')));
        } else {
            const settings = {
                user_id: 7,
                user_name: 'Administrator',
                user_slug: 'admin',
                is_site_admin: true,
                approval_status: 'approved',
                app_root: '/community',
                has_pandatask: true,
                has_community_tours: true,
                initial_groups: groups,
                root: '/wp-json/',
                ...JSON.parse(url.searchParams.get('settings') || '{}'),
            };
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><style>/* The host theme: its submenu animation and its plain buttons. */.sidebar-nav .submenu{max-height:0;overflow:hidden}.sidebar-nav li.open>.submenu{max-height:20rem}button:not([class]){background:#eee;border:1px solid #999;padding:.75rem 1.5rem}</style><link rel="stylesheet" href="/style.css"><style>body{margin:0;font:16px system-ui}a{color:inherit;text-decoration:none}svg{vertical-align:middle}.hidden{display:none}@media(min-width:1024px){.lg\\:hidden{display:none}.lg\\:block{display:block}}</style><button id="sidebar-toggle">Open menu</button><main style="margin:400px 0 0 700px"><button id="elsewhere">Elsewhere</button></main><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};window.surface=${JSON.stringify(url.searchParams.get('surface'))};</script><script type="module" src="/main.js"></script></html>`,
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

async function open(surface, { width = 1280, at = '/community/members', settings } = {}) {
    requests = [];
    const page = await browser.newPage({ viewport: { width, height: 640 } });
    page.setDefaultTimeout(5000);
    page.errors = [];
    page.on('pageerror', (error) => page.errors.push(error.message));
    const query = new URLSearchParams({ surface });
    if (settings) query.set('settings', JSON.stringify(settings));
    await page.goto(`${origin}${at}?${query}`);
    await page.locator('#iarf-network-sidebar').waitFor({ state: 'attached' });
    if (width < 1024) await page.locator('#sidebar-toggle').click();
    return page;
}

const entries = (page) =>
    page.locator('.sidebar-nav').evaluate((nav) =>
        [...nav.querySelectorAll('a, button')].map((entry) => ({
            text: entry.textContent.trim(),
            href: entry.getAttribute('href'),
            icon: entry.querySelector('svg')?.dataset.iarfIcon,
        })),
    );

const link = (page, name) => page.getByRole('link', { name, exact: true });
const button = (page, name) => page.getByRole('button', { name, exact: true });

test('the app and the site around it show the same menu', async () => {
    const [app, shell] = await Promise.all(surfaces.map((surface) => open(surface)));
    try {
        await app.getByText('3', { exact: true }).first().waitFor({ state: 'attached' });
        await shell.getByText('3', { exact: true }).first().waitFor({ state: 'attached' });
        // Alerts are turned on inside the app only.
        const inApp = (await entries(app)).filter(({ text }) => text !== 'Enable Notifications');
        assert.deepEqual(inApp, await entries(shell));
        assert.ok(inApp.some(({ text }) => text === 'Tours'));
        assert.deepEqual([...app.errors, ...shell.errors], []);
    } finally {
        await Promise.all([app.close(), shell.close()]);
    }
});

for (const surface of surfaces) {
    test(`${surface}: exactly one entry stands for the page, and its submenu shows it`, async () => {
        const cases = [
            ['/community/members/admin/settings/notifications', 'Notification Settings', 'account'],
            ['/community/members/admin/settings', 'Settings', 'account'],
            ['/community/members/admin', 'View Profile', 'account'],
            ['/community/members/someone', 'Members', null],
            ['/community/groups/alpha/events', 'All Groups', 'groups'],
            ['/community/groups/create', 'Create Group', 'groups'],
        ];
        for (const [at, name, submenu] of cases) {
            const page = await open(surface, { at });
            try {
                const current = page.locator('[aria-current]');
                await current.first().waitFor({ state: 'attached' });
                assert.deepEqual(
                    (await current.allTextContents()).map((text) => text.trim()),
                    [name],
                    at,
                );
                assert.equal(await current.getAttribute('aria-current'), 'page');
                const holder = submenu ? page.locator(`[data-submenu="${submenu}"]`) : current;
                const plain = page.locator('[data-submenu="post"]');
                const paint = (locator) =>
                    locator.evaluate((element) => getComputedStyle(element).backgroundColor);
                assert.notEqual(await paint(holder), await paint(plain), `${at} is marked`);
            } finally {
                await page.close();
            }
        }
    });

    test(`${surface}: a panel says it is open, takes focus and gives it back`, async () => {
        const page = await open(surface);
        try {
            const trigger = page.locator('[data-panel="notifications"]');
            assert.equal(await trigger.getAttribute('aria-expanded'), 'false');
            assert.equal(
                await trigger.getAttribute('href'),
                '/community/members/admin/notifications',
            );
            await trigger.focus();
            await page.keyboard.press('Enter');
            const panel = page.getByRole('region', { name: 'Notifications' });
            await panel.waitFor();
            assert.equal(await trigger.getAttribute('aria-expanded'), 'true');
            assert.equal(
                await trigger.getAttribute('aria-controls'),
                await panel.getAttribute('id'),
            );
            assert.equal(
                await page.evaluate(() => document.activeElement?.textContent),
                'Notifications',
            );
            await panel.getByText('Ann replied to you').waitFor();
            assert.equal(
                await link(panel, 'View all notifications').getAttribute('href'),
                '/community/members/admin/notifications',
            );
            await page.keyboard.press('Escape');
            await panel.waitFor({ state: 'detached' });
            assert.equal(
                await page.evaluate(() => document.activeElement?.getAttribute('data-panel')),
                'notifications',
            );

            // A press elsewhere closes it and leaves the focus where the reader put it.
            await trigger.click();
            await panel.waitFor();
            await page.locator('#elsewhere').click();
            await panel.waitFor({ state: 'detached' });
            assert.equal(await page.evaluate(() => document.activeElement?.id), 'elsewhere');
            assert.deepEqual(page.errors, []);
        } finally {
            await page.close();
        }
    });

    test(`${surface}: submenus open with the keyboard and close with Escape`, async () => {
        const page = await open(surface);
        try {
            const groupsMenu = page.locator('[data-submenu="groups"]');
            await groupsMenu.focus();
            await page.keyboard.press('Space');
            assert.equal(await groupsMenu.getAttribute('aria-expanded'), 'true');
            await page.keyboard.press('Tab');
            assert.equal(
                await page.evaluate(() => document.activeElement?.textContent),
                'My Groups',
            );
            await page.keyboard.press('Escape');
            assert.equal(await groupsMenu.getAttribute('aria-expanded'), 'false');
            assert.equal(
                await page.evaluate(() => document.activeElement?.getAttribute('data-submenu')),
                'groups',
            );
        } finally {
            await page.close();
        }
    });

    test(`${surface}: groups can be put in order without dragging`, async () => {
        const page = await open(surface);
        try {
            await page.locator('[data-submenu="groups"]').click();
            await page.locator('[data-panel="groups"]').click();
            const panel = page.getByRole('region', { name: 'My Groups' });
            await button(panel, 'Reorder Groups').click();
            const down = button(panel, 'Move Alpha down');
            await down.focus();
            await page.keyboard.press('Enter');
            assert.deepEqual(await panel.locator('.flyout-list-text').allTextContents(), [
                'Beta',
                'Alpha',
                'Gamma',
            ]);
            await panel.getByText('Alpha is now 2 of 3').waitFor({ state: 'attached' });
            const focused = () =>
                page.evaluate(() => document.activeElement?.getAttribute('aria-label'));
            assert.equal(await focused(), 'Move Alpha down', 'focus stays with the group');
            await page.keyboard.press('Enter');
            assert.equal(await focused(), 'Move Alpha up', 'at the end only the way back is left');
            // Closing keeps the order as well as "Done" does.
            const saved = page.waitForRequest((request) => request.url().includes('group-order'));
            await page.keyboard.press('Escape');
            assert.deepEqual((await saved).postDataJSON(), { order: [12, 13, 11] });
        } finally {
            await page.close();
        }
    });

    test(`${surface}: bookmarks open in the panel`, async () => {
        const page = await open(surface);
        try {
            await page.locator('[data-panel="bookmarks"]').click();
            const panel = page.getByRole('region', { name: 'Bookmarks' });
            await panel.getByText('A saved page').waitFor();
            await button(panel, 'Bookmark current page').waitFor();
            // The menu of one bookmark takes the first Escape, the panel the second.
            await button(panel, 'Actions for A saved page').click();
            await page.getByRole('menu').waitFor();
            await page.keyboard.press('Escape');
            await page.getByRole('menu').waitFor({ state: 'detached' });
            assert.equal(await panel.isVisible(), true);
            await page.keyboard.press('Escape');
            await panel.waitFor({ state: 'detached' });
        } finally {
            await page.close();
        }
    });

    test(`${surface}: the drawer on a phone opens at the page and closes layer by layer`, async () => {
        const page = await open(surface, {
            width: 390,
            at: '/community/members/admin/meetings',
        });
        try {
            const toggle = page.locator('#sidebar-toggle');
            const sidebar = page.locator('#iarf-network-sidebar');
            assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
            assert.equal(
                await page.locator('[data-submenu="my-items"]').getAttribute('aria-expanded'),
                'true',
            );
            assert.equal(await link(page, 'Meetings').isVisible(), true);
            await page.locator('[data-panel="bookmarks"]').click();
            await page.getByRole('region', { name: 'Bookmarks' }).waitFor();
            await page.keyboard.press('Escape');
            assert.equal(await toggle.getAttribute('aria-expanded'), 'true', 'the drawer stays');
            await page.keyboard.press('Escape');
            assert.equal(await toggle.getAttribute('aria-expanded'), 'false');
            assert.equal(await sidebar.evaluate((element) => element.inert), true);
            assert.equal(await page.evaluate(() => document.activeElement?.id), 'sidebar-toggle');
        } finally {
            await page.close();
        }
    });

    test(`${surface}: someone who waits for approval sees only what works`, async () => {
        const page = await open(surface, { settings: { approval_status: 'pending' } });
        try {
            assert.deepEqual(
                (await entries(page)).map(({ text }) => text),
                ['Search', 'Account Status', 'Log Out'],
            );
            assert.deepEqual(
                requests.filter(({ key }) => /groups|bookmarks/.test(key)),
                [],
            );
        } finally {
            await page.close();
        }
    });

    test(`${surface}: a member who reviews sign-ups finds them, and nothing else of the administration`, async () => {
        const allowed = { capabilities: { actions: { review_sign_ups: { allowed: true } } } };
        for (const [settings, signUps, admin] of [
            [{ is_site_admin: false, ...allowed }, 1, 0],
            [{ is_site_admin: false }, 0, 0],
            [allowed, 0, 1],
        ]) {
            const page = await open(surface, { settings });
            try {
                const found = (await entries(page)).filter(({ text }) => text === 'Sign-ups');
                assert.equal(found.length, signUps);
                if (signUps) assert.equal(found[0].href, '/community/sign-ups');
                assert.equal(await button(page, 'Admin').count(), admin);
            } finally {
                await page.close();
            }
        }
    });

    for (const width of [390, 1280]) {
        test(`${surface}: admin entries fit and scroll at ${width}px`, async () => {
            const page = await open(surface, { width });
            try {
                const admin = button(page, 'Admin');
                await admin.waitFor();
                const analytics = link(page, 'Analytics');
                const redirects = link(page, 'Redirects');
                assert.equal(await analytics.isVisible(), false);
                await admin.click();
                assert.equal(await admin.getAttribute('aria-expanded'), 'true');
                assert.equal(await analytics.getAttribute('href'), '/community/admin/stats');
                assert.equal(
                    await link(page, 'Profiles and Registration').getAttribute('href'),
                    '/community/admin/profiles',
                );
                const geometry = await redirects.evaluate((entry) => {
                    const menu = entry.closest('ul');
                    return {
                        menuBottom: menu.getBoundingClientRect().bottom,
                        lastBottom: entry.getBoundingClientRect().bottom,
                        menuHeight: menu.clientHeight,
                        contentHeight: menu.scrollHeight,
                    };
                });
                assert.ok(geometry.menuBottom >= geometry.lastBottom, 'the last entry fits');
                assert.ok(
                    geometry.menuHeight >= geometry.contentHeight,
                    'host-theme rules must not cap the expanded submenu',
                );
                // Only scroll the user-scrollable panel. scrollIntoViewIfNeeded can
                // also scroll overflow:hidden submenus and conceal host-theme clipping.
                await page.locator('.sidebar-panel-primary').evaluate((panel) => {
                    panel.scrollTop = panel.scrollHeight;
                });
                const reachable = await redirects.evaluate((entry) => {
                    const rect = entry.getBoundingClientRect();
                    return entry.contains(
                        document.elementFromPoint(
                            rect.x + rect.width / 2,
                            rect.y + rect.height / 2,
                        ),
                    );
                });
                assert.equal(reachable, true, 'the last entry can be reached by scrolling');
                assert.deepEqual(page.errors, []);
            } finally {
                await page.close();
            }
        });
    }
}
