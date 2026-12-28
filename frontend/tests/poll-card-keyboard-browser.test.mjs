import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-poll-card-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import PollCard from './src/features/polls/components/PollCard';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <PollCard pollId={7} />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'poll-card-fixture.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (request, response) => {
        if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (request.url.startsWith('/')) {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,user_name:'Fixture User',app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } else {
            response.statusCode = 404;
            response.end();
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

const option = (id, text) => ({ id, text, vote_count: 0, voters: [] });

function pollFixture({ multiple }) {
    return {
        id: 7,
        question: 'Which day suits you?',
        is_anonymous: false,
        is_multiple: multiple,
        max_choices: multiple ? 2 : 0,
        allow_vote_change: false,
        total_votes: 0,
        selection_count: 0,
        respondent_count: 0,
        has_voted: false,
        user_selection: [],
        options: [option(11, 'Tuesday'), option(12, 'Thursday'), option(13, 'Saturday')],
    };
}

async function openPoll({ multiple }) {
    const page = await browser.newPage({ viewport: { width: 900, height: 700 } });
    const errors = [];
    const votes = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) {
            await route.abort();
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/activity-polls/vote') {
            votes.push(route.request().postDataJSON());
            await route.fulfill({
                json: {
                    ...pollFixture({ multiple }),
                    has_voted: true,
                    user_selection: votes.at(-1).option_ids,
                },
            });
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/activity-polls/7') {
            await route.fulfill({ json: pollFixture({ multiple }) });
            return;
        }
        await route.continue();
    });
    const loaded = page.waitForResponse((response) => response.url().includes('/activity-polls/7'));
    await page.goto(origin + '/');
    await loaded;
    await page.getByRole('group', { name: 'Which day suits you?' }).waitFor();
    return { page, errors, votes };
}

test('a single-choice feed poll is a group of radio buttons that a keyboard can answer', async () => {
    const { page, errors, votes } = await openPoll({ multiple: false });
    const tuesday = page.getByRole('radio', { name: 'Tuesday' });
    const thursday = page.getByRole('radio', { name: 'Thursday' });
    assert.equal(await tuesday.count(), 1);
    assert.equal(await thursday.count(), 1);

    await page.keyboard.press('Tab');
    assert.equal(await tuesday.evaluate((el) => el === document.activeElement), true);
    await page.keyboard.press('ArrowDown');
    assert.equal(await thursday.isChecked(), true);
    assert.equal(await tuesday.isChecked(), false);

    const answered = page.waitForResponse((response) =>
        response.url().includes('/activity-polls/vote'),
    );
    await page.getByRole('button', { name: 'Vote', exact: true }).click();
    await answered;
    assert.deepEqual(votes, [{ poll_id: 7, option_ids: [12] }]);
    assert.deepEqual(errors, []);
    await page.close();
});

test('a multiple-choice feed poll uses checkboxes that stop at the limit', async () => {
    const { page, errors, votes } = await openPoll({ multiple: true });
    const tuesday = page.getByRole('checkbox', { name: 'Tuesday' });
    const thursday = page.getByRole('checkbox', { name: 'Thursday' });
    const saturday = page.getByRole('checkbox', { name: 'Saturday' });

    await tuesday.focus();
    await page.keyboard.press('Space');
    await thursday.focus();
    await page.keyboard.press('Space');
    assert.equal(await tuesday.isChecked(), true);
    assert.equal(await thursday.isChecked(), true);
    assert.equal(
        await saturday.isDisabled(),
        true,
        'the third option is held back once two are chosen',
    );

    const answered = page.waitForResponse((response) =>
        response.url().includes('/activity-polls/vote'),
    );
    await page.getByRole('button', { name: 'Vote', exact: true }).click();
    await answered;
    assert.deepEqual(votes, [{ poll_id: 7, option_ids: [11, 12] }]);
    assert.deepEqual(errors, []);
    await page.close();
});
