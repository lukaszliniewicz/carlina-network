import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;
let mode = 'failure',
    failPage = false,
    calls = [],
    pendingDetails,
    pendingSearches = [],
    libraryMode = 'none',
    libraryWriteMode = 'failure',
    libraryCalls = [];
const libraryPermalink = 'https://example.org/library/item/the-cosmic-self/';
// Six admissible matches after two the composer drops: it shows the first four.
const manyLibraryItems = [
    {
        id: 60,
        title: 'Own Private Cosmic Notes',
        permalink: `${libraryPermalink}60`,
        visibility: 'private',
    },
    {
        id: 61,
        title: 'Editor Unlisted Cosmic',
        permalink: `${libraryPermalink}61`,
        is_unlisted: '1',
    },
    ...[1, 2, 3, 4, 5, 6].map((n) => ({
        id: 70 + n,
        title: `Cosmic Volume ${n}`,
        permalink: `${libraryPermalink}${70 + n}`,
        visibility: 'public',
    })),
];
const libraryDescription = `<p>${'An <em>account</em> of liberal religion and the self, read in study groups. '.repeat(6)}</p>`;
// One admissible item and four the catalogue search must leave out.
const libraryItems = (base) => [
    {
        id: 42,
        title: 'The Cosmic Self',
        item_author: 'Ann Example & Bo Sample',
        description: libraryDescription,
        date_display: '1999-05-01',
        thumbnail_url: `${base}/cover.jpg`,
        permalink: libraryPermalink,
        visibility: 'public',
        is_unlisted: false,
        is_recommendation: false,
    },
    {
        id: 43,
        title: 'Unlisted Cosmic Notes',
        permalink: `${libraryPermalink}43`,
        is_unlisted: true,
    },
    {
        id: 44,
        title: 'Cosmic Recommendation',
        permalink: `${libraryPermalink}44`,
        is_recommendation: 1,
    },
    {
        id: 45,
        title: 'Private Cosmic Draft',
        permalink: `${libraryPermalink}45`,
        visibility: 'private',
    },
    { id: 46, title: 'No Link Cosmic', permalink: 'javascript:alert(1)', library_permalink: '' },
];
const book = {
    title: 'Beyond Resistance: The Institutional Church Meets the Postmodern World',
    author: 'John Dorhauer',
    isbn10: '0913552747',
    isbn13: '9780913552742',
    provider: 'openlibrary',
    year: '2015',
    infoLink: 'https://openlibrary.org/isbn/9780913552742',
};
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-book-browser-'));
    await build({
        stdin: {
            contents: `import React,{useState} from 'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import Modal from './src/shared/components/PostUpdateModal.tsx';import{UndoContext}from'./src/shared/context/undoContextState';
const edited={content:'Edited recommendation'};
function Harness(){const[open,setOpen]=useState(true),[type,setType]=useState('recommend'),[edit,setEdit]=useState(null),[mounted,setMounted]=useState(true),[restored,setRestored]=useState(null),[sequence,setSequence]=useState(0);const restore=()=>{const next=sequence+1;setSequence(next);setRestored({type:'post',payload:{content:'Restored draft',tags:[]},snapshot:{origin:location.pathname+location.search,type:'recommend',values:{content:'Restored draft',image_url:'',video_url:'',uploaded_video_url:'',link_url:'',link_title:'',title:'',theme:'',tags:''},attachments:[],notificationAudience:null,notificationSubject:'',isAnnouncement:false,selectedBook:{title:'Restored book '+next,infoLink:'https://example.com/restored'},recommendationKind:'book',manualEntry:false,libraryDestination:'public',linkPreview:null,showBulkAdd:false,bulkAddText:''}})};return <><nav><button onClick={()=>setOpen(true)}>Open composer</button><button onClick={()=>setType(t=>t==='recommend'?'text':'recommend')}>Switch type</button><button onClick={()=>setEdit(edited)}>Switch edited post</button><button onClick={()=>setMounted(false)}>Unmount composer</button><button onClick={()=>{setMounted(true);setOpen(true)}}>Remount composer</button><button onClick={restore}>Restore book</button></nav>{mounted&&<UndoContext.Provider value={{restoredDraft:restored,clearRestoredDraft:()=>setRestored(null),publishWithUndo:async(payload,execute)=>execute(payload),cancelAndRestore:async()=>{}}}><Modal isOpen={open} type={type} initialData={edit} title="Recommend a book" onClose={()=>setOpen(false)} onPost={payload=>window.posts.push(payload)} hideThemeSelector/></UndoContext.Provider>}</>};window.posts=[];window.notices=[];createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient()}><Harness/></QueryClientProvider>);`,
            resolveDir: root,
            sourcefile: 'book-entry.tsx',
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
                name: 'unrelated-services',
                setup(b) {
                    if (process.env.IARF_BOOK_SOURCE) {
                        b.onResolve({ filter: /PostUpdateModal\.tsx$/ }, () => ({
                            path: process.env.IARF_BOOK_SOURCE,
                            namespace: 'frozen-modal',
                        }));
                        b.onLoad(
                            { filter: /.*/, namespace: 'frozen-modal' },
                            async ({ path: source }) => ({
                                contents: await readFile(source, 'utf8'),
                                loader: 'tsx',
                                resolveDir: path.join(root, 'src/shared/components'),
                            }),
                        );
                    }
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onResolve(
                        { filter: /\/(RichTextEditor|MediaLibraryModal|PostPreview)$/ },
                        () => ({ path: 'unrelated', namespace: 'fixture' }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        resolveDir: root,
                        loader: 'jsx',
                        contents:
                            name === 'api'
                                ? `export * from ${JSON.stringify(path.join(root, 'src/api/library.ts'))};export const getTags=async()=>[];export const getLinkPreview=async()=>({});export const copyLinkPreviewPicture=async()=>({});export const uploadMedia=async()=>({});`
                                : name === 'feedback'
                                  ? `export const confirmDialog=async()=>true;export const toast={warning:message=>{window.notices.push(message);document.getElementById('notice').textContent=message},error:()=>{},success:()=>{}};`
                                  : 'export default function Unrelated(){return null}',
                    }));
                },
            },
        ],
    });
    const assets = path.join(process.env.IARF_BOOK_DIST || path.join(root, 'dist'), 'assets');
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/wp-json/free-library/v1/searches/books') {
                calls.push({ type: 'search', ...Object.fromEntries(url.searchParams) });
                res.setHeader('Content-Type', 'application/json');
                if (mode === 'failure' || (failPage && url.searchParams.get('page') === '2')) {
                    res.statusCode = 503;
                    res.end(
                        JSON.stringify({
                            code: 'book_provider_unavailable',
                            message: 'Book services are temporarily unavailable. Please try again.',
                        }),
                    );
                    return;
                }
                if (mode === 'deferred-search') {
                    const query = url.searchParams.get('query');
                    pendingSearches.push((failure = false) => {
                        res.statusCode = failure ? 503 : 200;
                        res.end(
                            JSON.stringify(
                                failure
                                    ? { message: 'Deferred provider failure' }
                                    : {
                                          books: [{ ...book, title: query }],
                                          provider: 'openlibrary',
                                          pagination: { total_pages: 1 },
                                      },
                            ),
                        );
                    });
                    return;
                }
                const page = Number(url.searchParams.get('page'));
                res.end(
                    JSON.stringify({
                        books:
                            mode === 'empty'
                                ? []
                                : [
                                      {
                                          ...book,
                                          ...(page === 2
                                              ? { title: 'Another book', isbn13: '9780913552759' }
                                              : {}),
                                      },
                                  ],
                        provider: 'openlibrary',
                        pagination: { total_pages: mode === 'empty' ? 0 : 2, current_page: page },
                    }),
                );
                return;
            }
            if (url.pathname === '/wp-json/free-library/v1/items') {
                res.setHeader('Content-Type', 'application/json');
                if (req.method !== 'GET') {
                    if (libraryWriteMode === 'created') {
                        let body = '';
                        for await (const chunk of req) body += chunk;
                        libraryCalls.push({
                            type: 'library-write',
                            method: req.method,
                            body: JSON.parse(body),
                        });
                        res.end(
                            JSON.stringify({
                                id: 501,
                                content_revision: 1,
                                permalink: `${libraryPermalink}501`,
                            }),
                        );
                        return;
                    }
                    libraryCalls.push({ type: 'library-write', method: req.method });
                    res.statusCode = 500;
                    res.end('{}');
                    return;
                }
                libraryCalls.push({ type: 'library', ...Object.fromEntries(url.searchParams) });
                if (libraryMode === 'failure') {
                    res.statusCode = 503;
                    res.end(JSON.stringify({ message: 'Library unavailable' }));
                    return;
                }
                res.end(
                    JSON.stringify(
                        libraryMode === 'items'
                            ? libraryItems(origin)
                            : libraryMode === 'many'
                              ? manyLibraryItems
                              : [],
                    ),
                );
                return;
            }
            if (url.pathname.endsWith('/searches/books/import')) {
                let body = '';
                for await (const chunk of req) body += chunk;
                calls.push({ type: 'import', ...JSON.parse(body) });
                if (mode === 'details') {
                    pendingDetails = (data, failure = false) => {
                        res.statusCode = failure ? 503 : 200;
                        res.setHeader('Content-Type', 'application/json');
                        res.end(
                            JSON.stringify(
                                failure
                                    ? { message: 'Deferred metadata failure' }
                                    : {
                                          data: data || {
                                              ...book,
                                              description:
                                                  'Enriched description from the matching edition',
                                              infoLink: 'https://openlibrary.org/books/OL27509831M',
                                              thumbnail_url:
                                                  'https://covers.openlibrary.org/b/id/8966554-M.jpg',
                                          },
                                      },
                            ),
                        );
                    };
                    return;
                }
                res.statusCode = 503;
                res.setHeader('Content-Type', 'application/json');
                res.end(JSON.stringify({ message: 'Unavailable' }));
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
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css') && !n.startsWith('shell-'))
                    .map((n) => `<link rel="stylesheet" href="/css/${n}">`)
                    .join(
                        '',
                    )}</head><body><div id="notice" role="status"></div><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1,identity:{short_name:'IARF'}};</script><script type="module" src="/main.js"></script></body></html>`,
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
/** The page says it is fetching before its request has reached this server. */
async function detailsAsked() {
    for (let tries = 0; !pendingDetails && tries < 500; tries += 1)
        await new Promise((resolve) => setTimeout(resolve, 20));
    assert.ok(pendingDetails, 'the details of the book were never asked for');
}
async function open(query = book.title) {
    calls = [];
    libraryCalls = [];
    failPage = false;
    pendingSearches = [];
    pendingDetails = undefined;
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(origin);
    await page.getByRole('textbox', { name: 'Book title, author or ISBN' }).fill(query);
    return { page, errors };
}
test('provider failure is visible, retry recovers, ISBN is normalized and import retains the result', async () => {
    mode = 'failure';
    const { page, errors } = await open(' ISBN-13: 978-0-91355-274-2 ');
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByRole('alert').waitFor();
        assert.equal(
            await page.getByText('No books found. Please try a different title or ISBN.').count(),
            0,
        );
        assert.equal(calls[0].query, '9780913552742');
        assert.equal(calls[0].search_by, 'isbn');
        assert.equal(calls[0].api, 'auto');
        if (process.env.IARF_BOOK_SCREENSHOT)
            await page.screenshot({
                path: process.env.IARF_BOOK_SCREENSHOT.replace('.png', '-error.png'),
            });
        mode = 'success';
        await page.getByRole('button', { name: 'Try again' }).click();
        await page.getByText(book.title, { exact: true }).waitFor();
        assert.equal(await page.getByRole('alert').count(), 0);
        await page.getByText(book.title, { exact: true }).click();
        await page.getByRole('status').filter({ hasText: 'search result has been kept' }).waitFor();
        assert.equal(calls.at(-1).source, 'openlibrary');
        assert.equal(
            await page.getByRole('textbox', { name: 'Title', exact: false }).inputValue(),
            book.title,
        );
        assert.equal(
            await page.getByRole('textbox', { name: 'Where to get it' }).inputValue(),
            book.infoLink,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('fallback pagination stays on the same source/query and failed next page preserves prior results', async () => {
    mode = 'success';
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByText(book.title, { exact: true }).waitFor();
        await page
            .getByRole('textbox', { name: 'Book title, author or ISBN' })
            .fill('An edited query');
        failPage = true;
        await page.getByRole('button', { name: 'Load More Results' }).click();
        await page.getByRole('alert').waitFor();
        assert.equal(await page.getByText(book.title, { exact: true }).count(), 1);
        assert.equal(calls.at(-1).api, 'openlibrary');
        assert.equal(calls.at(-1).query, book.title);
        assert.equal(calls.at(-1).page, '2');
        failPage = false;
        await page.getByRole('button', { name: 'Try again' }).click();
        await page.getByText('Another book', { exact: true }).waitFor();
        assert.equal(await page.getByRole('button', { name: 'Load More Results' }).count(), 0);
        assert.deepEqual(errors, []);
        if (process.env.IARF_BOOK_SCREENSHOT)
            await page.screenshot({ path: process.env.IARF_BOOK_SCREENSHOT });
    } finally {
        await page.close();
    }
});
test('a genuine empty response shows only the empty result state', async () => {
    mode = 'empty';
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByText('No books found. Please try a different title or ISBN.').waitFor();
        assert.equal(await page.getByRole('alert').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

for (const width of [320, 1280])
    test(`selected result shows details progress and then populates the form at ${width}px`, async () => {
        mode = 'details';
        const { page, errors } = await open();
        try {
            await page.setViewportSize({ width, height: 844 });
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await page.getByText(book.title, { exact: true }).click();
            const card = page.getByRole('button').filter({ hasText: book.title });
            await card.getByRole('status').waitFor();
            assert.equal(await card.getAttribute('aria-busy'), 'true');
            assert.equal(await card.isDisabled(), true);
            assert.equal(
                await page.getByRole('button', { name: 'Search', exact: true }).count(),
                1,
            );
            assert.equal(
                await page.getByRole('button', { name: 'Post', exact: true }).isDisabled(),
                true,
            );
            const bounds = await card.boundingBox();
            assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width);
            if (process.env.IARF_BOOK_SCREENSHOT)
                await page.screenshot({
                    path: process.env.IARF_BOOK_SCREENSHOT.replace('.png', `-loading-${width}.png`),
                });
            await detailsAsked();
            pendingDetails();
            await page.getByRole('textbox', { name: 'Description', exact: true }).waitFor();
            assert.equal(
                await page.getByRole('textbox', { name: 'Description', exact: true }).inputValue(),
                'Enriched description from the matching edition',
            );
            assert.equal(
                await page.getByRole('textbox', { name: 'Author', exact: true }).inputValue(),
                book.author,
            );
            assert.equal(
                await page.getByRole('button', { name: 'Enter book details manually' }).count(),
                0,
            );
            const sourceLink = page.getByRole('textbox', { name: 'Where to get it' });
            assert.equal(
                await sourceLink.inputValue(),
                'https://openlibrary.org/books/OL27509831M',
            );
            await sourceLink.fill('https://publisher.example/book');
            assert.equal(await sourceLink.inputValue(), 'https://publisher.example/book');
            if (process.env.IARF_BOOK_SCREENSHOT)
                await page.screenshot({
                    path: process.env.IARF_BOOK_SCREENSHOT.replace('.png', `-link-${width}.png`),
                });
            await page.getByRole('button', { name: 'Search for a different book' }).click();
            assert.equal(
                await page.getByRole('button', { name: 'Enter book details manually' }).isVisible(),
                true,
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
test('recommend steps follow the member: kind, find, chosen book with its source, why, then where it is saved', async () => {
    mode = 'details';
    const { page, errors } = await open();
    try {
        const steps = () =>
            page.$$eval('[data-recommend-step]', (nodes) =>
                nodes.map((node) => node.getAttribute('data-recommend-step')),
            );
        // Before anything is chosen: what it is, then the search, and no destination yet.
        assert.deepEqual(await steps(), ['kind', 'find']);
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        const card = page.locator('button.composer-book-result').first();
        await card.waitFor();
        // Each outside result says where it comes from.
        assert.match(await card.innerText(), /From Open Library/);
        const before = await card.boundingBox();
        await card.click();
        await page.getByRole('status').filter({ hasText: 'Fetching book details' }).waitFor();
        // The status takes the place of the source line: the row and the list do not move.
        const during = await card.boundingBox();
        assert.equal(during.height, before.height);
        assert.equal(during.y, before.y);
        await detailsAsked();
        pendingDetails();
        await page.getByRole('textbox', { name: 'Description', exact: true }).waitFor();
        assert.deepEqual(await steps(), ['kind', 'item', 'why', 'destination']);
        const summary = page.locator('[data-pick-source="openlibrary"]');
        assert.match(
            await summary.innerText(),
            /Filled in from Open Library\. You can correct the details below\./,
        );
        assert.match(await summary.innerText(), /ISBN 9780913552742/);
        // The summary comes first, the editable fields after it.
        const order = await page.evaluate(() => {
            const pick = document.querySelector('[data-pick-source]');
            const title = document.querySelector('[data-recommend-step="item"] input');
            return Boolean(pick.compareDocumentPosition(title) & Node.DOCUMENT_POSITION_FOLLOWING);
        });
        assert.equal(order, true);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('switching to manual entry discards late selected-book details', async () => {
    mode = 'details';
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByText(book.title, { exact: true }).click();
        await page.getByRole('status').filter({ hasText: 'Fetching book details' }).waitFor();
        await page.getByRole('button', { name: 'Enter book details manually' }).click();
        await page
            .getByRole('textbox', { name: 'Title', exact: false })
            .fill('My manually entered book');
        const response = page.waitForResponse((url) =>
            new URL(url.url()).pathname.endsWith('/searches/books/import'),
        );
        await detailsAsked();
        pendingDetails();
        await response;
        await page.waitForTimeout(100);
        assert.equal(
            await page.getByRole('textbox', { name: 'Title', exact: false }).inputValue(),
            'My manually entered book',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

async function settleDetails(page, data, failure = false) {
    const response = page.waitForResponse((url) =>
        new URL(url.url()).pathname.endsWith('/searches/books/import'),
    );
    await detailsAsked();
    pendingDetails(data, failure);
    await response;
    await page.waitForTimeout(80);
}
for (const boundary of ['close', 'edited post', 'type', 'unmount'])
    test(`late metadata failure is silent after ${boundary}`, async () => {
        mode = 'details';
        const { page, errors } = await open();
        try {
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await page.getByText(book.title, { exact: true }).click();
            await page.getByRole('status').filter({ hasText: 'Fetching book details' }).waitFor();
            if (boundary === 'close') {
                await page.getByRole('button', { name: 'Close post dialog' }).click();
                await page
                    .getByRole('button', { name: 'Open composer' })
                    .evaluate((button) => button.click());
            }
            if (boundary === 'edited post')
                await page
                    .getByRole('button', { name: 'Switch edited post' })
                    .evaluate((button) => button.click());
            if (boundary === 'type') {
                await page
                    .getByRole('button', { name: 'Switch type' })
                    .evaluate((button) => button.click());
                await page
                    .getByRole('button', { name: 'Switch type' })
                    .evaluate((button) => button.click());
            }
            if (boundary === 'unmount') {
                await page
                    .getByRole('button', { name: 'Unmount composer' })
                    .evaluate((button) => button.click());
                await page
                    .getByRole('button', { name: 'Remount composer' })
                    .evaluate((button) => button.click());
            }
            await settleDetails(page, null, true);
            assert.deepEqual(await page.evaluate(() => window.notices), []);
            assert.equal(
                await page
                    .getByRole('textbox', { name: 'Book title, author or ISBN' })
                    .inputValue(),
                '',
            );
            assert.equal(
                await page.getByRole('textbox', { name: 'Description', exact: true }).count(),
                0,
            );
            assert.equal(calls.filter((c) => c.type === 'import').length, 1);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
test('a second Undo restoration cannot be replaced by pending book metadata', async () => {
    mode = 'details';
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Close post dialog' }).click();
        await page
            .getByRole('button', { name: 'Restore book' })
            .evaluate((button) => button.click());
        assert.equal(
            await page.getByRole('textbox', { name: 'Title', exact: false }).inputValue(),
            'Restored book 1',
        );
        await page.getByRole('button', { name: 'Search for a different book' }).click();
        await page.getByRole('textbox', { name: 'Book title, author or ISBN' }).fill(book.title);
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByText(book.title, { exact: true }).click();
        await page.getByRole('status').filter({ hasText: 'Fetching book details' }).waitFor();
        await page
            .getByRole('button', { name: 'Restore book' })
            .evaluate((button) => button.click());
        assert.equal(
            await page.getByRole('textbox', { name: 'Title', exact: false }).inputValue(),
            'Restored book 2',
        );
        await settleDetails(page);
        assert.equal(
            await page.getByRole('textbox', { name: 'Title', exact: false }).inputValue(),
            'Restored book 2',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
for (const failure of [false, true])
    test(`retired search ${failure ? 'failure' : 'success'} leaves the new request busy and unchanged`, async () => {
        mode = 'deferred-search';
        const { page, errors } = await open('Old draft search');
        try {
            const firstRequest = page.waitForRequest((r) => r.url().includes('/searches/books?'));
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await firstRequest;
            await page.getByRole('button', { name: 'Close post dialog' }).click();
            await page
                .getByRole('button', { name: 'Open composer' })
                .evaluate((button) => button.click());
            await page
                .getByRole('textbox', { name: 'Book title, author or ISBN' })
                .fill('New draft search');
            const nextRequest = page.waitForRequest((r) => r.url().includes('query=New'));
            await page.getByRole('button', { name: 'Search', exact: true }).click();
            await nextRequest;
            // Wait for server receipt rather than relying on request-event scheduling.
            const deadline = Date.now() + 3000;
            while (pendingSearches.length < 2 && Date.now() < deadline)
                await new Promise((resolve) => setTimeout(resolve, 10));
            assert.equal(pendingSearches.length, 2);
            assert.equal(calls.length, 2);
            const oldResponse = page.waitForResponse((r) => r.url().includes('query=Old'));
            pendingSearches[0](failure);
            await oldResponse;
            await page.waitForTimeout(80);
            assert.equal(
                await page
                    .getByRole('textbox', { name: 'Book title, author or ISBN' })
                    .isDisabled(),
                true,
            );
            assert.equal(await page.getByRole('alert').count(), 0);
            assert.equal(await page.getByText('Old draft search', { exact: true }).count(), 0);
            pendingSearches[1]();
            await page.getByText('New draft search', { exact: true }).waitFor();
            assert.equal(
                await page.getByRole('textbox', { name: 'Book title, author or ISBN' }).isEnabled(),
                true,
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
test('rapid search and selection each dispatch one request; implicit submit does not publish', async () => {
    mode = 'details';
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).evaluate((button) => {
            button.click();
            button.click();
        });
        const result = page.getByRole('button').filter({ hasText: book.title });
        await result.waitFor();
        assert.equal(calls.filter((c) => c.type === 'search').length, 1);
        await result.evaluate((button) => {
            button.click();
            button.click();
        });
        await page.getByRole('status').filter({ hasText: 'Fetching book details' }).waitFor();
        assert.equal(calls.filter((c) => c.type === 'import').length, 1);
        await page
            .locator('form')
            .evaluate((form) =>
                form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })),
            );
        await page
            .getByRole('status')
            .filter({ hasText: 'Please wait for book retrieval' })
            .waitFor();
        assert.deepEqual(await page.evaluate(() => window.posts), []);
        await settleDetails(page, { author: '', title: null, description: 'Partial metadata' });
        assert.equal(
            await page.getByRole('textbox', { name: 'Title', exact: false }).inputValue(),
            book.title,
        );
        assert.equal(
            await page.getByRole('textbox', { name: 'Author', exact: true }).inputValue(),
            book.author,
        );
        assert.equal(
            await page.getByRole('textbox', { name: 'Description', exact: true }).inputValue(),
            'Partial metadata',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Library matches come first and post a link card without creating a Library item', async () => {
    mode = 'success';
    libraryMode = 'items';
    const { page, errors } = await open('  cosmic ');
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        const library = page.getByRole('region', { name: 'In the Library' });
        await library.waitFor();
        // The exact request the Library's own GET /items contract is tested with.
        assert.deepEqual(libraryCalls, [
            {
                type: 'library',
                search_mode: 'terms',
                search_in: 'all',
                is_recommendation: '0',
                orderby: 'search_relevance',
                per_page: '8',
                hierarchy: 'omit',
                search: 'cosmic',
                _locale: 'user',
            },
        ]);
        assert.equal(await library.getByRole('button').count(), 1);
        const pick = library.getByRole('button').filter({ hasText: 'The Cosmic Self' });
        assert.match(await pick.innerText(), /Ann Example & Bo Sample[\s\S]*1999/);
        for (const hidden of [
            'Unlisted Cosmic Notes',
            'Cosmic Recommendation',
            'Private Cosmic Draft',
            'No Link Cosmic',
        ])
            assert.equal(await page.getByText(hidden).count(), 0, hidden);
        await page.getByRole('heading', { name: 'Other books' }).waitFor();
        const rows = await page.locator('.composer-book-result').allInnerTexts();
        assert.match(rows[0], /The Cosmic Self/);
        assert.match(rows[1], /Beyond Resistance/);
        if (process.env.IARF_BOOK_SCREENSHOT)
            await page.screenshot({
                path: process.env.IARF_BOOK_SCREENSHOT.replace('.png', '-library-results.png'),
            });

        await pick.click();
        const link = page.getByRole('link', { name: 'View in the IARF Library' });
        await link.waitFor();
        assert.equal(await link.getAttribute('href'), libraryPermalink);
        assert.equal(await page.getByRole('textbox', { name: 'Where to get it' }).count(), 0);
        await page
            .getByText(
                'Your recommendation appears in this discussion, with a link to this item in the IARF Library.',
            )
            .waitFor();
        assert.equal(calls.filter((c) => c.type === 'import').length, 0);
        if (process.env.IARF_BOOK_SCREENSHOT)
            await page.screenshot({
                path: process.env.IARF_BOOK_SCREENSHOT.replace('.png', '-library-pick.png'),
            });

        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page.waitForFunction(() => window.posts.length === 1);
        const [post] = await page.evaluate(() => window.posts);
        assert.equal(libraryCalls.filter((c) => c.type === 'library-write').length, 0);
        assert.ok(post.tags.includes('recommendation'));
        const card = await page.evaluate((html) => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const anchor = doc.querySelector('blockquote a');
            return {
                image: doc.querySelector('img')?.getAttribute('src'),
                paragraphs: [...doc.querySelectorAll('blockquote p')].map((p) => p.textContent),
                href: anchor?.getAttribute('href'),
                target: anchor?.getAttribute('target'),
                rel: anchor?.getAttribute('rel'),
            };
        }, post.content);
        assert.equal(card.image, `${origin}/cover.jpg`);
        assert.equal(card.href, libraryPermalink);
        assert.equal(card.target, '_blank');
        assert.equal(card.rel, 'noopener noreferrer');
        assert.equal(card.paragraphs[0], 'Recommended from the IARF Library');
        assert.equal(card.paragraphs[1], 'The Cosmic Self');
        assert.equal(card.paragraphs[2], 'Ann Example & Bo Sample');
        assert.ok(card.paragraphs[3].endsWith('…') && card.paragraphs[3].length <= 281);
        assert.ok(card.paragraphs[3].startsWith('An account of liberal religion'));
        assert.deepEqual(errors, []);
    } finally {
        libraryMode = 'none';
        await page.close();
    }
});
test('an outside book posts a short plain summary and keeps the whole description for the Library', async () => {
    mode = 'details';
    libraryWriteMode = 'created';
    const longDescription = `<p>${'A <b>study</b> of how churches meet a changing world, with notes for groups. '.repeat(20)}</p><p>Second paragraph.</p>`;
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByText(book.title, { exact: true }).click();
        await page.getByRole('status').filter({ hasText: 'Fetching book details' }).waitFor();
        await detailsAsked();
        pendingDetails({
            ...book,
            description: longDescription,
            infoLink: 'https://openlibrary.org/books/OL27509831M',
        });
        await page.getByRole('textbox', { name: 'Description', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await page.waitForFunction(() => window.posts.length === 1);
        const [post] = await page.evaluate(() => window.posts);
        const writes = libraryCalls.filter((c) => c.type === 'library-write');
        assert.equal(writes.length, 1);
        assert.equal(writes[0].body.description, longDescription);
        const paragraphs = await page.evaluate(
            (html) =>
                [
                    ...new DOMParser()
                        .parseFromString(html, 'text/html')
                        .querySelectorAll('blockquote p'),
                ].map((p) => p.textContent),
            post.content,
        );
        assert.equal(paragraphs[0], 'Recommended book');
        assert.equal(paragraphs[1], book.title);
        assert.equal(paragraphs[2], book.author);
        assert.equal(paragraphs.length, 4);
        assert.ok(paragraphs[3].startsWith('A study of how churches meet a changing world'));
        assert.ok(paragraphs[3].endsWith('…') && paragraphs[3].length <= 281);
        assert.doesNotMatch(post.content, /&lt;|<b>|<br>/);
        assert.deepEqual(errors, []);
    } finally {
        libraryWriteMode = 'failure';
        await page.close();
    }
});
test('a Library search failure leaves the outside results as they were', async () => {
    mode = 'success';
    libraryMode = 'failure';
    const { page, errors } = await open('cosmic');
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByRole('button').filter({ hasText: book.title }).waitFor();
        assert.equal(libraryCalls.filter((c) => c.type === 'library').length, 1);
        assert.equal(await page.getByRole('region', { name: 'In the Library' }).count(), 0);
        assert.equal(await page.getByRole('heading', { name: 'Other books' }).count(), 0);
        assert.equal(await page.getByRole('alert').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        libraryMode = 'none';
        await page.close();
    }
});
test('Library matches alone are not reported as no books found', async () => {
    mode = 'empty';
    libraryMode = 'items';
    const { page, errors } = await open('cosmic');
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByRole('region', { name: 'In the Library' }).waitFor();
        assert.equal(
            await page.getByText('No books found. Please try a different title or ISBN.').count(),
            0,
        );
        assert.equal(await page.getByRole('heading', { name: 'Other books' }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        libraryMode = 'none';
        await page.close();
    }
});

test('the Library query is plain words and the composer keeps four admissible matches', async () => {
    mode = 'success';
    libraryMode = 'many';
    const { page, errors } = await open(' -cosmic "volume  ');
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        const library = page.getByRole('region', { name: 'In the Library' });
        await library.waitFor();
        assert.equal(libraryCalls.length, 1);
        assert.equal(libraryCalls[0].search, 'cosmic volume');
        assert.equal(libraryCalls[0].per_page, '8');
        const rows = await library.locator('.composer-book-result').allInnerTexts();
        assert.deepEqual(
            rows.map((row) => row.trim()),
            ['Cosmic Volume 1', 'Cosmic Volume 2', 'Cosmic Volume 3', 'Cosmic Volume 4'],
        );
        assert.deepEqual(errors, []);
    } finally {
        libraryMode = 'none';
        await page.close();
    }
});
test('a query with nothing searchable skips the Library', async () => {
    mode = 'success';
    libraryMode = 'items';
    const { page, errors } = await open('-- "" --');
    try {
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await page.getByRole('button').filter({ hasText: book.title }).waitFor();
        assert.equal(libraryCalls.length, 0);
        assert.equal(await page.getByRole('region', { name: 'In the Library' }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        libraryMode = 'none';
        await page.close();
    }
});
