import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import tailwindcss from '@tailwindcss/vite';
import { build } from 'esbuild';
import { build as buildStyles } from 'vite';
import { chromium } from 'playwright';

// The focus ring of the post action bar, drawn by the real index.css and the appearance tokens.
// Keyboard focus shows a 2 px ring in the focus colour of the theme; a mouse press shows none. The
// ring of a menu item is drawn inside it, because the menu clips what lies outside.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const tokensFile = path.join(
    path.dirname(root),
    'wp-content/plugins/iarf-network/inc/appearance-v1/tokens.css',
);
const LIGHT_FOCUS = 'rgb(26, 84, 148)';
const DARK_FOCUS = 'rgb(158, 203, 255)';
let directory, server, browser, origin, styles, tokens;

const entry = `
import { createRoot } from 'react-dom/client';
import ActivityActions from '@/features/activity/components/ActivityActions';

const noop = () => undefined;
const idle = { mutate: noop, isPending: false };
const item = { id: 7, component: 'groups', item_id: 3, type: 'activity_update', content: '<p>Hello</p>', favorite_count: 2, is_notify_all: false };
createRoot(document.getElementById('root')).render(
    <ActivityActions
        item={item}
        isLiked={false}
        isSubscribed={false}
        isPinned={false}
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
    />,
);
`;

before(async () => {
    const { output } = await buildStyles({
        root,
        configFile: false,
        logLevel: 'silent',
        plugins: [tailwindcss()],
        build: { write: false, rollupOptions: { input: path.join(root, 'src/index.css') } },
    });
    styles = output.find(({ fileName }) => fileName.endsWith('.css')).source.toString();
    tokens = await readFile(tokensFile, 'utf8');
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-keyboard-focus-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'keyboard-focus-entry.tsx',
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
                name: 'keyboard-focus-boundaries',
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
            if (url.pathname === '/index.css') {
                res.setHeader('Content-Type', 'text/css');
                res.end(styles);
                return;
            }
            if (url.pathname === '/tokens.css') {
                res.setHeader('Content-Type', 'text/css');
                res.end(tokens);
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/tokens.css"><link rel="stylesheet" href="/index.css"></head><body><div id="root" class="iarf-network" data-iarf-appearance="v1" data-iarf-product="network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1,user_name:'Test member'};</script><script type="module" src="/main.js"></script></body></html>`,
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

async function open(mode) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${origin}/`, { timeout: 30000 });
    await page.getByRole('button', { name: 'More post actions' }).waitFor();
    await page.evaluate(
        (value) => document.documentElement.setAttribute('data-iarf-mode', value),
        mode,
    );
    return { page, errors };
}

const ring = (page, locator) =>
    locator.evaluate((element) => {
        const style = getComputedStyle(element);
        return {
            style: style.outlineStyle,
            width: style.outlineWidth,
            offset: style.outlineOffset,
            color: style.outlineColor,
            focusVisible: element.matches(':focus-visible'),
        };
    });

async function tabTo(page, name) {
    for (let step = 0; step < 8; step += 1) {
        await page.keyboard.press('Tab');
        // An icon-only button is named by its aria-label, the others by their text.
        const label = await page.evaluate(() => {
            const element = document.activeElement;
            return element?.getAttribute('aria-label') ?? element?.textContent ?? '';
        });
        if (label.startsWith(name)) return;
    }
    throw new Error(`Tab never reached ${name}`);
}

test('a keyboard reader sees a 2 px ring on the like button, in the light and in the dark theme', async () => {
    for (const [mode, color] of [
        ['light', LIGHT_FOCUS],
        ['dark', DARK_FOCUS],
    ]) {
        const { page, errors } = await open(mode);
        await tabTo(page, 'Like');
        const like = page.getByRole('button', { name: /^Like(?!d)/ });
        const state = await ring(page, like);
        assert.equal(state.focusVisible, true, `${mode}: the keyboard focus is visible`);
        assert.equal(state.style, 'solid', `${mode}: the ring is drawn`);
        assert.equal(state.width, '2px', `${mode}: the ring is 2 px`);
        assert.equal(state.offset, '2px', `${mode}: the ring has an offset`);
        assert.equal(state.color, color, `${mode}: the ring has the focus colour`);
        assert.deepEqual(errors, []);
        await page.close();
    }
});

test('a mouse press on the like button draws no ring', async () => {
    const { page, errors } = await open('light');
    await page.getByRole('button', { name: /^Like(?!d)/ }).click();
    const state = await ring(page, page.getByRole('button', { name: /^Like/ }));
    assert.equal(state.focusVisible, false);
    assert.equal(state.style, 'none');
    assert.deepEqual(errors, []);
    await page.close();
});

test('a keyboard reader sees a ring inside the post menu item, and a mouse opening the menu draws none', async () => {
    const keyboard = await open('light');
    await tabTo(keyboard.page, 'More post actions');
    await keyboard.page.keyboard.press('Enter');
    await keyboard.page.getByRole('menuitemcheckbox', { name: 'Pin', exact: true }).waitFor();
    await keyboard.page.keyboard.press('ArrowDown');
    const item = await ring(keyboard.page, keyboard.page.locator('[role^="menuitem"]:focus'));
    assert.equal(item.style, 'solid', 'the menu item shows its ring');
    assert.equal(item.width, '2px');
    assert.equal(
        item.offset,
        '-2px',
        'the ring is drawn inside the item, where the menu does not clip it',
    );
    assert.deepEqual(keyboard.errors, []);
    await keyboard.page.close();

    const mouse = await open('light');
    await mouse.page.getByRole('button', { name: 'More post actions' }).click();
    await mouse.page.getByRole('menuitemcheckbox', { name: 'Pin', exact: true }).waitFor();
    const focused = await ring(mouse.page, mouse.page.locator('[role^="menuitem"]:focus'));
    assert.equal(
        focused.focusVisible,
        false,
        'a menu opened by a press does not show the focus ring',
    );
    assert.equal(focused.style, 'none');
    assert.deepEqual(mouse.errors, []);
    await mouse.page.close();
});
