import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;
let writes = [],
    failNetwork = false,
    failDelete = false,
    published = [],
    nextId = 501;
const screenshots = process.env.IARF_PUBLISHING_SCREENSHOTS;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-publishing-browser-'));
    await build({
        entryPoints: [path.join(root, 'e2e/harness/publishing.tsx')],
        bundle: true,
        minify: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        loader: { '.css': 'empty' },
    });
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    // Full Network pages exclude the separate WordPress shell stylesheet.
    const pageStyles = names.filter((name) => name.endsWith('.css') && !name.startsWith('shell-'));
    if (screenshots) await mkdir(screenshots, { recursive: true });
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname.startsWith('/wp-json/')) {
                res.setHeader('Content-Type', 'application/json');
                if (req.method !== 'GET') {
                    let body = '';
                    for await (const chunk of req) body += chunk;
                    writes.push({
                        method: req.method,
                        path: url.pathname,
                        data: body ? JSON.parse(body) : null,
                    });
                    if (url.pathname === '/wp-json/iarf/v1/activity' && failNetwork) {
                        res.statusCode = 500;
                        res.end(JSON.stringify({ message: 'Network write failed' }));
                        return;
                    }
                    if (url.pathname === '/wp-json/iarf/v1/activity') {
                        const data = JSON.parse(body);
                        const activity = {
                            ...data,
                            id: nextId++,
                            user_id: 1,
                            user_name: 'Test member',
                            action: '',
                            date: new Date().toISOString(),
                            type: data.type === 'poll' ? 'activity_poll' : 'activity_update',
                            content: { rendered: data.content },
                            comments: [],
                            iarf_attachments: data.attachments || [],
                        };
                        published.unshift(activity);
                        res.end(JSON.stringify(activity));
                        return;
                    }
                    if (req.method === 'DELETE' && url.pathname.includes('/activity/')) {
                        if (failDelete) {
                            res.statusCode = 503;
                            res.end(
                                JSON.stringify({ message: 'Deletion temporarily unavailable' }),
                            );
                            return;
                        }
                        published = published.filter(
                            (post) => post.id !== Number(url.pathname.split('/').pop()),
                        );
                    }
                    res.end(
                        JSON.stringify(
                            url.pathname.includes('free-library')
                                ? {
                                      id: 71,
                                      title: 'Resource',
                                      status: 'pending',
                                      content_revision: 1,
                                  }
                                : { id: 401, deleted: true },
                        ),
                    );
                    return;
                }
                if (url.pathname === '/wp-json/wp/v2/media') {
                    res.end(
                        JSON.stringify([
                            {
                                id: 81,
                                media_type: 'image',
                                mime_type: 'image/png',
                                source_url: '/fixture-cover.svg',
                                alt_text: 'Fixture photo',
                                title: { rendered: 'A retained photo' },
                                media_details: {},
                            },
                        ]),
                    );
                    return;
                }
                if (url.pathname === '/wp-json/buddypress/v1/activity') {
                    res.end(JSON.stringify(published));
                    return;
                }
                if (url.pathname.includes('searches/books')) {
                    res.statusCode = 503;
                    res.end(JSON.stringify({ message: 'Book services are unavailable' }));
                    return;
                }
                if (url.pathname.endsWith('/collections')) {
                    res.end(
                        JSON.stringify([
                            {
                                id: 91,
                                title: 'Private test group Library',
                                bp_group_id: 9,
                                visibility: 'private',
                            },
                        ]),
                    );
                    return;
                }
                if (url.pathname.endsWith('/items/71')) {
                    res.end(JSON.stringify({ id: 71, content_revision: 1, status: 'pending' }));
                    return;
                }
                if (url.pathname.includes('pandatask')) {
                    res.end(
                        JSON.stringify({
                            board_name: 'group_9',
                            summary: {
                                pending: 0,
                                open: 12,
                                in_progress: 2,
                                due_today: 0,
                                overdue: 1,
                            },
                            settings: { feed_widget_enabled: true, preview_count: 3 },
                            events: [
                                {
                                    id: 1,
                                    board_name: 'group_9',
                                    event_type: 'task_updated',
                                    created_at: '2026-09-13 12:00:00',
                                    actor_name: 'Another member',
                                    task_name:
                                        'A longer task title which must remain readable on mobile',
                                    task_id: 1,
                                    task_exists: true,
                                    current_board_name: 'group_9',
                                },
                            ],
                        }),
                    );
                    return;
                }
                res.end(JSON.stringify(url.pathname.includes('notification-prefs') ? {} : []));
                return;
            }
            if (url.pathname === '/fixture-cover.svg') {
                res.setHeader('Content-Type', 'image/svg+xml');
                res.end(
                    '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="80"><rect width="120" height="80" fill="skyblue"/></svg>',
                );
                return;
            }
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (url.pathname.startsWith('/css/') && names.includes(path.basename(url.pathname))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(url.pathname))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><style>:root{--wp--preset--color--primary:#246fbd;--wp--preset--color--primary-dark:#1a5494;--wp--preset--color--primary-subtle:#e8f2ff;--wp--preset--color--border:#dee2e6;--wp--preset--color--text-muted:#6c757d;--wp--preset--color--background-alt:#f8f9fa;--wp--preset--color--foreground:#343a40}</style><meta name="viewport" content="width=device-width,initial-scale=1">${pageStyles.map((n) => `<link rel="stylesheet" href="/css/${n}">`).join('')}</head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',app_root:'/',user_id:1,user_name:'Test member',is_site_admin:true,has_free_library:true,undo_window:10};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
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
async function open(scenario = '', width = 390) {
    writes = [];
    failNetwork = false;
    failDelete = false;
    published = [];
    nextId = 501;
    const page = await browser.newPage({ viewport: { width, height: 844 } });
    page.setDefaultTimeout(60000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route(
        /https:\/\/(www\.youtube\.com|player\.vimeo\.com|i\.ytimg\.com)\/.*/,
        (route) =>
            route.fulfill({ status: 200, contentType: 'text/html', body: 'Video player fixture' }),
    );
    // Exercise the actual ReactPlayer adapter with a deterministic provider SDK.
    await page.route('https://www.youtube.com/iframe_api', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'text/javascript',
            body: `window.YT={loaded:1,PlayerState:{},Player:class{constructor(node,options){this.frame=node instanceof HTMLIFrameElement?node:document.createElement('iframe');if(this.frame!==node){this.frame.src='https://www.youtube.com/embed/'+options.videoId;node.replaceWith(this.frame)}this.frame.title='YouTube video player';setTimeout(()=>options.events.onReady(),0);}addEventListener(){}removeEventListener(){}getOption(){return []}getVolume(){return 100}isMuted(){return false}getPlayerState(){return 2}getIframe(){return this.frame}getDuration(){return 120}getCurrentTime(){return 0}getVideoLoadedFraction(){return 1}getPlaybackRate(){return 1}setPlaybackRate(){}setVolume(){}unMute(){}mute(){}stopVideo(){}pauseVideo(){}destroy(){this.frame.remove()}}};window.onYouTubeIframeAPIReady?.();`,
        }),
    );
    // The composer and the member picker read the directory schema. It is answered here in the
    // shape the Network sends, with no filters or member types.
    await page.route('**/iarf/v1/directory/schema*', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                schema_version: 1,
                filters: [],
                details: [],
                member_types: [],
                defaults: { sort: 'active', view: 'grid' },
                mention_targets: [],
            }),
        }),
    );
    // The member picker lists the directory's members in the same envelope the Network sends.
    await page.route('**/iarf/v1/directory/members*', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                items: [
                    {
                        id: 23,
                        name: 'Jane Doe',
                        slug: 'jane-doe',
                        mention_name: 'jane',
                        member_types_display: [],
                        directory_details: [],
                        directory_summary: '',
                        directory_badges: [],
                    },
                ],
                total: 1,
                page: 1,
                per_page: 20,
                total_pages: 1,
            }),
        }),
    );
    await page.goto(`${origin}/?scenario=${scenario}`, {
        waitUntil: 'domcontentloaded',
        timeout: 60000,
    });
    return { page, errors };
}
// Tests freeze the page clock so the 15-second Undo window cannot lapse on a slow run. The
// frozen clock also holds back TanStack Query's setTimeout(0) notifications, so the feed's
// refetch after a successful Undo never reaches the screen. Once Undo has been clicked the
// window no longer matters: let time run again.
async function resumeAfterUndo(page) {
    await page.clock.resume();
}
// The clock runs in real time from install, and a pause at the moment of the call can already be
// in the page's past when it arrives. A second ahead keeps the pause clear of that race.
async function freezeClock(page) {
    await page.clock.install();
    await page.clock.pauseAt(Date.now() + 1000);
}
async function manualBook(page) {
    await page.getByRole('button', { name: 'Recommend', exact: true }).click();
    await page.getByRole('menuitem', { name: 'Book', exact: true }).click();
    await page.getByRole('button', { name: 'Enter book details manually' }).click();
    await page.getByRole('textbox', { name: 'Title', exact: false }).fill('Beyond Resistance');
    await page.getByRole('textbox', { name: 'Author', exact: true }).fill('John Dorhauer');
    await page.getByRole('textbox', { name: 'ISBN (optional)', exact: true }).fill('0913552747');
    await page
        .getByRole('textbox', { name: 'Description', exact: true })
        .fill('An institutional church in a changing world.');
    await page
        .getByRole('textbox', { name: 'Where to get it', exact: false })
        .fill('https://edenbookstore.shop/products/beyond-resistance');
    await page.locator('.tiptap').fill('My recommendation message');
}
test('manual book preview, immediate publication and undo retain the complete draft and explicit URL', async () => {
    const { page, errors } = await open();
    try {
        await manualBook(page);
        await freezeClock(page);
        await page.getByRole('button', { name: 'Preview post', exact: true }).click();
        await page.getByRole('region', { name: 'Post preview' }).waitFor();
        assert.equal(writes.length, 0);
        if (screenshots)
            await page.screenshot({ path: path.join(screenshots, 'book-preview-mobile.png') });
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        await resumeAfterUndo(page);
        assert.equal(
            await page.getByRole('textbox', { name: 'Where to get it', exact: false }).inputValue(),
            'https://edenbookstore.shop/products/beyond-resistance',
        );
        assert.equal(
            await page.getByRole('textbox', { name: 'ISBN (optional)' }).inputValue(),
            '0913552747',
        );
        assert.match(await page.locator('.tiptap').innerText(), /My recommendation message/);
        assert.equal(writes.length, 3);
        assert.equal(writes[2].method, 'DELETE');
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText('Beyond Resistance', { exact: true })
            .waitFor({ state: 'detached' });
        await page.getByRole('button', { name: 'Preview post' }).click();
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page.getByText('Published.', { exact: true }).first().waitFor();
        assert.equal(writes.length, 5);
        assert.equal(writes[0].data.type_slug, 'book');
        assert.equal(writes[3].method, 'PUT');
        assert.equal(writes[3].path, '/wp-json/free-library/v1/items/71');
        assert.equal(writes[0].data.post_to_activity, false);
        assert.equal(
            writes[0].data.versions[0].source_value,
            'https://edenbookstore.shop/products/beyond-resistance',
        );
        assert.match(writes[1].data.content, /Beyond Resistance/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('video selection and message survive undo without putting the embed into the text editor', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Compose video' }).click();
        await page.getByRole('button', { name: 'Embed from a URL' }).click();
        await page
            .getByRole('textbox', { name: 'Video URL', exact: false })
            .fill('https://youtu.be/dQw4w9WgXcQ');
        await page.locator('.tiptap').fill('Video commentary');
        await freezeClock(page);
        await page.getByRole('button', { name: 'Preview post' }).click();
        if (screenshots)
            await page.screenshot({ path: path.join(screenshots, 'video-preview-mobile.png') });
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        assert.equal(
            await page.getByRole('textbox', { name: 'Video URL', exact: false }).inputValue(),
            'https://youtu.be/dQw4w9WgXcQ',
        );
        assert.match(await page.locator('.tiptap').innerText(), /Video commentary/);
        assert.equal(await page.locator('.tiptap iframe').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('existing video editing separates the complete iframe from the message and saves the new URL', async () => {
    const { page, errors } = await open('edit');
    try {
        assert.equal(await page.locator('.tiptap iframe').count(), 0);
        await page
            .getByRole('textbox', { name: 'Video URL', exact: false })
            .fill('https://vimeo.com/12345678');
        await page.locator('.tiptap').fill('Updated message');
        await Promise.all([
            page.waitForResponse(
                (response) =>
                    response.url().includes('/activity/401') &&
                    response.request().method() === 'POST',
            ),
            page.getByRole('button', { name: 'Save Changes', exact: true }).click(),
        ]);
        assert.match(writes[0].data.content, /Updated message/);
        assert.match(writes[0].data.content, /player.vimeo.com\/video\/12345678/);
        assert.doesNotMatch(writes[0].data.content, /dQw4w9WgXcQ/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('formatting stays on one row at 320px and desktop, with advanced actions in More', async () => {
    for (const width of [320, 1200]) {
        const { page, errors } = await open('', width);
        try {
            await page.getByRole('button', { name: 'Compose text' }).click();
            const buttons = await page
                .locator('.iarf-rich-text-toolbar > button, .iarf-rich-text-toolbar > div > button')
                .evaluateAll((nodes) =>
                    nodes
                        .filter((node) => node.offsetParent)
                        .map((node) => node.getBoundingClientRect().top),
                );
            assert.ok(
                Math.max(...buttons) - Math.min(...buttons) < 5,
                `toolbar wrapped at ${width}`,
            );
            await page.getByRole('button', { name: 'More formatting', exact: true }).click();
            await page
                .getByRole('menuitem', { name: 'Insert Mermaid diagram', exact: true })
                .waitFor();
            const lastAction = page.getByRole('menuitem', { name: 'Paste Markdown', exact: true });
            await lastAction.waitFor();
            await lastAction.click({ trial: true });
            const menu = page.getByRole('menu', { name: 'More formatting', exact: true });
            const box = await menu.boundingBox();
            assert.ok(
                box.x >= 0 && box.x + box.width <= width && box.y >= 0 && box.y + box.height <= 844,
                `menu outside viewport at ${width}`,
            );
            const unobscured = await lastAction.evaluate((el) => {
                const box = el.getBoundingClientRect();
                return el.contains(
                    document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2),
                );
            });
            assert.equal(unobscured, true, `last menu item clipped at ${width}`);
            if (screenshots)
                await page.screenshot({ path: path.join(screenshots, `toolbar-${width}.png`) });
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});

async function publish(page) {
    await page.getByRole('button', { name: 'Post', exact: true }).click();
}
test('group recommendations default to the group collection and public selection excludes the group message', async () => {
    for (const destination of ['group', 'public']) {
        const { page, errors } = await open('group');
        try {
            await manualBook(page);
            assert.equal(
                await page.getByRole('radio', { name: /^Group library/ }).isChecked(),
                true,
            );
            if (destination === 'public')
                await page.getByRole('radio', { name: /^Public library/ }).check();
            await freezeClock(page);
            await publish(page);
            await page.getByText('Published.', { exact: true }).first().waitFor();
            const [library, activity] = writes;
            assert.deepEqual(library.data.collections, destination === 'group' ? [91] : []);
            assert.equal(library.data.visibility, destination === 'group' ? 'private' : 'public');
            assert.equal(library.data.is_unlisted, destination === 'group');
            if (destination === 'public') assert.equal(library.data.submission_reason, '');
            assert.equal(activity.data.component, 'groups');
            assert.equal(activity.data.item_id, 9);
            assert.match(activity.data.content, /My recommendation message/);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});
test('retry after a failed discussion write updates the saved Library entry without duplicating it', async () => {
    const { page, errors } = await open('group');
    try {
        await manualBook(page);
        await freezeClock(page);
        failNetwork = true;
        await publish(page);
        await page.getByText('The Library entry was saved.', { exact: false }).waitFor();
        assert.equal(await page.getByRole('radio', { name: /^Group library/ }).isDisabled(), true);
        await page
            .getByRole('textbox', { name: 'Description', exact: true })
            .fill('Corrected description');
        // With the clock stopped, the error notice lies over the button until it is closed.
        await page.getByRole('button', { name: /^Dismiss/ }).click();
        failNetwork = false;
        await publish(page);
        await page.getByText('Published.', { exact: true }).first().waitFor();
        assert.equal(
            writes.filter((write) => write.path.endsWith('/items') && write.method === 'POST')
                .length,
            1,
        );
        const update = writes.find(
            (write) => write.path.endsWith('/items/71') && write.method === 'PUT',
        );
        assert.equal(update.data.description, 'Corrected description');
        assert.deepEqual(update.data.collections, [91]);
        assert.equal(update.data.expected_revision, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('article and video recommendations create the matching Library type and video preview contains a player', async () => {
    for (const kind of ['Article', 'Video']) {
        const { page, errors } = await open();
        try {
            await page.getByRole('button', { name: 'Recommend', exact: true }).click();
            await page.getByRole('menuitem', { name: kind, exact: true }).click();
            await page
                .getByRole('textbox', { name: 'Title', exact: false })
                .fill(`Recommended ${kind}`);
            await page
                .getByRole('textbox', { name: `${kind} URL`, exact: false })
                .fill(
                    kind === 'Video'
                        ? 'https://youtu.be/dQw4w9WgXcQ'
                        : 'https://example.com/article',
                );
            await freezeClock(page);
            await page.getByRole('button', { name: 'Preview post', exact: true }).click();
            const preview = page.getByRole('region', { name: 'Post preview' });
            await preview.waitFor();
            if (kind === 'Video') {
                // The player is loaded from YouTube only when somebody presses play.
                const play = preview.getByRole('button', { name: /^Play/ });
                await play.waitFor({ timeout: 10000 });
                assert.equal(await preview.locator('iframe').count(), 0);
                await play.click();
                await preview.locator('iframe').waitFor({ timeout: 10000 });
                assert.equal(await preview.locator('iframe').count(), 1);
                if (screenshots)
                    await page.screenshot({
                        path: path.join(screenshots, 'video-recommendation-mobile.png'),
                    });
            }
            await page.getByRole('button', { name: 'Post', exact: true }).click();
            await page.getByText('Published.', { exact: true }).first().waitFor();
            assert.equal(writes[0].data.type_slug, kind.toLowerCase());
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});
test('manual book entry remains available when providers fail', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Recommend', exact: true }).click();
        await page.getByRole('menuitem', { name: 'Book', exact: true }).click();
        await page
            .getByRole('textbox', { name: 'Book title, author or ISBN' })
            .fill('Beyond Resistance');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByRole('alert').waitFor();
        await page.getByRole('button', { name: 'Enter book details manually' }).click();
        await page.getByRole('textbox', { name: 'Title', exact: false }).fill('Beyond Resistance');
        assert.equal(await page.getByRole('textbox', { name: 'ISBN (optional)' }).count(), 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('mobile task event dates sit above the full-width activity text', async () => {
    const { page, errors } = await open('tasks', 390);
    try {
        const message = page.getByText(
            'Another member updated “A longer task title which must remain readable on mobile”',
            { exact: true },
        );
        await message.waitFor();
        const date = page.locator('time').first();
        const [messageBox, dateBox] = await Promise.all([
            message.boundingBox(),
            date.boundingBox(),
        ]);
        assert.ok(dateBox.y < messageBox.y);
        assert.ok(messageBox.width > 220);
        if (screenshots)
            await page.screenshot({ path: path.join(screenshots, 'task-dates-mobile.png') });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('returning from preview preserves text, tags and poll choices before publication', async () => {
    for (const kind of ['text', 'poll']) {
        const { page, errors } = await open();
        try {
            await page.getByRole('button', { name: `Compose ${kind}` }).click();
            await page.locator('.tiptap').fill('Draft message to keep');
            await page.locator('input[name="tags"]').fill('news, books');
            if (kind === 'poll') {
                await page.locator('input[name="poll.question"]').fill('Which book next?');
                await page.getByPlaceholder('Option 1', { exact: true }).fill('First book');
                await page.getByPlaceholder('Option 2', { exact: true }).fill('Second book');
                await page.getByLabel('Anonymous Voting', { exact: true }).check();
                await page.locator('input[name="poll.is_multiple"]').check();
            }
            await freezeClock(page);
            await page.getByRole('button', { name: 'Preview post', exact: true }).click();
            await page.getByRole('button', { name: 'Edit draft', exact: true }).click();
            assert.match(await page.locator('.tiptap').innerText(), /Draft message to keep/);
            assert.equal(await page.locator('input[name="tags"]').inputValue(), 'news, books');
            await page.getByRole('button', { name: 'Preview post', exact: true }).click();
            await page.getByRole('button', { name: 'Post', exact: true }).click();
            await page.getByRole('button', { name: 'Undo', exact: true }).click();
            if (kind === 'poll') {
                assert.equal(
                    await page.locator('input[name="poll.question"]').inputValue(),
                    'Which book next?',
                );
                assert.equal(
                    await page.getByLabel('Anonymous Voting', { exact: true }).isChecked(),
                    true,
                );
                assert.equal(
                    await page.locator('input[name="poll.is_multiple"]').isChecked(),
                    true,
                );
                assert.equal(
                    await page.getByPlaceholder('Option 2', { exact: true }).inputValue(),
                    'Second book',
                );
            }
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});
test('admins can delete another member’s reply in flat, tree and focused views', async () => {
    for (const view of ['Flat', 'Tree', 'Focus']) {
        const { page, errors } = await open('replies', 1100);
        try {
            await page.getByText('A reply for moderation', { exact: true }).waitFor();
            if (view === 'Focus') {
                await page.getByText('Write a reply...', { exact: true }).click();
                await page.getByRole('button', { name: 'Focus View', exact: false }).click();
                await page
                    .locator('#focus-view-402')
                    .getByRole('button', { name: /^Delete(?: reply)?$/ })
                    .click();
            } else {
                await page.getByRole('button', { name: view, exact: true }).click();
                await page
                    .locator('#activity-402')
                    .getByRole('button', { name: /^Delete(?: reply)?$/ })
                    .click();
            }
            await Promise.all([
                page.waitForResponse((response) => response.request().method() === 'DELETE'),
                page
                    .getByRole('alertdialog')
                    .getByRole('button', { name: 'Delete reply', exact: true })
                    .click(),
            ]);
            const deletion = writes.find(
                (write) => write.method === 'DELETE' && write.path.includes('/activity/'),
            );
            assert.equal(deletion.path, '/wp-json/buddypress/v1/activity/402');
            assert.deepEqual(errors, []);
            if (screenshots && view === 'Tree')
                await page.screenshot({
                    path: path.join(screenshots, 'reply-moderation-desktop.png'),
                });
        } finally {
            await page.close();
        }
    }
});

test('Post appears in the real feed immediately; Undo expires after 15 seconds without another activity write', async () => {
    const { page, errors } = await open('', 1200);
    try {
        await page.getByRole('button', { name: 'Compose text' }).click();
        await page.locator('.tiptap').fill('Visible immediately after Post');
        await freezeClock(page);
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText('Visible immediately after Post', { exact: true })
            .waitFor();
        assert.equal(await page.getByRole('region', { name: 'Post preview' }).count(), 0);
        assert.equal(
            writes.filter((write) => write.path !== '/wp-json/iarf/v1/analytics/impressions')
                .length,
            1,
        );
        await page.clock.fastForward(14900);
        assert.equal(await page.getByRole('button', { name: 'Undo', exact: true }).count(), 1);
        if (screenshots)
            await page.screenshot({
                path: path.join(screenshots, 'published-feed-desktop.png'),
                animations: 'disabled',
            });
        // The visible post may send its ordinary impression telemetry.
        await page.clock.fastForward(200);
        assert.equal(await page.getByRole('button', { name: 'Undo', exact: true }).count(), 0);
        assert.equal(
            writes.filter((write) => write.path !== '/wp-json/iarf/v1/analytics/impressions')
                .length,
            1,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('failed Undo keeps the live post and only restores the draft after a successful retry', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Compose text' }).click();
        await page.locator('.tiptap').fill('Do not duplicate me');
        await freezeClock(page);
        await publish(page);
        await page.getByRole('button', { name: 'Undo', exact: true }).waitFor();
        failDelete = true;
        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        await page.getByRole('button', { name: 'Try Undo again', exact: true }).waitFor();
        assert.equal(await page.locator('.tiptap').count(), 0);
        assert.equal(
            await page
                .getByRole('region', { name: 'Discussion feed' })
                .getByText('Do not duplicate me', { exact: true })
                .count(),
            1,
        );
        failDelete = false;
        await page.getByRole('button', { name: 'Try Undo again', exact: true }).click();
        await resumeAfterUndo(page);
        await page.locator('.tiptap').waitFor();
        assert.match(await page.locator('.tiptap').innerText(), /Do not duplicate me/);
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText('Do not duplicate me', { exact: true })
            .waitFor({ state: 'detached' });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('recommendation choices wrap cleanly and helper text has breathing room at mobile and desktop widths', async () => {
    for (const width of [320, 390, 1155]) {
        const { page, errors } = await open('', width);
        try {
            await page.getByRole('button', { name: 'Recommend', exact: true }).click();
            await page.getByRole('menuitem', { name: 'Book', exact: true }).click();
            const helper = page.getByText('Your recommendation appears in this discussion.', {
                exact: false,
            });
            const kind = page.getByRole('group', { name: 'Recommendation type' });
            const search = page.getByRole('textbox', { name: 'Book title, author or ISBN' });
            // Before a book is chosen there is only the choice and the search: where the
            // Library entry goes is decided after the member says why they recommend it.
            assert.equal(await helper.count(), 0);
            const [kindBox, searchBox] = await Promise.all([
                kind.boundingBox(),
                search.boundingBox(),
            ]);
            assert.ok(
                searchBox.y - (kindBox.y + kindBox.height) >= 16,
                `search cramped at ${width}`,
            );
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
                true,
            );
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `recommendation-book-${width}.png`),
                });
            await kind.getByRole('button', { name: 'Article', exact: true }).click();
            await page.getByRole('button', { name: 'Add cover (optional)' }).waitFor();
            const why = page.locator('[data-recommend-step="why"]');
            const [articleHelper, whyBox, coverBox] = await Promise.all([
                helper.boundingBox(),
                why.boundingBox(),
                page.getByRole('button', { name: 'Add cover (optional)' }).boundingBox(),
            ]);
            assert.ok(coverBox.y - (kindBox.y + kindBox.height) >= 16);
            assert.ok(
                articleHelper.y - (whyBox.y + whyBox.height) >= 16,
                `outcome cramped under the message at ${width}`,
            );
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `recommendation-article-${width}.png`),
                });
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});

test('link URL, link title, message and tags survive publication and Undo', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Compose link' }).click();
        await page.locator('input[name="link_url"]').fill('https://example.com/source');
        await page.locator('input[name="link_title"]').fill('A useful source');
        await page.locator('.tiptap').fill('Why this source matters');
        await page.locator('input[name="tags"]').fill('reading, links');
        await publish(page);
        await page
            .getByRole('region', { name: 'Discussion feed' })
            .getByText('A useful source', { exact: true })
            .waitFor();
        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        await page.locator('input[name="link_url"]').waitFor();
        assert.equal(
            await page.locator('input[name="link_url"]').inputValue(),
            'https://example.com/source',
        );
        assert.equal(
            await page.locator('input[name="link_title"]').inputValue(),
            'A useful source',
        );
        assert.equal(await page.locator('input[name="tags"]').inputValue(), 'reading, links');
        assert.match(await page.locator('.tiptap').innerText(), /Why this source matters/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('photo selection and file attachments survive Undo without deleting the source media', async () => {
    const { page, errors } = await open('', 1100);
    try {
        await page.getByRole('button', { name: 'Compose image' }).click();
        await page.getByText('Choose photos or diagrams', { exact: true }).click();
        await page.getByRole('button', { name: 'A retained photo' }).click();
        await page.getByRole('button', { name: 'Insert Selected', exact: true }).click();
        await page.locator('.tiptap').fill('A photo to keep');
        await publish(page);
        await page.getByRole('button', { name: 'Undo', exact: true }).waitFor();
        assert.equal(writes[0].data.attachments[0].attachment_id, 81);
        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        await page.locator('.tiptap').waitFor();
        assert.match(await page.locator('.tiptap').innerText(), /A photo to keep/);
        await publish(page);
        await page.getByRole('button', { name: 'Undo', exact: true }).waitFor();
        assert.equal(writes[2].data.attachments[0].attachment_id, 81);
        assert.equal(
            writes.filter((write) => write.method === 'DELETE' && write.path.includes('/media/'))
                .length,
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('editor More menu escapes a short clipping container and supports keyboard selection', async () => {
    const { page, errors } = await open('bounded-editor', 320);
    try {
        await page.getByRole('button', { name: 'More formatting', exact: true }).click();
        const menu = page.getByRole('menu', { name: 'More formatting', exact: true });
        const code = menu.getByRole('menuitem', { name: 'Code Block', exact: true });
        await code.click({ trial: true });
        await menu.press('End');
        assert.equal(await code.evaluate((el) => el === document.activeElement), true);
        if (screenshots)
            await page.screenshot({
                path: path.join(screenshots, 'bounded-editor-menu-320.png'),
                animations: 'disabled',
            });
        await menu.press('Escape');
        await menu.waitFor({ state: 'detached' });
        await page.waitForFunction(
            () => document.activeElement?.getAttribute('aria-label') === 'More formatting',
        );
        assert.equal(
            await page
                .getByRole('button', { name: 'More formatting', exact: true })
                .evaluate((el) => el === document.activeElement),
            true,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('mobile composers and editors fill the viewport with independently scrolling content', async () => {
    for (const scenario of ['', 'edit']) {
        const { page, errors } = await open(scenario, 320);
        try {
            if (!scenario)
                await page.getByRole('button', { name: 'Compose text', exact: true }).click();
            const close = page.getByRole('button', {
                name: scenario ? 'Close editor' : 'Close post dialog',
                exact: true,
            });
            const form = page.locator('form');
            const panel = scenario ? form : form.locator('..');
            await page.locator('.tiptap').fill('Keep this draft while the screen changes.');
            for (const height of [844, 430]) {
                await page.setViewportSize({ width: 320, height });
                const bounds = await panel.boundingBox();
                assert.ok(
                    Math.abs(bounds.x) < 1 &&
                        Math.abs(bounds.y) < 1 &&
                        Math.abs(bounds.width - 320) < 1 &&
                        Math.abs(bounds.height - height) < 1,
                    `mobile ${scenario || 'composer'} does not fill 320×${height}: ${JSON.stringify(bounds)}`,
                );
                const headerBefore = await close.boundingBox();
                await page
                    .getByRole('button', { name: scenario ? 'Save Changes' : 'Post', exact: true })
                    .scrollIntoViewIfNeeded();
                const headerAfter = await close.boundingBox();
                assert.ok(
                    Math.abs(headerAfter.y - headerBefore.y) < 1 && headerAfter.y >= 0,
                    'header scrolled out of view',
                );
                const body = scenario ? form.locator('.custom-scrollbar').first() : form;
                assert.equal(await body.evaluate((el) => getComputedStyle(el).overflowY), 'auto');
                assert.equal(
                    await page.evaluate(() => document.documentElement.style.overflow),
                    'hidden',
                );
                assert.equal(
                    await form.evaluate((el) => el.scrollWidth <= el.clientWidth + 1),
                    true,
                );
            }
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `fullscreen-${scenario || 'composer'}-320.png`),
                    animations: 'disabled',
                });
            await page.setViewportSize({ width: 1200, height: 844 });
            await page.locator('.tiptap').waitFor();
            assert.match(await page.locator('.tiptap').innerText(), /Keep this draft/);
            if (scenario) {
                await page.waitForFunction(() => {
                    const form = document.querySelector('form');
                    return (
                        form &&
                        getComputedStyle(form).position === 'relative' &&
                        document.documentElement.style.overflow === ''
                    );
                });
                assert.equal(
                    await form.evaluate((el) => getComputedStyle(el).position),
                    'relative',
                );
                assert.equal(
                    await page.evaluate(() => document.documentElement.style.overflow),
                    '',
                );
            } else {
                const desktop = await panel.boundingBox();
                assert.ok(
                    desktop.x > 0 && desktop.y > 0 && desktop.height <= 844 * 0.9 + 1,
                    `desktop composer bounds: ${JSON.stringify(desktop)}; styles: ${JSON.stringify(await panel.evaluate((el) => ({ height: getComputedStyle(el).height, maxHeight: getComputedStyle(el).maxHeight, width: innerWidth, viewportHeight: innerHeight })))}`,
                );
            }
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            if (scenario) {
                // Changes to a published post are kept nowhere else, so closing asks first.
                await page
                    .getByRole('alertdialog', { name: 'Leave without saving?' })
                    .getByRole('button', { name: 'Leave without saving', exact: true })
                    .click();
            }
            await page.locator('.tiptap').waitFor({ state: 'detached' });
            assert.equal(await page.evaluate(() => document.documentElement.style.overflow), '');
            assert.equal(writes.length, 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});

test('General group posts clearly allow an omitted title', async () => {
    const { page, errors } = await open('group');
    try {
        await page.getByRole('button', { name: 'Compose text' }).click();
        const title = page.getByRole('textbox', { name: 'Topic Title (optional)', exact: true });
        assert.equal(await title.getAttribute('aria-required'), 'false');
        await page.locator('.tiptap').fill('An untitled group update');
        await page.getByRole('button', { name: 'Preview post', exact: true }).click();
        await page.getByRole('region', { name: 'Post preview' }).waitFor();
        assert.deepEqual(errors, []);
        assert.equal(writes.length, 0);
    } finally {
        await page.close();
    }
});

test('Markdown paste and file import preserve complex Mermaid fences with internal blank lines', async () => {
    const mermaidSource = [
        'flowchart TB',
        '    subgraph reception["1845 · Recognition across the Atlantic"]',
        '        B["Breslau congregation<br/>Declaration adopted 16 February"]',
        '        C["Christian Register<br/>American Unitarian newspaper"]',
        '        B -->|"April: twelve doctrinal articles published"| C',
        '    end',
        '',
        '    subgraph cooperation["1854 · Direct correspondence"]',
        '        P["Theodore Parker<br/>Boston"]',
        '        R["Johannes Ronge"]',
        '        P -->|"19 May: admiration and offer of cooperation"| R',
        '    end',
        '',
        '    subgraph participation["By 1870 · Organisational and publishing connections"]',
        '        G["German free congregations<br/>in North America"]',
        '        F["American Free Religious Association<br/>Founded 1867"]',
        '        G <--> |"Official correspondence"| F',
        '    end',
        '',
        '    E["Ralph Waldo Emerson"] -->|"Participated in"| F',
    ].join('\n');
    const markdown = `# Imported notes\n\nBefore the diagram.\n\n\`\`\`mermaid\n${mermaidSource}\n\`\`\`\n\nAfter the diagram.\n\n\`\`\`js\nconst value = 1;\n\`\`\``;
    for (const route of ['paste', 'file']) {
        const { page, errors } = await open('group');
        try {
            await page.getByRole('button', { name: 'Compose text' }).click();
            await page.getByRole('button', { name: 'More formatting', exact: true }).click();
            if (route === 'paste') {
                await page.getByRole('menuitem', { name: 'Paste Markdown', exact: true }).click();
                await page.getByRole('textbox', { name: 'Markdown Content' }).fill(markdown);
                await page.getByRole('button', { name: 'Save', exact: true }).click();
            } else {
                const chooser = page.waitForEvent('filechooser');
                await page
                    .getByRole('menuitem', { name: 'Upload Markdown file', exact: true })
                    .click();
                await (
                    await chooser
                ).setFiles({
                    name: 'diagram.md',
                    mimeType: 'text/markdown',
                    buffer: Buffer.from(markdown),
                });
            }
            await page.locator('.tiptap figure.iarf-mermaid').waitFor();
            const importedSource = await page.locator('.tiptap .iarf-mermaid-source').innerText();
            assert.match(importedSource, /end\n\n    subgraph cooperation/);
            assert.match(importedSource, /G <--> \|"Official correspondence"\| F/);
            assert.match(importedSource, /Ralph Waldo Emerson/);
            assert.doesNotMatch(importedSource, /After the diagram|<\/code>/);
            assert.equal(
                await page.locator('.tiptap pre').filter({ hasText: 'const value = 1;' }).count(),
                1,
            );
            await page.getByRole('button', { name: 'Preview post', exact: true }).click();
            await page
                .getByRole('region', { name: 'Post preview' })
                .locator('.iarf-mermaid-rendered svg')
                .waitFor();
            await freezeClock(page);
            await publish(page);
            await page.getByText('Published.', { exact: true }).first().waitFor();
            const feed = page.getByRole('region', { name: 'Discussion feed' });
            await feed.locator('.iarf-mermaid-rendered svg').waitFor();
            assert.match(writes[0].data.content, /figure class="iarf-mermaid"/);
            assert.match(await feed.innerText(), /After the diagram/);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});

test('Markdown tables remain editable and responsive through paste, import, preview and publishing', async () => {
    const markdown =
        '| Item | Count | Status | Owner | Notes |\n| :--- | ---: | :---: | --- | --- |\n| Alpha | 12 | Ready | Member | A useful note |\n| Beta | 3 | Waiting | Another member | https://example.org/averylongunbrokentablevaluewhichmustnotstretchthepage |';
    for (const route of ['paste', 'file']) {
        const { page, errors } = await open('group', 320);
        try {
            await page.getByRole('button', { name: 'Compose text' }).click();
            await page.getByRole('button', { name: 'More formatting', exact: true }).click();
            if (route === 'paste') {
                await page.getByRole('menuitem', { name: 'Paste Markdown', exact: true }).click();
                await page.getByRole('textbox', { name: 'Markdown Content' }).fill(markdown);
                await page.getByRole('button', { name: 'Save', exact: true }).click();
            } else {
                const chooser = page.waitForEvent('filechooser');
                await page
                    .getByRole('menuitem', { name: 'Upload Markdown file', exact: true })
                    .click();
                await (
                    await chooser
                ).setFiles({
                    name: 'table.md',
                    mimeType: 'text/markdown',
                    buffer: Buffer.from(markdown),
                });
            }
            const table = page.locator('.tiptap table');
            await table.waitFor();
            assert.equal(await table.locator('tr').count(), 3);
            assert.equal(await table.locator('th').count(), 5);
            assert.equal(
                await table
                    .locator('th')
                    .nth(1)
                    .evaluate((el) => getComputedStyle(el).textAlign),
                'right',
            );
            assert.equal(
                await table
                    .locator('td')
                    .nth(2)
                    .evaluate((el) => getComputedStyle(el).textAlign),
                'center',
            );
            await table.locator('td').first().click();
            await page.getByRole('button', { name: 'Add row', exact: true }).click();
            assert.equal(await table.locator('tr').count(), 4);
            await page.getByRole('button', { name: 'Add column', exact: true }).click();
            assert.equal(await table.locator('tr').first().locator('th,td').count(), 6);
            await table.locator('tr').first().locator('th,td').nth(1).locator('p').click();
            await page.keyboard.type('Temporary');
            assert.equal(
                await table.locator('tr').first().locator('th,td').nth(1).innerText(),
                'Temporary',
            );
            await page
                .getByRole('combobox', { name: 'Table actions' })
                .selectOption('deleteColumn');
            assert.equal(await table.locator('tr').first().locator('th,td').count(), 5);
            assert.match(await table.innerText(), /Alpha/);
            const controls = page.getByRole('group', { name: 'Table controls' });
            const bounds = await controls.locator('button, select').evaluateAll((nodes) =>
                nodes.map((node) => ({
                    top: node.getBoundingClientRect().top,
                    height: node.getBoundingClientRect().height,
                })),
            );
            assert.ok(
                Math.max(...bounds.map((box) => box.top)) -
                    Math.min(...bounds.map((box) => box.top)) <
                    2,
                JSON.stringify(bounds),
            );
            assert.ok(
                Math.max(...bounds.map((box) => box.height)) -
                    Math.min(...bounds.map((box) => box.height)) <
                    2,
                JSON.stringify(bounds),
            );
            assert.equal(
                await controls.getByRole('button', { name: 'Add row', exact: true }).innerText(),
                'Row',
            );
            assert.equal(
                await controls.getByRole('combobox').locator('option:checked').innerText(),
                'More',
            );
            const wrapper = page.locator('.tiptap .tableWrapper');
            assert.equal(await wrapper.evaluate((el) => el.scrollWidth > el.clientWidth), true);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
                true,
            );
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `table-editor-${route}-320.png`),
                });
            assert.equal(await controls.locator('.iarf-table-more-mobile').isVisible(), true);
            await page.setViewportSize({ width: 1200, height: 844 });
            assert.equal(await controls.locator('.iarf-table-more-desktop').isVisible(), true);
            assert.equal(await controls.locator('.iarf-table-more-mobile').isVisible(), false);
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `table-editor-${route}-1200.png`),
                });
            await page.setViewportSize({ width: 320, height: 844 });
            await page.getByRole('button', { name: 'Preview post', exact: true }).click();
            const preview = page.getByRole('region', { name: 'Post preview' });
            await preview.locator('table').waitFor();
            const scrollRegion = preview.getByRole('region', {
                name: /Table; scroll horizontally/,
            });
            await scrollRegion.focus();
            await page.keyboard.press('ArrowRight');
            await page.waitForFunction(() => document.activeElement?.scrollLeft > 0);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
                true,
            );
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `table-preview-${route}-320.png`),
                });
            await page.setViewportSize({ width: 1200, height: 844 });
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `table-preview-${route}-1200.png`),
                });
            await freezeClock(page);
            await publish(page);
            await page.getByText('Published.', { exact: true }).first().waitFor();
            const feed = page.getByRole('region', { name: 'Discussion feed' });
            await feed.locator('table').waitFor();
            assert.equal(await feed.locator('th').count(), 5);
            assert.match(writes[0].data.content, /text-align: right/);
            await page.getByRole('button', { name: 'Undo', exact: true }).click();
            await page.locator('.tiptap table').waitFor();
            assert.equal(await page.locator('.tiptap table tr').count(), 4);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});

test('tables can be inserted, navigated with Tab, and removed from the editor', async () => {
    const { page, errors } = await open('group');
    try {
        await page.getByRole('button', { name: 'Compose text' }).click();
        await page.getByRole('button', { name: 'More formatting', exact: true }).click();
        await page.getByRole('menuitem', { name: 'Insert table', exact: true }).click();
        const table = page.locator('.tiptap table');
        assert.equal(await table.locator('tr').count(), 3);
        await table.locator('th').first().click();
        await page.keyboard.type('Heading');
        await page.keyboard.press('Tab');
        await page.keyboard.type('Second heading');
        assert.equal(await table.locator('th').nth(1).innerText(), 'Second heading');
        await page.getByRole('combobox', { name: 'Table actions' }).selectOption('deleteTable');
        assert.equal(await page.locator('.tiptap table').count(), 0);
        await page.keyboard.press('Control+z');
        await table.waitFor();
        assert.equal(await table.locator('tr').count(), 3);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('pasted HTML tables retain merged cells and safe formatting when reopened', async () => {
    const { page, errors } = await open('group');
    try {
        await page.getByRole('button', { name: 'Compose text' }).click();
        await page.locator('.tiptap').focus();
        await page.locator('.tiptap').evaluate((el) => {
            const data = new DataTransfer();
            data.setData(
                'text/html',
                '<table><tr><th colspan="2">Combined heading</th></tr><tr><td rowspan="2"><strong>Shared</strong></td><td style="text-align:right" onclick="alert(1)">12</td></tr><tr><td><a href="https://example.org">Reference</a></td></tr></table>',
            );
            el.dispatchEvent(
                new ClipboardEvent('paste', {
                    clipboardData: data,
                    bubbles: true,
                    cancelable: true,
                }),
            );
        });
        const table = page.locator('.tiptap table');
        await table.waitFor();
        assert.equal(await table.locator('th').getAttribute('colspan'), '2');
        assert.equal(await table.locator('td').first().getAttribute('rowspan'), '2');
        assert.equal(await table.locator('[onclick]').count(), 0);
        await freezeClock(page);
        await publish(page);
        await page.getByText('Published.', { exact: true }).first().waitFor();
        assert.match(writes[0].data.content, /rowspan="2"/);
        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        await table.waitFor();
        assert.equal(await table.locator('th').getAttribute('colspan'), '2');
        assert.equal(await table.locator('td strong').innerText(), 'Shared');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

for (const width of [390, 1280]) {
    test(`notification actions are discoverable and keyboard navigable at ${width}px`, async () => {
        const { page, errors } = await open('', width);
        try {
            await page.getByRole('button', { name: 'Compose text' }).click();
            const editor = page.locator('.tiptap');
            await editor.click();
            await page.keyboard.type('@');
            const list = page.getByRole('listbox', { name: 'Actions and mentions' });
            await list.getByRole('option', { name: /Custom notification subject/ }).waitFor();
            assert.equal(await list.getByRole('option').count(), 4);
            assert.match(await list.locator('[aria-selected="true"]').textContent(), /Notify only/);
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `notification-actions-${width}.png`),
                });
            await page.keyboard.press('ArrowUp');
            assert.match(await list.locator('[aria-selected="true"]').textContent(), /Everyone/);
            await page.keyboard.press('ArrowUp');
            assert.match(
                await list.locator('[aria-selected="true"]').textContent(),
                /Custom notification subject/,
            );
            await page.keyboard.press('Enter');
            const subject = page.getByRole('textbox', {
                name: 'Notification subject',
                exact: true,
            });
            await subject.waitFor();
            assert.equal(
                await subject.evaluate((element) => document.activeElement === element),
                true,
            );
            assert.equal(await editor.textContent(), '');
            await subject.fill('Draft agenda — review by Friday');
            await subject.press('Enter');
            await page.keyboard.type('Please review the attached draft.');
            if (screenshots)
                await page.screenshot({
                    path: path.join(screenshots, `notification-subject-${width}.png`),
                });
            await page.getByRole('button', { name: 'Post', exact: true }).click();
            await page.getByRole('button', { name: 'Undo', exact: true }).click();
            await subject.waitFor();
            assert.equal(await subject.inputValue(), 'Draft agenda — review by Friday');
            const write = writes.find((write) => write.path === '/wp-json/iarf/v1/activity');
            assert.equal(write.data.notification_subject, 'Draft agenda — review by Friday');
            assert.doesNotMatch(write.data.content, /@subject|Draft agenda/);
            await page.getByRole('button', { name: 'Remove', exact: true }).click();
            assert.equal(await subject.count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}

test('reply subject search, Escape, empty results and pointer selection preserve the message', async () => {
    const { page, errors } = await open('reply-composer', 390);
    try {
        const editor = page.locator('.tiptap');
        await editor.click();
        await page.keyboard.type('@');
        await page.getByRole('option', { name: /Custom notification subject/ }).waitFor();
        await page.keyboard.press('Escape');
        assert.equal(await page.getByRole('listbox').count(), 0);
        await page.keyboard.press('Enter');
        assert.equal(
            await page.getByRole('textbox', { name: 'Notification subject', exact: true }).count(),
            0,
        );
        await editor.press('ControlOrMeta+A');
        await editor.press('Backspace');
        await page.keyboard.type('@zzzzzz');
        await page
            .getByText('No matching actions or members.', { exact: true })
            .waitFor({ timeout: 5000 })
            .catch(async (error) => {
                if (screenshots)
                    await page.screenshot({
                        path: path.join(screenshots, 'reply-empty-failure.png'),
                    });
                throw error;
            });
        await page.keyboard.press('Enter');
        assert.match(await editor.textContent(), /@zzzzzz/);
        await editor.press('ControlOrMeta+A');
        await editor.press('Backspace');
        await page.keyboard.type('@topic');
        await page
            .getByRole('option', { name: /Custom notification subject/ })
            .click({ timeout: 5000 })
            .catch(async (error) => {
                if (screenshots)
                    await page.screenshot({
                        path: path.join(screenshots, 'reply-subject-failure.png'),
                    });
                throw error;
            });
        const subject = page.getByRole('textbox', { name: 'Notification subject', exact: true });
        await subject.fill('Meeting draft ready for review');
        await editor.fill('Here is the draft.');
        await Promise.all([
            page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname.endsWith('/iarf/v1/activity'),
            ),
            page.getByRole('button', { name: 'Reply', exact: true }).click(),
        ]);
        const write = writes.find((write) => write.path === '/wp-json/iarf/v1/activity');
        assert.equal(write.data.notification_subject, 'Meeting draft ready for review');
        assert.equal(write.data.type, 'activity_comment');
        assert.equal(write.data.primary_item_id, 401);
        assert.doesNotMatch(write.data.content, /@topic/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Focus View supports subject actions without submitting the reply', async () => {
    const { page, errors } = await open('focus-composer', 1280);
    try {
        const editor = page.locator('.tiptap');
        await editor.click();
        await page.keyboard.type('@subject');
        await page.getByRole('option', { name: /Custom notification subject/ }).waitFor();
        await page.keyboard.press('Tab');
        const subject = page.getByRole('textbox', { name: 'Notification subject', exact: true });
        await subject.fill('Budget draft — comments requested');
        await subject.press('Enter');
        assert.equal(writes.length, 0);
        assert.equal(await editor.evaluate((element) => document.activeElement === element), true);
        await page.keyboard.type('Please comment on the budget.');
        if (screenshots)
            await page.screenshot({
                path: path.join(screenshots, 'notification-focus-desktop.png'),
            });
        await Promise.all([
            page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname.endsWith('/iarf/v1/activity'),
            ),
            page.getByRole('button', { name: /Post Reply/ }).click(),
        ]);
        assert.equal(
            writes.find((write) => write.path === '/wp-json/iarf/v1/activity').data
                .notification_subject,
            'Budget draft — comments requested',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('member mentions and audience actions still work alongside subject actions', async () => {
    const { page, errors } = await open('reply-composer', 390);
    try {
        let memberSearches = 0;
        await page.route('**/buddypress/v1/members?**', (route) => {
            memberSearches++;
            return route.fulfill({
                contentType: 'application/json',
                body: JSON.stringify([{ id: 23, name: 'Jane Doe', mention_name: 'jane' }]),
            });
        });
        const editor = page.locator('.tiptap');
        await editor.click();
        await page.keyboard.type('@');
        await page.getByRole('listbox').waitFor();
        assert.equal(memberSearches, 0, 'bare @ does not fetch arbitrary members');
        await page.keyboard.type('jane');
        await page.getByRole('option', { name: /Jane Doe/ }).waitFor();
        await page.keyboard.press('Enter');
        assert.match(await editor.innerHTML(), /data-id="jane"/);
        await page.keyboard.type(' @only');
        await page.getByRole('option', { name: /Notify only selected members/ }).click();
        await page.getByText('Notify only selected members', { exact: true }).waitFor();
        assert.doesNotMatch(await editor.textContent(), /@only/);
        assert.equal(writes.length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('profile composer sends the subject through the canonical activity endpoint', async () => {
    const { page, errors } = await open('member-composer', 390);
    try {
        await page.getByRole('button', { name: /What's new/ }).click();
        const editor = page.locator('.tiptap');
        await editor.click();
        await page.keyboard.type('@subject');
        await page.getByRole('option', { name: /Custom notification subject/ }).click();
        await page
            .getByRole('textbox', { name: 'Notification subject', exact: true })
            .fill('A draft from my profile');
        await editor.fill('Please review this draft.');
        await Promise.all([
            page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname.endsWith('/iarf/v1/activity'),
            ),
            page.getByRole('button', { name: 'Post', exact: true }).click(),
        ]);
        assert.equal(
            writes.find((write) => write.path === '/wp-json/iarf/v1/activity').data
                .notification_subject,
            'A draft from my profile',
        );
        assert.equal(
            writes.some((write) => write.path === '/wp-json/buddypress/v1/activity'),
            false,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
