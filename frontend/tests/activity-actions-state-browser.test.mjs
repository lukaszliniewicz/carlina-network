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

// The post action bar and the compact card over the real components. A switch that is on or off
// says so: the like buttons carry aria-pressed, and the pin and notify-all items of the post menu
// are menu item checkboxes with aria-checked. The menu must still be walked with the arrow keys.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const entry = `
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router';
import ActivityActions from '@/features/activity/components/ActivityActions';
import CompactActivityCard from '@/features/activity/components/CompactActivityCard';

const noop = () => undefined;
const idle = { mutate: noop, isPending: false };
const { item, isLiked, isPinned, card } = window.fixture;
const view = card ? (
    <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter>
            <CompactActivityCard item={{ ...item, favorited: isLiked }} globalThemes={[]} onExpand={noop} />
        </MemoryRouter>
    </QueryClientProvider>
) : (
    <ActivityActions
        item={item}
        isLiked={isLiked}
        isSubscribed={false}
        isPinned={isPinned}
        canEditMeta={false}
        canPin
        canDelete={false}
        canMove={false}
        canShare={false}
        commentCount={0}
        level={0}
        onLike={noop}
        subscribeMutation={idle}
        pinMutation={idle}
        notifyAllMutation={idle}
        deleteMutation={idle}
        handleReplyClick={noop}
        handleCopyLink={noop}
        handleEditClick={noop}
        onShareClick={noop}
        setIsMoving={noop}
        isMoving={false}
    />
);
createRoot(document.getElementById('root')).render(view);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-activity-actions-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'activity-actions-entry.tsx',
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
        plugins: [
            {
                name: 'activity-actions-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({
                        resolveDir: root,
                        loader: 'js',
                        contents:
                            'export const toast={error(){},warning(){},success(){},info(){},dismiss(){}};export const confirmDialog=async()=>true;export const promptDialog=async()=>null;',
                    }));
                },
            },
        ],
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

const post = (extra = {}) => ({
    id: 7,
    component: 'groups',
    item_id: 3,
    type: 'activity_update',
    content: '<p>Hello</p>',
    date: '2026-12-20T10:00:00+01:00',
    iarf_created_at: '2026-12-20T10:00:00+01:00',
    favorite_count: 2,
    is_notify_all: false,
    ...extra,
});

async function open(fixture, ready) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.addInitScript((state) => {
        window.fixture = state;
    }, fixture);
    await page.goto(`${origin}/`, { timeout: 30000 });
    await page.locator(ready).first().waitFor();
    return { page, errors };
}

test('the like button says whether the reader has liked the post', async () => {
    for (const isLiked of [false, true]) {
        const { page, errors } = await open(
            { item: post(), isLiked, isPinned: false },
            'button[aria-label="More post actions"]',
        );
        // The name ends with the count of likes, so it is matched from its start.
        const like = page.getByRole('button', { name: isLiked ? /^Liked/ : /^Like(?!d)/ });
        assert.equal(await like.getAttribute('aria-pressed'), String(isLiked));
        assert.deepEqual(errors, []);
        await page.close();
    }
});

test('the like button of the compact card says whether the reader has liked the post', async () => {
    for (const isLiked of [false, true]) {
        const { page, errors } = await open(
            { item: post(), isLiked, card: true },
            'button[title="Like"], button[title="Unlike"]',
        );
        const like = page.locator('button[title="Like"], button[title="Unlike"]');
        assert.equal(await like.getAttribute('aria-pressed'), String(isLiked));
        assert.deepEqual(errors, []);
        await page.close();
    }
});

test('the pin and notify-all items of the post menu say whether they are on', async () => {
    const { page, errors } = await open(
        { item: post({ is_notify_all: true }), isLiked: false, isPinned: false },
        'button[aria-label="More post actions"]',
    );
    await page.getByRole('button', { name: 'More post actions' }).click();
    const pin = page.getByRole('menuitemcheckbox', { name: 'Pin', exact: true });
    const notify = page.getByRole('menuitemcheckbox', { name: 'Notify All', exact: true });
    assert.equal(await pin.getAttribute('aria-checked'), 'false');
    assert.equal(await notify.getAttribute('aria-checked'), 'true');
    assert.deepEqual(errors, []);
    await page.close();
});

test('a pinned post reads as pinned in the menu, and the arrow keys still move through the items', async () => {
    const { page, errors } = await open(
        { item: post(), isLiked: false, isPinned: true },
        'button[aria-label="More post actions"]',
    );
    await page.getByRole('button', { name: 'More post actions' }).click();
    const unpin = page.getByRole('menuitemcheckbox', { name: 'Unpin', exact: true });
    assert.equal(await unpin.getAttribute('aria-checked'), 'true');
    await page.keyboard.press('ArrowDown');
    const focused = await page.evaluate(() => {
        const element = document.activeElement;
        return { role: element?.getAttribute('role'), label: element?.textContent?.trim() };
    });
    assert.match(focused.role ?? '', /^menuitem/);
    assert.ok(focused.label, 'a menu item takes the focus');
    assert.deepEqual(errors, []);
    await page.close();
});
