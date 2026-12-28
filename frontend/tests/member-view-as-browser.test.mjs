import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, beforeEach, test } from 'node:test';
import { createServer } from 'node:http';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium, expect } from '@playwright/test';

// Members look at their own page as somebody else gets it, against a small member API.
const root = path.resolve(import.meta.dirname, '..');
const entry = `
import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createBrowserRouter,RouterProvider}from'react-router';
import MemberView from'./src/features/directory/pages/MemberView';
import{MemberProfile}from'./src/features/directory/components/member-tabs/MemberProfile';
import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
const router=createBrowserRouter([{path:'/network/members/:slug',element:<MemberView/>,children:[{index:true,element:<MemberProfile/>},{path:'*',element:<p>Section</p>}]}]);
createRoot(document.getElementById('root')).render(<RouteLoadingSessionProvider><QueryClientProvider client={new QueryClient()}><RouterProvider router={router}/></QueryClientProvider></RouteLoadingSessionProvider>);
`;
const seenBy = {
    owner: ['Bio text', 'Phone text', 'Interests text'],
    member: ['Bio text'],
    friend: ['Bio text', 'Phone text'],
};
const page = (viewer, friendships) => ({
    id: 7,
    slug: 'ada',
    name: 'Ada Fixture',
    avatar: '',
    friendship_status: 'not_friends',
    profile_semantics_managed: true,
    ...(viewer === 'owner' ? { account_email: 'ada@example.test' } : {}),
    xprofile_groups: [
        {
            id: 1,
            name: 'Base',
            fields: seenBy[viewer].map((value, index) => ({
                id: index + 1,
                name: value.replace(' text', ''),
                semantic_role: value === 'Bio text' ? 'bio' : null,
                type: 'textbox',
                value,
                raw_value: value,
                is_required: false,
                ...(viewer === 'owner'
                    ? {
                          visibility: {
                              level: 'loggedin',
                              can_change: true,
                              choices: friendships
                                  ? ['loggedin', 'friends', 'adminsonly']
                                  : ['loggedin', 'adminsonly'],
                          },
                      }
                    : {}),
            })),
        },
    ],
});
let browser, server, origin, files, asked, friendships, refuse, hold;

before(async () => {
    const result = await build({
        stdin: { contents: entry, sourcefile: 'view-as.tsx', resolveDir: root, loader: 'tsx' },
        bundle: true,
        write: false,
        format: 'esm',
        outdir: 'out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    files = Object.fromEntries(
        result.outputFiles.map((file) => [`/${path.basename(file.path)}`, file.text]),
    );
    server = createServer(async (request, response) => {
        const { pathname, searchParams } = new URL(request.url, 'http://localhost');
        if (files[pathname]) {
            const type = pathname.endsWith('.css') ? 'text/css' : 'text/javascript';
            response.setHeader('Content-Type', type);
            return response.end(files[pathname]);
        }
        if (pathname.startsWith('/wp-json/')) {
            const viewer = searchParams.get('view_as');
            const isMember = /\/members\/(ada|eve)$/.test(pathname);
            if (isMember) asked.push(viewer ?? 'owner');
            if (viewer) await hold;
            response.writeHead(viewer && refuse ? 503 : 200, {
                'Content-Type': 'application/json',
            });
            return response.end(
                JSON.stringify(isMember ? page(viewer ?? 'owner', friendships) : []),
            );
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width"><title>View as</title><link rel="stylesheet" href="/stdin.css"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:${pathname.includes('/ada') ? 7 : 8},root:'/wp-json/',app_root:'/network',is_site_admin:true};</script><script type="module" src="/stdin.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});
beforeEach(() => {
    asked = [];
    friendships = true;
    refuse = false;
    hold = undefined;
});

const button = (view, name) => view.getByRole('button', { name, exact: true });
const enter = (view) => button(view, 'See what others see');
async function visit(address, run) {
    const view = await browser.newPage();
    view.setDefaultTimeout(6000);
    const errors = [];
    view.on('pageerror', (error) => errors.push(String(error)));
    try {
        await view.goto(origin + address);
        await run(view);
        assert.deepEqual(errors, []);
    } finally {
        await view.close();
    }
}

test('the owner sees what other members and friends are sent, and comes back', () =>
    visit('/network/members/ada', async (view) => {
        await expect(view.getByText('Interests text')).toBeVisible();
        await enter(view).click();
        await expect(view.getByText(/^This is how other members see your profile\./)).toBeVisible();
        await expect(view.getByText('Bio text')).toBeVisible();
        for (const hidden of ['Phone text', 'Interests text', 'ada@example.test'])
            await expect(view.getByText(hidden)).toHaveCount(0);
        for (const own of ['Edit Profile', 'Message', 'Add Friend'])
            await expect(view.getByRole('button', { name: own })).toHaveCount(0);

        await expect(view.getByRole('navigation', { name: 'Profile sections' })).toHaveCount(0);

        await button(view, 'See it as a friend').click();
        await expect(view.getByText(/^This is how a friend sees your profile\./)).toBeVisible();
        await expect(view.getByText('Phone text')).toBeVisible();
        await expect(view.getByText('Interests text')).toHaveCount(0);

        await button(view, 'Back to your view').click();
        await expect(view.getByText('Interests text')).toBeVisible();
        await expect(view.getByRole('button', { name: 'Edit Profile' })).toBeVisible();
        assert.equal(new URL(view.url()).search, '');
        assert.deepEqual(asked, ['owner', 'member', 'friend']);
    }));

test('nothing of the own page is shown while the other view loads or when it fails', () =>
    visit('/network/members/ada', async (view) => {
        await expect(view.getByText('Interests text')).toBeVisible();
        let release;
        hold = new Promise((resolve) => (release = resolve));
        refuse = true;
        await enter(view).click();
        await expect(view.getByText('Loading this view…')).toBeVisible();
        await expect(view.getByText('Interests text')).toHaveCount(0);
        release();
        await expect(view.getByText('This view could not be loaded.')).toBeVisible();
        await expect(view.getByText('Interests text')).toHaveCount(0);
        await button(view, 'Back to your view').click();
        await expect(view.getByText('Interests text')).toBeVisible();
    }));

test('the friend view is offered only where friendships are in use', async () => {
    friendships = false;
    await visit('/network/members/ada', async (view) => {
        await enter(view).click();
        await expect(view.getByText(/^This is how other members see your profile\./)).toBeVisible();
        await expect(button(view, 'See it as a friend')).toHaveCount(0);
    });
});

test('nobody else, and no other section or the editor, offers the preview', async () => {
    for (const address of [
        '/network/members/ada/groups?view_as=member',
        '/network/members/ada?edit=1&view_as=member',
        '/network/members/eve?view_as=member',
    ])
        await visit(address, async (view) => {
            await expect(view.getByRole('heading', { level: 1 })).toBeVisible();
            await expect(enter(view)).toHaveCount(0);
            await expect(
                view.getByText(/^This is how other members see your profile\./),
            ).toHaveCount(0);
        });
    assert.ok(!asked.includes('member'));
});
