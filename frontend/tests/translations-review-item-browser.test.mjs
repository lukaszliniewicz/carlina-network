import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The Translations page in a real browser: an item and its queue, answered by the contract's
// example responses (tests/review-v1/examples), with the shared guard for unsaved corrections.
const root = path.resolve(import.meta.dirname, '..');
const examples = path.resolve(root, '..', 'tests', 'review-v1', 'examples');
const example = async (name) => JSON.parse(await readFile(path.join(examples, name), 'utf8'));
const copy = (value) => structuredClone(value);

let directory,
    server,
    browser,
    origin,
    item,
    summary,
    items,
    suggestions,
    saved,
    partial,
    queued,
    decided;
// The answers of the current test: the item to show, and what an intent gets back.
let scenario;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-translations-review-item-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Route, Routes } from 'react-router';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                import { installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
                import TranslationsPage from './src/features/translations/TranslationsPage.tsx';
                installUnsavedWorkGuard();
                const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={queryClient}>
                        <BrowserRouter>
                            <nav>
                                <a href="/network/translations?language=pl">Translations menu</a>
                                <a href="/network/groups">Groups</a>
                            </nav>
                            <Routes>
                                <Route path="/network/translations" element={<TranslationsPage />} />
                                <Route path="/network/groups" element={<p>List of groups</p>} />
                            </Routes>
                        </BrowserRouter>
                        <FeedbackHost />
                    </QueryClientProvider>
                );
            `,
            resolveDir: root,
            sourcefile: 'translations-review-item-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'css' },
        logLevel: 'silent',
    });
    item = await example('item.json');
    summary = await example('summary.json');
    items = await example('items_response.json');
    suggestions = await example('suggestions_list.json');
    saved = await example('intent_response.json');
    partial = await example('intent_response.partial.json');
    queued = await example('intent_response.queued.json');
    decided = await example('suggestion.decided.json');
    server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        if (pathname === '/main.css') {
            response.setHeader('Content-Type', 'text/css');
            response.end(await readFile(path.join(directory, 'main.css')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html lang="en"><head><meta charset="utf-8"><link rel="stylesheet" href="/main.css"><script>window.IARF_Settings = { root: '/wp-json/', nonce: 'test', app_root: '/network', user_id: 7, login_url: '/wp-login.php', translations: { reviewer: true } };${wpI18nStubScript}</script></head><body><div id="root"></div><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    await new Promise((resolve) => server.close(resolve));
    await rm(directory, { recursive: true, force: true });
});

/** Answers the review API from the scenario: the summary, the lists, the item and its intents. */
async function serveReview(page) {
    await page.route(/\/wp-json\/iarf\/v1\/translation-review\//, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());
        const method = request.method();
        if (method === 'GET' && pathname.endsWith('/summary'))
            return route.fulfill({
                json: { ...copy(summary), features: ['history', 'suggestions'] },
            });
        if (method === 'GET' && pathname.endsWith('/items'))
            return route.fulfill({ json: copy(items) });
        if (method === 'GET' && pathname.endsWith('/suggestions'))
            return route.fulfill({ json: copy(suggestions) });
        if (method === 'GET' && pathname.includes('/items/'))
            return route.fulfill({ json: scenario.item() });
        if (method === 'POST' && pathname.includes('/suggestions/')) {
            scenario.decisions.push(request.postDataJSON());
            return route.fulfill({ json: copy(decided) });
        }
        if (method === 'POST' && pathname.includes('/items/')) {
            const body = request.postDataJSON();
            scenario.intents.push(body);
            const answer = await scenario.intent(body);
            return route.fulfill({ status: answer.status ?? 200, json: answer.json });
        }
        return route.fulfill({
            status: 404,
            json: { code: 'rest_no_route', message: 'Not found', data: { status: 404 } },
        });
    });
}

/** A scenario: the item the screen reads, and the answers to its acts (`intent`) and decisions. */
function newScenario({ publish = false } = {}) {
    return {
        item: () => copy(publish ? { ...item, can: { ...item.can, publish: true } } : item),
        intents: [],
        decisions: [],
        intent: async () => ({ json: copy(saved) }),
    };
}

async function openItem(options) {
    scenario = newScenario(options);
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    await serveReview(page);
    await page.goto(
        `${origin}/network/translations?language=pl&ref=${encodeURIComponent(item.ref)}`,
    );
    await page.locator('.iarf-review-passage__target iarf-passage-editor').first().waitFor();
    return page;
}

async function typeInto(page, index, text) {
    const field = page
        .locator('.iarf-review-passage__target iarf-passage-editor')
        .nth(index)
        .locator('[role="textbox"]:not([data-empty]), textarea.iarf-review-field')
        .first();
    await field.click();
    await field.pressSequentially(text, { delay: 5 });
}

const question = (page) => page.getByRole('alertdialog').or(page.getByRole('dialog'));

test('a link to the queue asks before unsaved corrections are left, and leaves when told to', async () => {
    const page = await openItem();
    await typeInto(page, 0, ' dodatek');
    await page.getByRole('link', { name: 'Back to the list' }).click();
    await question(page).waitFor();
    await question(page).getByRole('button', { name: 'Cancel' }).click();
    assert.ok(new URL(page.url()).searchParams.has('ref'), 'the item stays open');

    await page.getByRole('link', { name: 'Back to the list' }).click();
    await question(page).getByRole('button', { name: 'Leave without saving' }).click();
    await page.waitForURL((url) => !url.searchParams.has('ref'));
    await page.close();
});

test('a link of the app to another view of the page asks first, too', async () => {
    const page = await openItem();
    await typeInto(page, 0, ' dodatek');
    await page.getByRole('link', { name: 'Translations menu' }).click();
    await question(page).waitFor();
    await question(page).getByRole('button', { name: 'Cancel' }).click();
    assert.ok(new URL(page.url()).searchParams.has('ref'), 'the item stays open');

    await page.getByRole('link', { name: 'Translations menu' }).click();
    await question(page).getByRole('button', { name: 'Leave without saving' }).click();
    await page.waitForURL((url) => !url.searchParams.has('ref'));
    await page.close();
});

test('Back from the item asks first, and goes back when told to', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    await serveReview(page);
    scenario = newScenario();
    await page.goto(`${origin}/network/translations?language=pl&filter=all`);
    await page.locator('a[href*="ref="]').first().click();
    await page.locator('.iarf-review-passage__target iarf-passage-editor').first().waitFor();
    await typeInto(page, 0, ' dodatek');
    // Not page.goBack(): it waits for a load that a cancelled move never brings.
    await page.evaluate(() => history.back());
    await question(page).waitFor();
    await question(page).getByRole('button', { name: 'Cancel' }).click();
    assert.ok(new URL(page.url()).searchParams.has('ref'), 'the item stays open');

    await page.evaluate(() => history.back());
    await question(page).getByRole('button', { name: 'Leave without saving' }).click();
    await page.waitForURL((url) => !url.searchParams.has('ref'));
    await page.close();
});

test('leaving the item asks nothing while there are no unsaved corrections', async () => {
    const page = await openItem();
    await page.getByRole('link', { name: 'Back to the list' }).click();
    await page.waitForURL((url) => !url.searchParams.has('ref'));
    assert.equal(await question(page).count(), 0);
    await page.close();
});

const editorValue = (page, index) =>
    page
        .locator('.iarf-review-passage__target iarf-passage-editor')
        .nth(index)
        .evaluate((element) => element.value);

test('text typed while a save is on its way stays unsaved, and is saved next', async () => {
    const page = await openItem();
    const sent = [];
    let release;
    const gate = new Promise((resolve) => {
        release = resolve;
    });
    scenario.intent = async (body) => {
        sent.push(body);
        if (sent.length === 1) await gate;
        return { json: copy(saved) };
    };
    await typeInto(page, 0, ' dodatek');
    await page.getByRole('button', { name: 'Save for later' }).click();
    await page.getByText('Saving…').waitFor();
    await typeInto(page, 0, ' drugi');
    release();
    await page.getByText('Saved.').waitFor();

    assert.equal(
        await page.locator('.iarf-review-passage--changed').count(),
        1,
        'the text typed meanwhile is marked as changed',
    );
    assert.match(
        await editorValue(page, 0),
        /drugi/,
        'the text typed meanwhile stays in the editor',
    );
    await page.getByRole('button', { name: 'Save for later' }).click();
    await page.getByText('Saved.').waitFor();
    assert.equal(sent.length, 2);
    assert.match(sent[1].passages[0].text, /drugi/, 'the next save sends the text typed meanwhile');
    await page.close();
});

test('after a conflict, the text kept under a passage stays until it is chosen, and counts as unsaved', async () => {
    const page = await openItem();
    const [first, second] = item.passages.map((passage) => passage.key);
    const sent = [];
    scenario.intent = async (body) => {
        sent.push(body);
        if (sent.length > 1) return { json: copy(saved) };
        return {
            status: 409,
            json: {
                code: 'review_conflict',
                message: 'Someone saved this while you were working.',
                data: {
                    status: 409,
                    passages: [
                        {
                            key: first,
                            reason: 'live_changed',
                            text: 'Pierwsza poprawka',
                            placed: first,
                        },
                        {
                            key: second,
                            reason: 'live_changed',
                            text: 'Druga poprawka',
                            placed: second,
                        },
                    ],
                },
            },
        };
    };
    await typeInto(page, 0, ' pierwsza');
    await typeInto(page, 1, ' druga');
    await page.getByRole('button', { name: 'Save for later' }).click();
    await page.getByText('Pierwsza poprawka').waitFor();
    await page.getByText('Druga poprawka').waitFor();

    // The first passage is put right and saved: the text kept under the second one stays.
    await typeInto(page, 0, ' jeszcze');
    await page.getByRole('button', { name: 'Save for later' }).click();
    await page.getByText('Saved.').waitFor();
    assert.equal(
        await page.getByText('Pierwsza poprawka').count(),
        0,
        'the passage that was saved lets go of its kept text',
    );
    assert.equal(
        await page.getByText('Druga poprawka').count(),
        1,
        'the other passage keeps its text',
    );

    await page.getByRole('link', { name: 'Back to the list' }).click();
    await question(page).waitFor();
    await question(page).getByRole('button', { name: 'Cancel' }).click();
    assert.ok(new URL(page.url()).searchParams.has('ref'), 'the item stays open');
    await page.close();
});

test('a publication that leaves a passage out keeps its text in the form, and says so', async () => {
    const page = await openItem({ publish: true });
    const [first] = item.passages.map((passage) => passage.key);
    scenario.intent = async () => ({
        json: {
            ...copy(partial),
            item: copy(item),
            passages: [
                { key: first, reason: 'live_changed', text: 'Moja poprawka', placed: first },
            ],
        },
    });
    await page.getByRole('button', { name: 'Use this' }).click();
    await typeInto(page, 0, ' dodatek');
    await page.getByRole('button', { name: 'Publish corrections' }).click();
    await page
        .getByText('Published. 1 passage was changed meanwhile and needs your decision.')
        .waitFor();

    assert.ok(new URL(page.url()).searchParams.has('ref'), 'the item stays open');
    assert.equal(
        await page.locator('.iarf-review-passage').first().getByText('Changed meanwhile').count(),
        1,
        'the refused passage says why',
    );
    assert.equal(
        await page.locator('.iarf-review-passage--changed').count(),
        1,
        'the refused text stays changed in its editor',
    );
    assert.equal(
        scenario.decisions.length,
        0,
        'a suggestion whose text was refused is not marked applied',
    );
    await page.close();
});

test('a publication that waits for the subtitle service says so where the reviewer lands', async () => {
    const page = await openItem({ publish: true });
    scenario.intent = async () => ({ json: { ...copy(queued), item: copy(item) } });
    await typeInto(page, 0, ' kolejka');
    await page.getByRole('button', { name: 'Publish corrections' }).click();
    await page.waitForURL((url) => url.searchParams.get('ref') === item.next.ref);
    await page
        .getByText(
            'Your corrections will be applied as soon as the subtitle service is back online',
        )
        .waitFor();
    await page.close();
});
