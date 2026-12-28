import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// Behaviour of the search dialog over stubbed REST answers: what a member sees
// when results are added, paged, retried or interrupted.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import './src/search/search-bootstrap';
import { openSearchDialog } from './src/search/search-dialog';
window.addEventListener('iarf-app-navigate', (event) => window.fixture.navigations.push(event.detail.path));
document.getElementById('open').addEventListener('click', () => void openSearchDialog({}));
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-search-dialog-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'search-dialog-entry.ts',
            resolveDir: root,
            loader: 'ts',
        },
        bundle: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        loader: { '.css': 'css' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else if (req.url === '/main.css') {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(path.join(directory, 'main.css')).catch(() => ''));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><link rel="stylesheet" href="/main.css"></head><body><div id="iarf-network-app-root"></div><button id="open" type="button">Search</button><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',app_root:'/network'};window.fixture={navigations:[]};</script><script type="module" src="/main.js"></script></body></html>`,
            );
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

const providerDescriptor = (key, label, overrides = {}) => ({
    key,
    label,
    result_noun: 'result',
    icon: 'search',
    owner: 'network',
    contract_version: 1,
    order: 10,
    default_enabled: true,
    scope: 'global',
    cache: 'no-store',
    execution: 'local',
    ...overrides,
});
const hit = (provider, id, title, url) => ({
    id: `${provider}:${id}`,
    resource_id: String(id),
    provider,
    provider_label: provider,
    type: 'message',
    title,
    excerpt: '',
    url,
    image: null,
    image_srcset: '',
    image_width: 0,
    image_height: 0,
    image_alt: '',
    image_shape: 'square',
    meta: '',
    badges: [],
});
const answer = ({ providers = [], results = [], status = [], actorClass = 'approved_member' }) => ({
    results,
    meta: {
        contract_version: 2,
        request_id: 'fixture',
        scope: 'global',
        group_id: null,
        group_name: '',
        actor_class: actorClass,
        minimum_length: 3,
        per_provider: 6,
        providers,
        provider_status: status,
        total: results.length,
        duration_ms: 1,
        input_state: 'ready',
    },
});

/** Replies for the failure tests: an HTTP failure, a dropped connection, and a page that is not JSON. */
const failed = (status, json) => ({ __reply: { status, json } });
const dropped = () => ({ __reply: { abort: true } });
const notJson = () => ({
    __reply: { status: 200, raw: '<!doctype html><title>Maintenance</title>' },
});

/** Opens the dialog; `respond({ term, page, filters })` returns the JSON answer for a search request. */
async function openDialog(respond) {
    const page = await browser.newPage();
    await page.route('**/wp-json/iarf/v1/search**', async (route) => {
        const url = new URL(route.request().url());
        const term = url.searchParams.get('term') ?? '';
        const body = await respond({
            term,
            page: Number(url.searchParams.get('page') || 1),
            filters: url.searchParams.getAll('filters[]'),
        });
        // A reply made by `failed`, `dropped` or `notJson` is sent as that failure; anything else is a 200 answer.
        if (body?.__reply?.abort) return route.abort('internetdisconnected');
        if (body?.__reply) {
            const { status, json, raw } = body.__reply;
            return route
                .fulfill(
                    raw === undefined
                        ? { status, json }
                        : { status, contentType: 'text/html', body: raw },
                )
                .catch(() => {});
        }
        await route.fulfill({ json: body }).catch(() => {});
    });
    await page.goto(origin);
    await page.click('#open');
    const field = page
        .getByRole('searchbox')
        .or(page.locator('.iarf-network-search input'))
        .first();
    await expect(field).toBeVisible();
    return { page, field };
}

