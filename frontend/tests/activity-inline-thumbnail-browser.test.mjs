// A recommendation is shown as one card with its cover; other small images stay thumbnails in
// the text, and photographs go to the collage.
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-inline-thumbnail-'));
    await build({
        stdin: {
            contents: `import{processContent}from'@/features/activity/components/activityUtils';window.processContent=processContent;`,
            sourcefile: 'inline-thumbnail-entry.ts',
            resolveDir: root,
            loader: 'ts',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><script>${wpI18nStubScript}window.wp.i18n.__=(text)=>text==='Recommended book'?'Empfohlenes Buch':text;</script><script type="module" src="/main.js"></script></body></html>`,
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

const blocksFor = async (html) => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        await page.waitForFunction(() => typeof window.processContent === 'function');
        return await page.evaluate((content) => window.processContent(content), html);
    } finally {
        await page.close();
    }
};

// What the composer writes (src/shared/components/PostUpdateModal.tsx, `card`).
const card =
    '<p>A clear introduction.</p>' +
    '<p><img src="https://books.example/cover.jpg" alt="The World\'s Religions" width="120"></p>' +
    '<blockquote><p><strong>Recommended book</strong></p><p><a href="https://books.example/1">The World\'s Religions</a></p></blockquote>';

const cardOf = async (html) => {
    const page = await browser.newPage();
    try {
        await page.goto(origin);
        await page.waitForFunction(() => typeof window.processContent === 'function');
        return await page.evaluate((content) => {
            const blocks = window.processContent(content);
            const host = document.createElement('div');
            host.innerHTML = blocks[0]?.type === 'html' ? blocks[0].content : '';
            const card = host.querySelector(':scope > .iarf-recommendation-card');
            const cls = (name) => card?.querySelector(`.iarf-recommendation-${name}`);
            return {
                types: blocks.map((block) => block.type),
                card: Boolean(card),
                quote: Boolean(host.querySelector('blockquote')),
                coverInCard:
                    card?.firstElementChild?.matches('img.iarf-recommendation-cover') || false,
                looseImages: host.querySelectorAll(':scope > p > img').length,
                label: cls('label')?.textContent || '',
                title: cls('title')?.textContent || '',
                href: cls('title')?.querySelector('a')?.getAttribute('href') || '',
                byline: cls('byline')?.textContent || '',
                summary: cls('summary')?.textContent || '',
                intro: host.querySelector(':scope > p')?.textContent || '',
            };
        }, html);
    } finally {
        await page.close();
    }
};

test("a recommendation is one card, the cover inside it and the label in the reader's language", async () => {
    const shaped = await cardOf(card);
    assert.deepEqual(shaped.types, ['html']);
    assert.equal(shaped.card, true);
    assert.equal(shaped.quote, false);
    assert.equal(shaped.coverInCard, true);
    assert.equal(shaped.looseImages, 0);
    assert.equal(shaped.label, 'Empfohlenes Buch');
    assert.equal(shaped.title, "The World's Religions");
    assert.equal(shaped.href, 'https://books.example/1');
    assert.equal(shaped.intro, 'A clear introduction.');
});

test('the author line and the summary keep their places', async () => {
    // The Library form (PostUpdateModal): byline then summary, the title in <strong>.
    const both = await cardOf(
        '<blockquote><p><strong>Recommended from the IARF Library</strong></p>' +
            '<p><a href="https://iarf.example/library/7" target="_blank" rel="noopener noreferrer"><strong>Faith in Dialogue</strong></a></p>' +
            '<p>Anna Kowalska</p><p>Short essays on listening across traditions.</p></blockquote>',
    );
    assert.equal(both.label, 'Recommended from the IARF Library');
    assert.equal(both.title, 'Faith in Dialogue');
    assert.equal(both.byline, 'Anna Kowalska');
    assert.equal(both.summary, 'Short essays on listening across traditions.');
    assert.equal(both.coverInCard, false);

    const byline = await cardOf(
        '<blockquote><p><strong>Recommended article</strong></p><p><a href="https://a.example/">On Hospitality</a></p><p>Kofi Mensah, Noor Ahmed</p></blockquote>',
    );
    assert.equal(byline.byline, 'Kofi Mensah, Noor Ahmed');
    assert.equal(byline.summary, '');

    const summary = await cardOf(
        '<blockquote><p><strong>Recommended video</strong></p><p><a href="https://v.example/">A Shared Table</a></p><p>Three communities cook for one another…</p></blockquote>',
    );
    assert.equal(summary.byline, '');
    assert.equal(summary.summary, 'Three communities cook for one another…');
});

test('a quotation that is not a recommendation stays as written', async () => {
    for (const quote of [
        '<blockquote><p>Recommended by everyone who read it.</p><p><a href="https://a.example/">A link</a></p></blockquote>',
        '<blockquote><p><strong>Recommended book</strong></p><p>Read <a href="https://a.example/">this</a> first.</p></blockquote>',
        '<blockquote><p><strong>Recommended book</strong></p></blockquote>',
    ]) {
        const shaped = await cardOf(quote);
        assert.equal(shaped.card, false, quote);
        assert.equal(shaped.quote, true, quote);
    }
});

test('a small image elsewhere in the text stays a thumbnail', async () => {
    const blocks = await blocksFor(
        '<p>A clear introduction.</p><p><img src="https://books.example/cover.jpg" alt="Cover" width="120"></p><p>More soon.</p>',
    );
    assert.deepEqual(
        blocks.map((block) => block.type),
        ['html'],
    );
    assert.match(blocks[0].content, /<img[^>]*class="iarf-inline-thumbnail"/);
});

test('a photograph still goes to the collage', async () => {
    for (const photo of [
        '<p><img src="https://iarf.example/photo.jpg" alt="Meeting"></p>',
        '<p><img src="https://iarf.example/photo.jpg" alt="Meeting" width="1200" height="800"></p>',
        '<img src="https://iarf.example/photo.jpg" alt="Meeting">',
    ]) {
        const blocks = await blocksFor(`<p>Yesterday.</p>${photo}`);
        assert.deepEqual(
            blocks.map((block) => block.type),
            ['html', 'collage'],
            photo,
        );
        assert.doesNotMatch(blocks[0].content, /iarf-inline-thumbnail/);
    }
});

test('a thumbnail beside a photograph does not hold the photograph back', async () => {
    const blocks = await blocksFor(
        '<p><img src="https://iarf.example/a.jpg" alt="" width="120"><img src="https://iarf.example/b.jpg" alt=""></p>',
    );
    assert.deepEqual(
        blocks.map((block) => block.type),
        ['collage'],
    );
    assert.equal(blocks[0].images.length, 2);
});
