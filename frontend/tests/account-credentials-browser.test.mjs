import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium, expect } from '@playwright/test';

const root = path.resolve(import.meta.dirname, '..');
let scratch, server, browser, origin;
const entry = `import React from 'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import Account from './src/features/directory/components/member-tabs/AccountCredentials';const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><Account memberId={5}/></QueryClientProvider>);`;
const i18n = wpI18nStubScript;

before(async () => {
    scratch = await mkdtemp(path.join(tmpdir(), 'iarf-account-ui-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'account-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(scratch, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(scratch, 'main.js')));
            return;
        }
        const settings = {
            user_id: 5,
            nonce: 'synthetic-wp-nonce',
            root: '/wp-json/',
            app_root: '/network',
            login_url: '/wp-login.php',
        };
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><main id="root"></main><script>window.IARF_Settings=${JSON.stringify(settings)};${i18n}</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (scratch) await rm(scratch, { recursive: true, force: true });
});

async function fixture(opts = {}) {
    const context = await browser.newContext({
        viewport: { width: opts.width ?? 1024, height: 900 },
    });
    const page = await context.newPage();
    const calls = [];
    let state = {
        email: 'ada@example.org',
        pending_email: null,
        pending_expires_at: null,
        ...opts.state,
    };
    await page.route('**/wp-json/**', async (route) => {
        const req = route.request();
        const call = {
            path: new URL(req.url()).pathname,
            method: req.method(),
            body: req.postDataJSON(),
        };
        calls.push(call);
        if (call.method === 'GET') {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(state),
            });
            return;
        }
        const result = opts.reply?.(call) ?? {
            data: { success: true, pending_email: null, password_changed: false },
        };
        if (result.state) state = { ...state, ...result.state };
        await route.fulfill({
            status: result.status ?? 200,
            contentType: 'application/json',
            body: JSON.stringify(result.data),
        });
    });
    await page.goto(origin + '/' + (opts.query ?? ''));
    await expect(page.getByLabel('Email address')).toHaveValue(state.email);
    return { page, calls, close: () => context.close() };
}
const posts = (calls) => calls.filter((c) => c.method === 'POST');

test('a new address asks for the current password and stays pending until confirmed', async () => {
    const f = await fixture({
        reply: () => ({
            data: { success: true, pending_email: 'new@example.org', password_changed: false },
            state: {
                pending_email: 'new@example.org',
                pending_expires_at: '2026-11-19T20:00:00+00:00',
            },
        }),
    });
    try {
        const save = f.page.getByRole('button', { name: 'Save changes' });
        await expect(save).toBeDisabled();
        await expect(f.page.getByLabel('Current password')).toHaveCount(0);
        await f.page.getByLabel('Email address').fill('new@example.org');
        await expect(f.page.getByLabel('Current password')).toBeVisible();
        await expect(f.page.getByRole('link', { name: /Set one by email/ })).toHaveAttribute(
            'href',
            '/wp-login.php?action=lostpassword',
        );
        await f.page.getByLabel('Current password').fill('right-password');
        await save.click();
        await expect(
            f.page.getByText('We sent a confirmation link to new@example.org'),
        ).toBeVisible();
        assert.deepEqual(posts(f.calls)[0], {
            path: '/wp-json/iarf/v1/members/5/account',
            method: 'POST',
            body: { email: 'new@example.org', current_password: 'right-password' },
        });
        await expect(f.page.getByLabel('Email address')).toHaveValue('ada@example.org');
        await expect(f.page.getByText('Waiting for you to confirm new@example.org')).toBeVisible();
        await expect(f.page.getByLabel('Current password')).toHaveCount(0);
    } finally {
        await f.close();
    }
});