test('More from a source adds messages that share an address and title with one already shown', async () => {
    const providers = [providerDescriptor('messages', 'My messages', { order: 90 })];
    const thread = `${origin}/network/messages/?thread_id=7`;
    const { page, field } = await openDialog(({ term, page: pageNumber }) => {
        if (term === '') return answer({ providers });
        if (pageNumber === 2) {
            return answer({
                providers,
                results: [hit('messages', 8, 'Ana · Project', thread)],
                status: [
                    {
                        key: 'messages',
                        status: 'complete',
                        count: 1,
                        has_more: false,
                        limited: false,
                        duration_ms: 1,
                    },
                ],
            });
        }
        return answer({
            providers,
            results: [hit('messages', 7, 'Ana · Project', thread)],
            status: [
                {
                    key: 'messages',
                    status: 'complete',
                    count: 1,
                    has_more: true,
                    limited: false,
                    duration_ms: 1,
                },
            ],
        });
    });
    try {
        await field.fill('friday');
        await expect(page.locator('[data-search-result-id]')).toHaveCount(1);
        await page.getByRole('button', { name: 'More from My messages' }).click();
        await expect(page.locator('[data-search-result-id]')).toHaveCount(2);
    } finally {
        await page.close();
    }
});

test('Ctrl+K inside the open dialog moves to the field and keeps the search and the place to return to', async () => {
    const providers = [providerDescriptor('groups', 'Groups')];
    const { page, field } = await openDialog(({ term }) =>
        term === ''
            ? answer({ providers })
            : answer({
                  providers,
                  results: [hit('groups', 1, 'Youth Network', `${origin}/network/groups/youth`)],
                  status: [
                      {
                          key: 'groups',
                          status: 'complete',
                          count: 1,
                          has_more: false,
                          limited: false,
                          duration_ms: 1,
                      },
                  ],
              }),
    );
    try {
        await field.fill('youth');
        await expect(page.locator('[data-search-result-id]')).toHaveCount(1);
        await page.locator('[data-search-result-id] a').focus();
        await page.keyboard.press('Control+k');
        await expect(field).toBeFocused();
        await expect(field).toHaveValue('youth');
        await expect(page.locator('[data-search-result-id]')).toHaveCount(1);
        await page.keyboard.press('Escape');
        await expect(page.locator('#open')).toBeFocused();
    } finally {
        await page.close();
    }
});

test('Ctrl+S is left to the page, and Ctrl+K opens search', async () => {
    const page = await browser.newPage();
    await page.route('**/wp-json/iarf/v1/search**', (route) =>
        route.fulfill({ json: answer({ providers: [providerDescriptor('groups', 'Groups')] }) }),
    );
    await page.goto(origin);
    try {
        await page.evaluate(() => {
            window.fixture.saveDefaultPrevented = [];
            window.addEventListener('keydown', (event) => {
                if (event.key.toLowerCase() === 's') {
                    window.fixture.saveDefaultPrevented.push(event.defaultPrevented);
                }
            });
        });
        await page.keyboard.press('Control+s');
        await expect
            .poll(() => page.evaluate(() => window.fixture.saveDefaultPrevented))
            .toEqual([false]);
        await expect(page.locator('#iarf-network-search-dialog')).toHaveCount(0);

        await page.keyboard.press('Control+k');
        await expect(page.locator('#iarf-network-search-dialog')).toBeVisible();
    } finally {
        await page.close();
    }
});

test('Typing before the sources arrive says Loading sources, then searches once they do', async () => {
    const providers = [providerDescriptor('groups', 'Groups')];
    let releaseSources;
    const sourcesArrived = new Promise((resolve) => {
        releaseSources = resolve;
    });
    const { page, field } = await openDialog(async ({ term }) => {
        if (term === '') {
            await sourcesArrived;
            return answer({ providers });
        }
        return answer({
            providers,
            results: [hit('groups', 1, 'Youth Network', `${origin}/network/groups/youth`)],
            status: [
                {
                    key: 'groups',
                    status: 'complete',
                    count: 1,
                    has_more: false,
                    limited: false,
                    duration_ms: 1,
                },
            ],
        });
    });
    try {
        await field.fill('youth');
        await expect(page.locator('.iarf-network-search__prompt')).toHaveText('Loading sources…');
        releaseSources();
        await expect(page.locator('[data-search-result-id]')).toHaveCount(1);
    } finally {
        await page.close();
    }
});

