import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdir, mkdtemp, readdir, readFile, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The group header on the Tasks tab and after scrolling on other tabs, against a
// fixture group served through the real API client. Pandatask is stubbed: its
// mountBoard records its props, and the stub board fills its container like the
// real board does when embedded. IARF_GROUP_TASKS_SCREENS=<dir> also saves
// review screenshots (light and dark, top and scrolled), styled with dist CSS.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const screensDir = process.env.IARF_GROUP_TASKS_SCREENS || '';
let directory, server, browser, origin, cssNames, headerCss;

// The shell fixture: a fixed 72px shell header and the app frame with the
// padding and 1400px cap Layout and the plugin CSS give it in production,
// and the part of Tailwind's preflight that removes the browser's margins on
// lists and headings, so spacing measured here is the spacing members see.
const fixtureCss = `
ul,ol,h1,h2,h3,p{margin:0}ul,ol{padding:0}
.iarf-app-frame{box-sizing:border-box;width:100%;max-width:1400px;margin-inline:auto;padding:12px 10px}
@media (min-width:640px){.iarf-app-frame{padding:32px 24px}}
@media (min-width:1024px){.iarf-app-frame{padding-right:32px;padding-left:32px}}
`;

const entry = `
import React from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createMemoryRouter,Outlet,RouterProvider}from'react-router';
import GroupView from './src/features/groups/pages/GroupView';
import GroupTasks from './src/features/groups/pages/GroupTasks';
import{mountFeedbackSystem}from'./src/shared/feedback';
import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
mountFeedbackSystem();
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
function Shell(){return <><div data-testid="shell-header" style={{position:'fixed',top:0,left:0,right:0,height:'72px',zIndex:50,background:'#334155',color:'#fff',display:'flex',alignItems:'center',padding:'0 16px'}}>Fixture shell header</div><div className="iarf-app-frame w-full max-w-[1400px] mx-auto px-2.5 sm:px-6 lg:px-8 py-3 sm:py-8" style={{paddingTop:'84px'}}><Outlet/></div></>}
function HomeFixture(){return <div><h2>Group home fixture</h2>{Array.from({length:30},(_,i)=>(<div key={i} style={{height:'80px',borderTop:'1px solid #e5e7eb'}}>Home fixture section {i+1}</div>))}<div data-testid="home-end">End of home fixture</div></div>}
const tab=new URLSearchParams(location.search).get('tab')||'home';
const router=createMemoryRouter([{element:<Shell/>,children:[{path:'/network/groups/:slug/*',element:<GroupView/>,children:[{index:true,element:<HomeFixture/>},{path:'home',element:<HomeFixture/>},{path:'tasks',element:<GroupTasks/>},{path:'members',element:<HomeFixture/>}]}]},{path:'/network/groups',element:<h1>All groups</h1>}],{initialEntries:['/network/groups/interfaith/'+tab]});
window.fixtureRouter=router;
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><RouteLoadingSessionProvider><RouterProvider router={router}/></RouteLoadingSessionProvider></QueryClientProvider>);
`;

const avatar =
    'data:image/svg+xml,' +
    encodeURIComponent(
        '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" fill="#246fbd"/></svg>',
    );
