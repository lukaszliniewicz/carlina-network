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

// The topic card, the theme list, the reply prompt and the photo tiles over the real components.
// Keyboard users reach a topic title, a theme name, the reply prompt and a photo by Tab; a press on
// the rest of a card, on its names and on its admin controls does what it did before.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const entry = `
import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import TopicList from '@/features/activity/components/TopicList';
import ForumSidebar from '@/features/activity/components/ForumSidebar';
import ActivityThread from '@/features/activity/components/ActivityThread';
import PhotoCollage from '@/features/activity/components/PhotoCollage';

const noop = () => undefined;
const note = (name) => window.fixture.calls.push(name);
const Thread = () => {
    const [open, setOpen] = useState(false);
    return (
        <ActivityThread
            item={{ id: 7, type: 'activity_update', content: '<p>Hello</p>', favorite_count: 0 }}
            commentsToRender={[]}
            localViewMode="threaded"
            viewMode="threaded"
            handleViewModeChange={noop}
            isReplying={false}
            replyContextItem={null}
            setIsFocusMode={noop}
            isFocusMode={false}
            handleReplySuccess={noop}
            setIsReplying={noop}
            isBottomReplyOpen={open}
            setIsBottomReplyOpen={setOpen}
            settings={{ user_avatar: '' }}
            renderComment={noop}
        />
    );
};
const views = {
    topics: (
        <TopicList
            theme={null}
            onSelectTopic={(title) => note('select:' + title)}
            onNewTopic={noop}
            themes={[]}
        />
    ),
    admin: (
        <TopicList
            theme={null}
            groupId={7}
            canAdmin
            onSelectTopic={(title) => note('select:' + title)}
            onNewTopic={noop}
            themes={[]}
        />
    ),
    forum: (
        <ForumSidebar
            group={null}
            activeTheme={null}
            onSelect={(slug) => note('select:' + slug)}
            isOpen
            onClose={noop}
            contextType="global"
            globalThemes={[{ slug: 'gardening', label: 'Gardening', color: '#16a34a' }]}
        />
    ),
    groupForum: (
        <ForumSidebar
            group={{ id: 7 }}
            activeTheme={null}
            onSelect={noop}
            isOpen
            onClose={noop}
        />
    ),
    thread: <Thread />,
    photos: (
        <PhotoCollage
            images={[
                { id: 1, url: '/one.jpg', thumbnail: '/one.jpg', card_url: '/one.jpg' },
                { id: 2, url: '/two.jpg', thumbnail: '/two.jpg', card_url: '/two.jpg' },
            ]}
            onOpenLightbox={(index) => note('open:' + index)}
        />
    ),
};
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        {views[window.fixture.view]}
    </QueryClientProvider>,
);
`;

// The real API barrel, with the calls these views make replaced by local ones.
const apiPath = path.join(root, 'src/api/index.ts');
const fixtureApi = `
export * from '${apiPath}';
export default { get: async () => ({ data: { iarf_settings: { forum_themes: [{ slug: 'choir', label: 'Choir', color: '#16a34a' }] } } }) };
const note = (name) => window.fixture.calls.push(name);
export const getActivityTopics = async () => window.fixture.topics;
export const getThemeSubscriptions = async () => [];
export const toggleThemeSubscription = async () => { note('subscribe'); return { is_subscribed: true }; };
export const toggleTopicNotifyAll = async (groupId, title, enabled) => { note('notify:' + title + ':' + enabled); return {}; };
`;

const feedbackStub = `
export const toast = { error() {}, warning() {}, success(text) { window.fixture.calls.push(text); }, info() {}, dismiss() {} };
export const confirmDialog = async () => true;
export const promptDialog = async () => null;
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-keyboard-controls-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'keyboard-controls-entry.tsx',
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
        loader: { '.css': 'empty', '.scss': 'empty' },
        plugins: [
            {
                name: 'keyboard-controls-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^api$/, namespace: 'fixture' }, () => ({
                        resolveDir: root,
                        loader: 'js',
                        contents: fixtureApi,
                    }));
                    b.onLoad({ filter: /^feedback$/, namespace: 'fixture' }, () => ({
                        resolveDir: root,
                        loader: 'js',
                        contents: feedbackStub,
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

const topic = {
    title: 'Gardening tips',
    post_count: 2,
    author_name: 'Ann',
    author_avatar: { thumb: '' },
    last_active_iso: '2026-12-20T10:00:00+01:00',
    root_excerpt: 'A summary of the topic',
    latest_content: 'Latest words',
    latest_user_name: 'Ben',
    latest_avatar: '',
    latest_date: '2026-12-21T10:00:00+01:00',
    is_reply: true,
    is_notify_all: false,
    group_name: '',
};

// Opens the page with the fixture view and waits for `ready(page)` to show, so that a failure
// names the missing control together with any error the page threw.
async function open(fixture, ready) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.addInitScript((state) => {
        window.fixture = { calls: [], ...state };
    }, fixture);
    await page.goto(`${origin}/`, { timeout: 30000 });
    await ready(page)
        .first()
        .waitFor()
        .catch((error) => {
            throw new Error(
                `${error.message.split('\n')[0]}\nPage errors: ${JSON.stringify(errors)}`,
            );
        });
    return { page, errors };
}

// Moves focus with Tab until the control with this label has it.
async function tabTo(page, label, limit = 20) {
    for (let step = 0; step < limit; step += 1) {
        await page.keyboard.press('Tab');
        const focused = await page.evaluate(() => {
            const element = document.activeElement;
            return element?.getAttribute('aria-label') ?? element?.textContent?.trim() ?? '';
        });
        if (focused === label) return;
    }
    throw new Error(`Keyboard focus did not reach "${label}" within ${limit} tab stops`);
}

const calls = (page) => page.evaluate(() => window.fixture.calls.slice());

test('a topic opens by the keyboard from its title', async () => {
    const { page, errors } = await open({ view: 'topics', topics: [topic] }, (page) =>
        page.getByText('Gardening tips', { exact: true }),
    );
    await tabTo(page, 'Gardening tips');
    await page.keyboard.press('Enter');
    assert.deepEqual(await calls(page), ['select:Gardening tips']);
    assert.deepEqual(errors, []);
    await page.close();
});

test('a press on a topic card opens it from its name and from its text', async () => {
    const { page, errors } = await open({ view: 'topics', topics: [topic] }, (page) =>
        page.getByText('Started by Ann'),
    );
    await page.getByText('Started by Ann').click();
    assert.deepEqual(await calls(page), ['select:Gardening tips']);
    await page.getByText('A summary of the topic').click();
    assert.deepEqual(await calls(page), ['select:Gardening tips', 'select:Gardening tips']);
    assert.deepEqual(errors, []);
    await page.close();
});

test('the admin controls on a topic card act without opening the topic', async () => {
    const { page, errors } = await open({ view: 'admin', topics: [topic] }, (page) =>
        page.getByRole('button', { name: /^Notify everyone/ }),
    );
    await page.getByRole('button', { name: /^Notify everyone/ }).click();
    await page.getByRole('button', { name: /^Change the theme of/ }).click();
    assert.deepEqual(await calls(page), ['notify:Gardening tips:true']);
    assert.deepEqual(errors, []);
    await page.close();
});

test('a theme opens by the keyboard from its name, and its subscribe control does not open it', async () => {
    const { page, errors } = await open({ view: 'forum' }, (page) =>
        page.getByText('Gardening', { exact: true }),
    );
    await tabTo(page, 'Gardening');
    await page.keyboard.press('Enter');
    assert.deepEqual(await calls(page), ['select:gardening']);
    await page.getByRole('button', { name: 'Subscribe to Gardening' }).click();
    assert.deepEqual(await calls(page), ['select:gardening', 'subscribe']);
    assert.deepEqual(errors, []);
    await page.close();
});

test('following a theme of a group says what will happen', async () => {
    const { page, errors } = await open({ view: 'groupForum' }, (page) =>
        page.getByText('Choir', { exact: true }),
    );
    await page.getByRole('button', { name: 'Subscribe to Choir' }).click();
    await page.waitForFunction(() => window.fixture.calls.length === 2);
    assert.deepEqual(await calls(page), [
        'subscribe',
        'You will hear of every new post in Choir at once.',
    ]);
    assert.deepEqual(errors, []);
    await page.close();
});

test('the reply prompt opens the reply form by the keyboard', async () => {
    const { page, errors } = await open({ view: 'thread' }, (page) =>
        page.getByText('Write a reply...', { exact: true }),
    );
    await tabTo(page, 'Write a reply...');
    await page.keyboard.press('Enter');
    await page
        .getByRole('button', { name: 'Write a reply...', exact: true })
        .waitFor({ state: 'detached' });
    assert.deepEqual(errors, []);
    await page.close();
});

test('a photo of a post opens the lightbox by the keyboard and by a press', async () => {
    const { page, errors } = await open({ view: 'photos' }, (page) =>
        page.getByRole('button', { name: 'Open photo 1 of 2', exact: true }),
    );
    await tabTo(page, 'Open photo 1 of 2');
    await page.keyboard.press('Enter');
    await page.getByRole('button', { name: 'Open photo 2 of 2', exact: true }).click();
    assert.deepEqual(await calls(page), ['open:0', 'open:1']);
    assert.deepEqual(errors, []);
    await page.close();
});