test('Try again after the sources fail to load runs the search that was typed', async () => {
    const providers = [providerDescriptor('groups', 'Groups')];
    let sourceRequests = 0;
    const { page, field } = await openDialog(({ term }) => {
        if (term !== '') {
            return answer({
                providers,
                results: [hit('groups', 1, 'Youth Network', `${origin}/network/groups/youth`)],
                status: [
                    {
                        key: 'groups',
                        status: 'complete',
                        count: 1,
                        has_more: false,
                        limited: false,
                        duration_ms: 1,
                    },
                ],
            });
        }
        sourceRequests += 1;
        return sourceRequests === 1
            ? failed(500, { message: 'Internal error' })
            : answer({ providers });
    });
    try {
        await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
        await field.fill('youth');
        await page.getByRole('button', { name: 'Try again' }).click();
        await expect(page.locator('[data-search-result-id]')).toHaveCount(1);
    } finally {
        await page.close();
    }
});

test('The chosen sources stay selected when the dialog is closed and opened again', async () => {
    const providers = [
        providerDescriptor('groups', 'Groups'),
        providerDescriptor('messages', 'My messages', { default_enabled: false, order: 90 }),
    ];
    let sourceRequests = 0;
    const searchedWith = [];
    const { page, field } = await openDialog(({ term, filters }) => {
        if (term === '') {
            sourceRequests += 1;
            return answer({ providers });
        }
        searchedWith.push(filters.join(','));
        return answer({ providers });
    });
    try {
        const messages = page.locator(
            'button.iarf-network-search__source-tile[data-search-provider="messages"]',
        );
        await messages.click();
        await expect(messages).toHaveAttribute('aria-checked', 'true');
        await page.keyboard.press('Escape');
        await expect(page.locator('#iarf-network-search-dialog')).toHaveAttribute(
            'aria-hidden',
            'true',
        );
        await page.click('#open');
        await expect(messages).toHaveAttribute('aria-checked', 'true');
        await field.fill('friday');
        await expect.poll(() => searchedWith.at(-1)).toBe('groups,messages');
        expect(sourceRequests).toBe(1);
    } finally {
        await page.close();
    }
});

test('An ended session says so and offers Reload, without the server text', async () => {
    const providers = [providerDescriptor('groups', 'Groups')];
    const { page, field } = await openDialog(({ term }) =>
        term === ''
            ? answer({ providers })
            : failed(403, { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }),
    );
    try {
        await field.fill('youth');
        await expect(page.locator('.iarf-network-search__error p')).toHaveText(
            'Your session has ended. Reload the page to sign in again.',
        );
        await expect(page.getByRole('button', { name: 'Reload' })).toBeVisible();
        await expect(page.getByText('Cookie check failed')).toHaveCount(0);
    } finally {
        await page.close();
    }
});

test('A dropped connection says the site could not be reached, without the browser text', async () => {
    const providers = [providerDescriptor('groups', 'Groups')];
    const { page, field } = await openDialog(({ term }) =>
        term === '' ? answer({ providers }) : dropped(),
    );
    try {
        await field.fill('youth');
        await expect(page.locator('.iarf-network-search__error p')).toHaveText(
            'Search could not reach the site. Check your connection, then try again.',
        );
        await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
        await expect(page.getByText('Failed to fetch')).toHaveCount(0);
    } finally {
        await page.close();
    }
});

test('A search answer that is not JSON is a failure, not a script error', async () => {
    const providers = [providerDescriptor('groups', 'Groups')];
    const { page, field } = await openDialog(({ term }) =>
        term === '' ? answer({ providers }) : notJson(),
    );
    try {
        await field.fill('youth');
        await expect(page.locator('.iarf-network-search__error p')).toHaveText(
            'Search could not be completed. Please try again.',
        );
        await expect(page.getByText('Cannot read', { exact: false })).toHaveCount(0);
    } finally {
        await page.close();
    }
});

