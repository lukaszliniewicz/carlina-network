import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// Pictures pasted or dropped into the real text box. The first box is an ordinary text; the second belongs to a form
// that keeps pictures beside its text, as the post and reply forms do.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const entry = `
import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import RichTextEditor from './src/shared/components/RichTextEditor';
import { usePicturesPending } from './src/shared/editor/picturesPending';
import { mountFeedbackSystem } from './src/shared/feedback/mountFeedbackSystem';
mountFeedbackSystem();
window.taken = [];
window.dropped = 0;
function Page() {
    const [text, setText] = useState(window.startText || '');
    const pending = usePicturesPending();
    const [owned, setOwned] = useState('');
    const [open, setOpen] = useState(true);
    window.html = text;
    window.ownedHtml = owned;
    return (
        <>
            {open && <RichTextEditor value={text} onChange={setText} ariaLabel="Text" />}
            <button onClick={() => setText('')}>Clear</button>
            <button disabled={pending} onClick={() => (window.saved = window.html)}>Save</button>
            <button onClick={() => setOpen(false)}>Close</button>
            <div onDrop={(event) => { event.preventDefault(); window.dropped += event.dataTransfer.files.length; }} onDragOver={(event) => event.preventDefault()}>
                <RichTextEditor value={owned} onChange={setOwned} ariaLabel="Owned text" onPictures={(files) => window.taken.push(...files.map((file) => file.name))} />
            </div>
            <RichTextEditor pictures={false} value={window.plainHtml || ''} onChange={(html) => (window.plainHtml = html)} ariaLabel="Plain text" />
        </>
    );
}
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={new QueryClient()}><Page /></QueryClientProvider>,
);`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-text-pictures-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'text-pictures.tsx',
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
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            return res.end(await readFile(path.join(directory, 'main.js')));
        }
        if (req.url.startsWith('/files/')) {
            res.setHeader('Content-Type', 'image/svg+xml');
            return res.end(
                '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><rect width="40" height="40"/></svg>',
            );
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><style>.ProseMirror{min-height:80px;padding:8px}</style></head><body class="iarf-network"><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:11,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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

/** Opens the page. An upload waits until `state.release()` when `hold` is set, and fails when its name is refused. */
async function open({ hold = false, refuse = '', slow = '', text = '' } = {}) {
    const context = await browser.newContext({
        permissions: ['clipboard-read', 'clipboard-write'],
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10_000);
    const state = { uploads: [], errors: [], release: () => {} };
    const held = hold ? new Promise((resolve) => (state.release = resolve)) : null;
    page.on('pageerror', (error) => state.errors.push(error.message));
    await page.route('**/wp-json/**', async (route) => {
        const name = /filename="([^"]+)"/.exec(route.request().postData() ?? '')?.[1] ?? '';
        state.uploads.push(name);
        const id = 900 + state.uploads.length;
        if (held) await held;
        if (slow && name.startsWith(slow)) await new Promise((resolve) => setTimeout(resolve, 400));
        if (refuse && name.startsWith(refuse))
            return route.fulfill({
                status: 415,
                contentType: 'application/json',
                body: JSON.stringify({ code: 'refused', message: 'This picture is too large.' }),
            });
        return route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                id,
                source_url: `/files/${name}`,
                mime_type: 'image/png',
                title: { rendered: name.replace(/\.\w+$/, '') },
            }),
        });
    });
    await page.addInitScript((start) => (window.startText = start), text);
    await page.goto(origin);
    return { page, state, close: () => context.close() };
}
const box = (page, name = 'Text') => page.getByRole('textbox', { name, exact: true });
const pictures = (page) =>
    page.evaluate(() =>
        [...new DOMParser().parseFromString(window.html, 'text/html').images].map((image) => ({
            src: image.getAttribute('src'),
            alt: image.getAttribute('alt') ?? '',
            id: image.dataset.iarfAttachmentId,
        })),
    );
/** Pastes or drops files the way the browser hands them over. */
const hand = (page, kind, files, { target = 'Text', text = '' } = {}) =>
    page.evaluate(
        ({ kind, files, target, text }) => {
            const data = new DataTransfer();
            for (const [name, type] of files) data.items.add(new File(['x'], name, { type }));
            if (text) data.setData('text/plain', text);
            const element = document.querySelector(`[aria-label="${target}"]`);
            const { left, top } = element.getBoundingClientRect();
            const event =
                kind === 'paste'
                    ? new ClipboardEvent('paste', {
                          clipboardData: data,
                          bubbles: true,
                          cancelable: true,
                      })
                    : new DragEvent('drop', {
                          dataTransfer: data,
                          bubbles: true,
                          cancelable: true,
                          clientX: left + 12,
                          clientY: top + 12,
                      });
            element.dispatchEvent(event);
            return event.defaultPrevented;
        },
        { kind, files, target, text },
    );

test('a screenshot on the clipboard is uploaded and put in with Ctrl+V', async () => {
    const { page, state, close } = await open({ hold: true });
    await box(page).click();
    await page.keyboard.type('Before');
    await page.evaluate(async () => {
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 4;
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
    });
    await page.keyboard.press('Control+V');
    await page.getByText('Uploading 1 picture…').waitFor();
    // Writing goes on while the picture is on its way, and what is written comes after it.
    await page.keyboard.type('After');
    assert.equal((await page.evaluate(() => window.html)).includes('Uploading'), false);
    state.release();
    await box(page).locator('img').waitFor();
    assert.equal(await page.getByText('Uploading 1 picture…').count(), 0);
    assert.deepEqual(await pictures(page), [{ src: '/files/image.png', alt: '', id: '901' }]);
    const html = await page.evaluate(() => window.html);
    assert.ok(html.indexOf('Before') < html.indexOf('<img'), html);
    assert.ok(html.indexOf('<img') < html.indexOf('After'), html);
    await page.keyboard.type('!');
    assert.ok((await page.evaluate(() => window.html)).includes('After!'));
    assert.deepEqual(state.errors, []);
    await close();
});

test('several dropped pictures arrive in their order, and one that fails says why', async () => {
    const { page, state, close } = await open({ refuse: 'two' });
    assert.equal(
        await hand(
            page,
            'drop',
            [
                ['one.png', 'image/png'],
                ['two.png', 'image/png'],
                ['three.heif', ''],
            ]
                .filter(([name]) => name !== 'three.heif')
                .concat([['three.webp', 'image/webp']]),
        ),
        true,
    );
    await page.getByText('Upload failed: This picture is too large.').last().waitFor();
    await box(page).locator('img').nth(1).waitFor();
    assert.deepEqual(
        (await pictures(page)).map(({ alt }) => alt),
        ['one', 'three'],
    );
    assert.deepEqual(state.errors, []);
    await close();
});

test('text on the clipboard stays text, also when an office program adds a picture of it', async () => {
    const { page, state, close } = await open();
    await box(page).click();
    await hand(page, 'paste', [['image.png', 'image/png']], { text: 'Two cells\tof a table' });
    await page.waitForFunction(() => window.html.includes('Two cells'));
    // A file manager adds the name of the file: there the file is meant.
    await hand(page, 'paste', [['plan.png', 'image/png']], { text: '/home/mary/plan.png' });
    await box(page).locator('img').waitFor();
    assert.deepEqual(state.uploads, ['plan.png']);
    assert.equal((await page.evaluate(() => window.html)).includes('/home/mary'), false);
    await close();
});

test('a dropped document does not take the page away', async () => {
    const { page, state, close } = await open();
    assert.equal(await hand(page, 'drop', [['minutes.pdf', 'application/pdf']]), true);
    await page.getByText('Only pictures can be put into the text.').last().waitFor();
    assert.deepEqual(state.uploads, []);
    await close();
});

test('a text whose readers could not open a picture takes none and says so', async () => {
    const { page, state, close } = await open();
    const refusal = page.getByText('Pictures cannot be added to this text.');
    await box(page, 'Plain text').click();
    await page.keyboard.type('Before.');
    await hand(page, 'paste', [['image.png', 'image/png']], { target: 'Plain text' });
    await refusal.last().waitFor();
    assert.equal(
        await hand(page, 'drop', [['photo.jpg', 'image/jpeg']], { target: 'Plain text' }),
        true,
        'the browser does not open the picture in place of the page',
    );
    await page.keyboard.type(' After.');
    assert.equal(await page.evaluate(() => window.plainHtml), '<p>Before. After.</p>');
    assert.deepEqual(state.uploads, []);
    // Two of the three boxes offer the button.
    assert.equal(await page.getByRole('button', { name: 'Image', exact: true }).count(), 2);
    await close();
});

test('a form that keeps pictures beside its text gets them, each once', async () => {
    const { page, state, close } = await open();
    await box(page, 'Owned text').click();
    await hand(page, 'paste', [['image.png', 'image/png']], { target: 'Owned text' });
    assert.deepEqual(await page.evaluate(() => window.taken), ['image.png']);
    await hand(page, 'drop', [['photo.jpg', 'image/jpeg']], { target: 'Owned text' });
    assert.equal(await page.evaluate(() => window.dropped), 1);
    assert.deepEqual(await page.evaluate(() => window.taken), ['image.png']);
    assert.deepEqual(state.uploads, []);
    assert.equal(await page.evaluate(() => window.ownedHtml.includes('<img')), false);
    await close();
});

for (const step of ['Clear', 'Close']) {
    test(`a picture whose text is gone says so (${step})`, async () => {
        const { page, state, close } = await open({ hold: true });
        await box(page).click();
        await page.keyboard.type('A reply');
        await hand(page, 'paste', [['image.png', 'image/png']]);
        await page.getByText('Uploading 1 picture…').waitFor();
        await page.getByRole('button', { name: step, exact: true }).click();
        await page.getByText('Uploading 1 picture…').waitFor({ state: 'detached' });
        state.release();
        await page.getByText('A picture arrived too late and was not added.').last().waitFor();
        assert.equal((await pictures(page)).length, 0);
        assert.deepEqual(state.errors, []);
        await close();
    });
}

/** The text as its blocks in order: a picture by its name in brackets, a line by what it says, an empty one as _. */
const blocks = (page) =>
    page.evaluate(() => {
        const read = (parent) =>
            [...parent.children].flatMap((node) => {
                if (node.matches('colgroup')) return [];
                if (node.matches('div')) return read(node);
                if (node.matches('ul, ol, li, table, tbody, tr, td, th, blockquote'))
                    return [`${node.tagName.toLowerCase()}(`, ...read(node), ')'];
                const image = node.matches('img') ? node : node.querySelector('img');
                return [image ? `[${image.alt}]` : node.textContent || '_'];
            });
        return read(new DOMParser().parseFromString(window.html, 'text/html').body)
            .join(' ')
            .trim();
    });
const arrived = (page, count) =>
    box(page)
        .locator('img')
        .nth(count - 1)
        .waitFor();

test('typing on after a picture has arrived never replaces it', async () => {
    const { page, state, close } = await open();
    await box(page).click();
    await hand(page, 'paste', [['one.png', 'image/png']]);
    await arrived(page, 1);
    await page.keyboard.type('hello');
    assert.equal(await blocks(page), '[one] hello');
    await page.keyboard.press('Enter');
    await page.keyboard.type('and more');
    await hand(page, 'paste', [['two.png', 'image/png']]);
    await arrived(page, 2);
    await page.keyboard.type('the end');
    assert.equal(await blocks(page), '[one] hello and more [two] the end');
    assert.deepEqual(state.errors, []);
    await close();
});

test('pictures pasted one after the other keep their order, whichever upload is faster', async () => {
    for (const text of ['', 'Before']) {
        for (const slow of ['', 'one', 'two']) {
            const { page, state, close } = await open({ slow });
            await box(page).click();
            if (text) await page.keyboard.type(text);
            for (const name of ['one', 'two', 'three'])
                await hand(page, 'paste', [[`${name}.png`, 'image/png']]);
            await arrived(page, 3);
            await page.keyboard.type('After');
            assert.equal(
                await blocks(page),
                `${text} [one] [two] [three] After`.trim(),
                `text "${text}", slow "${slow}"`,
            );
            assert.deepEqual(state.errors, []);
            await close();
        }
    }
});

for (const [where, text, expected] of [
    ['an empty line between two lines', '<p>One</p><p></p><p>Two</p>', 'One [one] typed Two'],
    [
        'an empty list item',
        '<ul><li><p>One</p></li><li><p></p></li></ul>',
        'ul( li( One ) li( typed [one] ) ) _',
    ],
    [
        'an empty table cell',
        '<table><tbody><tr><td><p></p></td><td><p>Two</p></td></tr></tbody></table>',
        'table( tbody( tr( td( [one] typed ) td( Two ) ) ) ) _',
    ],
]) {
    test(`a picture pasted into ${where} stays there, and so does the caret`, async () => {
        const { page, state, close } = await open({ text });
        await box(page).locator('p:has(> br:only-child), p:empty').first().click();
        // The editor hears of the new caret from the browser, a moment after the click.
        await page.waitForTimeout(100);
        await hand(page, 'paste', [['one.png', 'image/png']]);
        await arrived(page, 1);
        await page.keyboard.type('typed');
        assert.equal(await blocks(page), expected);
        assert.deepEqual(state.errors, []);
        await close();
    });
}

test('a picture pasted into code goes below it and leaves the code whole', async () => {
    const { page, state, close } = await open({
        text: '<pre><code>let a = 1;</code></pre><p>Text</p>',
    });
    await box(page).locator('pre').click();
    await page.keyboard.press('Home');
    await page.keyboard.press('ArrowRight');
    await hand(page, 'paste', [['one.png', 'image/png']]);
    await arrived(page, 1);
    assert.equal(await blocks(page), 'let a = 1; [one] Text');
    assert.deepEqual(state.errors, []);
    await close();
});

test('one step back takes the picture out again and leaves the text', async () => {
    const { page, close } = await open();
    await box(page).click();
    await page.keyboard.type('Some words');
    await page.waitForTimeout(600);
    await hand(page, 'paste', [['one.png', 'image/png']]);
    await arrived(page, 1);
    await page.keyboard.press('Control+z');
    assert.equal(await blocks(page), 'Some words');
    await close();
});

test('a text can be saved only when its pictures are in it', async () => {
    const { page, state, close } = await open({ hold: true });
    const save = page.getByRole('button', { name: 'Save', exact: true });
    await box(page).click();
    await hand(page, 'paste', [['one.png', 'image/png']]);
    await page.getByText('Uploading 1 picture…').waitFor();
    assert.equal(await save.isDisabled(), true);
    state.release();
    await save.click();
    assert.match(await page.evaluate(() => window.saved), /<img[^>]+one\.png/);
    await close();
});

test('every form with a text box takes the pictures itself or waits for them', async () => {
    // MeetingPostEditor is a part of the meeting forms: MeetingEditorActions and MeetingDraftWorkspace wait.
    const parts = [
        'features/groups/components/meetings/MeetingPostEditor.tsx',
        'shared/components/RichTextEditor.tsx',
    ];
    const files = (await readdir(path.join(root, 'src'), { recursive: true })).filter((file) =>
        file.endsWith('.tsx'),
    );
    const careless = [];
    const openCourseTexts = [];
    for (const file of files) {
        const source = await readFile(path.join(root, 'src', file), 'utf8');
        if (!/<RichTextEditor\b(?!H)/.test(source.replace(/useRef<RichTextEditor\w*/g, '')))
            continue;
        const boxes = source.match(/<RichTextEditor\s/g)?.length ?? 0;
        const taken = source.match(/onPictures=|pictures=\{false\}/g)?.length ?? 0;
        if (boxes > taken && !/\|\|\s+picturesPending|disabled=\{picturesPending\}/.test(source))
            careless.push(file);
        if (file.startsWith('features/lms/') && !source.includes('pictures={false}'))
            openCourseTexts.push(file);
    }
    assert.deepEqual(
        careless.filter((file) => !parts.includes(file)),
        [],
    );
    // A course description is copied, translated and published apart from its pictures; course pages hold them.
    assert.deepEqual(openCourseTexts, []);
});
