import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// A failed refresh of a poll that is already on screen keeps the ballot and the member's selection.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const poll = {
    id: 7,
    poll_id: 7,
    status: 'open',
    timezone: 'UTC',
    options_revision: 1,
    poll_options: ['Monday', 'Tuesday'],
    responses: [],
    current_user_response: null,
    settings: { timezone: 'UTC' },
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-poll-vote-'));
    await build({
        stdin: {
            contents: `import React from 'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import PollVote from'@/features/polls/components/PollVote';
window.calls={loads:0,submits:0};window.failRefresh=false;window.failSubmit=false;
window.pollApi={get:async()=>{window.calls.loads+=1;if(window.calls.loads>1&&window.failRefresh)throw new Error('Refresh failed');return structuredClone(window.pollData)},submit:async()=>{window.calls.submits+=1;if(window.failSubmit)throw new Error('Vote failed');return structuredClone(window.pollData)}};
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><PollVote pollId={7} /></QueryClientProvider>);`,
            sourcefile: 'poll-vote-entry.tsx',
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
                name: 'poll-vote-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        resolveDir: root,
                        loader: 'jsx',
                        contents:
                            name === 'api'
                                ? `export const getSchedulerPoll=(...args)=>window.pollApi.get(...args);export const getPublicSchedulerPoll=(...args)=>window.pollApi.get(...args);export const submitSchedulerResponse=(...args)=>window.pollApi.submit(...args);export const submitPublicSchedulerResponse=(...args)=>window.pollApi.submit(...args);export const deleteSchedulerResponse=async()=>{};export const deleteSchedulerPoll=async()=>{};export const callSchedulerPollDate=async()=>{};export const retrySchedulerPollCompletion=async()=>{};export const createSchedulerPoll=async()=>{};export const updateSchedulerPoll=async()=>{};export const rescheduleSchedulerPoll=async()=>{};`
                                : `const notice=(level,message)=>{document.getElementById('notice').textContent=message};export const toast={error:m=>notice('error',m),warning:m=>notice('warning',m),success:m=>notice('success',m),info:m=>notice('info',m),dismiss:()=>{}};export const confirmDialog=async()=>true;export const promptDialog=async()=>null;`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(process.env.IARF_POLL_VOTE_DIST || path.join(root, 'dist'), 'assets');
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (
                /^\/(css|assets)\//.test(url.pathname) &&
                names.includes(path.basename(url.pathname))
            ) {
                res.setHeader(
                    'Content-Type',
                    url.pathname.endsWith('.css') ? 'text/css' : 'font/woff2',
                );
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
                    )}</head><body><div id="notice" role="status"></div><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1,user_name:'Test member'};window.pollData=${JSON.stringify(poll)};</script><script type="module" src="/main.js"></script></body></html>`,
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

async function fixture(width) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(origin + '/');
    await monday(page).waitFor();
    return { page, errors };
}

const monday = (page) =>
    page.locator('input[type="checkbox"][aria-label="Available on Monday"]:visible').first();

for (const width of [1280, 390]) {
    test(`a failed refresh after a failed vote keeps the ballot and the selection (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await monday(page).check();
            await page.evaluate(() => {
                window.failSubmit = true;
                window.failRefresh = true;
            });
            await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
            await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
            assert.equal(await monday(page).isChecked(), true, 'the selection survives');
            assert.equal(
                await page.getByText('Error loading poll', { exact: true }).isVisible(),
                true,
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`Try again reloads the poll without losing the ballot (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await monday(page).check();
            await page.evaluate(() => {
                window.failSubmit = true;
                window.failRefresh = true;
            });
            await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
            await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
            await page.evaluate(() => {
                window.failSubmit = false;
                window.failRefresh = false;
            });
            await page.getByRole('button', { name: 'Try again', exact: true }).click();
            await page.getByRole('button', { name: 'Try again', exact: true }).waitFor({
                state: 'detached',
            });
            assert.equal(await monday(page).isChecked(), true, 'the selection survives the retry');
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}