const group = {
    id: 12,
    slug: 'interfaith',
    name: 'Interfaith Dialogue',
    status: 'public',
    description: { rendered: '<p>Fixture description for the interfaith group.</p>' },
    avatar_urls: { full: avatar, thumb: avatar },
    total_member_count: 42,
    group_types_display: ['Faith community'],
    parent_groups: [
        { id: 5, name: 'Parent Council', slug: 'parent-council', total_member_count: 9 },
    ],
    subgroups: [
        { id: 20, name: 'Youth Circle', slug: 'youth-circle', avatar: '', total_member_count: 7 },
    ],
    user_status: {
        is_member: true,
        is_admin: false,
        is_mod: false,
        is_banned: false,
        is_pending: false,
        is_invited: false,
    },
    nav_items: [
        { id: 1, slug: 'home', name: 'Home', is_native: true, link: '' },
        { id: 2, slug: 'tasks', name: 'Tasks', is_native: true, link: '' },
        { id: 3, slug: 'members', name: 'Members', is_native: true, link: '' },
    ],
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-group-tasks-header-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'group-tasks-header-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'empty', '.scss': 'empty' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    cssNames = existsSync(assets)
        ? (await readdir(assets)).filter(
              (name) => name.endsWith('.css') && !name.startsWith('shell-'),
          )
        : [];
    if (screensDir)
        assert.ok(cssNames.length, 'build Network CSS (npm run build) before taking screenshots');
    const cssPath = path.join(root, 'src/features/groups/components/group-header.css');
    headerCss = existsSync(cssPath) ? await readFile(cssPath, 'utf8') : '';
    const pandataskStub = [
        'window.__mountCalls=[];',
        "window.pandatask_api_settings={root:'/wp-json/',nonce:'fixture'};",
        'window.Pandatask={mountBoard:function(container,props){window.__mountCalls.push(props);',
        'container.innerHTML=\'<div data-testid="board-stub" style="height:1500px;background:#eef4fb">Board fixture</div>\';',
        'return function(){};}};',
    ].join('');
    server = createServer(async (req, res) => {
        const url = new URL(req.url, 'http://fixture');
        if (url.pathname === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        if (url.pathname.startsWith('/css/') && cssNames.includes(path.basename(url.pathname))) {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(path.join(assets, path.basename(url.pathname))));
            return;
        }
        const mode = url.searchParams.get('mode') === 'dark' ? 'dark' : 'light';
        const css = url.searchParams.get('css') === '1' ? cssNames : [];
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en-GB" data-iarf-mode="${mode}"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Group tasks header fixture</title><style>${fixtureCss}${headerCss}body{margin:0}</style>${css.map((name) => `<link rel="stylesheet" href="/css/${name}">`).join('')}</head><body class="iarf-app-page"><div id="root" class="iarf-app iarf-app--network iarf-network" data-iarf-app="network" data-iarf-product="network" data-iarf-product-kind="react" data-iarf-appearance="v1" data-iarf-mode="${mode}"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,user_name:'Fixture member',root:'/wp-json/',app_root:'/network',nonce:'fixture'};${pandataskStub}</script><script type="module" src="/main.js"></script></body></html>`,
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

async function open({
    tab = 'tasks',
    width = 1280,
    dark = false,
    css = false,
    answer = () => group,
} = {}) {
    const context = await browser.newContext({
        viewport: { width, height: 900 },
        locale: 'en-GB',
        colorScheme: dark ? 'dark' : 'light',
        serviceWorkers: 'block',
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    const changes = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/wp-json/**', async (route) => {
        const url = new URL(route.request().url());
        const isGroup = url.pathname === '/wp-json/buddypress/v1/groups';
        const change = route.request().method() !== 'GET';
        if (change) changes.push(`${route.request().method()} ${url.pathname.slice(9)}`);
        const refusal = change && answer(changes).refuse;
        const data = refusal ? { message: refusal } : isGroup ? [answer(changes)] : [];
        await route.fulfill({
            status: refusal ? 403 : 200,
            contentType: 'application/json',
            body: JSON.stringify(data),
        });
    });
    await page.goto(`${origin}/?tab=${tab}&mode=${dark ? 'dark' : 'light'}&css=${css ? 1 : 0}`);
    await expect(page.locator('h1').first()).toBeVisible();
    return { context, page, errors, changes };
}

const frameContentWidth = (page) =>
    page.evaluate(() => {
        const frame = document.querySelector('.iarf-app-frame');
        const style = getComputedStyle(frame);
        return frame.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
    });

const documentY = (page, selector) =>
    page.evaluate((sel) => {
        const element = document.querySelector(sel);
        return element.getBoundingClientRect().top + window.scrollY;
    }, selector);

test('GroupTasks mounts Pandatask with embedded strictly boolean true', async () => {
    const { context, page, errors } = await open();
    try {
        await expect(page.getByTestId('board-stub')).toBeVisible();
        const calls = await page.evaluate(() => window.__mountCalls);
        assert.equal(calls.length, 1);
        assert.equal(calls[0].boardName, 'group_12');
        assert.equal(typeof calls[0].embedded, 'boolean');
        assert.equal(calls[0].embedded, true);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

for (const width of [1440, 1920]) {
    test(`the board fills the app frame content box at ${width}px with no 1100px cap`, async () => {
        const { context, page, errors } = await open({ width });
        try {
            await expect(page.getByTestId('board-stub')).toBeVisible();
            const board = await page.getByTestId('board-stub').boundingBox();
            const wrapper = await page.locator('.iarf-group-view--tasks').boundingBox();
            const content = await frameContentWidth(page);
            assert.ok(
                Math.abs(board.width - content) <= 1.5,
                `board ${board.width}px against frame content ${content}px`,
            );
            assert.ok(
                Math.abs(wrapper.width - content) <= 1.5,
                `wrapper ${wrapper.width}px against frame content ${content}px`,
            );
            if (width === 1920) assert.ok(board.width > 1200, 'the 1100px cap is gone');
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}

test('on a phone the Tasks board spans the viewport edge to edge', async () => {
    const { context, page, errors } = await open({ width: 390 });
    try {
        await expect(page.getByTestId('board-stub')).toBeVisible();
        const board = await page.getByTestId('board-stub').boundingBox();
        const clientWidth = await page.evaluate(() => document.documentElement.clientWidth);
        assert.ok(board.x <= 1, `board left edge at ${board.x}px`);
        assert.ok(
            board.x + board.width >= clientWidth - 1,
            `board right edge at ${board.x + board.width}px for client width ${clientWidth}px`,
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('Tasks shows the identity bar, one h1, and group details behind the disclosure', async () => {
    const { context, page, errors } = await open({ width: 768 });
    try {
        await expect(page.getByTestId('board-stub')).toBeVisible();
        const bar = page.getByTestId('group-identity-bar');
        await expect(bar).toBeVisible();
        assert.equal(await page.locator('h1').count(), 1);
        await expect(bar).toContainText('Interfaith Dialogue');
        await expect(bar.locator('[role="img"][aria-label="public"]')).toHaveCount(1);
        assert.equal(
            await page.getByText('Fixture description for the interfaith group.').count(),
            0,
        );
        const search = page.locator('[data-iarf-search-trigger]');
        assert.equal(await search.count(), 1);
        assert.equal(await search.getAttribute('data-iarf-search-scope'), 'group');
        assert.equal(await search.getAttribute('data-iarf-search-group-id'), '12');
        assert.equal(await search.getAttribute('data-iarf-search-group-slug'), 'interfaith');
        assert.equal(await search.getAttribute('aria-label'), 'Search this group');
        // From 640px the search trigger carries its visible label.
        await expect(search.locator('.iarf-group-identity-bar__search-label')).toBeVisible();
        await page.getByRole('button', { name: 'Group details' }).click();
        await expect(page.getByText('Fixture description for the interfaith group.')).toBeVisible();
        await page.getByRole('button', { name: /Subgroups 1/ }).click();
        await expect(page.getByRole('link', { name: /Youth Circle/ })).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('below 640px the search trigger is icon only but keeps its accessible name', async () => {
    const { context, page, errors } = await open({ width: 390 });
    try {
        await expect(page.getByTestId('board-stub')).toBeVisible();
        const search = page.getByTestId('group-identity-bar').locator('[data-iarf-search-trigger]');
        await expect(search.locator('.iarf-group-identity-bar__search-label')).toBeHidden();
        assert.equal(await search.getAttribute('aria-label'), 'Search this group');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('home collapses to the identity bar after scrolling past the full header, without moving the content', async () => {
    const { context, page, errors } = await open({ tab: 'home', width: 1280 });
    try {
        await expect(page.getByText('Fixture description for the interfaith group.')).toBeVisible();
        assert.equal(await page.getByTestId('group-identity-bar').count(), 0);
        assert.equal(await page.locator('h1').count(), 1);
        const before = await documentY(page, '[data-testid="home-end"]');
        await page.evaluate(() => window.scrollTo(0, 1500));
        await expect(page.getByTestId('group-identity-bar')).toBeVisible();
        assert.equal(await page.locator('h1').count(), 1);
        assert.equal(
            await page.getByText('Fixture description for the interfaith group.').count(),
            0,
        );
        const after = await documentY(page, '[data-testid="home-end"]');
        assert.ok(Math.abs(after - before) <= 2, `content moved from ${before} to ${after}`);
        await page.evaluate(() => window.scrollTo(0, 0));
        await expect(page.getByText('Fixture description for the interfaith group.')).toBeVisible();
        assert.equal(await page.getByTestId('group-identity-bar').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('every section but the first opens with the one-line header', async () => {
    const { context, page, errors } = await open({ tab: 'members', width: 390 });
    try {
        await expect(page.getByTestId('group-identity-bar')).toBeVisible();
        assert.equal(await page.locator('h1').count(), 1);
        await page.evaluate(() => window.fixtureRouter.navigate('/network/groups/interfaith'));
        await expect(page.getByText('Fixture description for the interfaith group.')).toBeVisible();
        assert.equal(await page.getByTestId('group-identity-bar').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

const standing = (user_status, extra = {}) => ({
    ...group,
    ...extra,
    user_status: { ...group.user_status, ...user_status },
});

test('somebody who is not in a public group can join it from its header', async () => {
    const outside = standing({ is_member: false });
    const { context, page, changes } = await open({
        tab: 'home',
        answer: (made) => (made.length ? group : outside),
    });
    try {
        await expect(page.getByRole('button', { name: 'Leave group' })).toHaveCount(0);
        await page.getByRole('button', { name: 'Join Group' }).click();
        await expect(page.getByRole('button', { name: 'Join Group' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Leave group' })).toBeVisible();
        assert.deepEqual(changes, ['POST buddypress/v1/groups/12/members']);
    } finally {
        await context.close();
    }
});

test('a member leaves after a question that says what ends, and lands on the groups', async () => {
    const { context, page, changes } = await open({ tab: 'home' });
    try {
        await page.getByRole('button', { name: 'Leave group' }).click();
        const question = page.getByRole('alertdialog').or(page.getByRole('dialog'));
        await expect(question).toContainText('Leave Interfaith Dialogue?');
        await expect(question).toContainText('You can join again at any time.');
        await question.getByRole('button', { name: 'Cancel' }).click();
        assert.deepEqual(changes, []);
        // The bare fixture lays the question out in the page, so answering it scrolled.
        await page.evaluate(() => window.scrollTo(0, 0));
        await page.getByRole('button', { name: 'Leave group' }).click();
        await question.getByRole('button', { name: 'Leave group' }).click();
        await expect(page.getByRole('heading', { name: 'All groups' })).toBeVisible();
        assert.deepEqual(changes, ['DELETE buddypress/v1/groups/12/members/7']);
    } finally {
        await context.close();
    }
});

test('the last administrator is told why they cannot leave, and stays', async () => {
    const refuse = 'Group needs 1 admin at least.';
    const { context, page } = await open({ tab: 'home', answer: () => ({ ...group, refuse }) });
    try {
        await page.getByRole('button', { name: 'Leave group' }).click();
        const question = page.getByRole('alertdialog').or(page.getByRole('dialog'));
        await question.getByRole('button', { name: 'Leave group' }).click();
        await expect(page.getByText(refuse, { exact: true })).toBeVisible();
        await expect(page.locator('h1')).toContainText('Interfaith Dialogue');
    } finally {
        await context.close();
    }
});

test('a membership that comes from the parent group is not offered to be left here', async () => {
    const { context, page } = await open({
        tab: 'home',
        answer: () => standing({ is_inherited_member: true }),
    });
    try {
        await expect(page.getByText(/You are a member through the parent group/)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Leave group' })).toHaveCount(0);
    } finally {
        await context.close();
    }
});

test('a header taller than the screen stays until it is scrolled past', async () => {
    const { context, page } = await open({ tab: 'home', width: 390 });
    try {
        await expect(page.getByText('Fixture description for the interfaith group.')).toBeVisible();
        await page.setViewportSize({ width: 390, height: 240 });
        await page.waitForTimeout(300);
        assert.equal(await page.getByTestId('group-identity-bar').count(), 0);
        await page.evaluate(() => window.scrollTo(0, 1500));
        await expect(page.getByTestId('group-identity-bar')).toBeVisible();
    } finally {
        await context.close();
    }
});

test('the header carries no border or shadow in either state', async () => {
    const tasks = await open({ width: 1280 });
    try {
        await expect(tasks.page.getByTestId('board-stub')).toBeVisible();
        const sticky = await tasks.page.evaluate(() => {
            const style = getComputedStyle(document.querySelector('.iarf-group-sticky-header'));
            return { borderTopWidth: style.borderTopWidth, boxShadow: style.boxShadow };
        });
        assert.equal(sticky.borderTopWidth, '0px');
        assert.equal(sticky.boxShadow, 'none');
        assert.deepEqual(tasks.errors, []);
    } finally {
        await tasks.context.close();
    }
    const home = await open({ tab: 'home', width: 1280 });
    try {
        await expect(
            home.page.getByText('Fixture description for the interfaith group.'),
        ).toBeVisible();
        const full = await home.page.evaluate(() => {
            const style = getComputedStyle(document.querySelector('.iarf-group-full-header'));
            return { borderTopWidth: style.borderTopWidth, boxShadow: style.boxShadow };
        });
        assert.equal(full.borderTopWidth, '0px');
        assert.equal(full.boxShadow, 'none');
        assert.deepEqual(home.errors, []);
    } finally {
        await home.context.close();
    }
});

// The space from the bottom of the visible header (the full header and tab
// strip, or the identity bar) to the top of the content. Before N-01 the
// bordered header card's mb-6 gave it; the card went and so did the gap.
const headerToContent = (page) =>
    page.evaluate(() => {
        const sentinel = document.querySelector('[data-testid="group-header-sentinel"]');
        let bottom = -Infinity;
        for (let el = sentinel.previousElementSibling; el; el = el.previousElementSibling) {
            const box = el.getBoundingClientRect();
            if (box.height > 0 && el.getAttribute('aria-hidden') !== 'true')
                bottom = Math.max(bottom, box.bottom);
        }
        const body = document.querySelector('.group-body');
        return {
            gap: Math.round(body.getBoundingClientRect().top - bottom),
            margin: getComputedStyle(body).marginTop,
        };
    });

for (const width of [390, 1280]) {
    test(`the content keeps a gap below the header at ${width}px`, async () => {
        const home = await open({ tab: 'home', width });
        try {
            await expect(
                home.page.getByText('Fixture description for the interfaith group.'),
            ).toBeVisible();
            const top = await headerToContent(home.page);
            assert.ok(top.gap >= 24 && top.gap <= 28, `home gap ${top.gap}px, not about 24px`);
            await home.page.evaluate(() => window.scrollTo(0, 1500));
            await expect(home.page.getByTestId('group-identity-bar')).toBeVisible();
            assert.equal((await headerToContent(home.page)).margin, top.margin);
            assert.deepEqual(home.errors, []);
        } finally {
            await home.context.close();
        }
        const tasks = await open({ width });
        try {
            await expect(tasks.page.getByTestId('board-stub')).toBeVisible();
            const { gap } = await headerToContent(tasks.page);
            assert.ok(gap >= 16 && gap <= 20, `Tasks gap ${gap}px, not about 16px`);
            const header = await tasks.page.locator('.iarf-group-sticky-header').boundingBox();
            const board = await tasks.page.getByTestId('board-stub').boundingBox();
            assert.ok(
                board.y - (header.y + header.height) >= 16,
                'the board starts at least 16px below the identity bar and tabs',
            );
            assert.deepEqual(tasks.errors, []);
        } finally {
            await tasks.context.close();
        }
    });
}

test(
    'review screenshots',
    { skip: !screensDir && 'set IARF_GROUP_TASKS_SCREENS to save them' },
    async () => {
        await mkdir(screensDir, { recursive: true });
        for (const width of [360, 768, 1280]) {
            for (const dark of [false, true]) {
                for (const tab of ['tasks', 'home']) {
                    const { context, page } = await open({ tab, width, dark, css: true });
                    try {
                        await expect(page.locator('h1').first()).toBeVisible();
                        await page.waitForTimeout(150);
                        await page.screenshot({
                            path: path.join(
                                screensDir,
                                `${tab}-top-${width}-${dark ? 'dark' : 'light'}.png`,
                            ),
                        });
                        await page.evaluate(() => window.scrollTo(0, 1200));
                        await page.waitForTimeout(250);
                        await page.screenshot({
                            path: path.join(
                                screensDir,
                                `${tab}-scrolled-${width}-${dark ? 'dark' : 'light'}.png`,
                            ),
                        });
                    } finally {
                        await context.close();
                    }
                }
            }
        }
    },
);