test('A source changed while Enter waits for the first result does not open a result later', async () => {
    const providers = [
        providerDescriptor('groups', 'Groups'),
        providerDescriptor('messages', 'My messages', { default_enabled: false, order: 90 }),
    ];
    let releaseFirst;
    const firstHeld = new Promise((resolve) => {
        releaseFirst = resolve;
    });
    let searches = 0;
    const { page, field } = await openDialog(async ({ term }) => {
        if (term === '') return answer({ providers });
        searches += 1;
        if (searches === 1) await firstHeld;
        return answer({
            providers,
            results: [hit('groups', 1, 'Youth Network', `${origin}/network/groups/youth`)],
            status: [
                {
                    key: 'groups',
                    status: 'complete',
                    count: 1,
                    has_more: false,
                    limited: false,
                    duration_ms: 1,
                },
            ],
        });
    });
    try {
        await field.fill('youth');
        await field.press('Enter');
        await expect.poll(() => searches).toBe(1);
        await page
            .locator('.iarf-network-search__sources [data-search-select-all]')
            .first()
            .click();
        await expect(page.locator('[data-search-result-id]')).toHaveCount(1);
        expect(await page.evaluate(() => window.fixture.navigations)).toEqual([]);
        releaseFirst();
    } finally {
        await page.close();
    }
});

test('A More from click on one source leaves another source loading and its button in place', async () => {
    const providers = [
        providerDescriptor('messages', 'My messages', { order: 90 }),
        providerDescriptor('groups', 'Groups', { order: 100 }),
    ];
    const status = (key, hasMore) => [
        { key, status: 'complete', count: 1, has_more: hasMore, limited: false, duration_ms: 1 },
    ];
    let releaseMessages;
    const messagesPageTwoHeld = new Promise((resolve) => {
        releaseMessages = resolve;
    });
    const { page, field } = await openDialog(async ({ term, page: pageNumber, filters }) => {
        if (term === '') return answer({ providers });
        const only = (key) => filters.length === 1 && filters[0] === key;
        if (only('messages') && pageNumber === 2) {
            await messagesPageTwoHeld;
            return answer({
                providers,
                results: [
                    hit('messages', 8, 'Ana · Second', `${origin}/network/messages/?thread_id=8`),
                ],
                status: status('messages', false),
            });
        }
        if (only('groups') && pageNumber === 2) {
            return answer({
                providers,
                results: [hit('groups', 2, 'Group second', `${origin}/network/groups/second`)],
                status: status('groups', false),
            });
        }
        return answer({
            providers,
            results: [
                hit('messages', 7, 'Ana · First', `${origin}/network/messages/?thread_id=7`),
                hit('groups', 1, 'Group first', `${origin}/network/groups/first`),
            ],
            status: [...status('messages', true), ...status('groups', true)],
        });
    });
    try {
        await field.fill('friday');
        await expect(page.locator('[data-search-result-id]')).toHaveCount(2);
        await page.getByRole('button', { name: 'More from My messages' }).click();
        await page.getByRole('button', { name: 'More from Groups' }).click();
        await expect(page.locator('[data-search-result-id]')).toHaveCount(3);
        releaseMessages();
        await expect(page.locator('[data-search-result-id]')).toHaveCount(4);
        await expect(page.getByRole('button', { name: 'Loading more…' })).toHaveCount(0);
    } finally {
        await page.close();
    }
});

test('The header is the heading alone, and a pending account is told when member results appear', async () => {
    const providers = [providerDescriptor('groups', 'Groups')];
    const { page } = await openDialog(() => answer({ providers, actorClass: 'restricted' }));
    try {
        await expect(page.locator('.iarf-network-search__actor-note')).toHaveText(
            'Member results appear once your account is approved.',
        );
        await expect(page.locator('.iarf-network-search__eyebrow')).toHaveCount(0);
        await expect(page.locator('#iarf-network-search-description')).toHaveCount(0);
        await expect(page.locator('#iarf-network-search-title')).toHaveText(/^Search /);
    } finally {
        await page.close();
    }
});