test('a refused password shows the server message and clears the field', async () => {
    const f = await fixture({
        reply: () => ({
            status: 403,
            data: {
                code: 'account_current_password_incorrect',
                message: 'Your current password is not correct.',
                data: { status: 403 },
            },
        }),
    });
    try {
        await f.page.getByLabel('New password', { exact: true }).fill('brand-new-pass');
        await f.page.getByLabel('Repeat new password').fill('brand-new-pass');
        await f.page.getByLabel('Current password').fill('wrong');
        await f.page.getByRole('button', { name: 'Save changes' }).click();
        await expect(f.page.getByRole('alert')).toHaveText('Your current password is not correct.');
        await expect(f.page.getByLabel('Current password')).toHaveValue('');
        assert.deepEqual(posts(f.calls)[0].body, {
            email: 'ada@example.org',
            password: 'brand-new-pass',
            current_password: 'wrong',
        });
    } finally {
        await f.close();
    }
});

test('mismatched new passwords never reach the server', async () => {
    const f = await fixture();
    try {
        await f.page.getByLabel('New password', { exact: true }).fill('brand-new-pass');
        await f.page.getByLabel('Repeat new password').fill('brand-new-pas');
        await f.page.getByLabel('Current password').fill('right-password');
        await f.page.getByRole('button', { name: 'Save changes' }).click();
        await expect(f.page.getByRole('alert')).toHaveText('The new passwords do not match.');
        assert.equal(posts(f.calls).length, 0);
    } finally {
        await f.close();
    }
});

test('a changed password says other devices were signed out', async () => {
    const f = await fixture({
        reply: () => ({ data: { success: true, pending_email: null, password_changed: true } }),
    });
    try {
        await f.page.getByLabel('New password', { exact: true }).fill('brand-new-pass');
        await f.page.getByLabel('Repeat new password').fill('brand-new-pass');
        await f.page.getByLabel('Current password').fill('right-password');
        await f.page.getByRole('button', { name: 'Save changes' }).click();
        await expect(f.page.getByRole('status')).toHaveText(
            'Password changed. Your other devices have been signed out.',
        );
        await expect(f.page.getByLabel('New password', { exact: true })).toHaveValue('');
    } finally {
        await f.close();
    }
});

test('changing the address and the password together reports both', async () => {
    const f = await fixture({
        reply: () => ({
            data: { success: true, pending_email: 'new@example.org', password_changed: true },
            state: {
                pending_email: 'new@example.org',
                pending_expires_at: '2026-11-19T20:00:00+00:00',
            },
        }),
    });
    try {
        await f.page.getByLabel('Email address').fill('new@example.org');
        await f.page.getByLabel('New password', { exact: true }).fill('brand-new-pass');
        await f.page.getByLabel('Repeat new password').fill('brand-new-pass');
        await f.page.getByLabel('Current password').fill('right-password');
        await f.page.getByRole('button', { name: 'Save changes' }).click();
        await expect(f.page.getByRole('status')).toHaveText(
            'We sent a confirmation link to new@example.org. Your address changes when you open it. Password changed. Your other devices have been signed out.',
        );
    } finally {
        await f.close();
    }
});

test('a case-only edit with a new password does not claim a new link was sent', async () => {
    const f = await fixture({
        state: {
            pending_email: 'older@example.org',
            pending_expires_at: '2026-11-19T20:00:00+00:00',
        },
        reply: () => ({
            data: { success: true, pending_email: 'older@example.org', password_changed: true },
        }),
    });
    try {
        await f.page.getByLabel('Email address').fill('Ada@Example.org');
        await f.page.getByLabel('New password', { exact: true }).fill('brand-new-pass');
        await f.page.getByLabel('Repeat new password').fill('brand-new-pass');
        await f.page.getByLabel('Current password').fill('right-password');
        await f.page.getByRole('button', { name: 'Save changes' }).click();
        await expect(f.page.getByRole('status')).toHaveText(
            'Password changed. Your other devices have been signed out.',
        );
    } finally {
        await f.close();
    }
});

