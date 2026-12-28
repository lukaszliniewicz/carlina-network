import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';

// The Notifications tab: read and unread together, page by page, and the actions that change them.
const root = path.resolve(import.meta.dirname, '..');
let browser;
let bundle;

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createMemoryRouter,Outlet,RouterProvider}from'react-router';
import{MemberNotifications}from'./src/features/directory/components/member-tabs/MemberNotifications';
import{mountFeedbackSystem}from'./src/shared/feedback';
mountFeedbackSystem();
const router=createMemoryRouter([{path:'/members/:slug',element:<Outlet context={{isOwnProfile:true}}/>,children:[{path:'notifications',element:<MemberNotifications/>}]}],{initialEntries:['/members/ada/notifications']});
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><RouterProvider router={router}/></QueryClientProvider>);`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        format: 'esm',
        outdir: 'out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    bundle = result.outputFiles.find((file) => file.path.endsWith('.js')).text;
    browser = await chromium.launch({ headless: true });
});
after(() => browser?.close());

const note = (id, isNew, date) => ({
    id,
    is_new: isNew,
    date_notified: date,
    description: { rendered: `Notice ${id}` },
});
const minutesAgo = (minutes) => new Date(Date.now() - minutes * 60_000).toISOString();

async function open({ refuse = false } = {}) {
    let notes = [
        note(3, true, minutesAgo(5)),
        note(2, false, minutesAgo(60 * 26)),
        ...Array.from({ length: 21 }, (_, i) =>
            note(120 - i, false, `2025-03-04T10:${40 - i}:00Z`),
        ),
    ];
    const sent = [];
    const page = await browser.newPage({ locale: 'en-GB' });
    page.setDefaultTimeout(5000);
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (!url.pathname.startsWith('/wp-json/'))
            return route.fulfill({
                contentType: 'text/html',
                body: `<!doctype html><html lang="en"><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,user_slug:'ada',root:'/wp-json/',app_root:'/network',nonce:'x'};</script></body></html>`,
            });
        const where = url.pathname.replace('/wp-json/', '');
        if (request.method() !== 'GET') {
            sent.push(`${request.method()} ${where}`);
            if (refuse) return route.fulfill({ status: 500, json: { message: 'No.' } });
            const id = Number(where.split('/').at(-1));
            if (request.method() === 'DELETE') notes = notes.filter((one) => one.id !== id);
            else
                notes = notes.map((one) =>
                    !id || one.id === id ? { ...one, is_new: false } : one,
                );
            return route.fulfill({ json: {} });
        }
        const isNew = url.searchParams.get('is_new') === 'true';
        const size = Number(url.searchParams.get('per_page'));
        const from = (Number(url.searchParams.get('page')) - 1) * size;
        return route.fulfill({
            json: notes.filter((one) => one.is_new === isNew).slice(from, from + size),
        });
    });
    await page.goto('http://network.test/');
    await page.addScriptTag({ type: 'module', content: bundle });
    await page.getByText('Notice 3', { exact: true }).waitFor();
    return { page, sent };
}

test('read notifications stay, newest first, with times in words, and older ones follow', async () => {
    const { page } = await open();
    const texts = page.getByText(/^Notice \d+$/);
    assert.deepEqual((await texts.allTextContents()).slice(0, 3), [
        'Notice 3',
        'Notice 2',
        'Notice 120',
    ]);
    await expect(page.getByText('5 minutes ago')).toBeVisible();
    await expect(page.getByText('yesterday')).toBeVisible();
    await expect(page.getByText('4 March 2025').first()).toBeVisible();
    await page.getByRole('button', { name: 'Show more' }).click();
    await expect(texts).toHaveCount(23);
    await expect(page.getByRole('button', { name: 'Show more' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Unread' }).click();
    await expect(texts).toHaveCount(1);
    await page.close();
});

test('marking and deleting change the paged list at once and reach the server', async () => {
    const { page, sent } = await open();
    await page.getByTitle('Mark as Read').click();
    await expect(page.getByTitle('Mark as Read')).toHaveCount(0);
    await expect(page.getByText('Notice 3', { exact: true })).toBeVisible();
    await page.getByTitle('Delete').first().click();
    await expect(page.getByText('Notice 3', { exact: true })).toHaveCount(0);
    assert.deepEqual(sent, [
        'POST buddypress/v1/notifications/3',
        'DELETE buddypress/v1/notifications/3',
    ]);
    await page.close();
});

test('all can be marked as read, and a refusal puts everything back with a message', async () => {
    const good = await open();
    await good.page.getByRole('button', { name: 'Mark all read' }).click();
    await expect(good.page.getByRole('button', { name: 'Mark all read' })).toHaveCount(0);
    assert.deepEqual(good.sent, ['POST iarf/v1/notifications/read-all']);
    await good.page.close();

    const bad = await open({ refuse: true });
    await bad.page.getByRole('button', { name: 'Mark all read' }).click();
    await expect(
        bad.page.getByText('Notifications could not be marked as read. Please try again.', {
            exact: true,
        }),
    ).toBeVisible();
    await expect(bad.page.getByRole('button', { name: 'Mark all read' })).toBeVisible();
    await bad.page.close();
});