test('a pending change can be cancelled without a password', async () => {
    const f = await fixture({
        state: {
            pending_email: 'new@example.org',
            pending_expires_at: '2026-11-19T20:00:00+00:00',
        },
        reply: () => ({
            data: { success: true, pending_email: null, password_changed: false },
            state: { pending_email: null, pending_expires_at: null },
        }),
    });
    try {
        await f.page.getByRole('button', { name: 'Cancel change' }).click();
        await expect(f.page.getByText('The email change was cancelled.')).toBeVisible();
        await expect(f.page.getByText('Waiting for you to confirm')).toHaveCount(0);
        assert.deepEqual(posts(f.calls)[0].body, {
            email: 'ada@example.org',
            cancel_pending_email: true,
        });
    } finally {
        await f.close();
    }
});

const token = 'A'.repeat(43);

test('the emailed link asks for a click, then confirms the pending address', async () => {
    const f = await fixture({
        query: `?tab=settings&confirm_email=${token}`,
        width: 360,
        state: {
            pending_email: 'new@example.org',
            pending_expires_at: '2026-11-19T20:00:00+00:00',
        },
        reply: () => ({
            data: {
                success: true,
                email: 'new@example.org',
                pending_email: null,
                password_changed: false,
            },
            state: { email: 'new@example.org', pending_email: null, pending_expires_at: null },
        }),
    });
    try {
        assert.equal(
            new URL(f.page.url()).search,
            '?tab=settings',
            'the token leaves the address bar',
        );
        await expect(
            f.page.getByText('Confirm new@example.org as the sign-in address for your account.'),
        ).toBeVisible();
        await expect(f.page.getByText('Waiting for you to confirm')).toHaveCount(0);
        const overflow = await f.page.evaluate(
            () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        assert.ok(overflow <= 0, `no horizontal overflow at 360px (got ${overflow})`);
        assert.equal(posts(f.calls).length, 0, 'opening the link changes nothing by itself');
        await f.page.getByRole('button', { name: 'Confirm address' }).click();
        await expect(f.page.getByRole('status').first()).toHaveText(
            'Your new email address is confirmed.',
        );
        assert.deepEqual(posts(f.calls)[0], {
            path: '/wp-json/iarf/v1/members/5/account',
            method: 'POST',
            body: { confirm_email_token: token },
        });
        await expect(f.page.getByLabel('Email address')).toHaveValue('new@example.org');
        await expect(f.page.getByRole('button', { name: 'Confirm address' })).toHaveCount(0);
    } finally {
        await f.close();
    }
});

test('a spent link says so and sends nothing', async () => {
    const f = await fixture({ query: `?confirm_email=${token}` });
    try {
        await expect(f.page.getByRole('status').first()).toHaveText(
            'That confirmation link has expired or was already used. You can ask for the change again below.',
        );
        await expect(f.page.getByRole('button', { name: 'Confirm address' })).toHaveCount(0);
        assert.equal(posts(f.calls).length, 0);
    } finally {
        await f.close();
    }
});

test('a refused confirmation shows the reason and can be left for later', async () => {
    const f = await fixture({
        query: `?confirm_email=${token}`,
        state: {
            pending_email: 'new@example.org',
            pending_expires_at: '2026-11-19T20:00:00+00:00',
        },
        reply: () => ({
            status: 409,
            data: {
                code: 'account_email_taken',
                message:
                    'That address is now used by another account, so your email address was not changed.',
                data: { status: 409 },
            },
            state: { pending_email: null, pending_expires_at: null },
        }),
    });
    try {
        await f.page.getByRole('button', { name: 'Confirm address' }).click();
        await expect(f.page.getByRole('status').first()).toHaveText(
            'That address is now used by another account, so your email address was not changed.',
        );
        await expect(f.page.getByLabel('Email address')).toHaveValue('ada@example.org');
    } finally {
        await f.close();
    }
    const later = await fixture({
        query: `?confirm_email=${token}`,
        state: {
            pending_email: 'new@example.org',
            pending_expires_at: '2026-11-19T20:00:00+00:00',
        },
    });
    try {
        await later.page.getByRole('button', { name: 'Not now' }).click();
        await expect(
            later.page.getByText('Waiting for you to confirm new@example.org'),
        ).toBeVisible();
        assert.equal(posts(later.calls).length, 0);
    } finally {
        await later.close();
    }
});
