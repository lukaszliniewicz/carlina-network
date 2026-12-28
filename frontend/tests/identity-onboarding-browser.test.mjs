import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium, expect } from '@playwright/test';
import { compile } from 'sass';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
const root = path.resolve(import.meta.dirname, '..');
let scratch, server, browser, origin;
const entry = `import React from 'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import{BrowserRouter}from'react-router';import Page from './src/features/directory/pages/GoogleOnboarding';import Connections from './src/features/directory/identity/IdentityConnections';import Access from './src/features/directory/management/settings/RegistrationAccessSettings';const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});const view=new URLSearchParams(location.search).get('view');createRoot(document.getElementById('root')).render(<BrowserRouter><QueryClientProvider client={client}>{view==='connections'?<Connections/>:view==='access'?<Access fields={window.fields}/>:<Page/>}</QueryClientProvider></BrowserRouter>);`;
before(async () => {
    scratch = await mkdtemp(path.join(tmpdir(), 'iarf-identity-ui-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'identity-entry.tsx',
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
        if (req.url === '/style.css' && process.env.IARF_MANAGER_CSS) {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(process.env.IARF_MANAGER_CSS));
            return;
        }
        const q = new URL(req.url, 'http://localhost').searchParams;
        const local = q.has('local');
        const settings = {
            user_id: local || q.get('view') === 'connections' ? 7 : 0,
            nonce: 'synthetic-wp-nonce',
            root: '/wp-json/',
            app_root: '/network',
            login_url: '/wp-login.php',
            profile_completion_required: local,
            google_identity: q.has('google')
                ? { enabled: true, start_url: '/google-start', logo_url: '/google-g.svg' }
                : { enabled: false },
        };
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${process.env.IARF_MANAGER_CSS ? '<link rel="stylesheet" href="/style.css">' : ''}</head><body class="iarf-app-page"><main id="root" class="iarf-network iarf-app iarf-app--network" data-iarf-app="network" data-iarf-product="network" data-iarf-appearance="v1"></main><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};window.fields=${JSON.stringify(fields())};</script><script type="module" src="/main.js"></script></body></html>`,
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
const item = (id, extra = {}) => ({
    id,
    kind: 'profile',
    key: id,
    value_kind: 'text',
    label: id === 'name' ? 'Full name' : 'Country',
    help: '',
    required: true,
    native_required: false,
    when: null,
    required_when: null,
    widget: 'text',
    choices: [],
    constraints: {},
    presentation: { width: 'full' },
    selection: {},
    ...extra,
});
const form = () => ({
    schema_version: 2,
    form_key: 'main',
    title: 'Join the community',
    description: 'Meet people and share ideas.',
    revision: 'a'.repeat(64),
    catalogue_revision: 'b'.repeat(64),
    sections: [
        {
            id: 'profile',
            title: 'Your details',
            description: '',
            items: [
                item('name'),
                item('country', {
                    value_kind: 'single_choice',
                    widget: 'country_picker',
                    choices: [
                        { value: 'Japan', label: 'Japan' },
                        { value: 'Poland', label: 'Poland' },
                    ],
                }),
            ],
        },
    ],
});
const session = (extra = {}) => ({
    phase: 'enrollment',
    connected: false,
    existing_account: false,
    csrf_nonce: 'synthetic-browser-nonce',
    identity: { email: 'synthetic@example.test', display_name: 'Synthetic Member' },
    schema: form(),
    answers: { name: 'Synthetic Member', country: 'Japan' },
    context_revision: 'c'.repeat(64),
    catalogue_revision: 'b'.repeat(64),
    native_signature: 'd'.repeat(64),
    approval_mode: 'manual',
    ...extra,
});
function fields() {
    return ['name', 'country'].map((key, index) => ({
        field_key: key,
        name: key === 'name' ? 'Full name' : 'Country',
        group: { name: 'Profile', id: 1, order: 0 },
        source: { provider: 'buddypress', field_id: index + 1 },
        member_types: [],
        kind: 'text',
        policy: {
            enabled: true,
            archived: false,
            edit_contexts: ['registration', 'profile', 'admin'],
            validation: { format: 'native' },
            retired_choices: [],
        },
    }));
}
async function fixture(opts = {}) {
    const context = await browser.newContext({
        viewport: { width: opts.width ?? 1280, height: 1100 },
    });
    const page = await context.newPage();
    const calls = [];
    await page.route('**/wp-json/**', async (route) => {
        const req = route.request();
        const call = {
            path: new URL(req.url()).pathname,
            method: req.method(),
            body: req.postDataJSON(),
            headers: req.headers(),
        };
        calls.push(call);
        const result = (await opts.reply?.(call)) ?? { data: session(opts.session) };
        await route.fulfill({
            status: result.status ?? 200,
            contentType: 'application/json',
            body: JSON.stringify(result.data),
        });
    });
    await page.goto(origin + '/?' + (opts.query ?? ''));
    return { page, calls, close: () => context.close() };
}

test('profile-only enrollment retries identical body and keeps passwords out of the form', async () => {
    let posts = 0;
    const f = await fixture({
        reply: (call) =>
            call.method === 'POST'
                ? ++posts === 1
                    ? {
                          status: 503,
                          data: {
                              code: 'google_identity_unavailable',
                              message: 'Please retry.',
                              data: { status: 503 },
                          },
                      }
                    : { data: { success: true, redirect_url: '/finished' } }
                : undefined,
    });
    try {
        await expect(f.page.getByText('Verified with Google')).toBeVisible();
        assert.equal(await f.page.locator('input[type=password],input[type=email]').count(), 0);
        await f.page.getByRole('button', { name: 'Create account', exact: true }).click();
        await expect(f.page.getByRole('button', { name: 'Retry request' })).toBeVisible();
        await expect(f.page.getByRole('textbox', { name: /Full name/ })).toBeDisabled();
        await f.page.getByRole('button', { name: 'Retry request' }).click();
        await expect(f.page).toHaveURL(origin + '/finished');
        const sent = f.calls.filter((c) => c.method === 'POST');
        assert.deepEqual(sent[0].body, sent[1].body);
        assert.deepEqual(Object.keys(sent[0].body).sort(), ['answers', 'context_revision']);
        assert.equal(sent[0].headers['x-network-identity-nonce'], 'synthetic-browser-nonce');
        assert.equal(await f.page.evaluate(() => localStorage.length), 0);
    } finally {
        await f.close();
    }
});
test('the Google form uses the renamed hidden guard and accepts a bare website address', async () => {
    const sessionWithWebsite = session();
    sessionWithWebsite.schema.sections[0].items.push(
        item('website', {
            key: 'custom.website',
            label: 'Website',
            value_kind: 'url',
            widget: 'url',
            required: false,
        }),
    );
    const f = await fixture({
        session: sessionWithWebsite,
        reply: (call) =>
            call.method === 'POST'
                ? { data: { success: true, redirect_url: '/finished' } }
                : undefined,
    });
    try {
        const guard = f.page.locator('input[name="iarf_registration_guard"]');
        await expect(guard).toHaveCount(1);
        assert.equal(await guard.getAttribute('autocomplete'), 'off');
        assert.equal(await guard.getAttribute('tabindex'), '-1');
        assert.equal(
            await guard.evaluate((node) => node.closest('[hidden][aria-hidden="true"]') !== null),
            true,
        );
        assert.equal(await f.page.locator('input[name="website"]').count(), 0);
        const website = f.page.getByLabel('Website', { exact: false });
        assert.equal(await website.getAttribute('type'), 'text');
        assert.equal(await website.getAttribute('inputmode'), 'url');
        await website.fill('example.org');
        await f.page.getByRole('button', { name: 'Create account', exact: true }).click();
        await expect(f.page).toHaveURL(origin + '/finished');
        const sent = f.calls.find((c) => c.method === 'POST');
        assert.equal(sent.body.answers.website, 'example.org');
        assert.deepEqual(Object.keys(sent.body).sort(), ['answers', 'context_revision']);
    } finally {
        await f.close();
    }
});
test('the form says who will see each answer, and that some of it can be changed later', async () => {
    const later = 'You can change who sees some of these answers later, on your profile.';
    const open = (field_visibility) =>
        fixture({
            session: { schema: { ...form(), ...(field_visibility && { field_visibility }) } },
        });
    const f = await open({
        name: { level: 'adminsonly', can_change: true },
        country: { level: 'public', can_change: false },
    });
    try {
        const about = (id) => f.page.locator(`[data-field-id="${id}"]`);
        await expect(about('name')).toContainText('Visible to you and administrators');
        await expect(about('country')).toContainText('Visible to everyone');
        await expect(f.page.getByText(later)).toBeVisible();
    } finally {
        await f.close();
    }
    for (const visibility of [{ country: { level: 'public', can_change: false } }, undefined]) {
        const plain = await open(visibility);
        try {
            await expect(plain.page.getByRole('textbox', { name: /Full name/ })).toBeVisible();
            await expect(plain.page.getByText(later)).toHaveCount(0);
            await expect(plain.page.getByText(/^Visible to/)).toHaveCount(visibility ? 1 : 0);
        } finally {
            await plain.close();
        }
    }
});
test('a long label never runs under the note on who sees the answer', async () => {
    const long = 'Voornaamwoordenvoorkeuren';
    const choices = [{ value: 'a', label: 'WhatsApp' }];
    const schema = form();
    schema.sections[0].items = [
        item('name', { label: long, required: false, presentation: { width: 'half' } }),
        item('apps', { label: long, required: false, value_kind: 'multi_choice', choices }),
    ];
    const note = { level: 'loggedin', can_change: true };
    schema.field_visibility = { name: note, apps: note };
    const f = await fixture({ session: { schema, answers: {} } });
    try {
        await f.page.addStyleTag({
            content: await readFile(path.join(scratch, 'main.css'), 'utf8'),
        });
        await expect(f.page.locator('.field-aside')).toHaveCount(2);
        for (const [width, below] of [
            [320, true],
            [390, true],
            [700, false],
        ]) {
            await f.page.setViewportSize({ width, height: 900 });
            const rows = await f.page.locator('.field-with-aside').evaluateAll((nodes) =>
                nodes.map((node) => {
                    const range = document.createRange();
                    range.selectNodeContents(node.querySelector('legend, label'));
                    const text = range.getBoundingClientRect();
                    const aside = node.querySelector('.field-aside').getBoundingClientRect();
                    const input = node.querySelector('input').getBoundingClientRect();
                    return {
                        clear: aside.left >= text.right || aside.top >= text.bottom,
                        below: aside.top >= input.bottom,
                    };
                }),
            );
            assert.deepEqual(rows, [
                { clear: true, below },
                { clear: true, below },
            ]);
        }
    } finally {
        await f.close();
    }
});
test('a text area and a drop-down look like the other fields, and a drop-down has an arrow', async () => {
    const choices = [{ value: 'a', label: 'Dutch Chapter' }];
    const schema = form();
    const more = { required: false };
    schema.sections[0].items = [
        item('name', more),
        item('bio', { ...more, value_kind: 'textarea' }),
        item('chapter', { ...more, value_kind: 'single_choice', widget: 'select', choices }),
    ];
    const f = await fixture({ session: { schema, answers: {} } });
    try {
        // The theme styles bare text areas and lists; the shared field has to win over it.
        await f.page.addStyleTag({
            content: `main.iarf-app :is(textarea, select) { background: #eef1f5; border-color: #d4dae1; font-size: 1rem; }
                ${compile(path.join(root, 'src/shared/components/ui/controls.scss')).css}`,
        });
        // The new colours fade in; they are read once they have settled.
        await f.page.evaluate(() =>
            Promise.all(document.getAnimations().map((animation) => animation.finished)),
        );
        const look = (selector) =>
            f.page
                .locator(selector)
                .first()
                .evaluate((node) => {
                    const style = getComputedStyle(node);
                    return [
                        'background-color',
                        'border-top',
                        'border-radius',
                        'font-size',
                        'color',
                    ].map((name) => style.getPropertyValue(name));
                });
        const text = await look('input[type="text"]');
        assert.deepEqual(await look('textarea'), text);
        assert.deepEqual(await look('select'), text);
        assert.ok((await f.page.locator('textarea').boundingBox()).height > 100);
        const list = await f.page.getByRole('combobox', { name: 'Country' }).boundingBox();
        const arrow = await f.page.locator('select + svg').boundingBox();
        assert.ok(arrow.x > list.x + list.width / 2 && arrow.x + arrow.width < list.x + list.width);
        assert.ok(Math.abs(arrow.y + arrow.height / 2 - (list.y + list.height / 2)) < 1);
    } finally {
        await f.close();
    }
});
test('local completion prefills values and works with Google disabled on mobile', async () => {
    const f = await fixture({
        query: 'local',
        width: 390,
        reply: (call) =>
            call.method === 'GET'
                ? {
                      data: session({
                          phase: 'completion',
                          identity: null,
                          answers: { name: 'Existing Member', country: 'Mars' },
                      }),
                  }
                : { data: { success: true, redirect_url: '/finished' } },
    });
    try {
        await expect(f.page.getByRole('heading', { name: 'Complete your profile' })).toBeVisible();
        await expect(f.page.getByRole('textbox', { name: /Full name/ })).toHaveValue(
            'Existing Member',
        );
        await f.page.getByRole('combobox', { name: /Country/ }).fill('Pol');
        await f.page.getByRole('option', { name: 'Poland', exact: true }).click();
        assert.equal(
            await f.page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
            false,
        );
        assert.equal(await f.page.locator('main main').count(), 0);
        await f.page.getByRole('button', { name: 'Save and continue' }).click();
        await expect(f.page).toHaveURL(origin + '/finished');
        const sent = f.calls.find((c) => c.method === 'POST');
        assert.equal(sent.path, '/wp-json/iarf/v1/profile-completion');
        assert.deepEqual(sent.body.answers, { name: 'Existing Member', country: 'Poland' });
        // Only the completion itself: the fixture serves the app at /finished too, and that
        // new page asks for the Google session whenever it loads before this line runs.
        assert.equal(
            f.calls
                .slice(0, f.calls.indexOf(sent))
                .some((c) => c.path.includes('/identity/google/')),
            false,
        );
    } finally {
        await f.close();
    }
});
test('email challenge sends no automatic request', async () => {
    let limited = false;
    const f = await fixture({
        session: { phase: 'email_challenge', schema: null },
        reply: (call) =>
            call.method !== 'POST'
                ? undefined
                : limited
                  ? { status: 429, data: { code: 'google_identity_rate_limited', message: 'x' } }
                  : { data: { success: true } },
    });
    try {
        await expect(
            f.page.getByRole('heading', { name: 'Confirm your email address' }),
        ).toBeVisible();
        await expect(f.page.getByText('synthetic@example.test')).toBeVisible();
        await expect(f.page.getByRole('button', { name: 'I’ve opened the link' })).toBeVisible();
        assert.equal(f.calls.filter((c) => c.method === 'POST').length, 0);
        await f.page.getByRole('button', { name: 'Email me a link', exact: true }).click();
        await expect(f.page.getByRole('status')).toContainText('Link sent');
        assert.deepEqual(f.calls.find((c) => c.method === 'POST').body, {});
        assert.equal(
            f.calls.find((c) => c.method === 'POST').path,
            '/wp-json/iarf/v1/identity/google/send-email',
        );
        limited = true;
        await f.page.getByRole('button', { name: 'Send another link', exact: true }).click();
        await expect(f.page.getByRole('alert')).toContainText('Please wait a few minutes');
    } finally {
        await f.close();
    }
});
test('checking an opened link shows progress, then says when it has not been seen here', async () => {
    let holding = false;
    let release;
    const held = new Promise((resolve) => {
        release = resolve;
    });
    const f = await fixture({
        session: { phase: 'email_challenge', schema: null },
        reply: async (call) => {
            if (call.method === 'GET' && holding) await held;
            return undefined;
        },
    });
    try {
        await expect(
            f.page.getByRole('heading', { name: 'Confirm your email address' }),
        ).toBeVisible();
        holding = true;
        await f.page.getByRole('button', { name: 'I’ve opened the link' }).click();
        await expect(f.page.getByRole('button', { name: 'Checking…' })).toBeDisabled();
        release();
        await expect(f.page.getByRole('status')).toContainText(
            'We haven’t seen the link in this browser yet',
        );
        await expect(f.page.getByRole('button', { name: 'I’ve opened the link' })).toBeEnabled();
    } finally {
        await f.close();
    }
});
test('a link check that cannot reach the server says so', async () => {
    let failing = false;
    const f = await fixture({
        session: { phase: 'email_challenge', schema: null },
        reply: (call) =>
            call.method === 'GET' && failing
                ? { status: 503, data: { code: 'google_identity_unavailable', message: 'x' } }
                : undefined,
    });
    try {
        await expect(
            f.page.getByRole('heading', { name: 'Confirm your email address' }),
        ).toBeVisible();
        failing = true;
        await f.page.getByRole('button', { name: 'I’ve opened the link' }).click();
        await expect(f.page.getByRole('alert')).toContainText('We couldn’t check just now');
    } finally {
        await f.close();
    }
});
test('existing-account challenge explains the link and sends only on request', async () => {
    const f = await fixture({
        session: { phase: 'email_challenge', schema: null, existing_account: true },
        reply: (call) => (call.method === 'POST' ? { data: { success: true } } : undefined),
    });
    try {
        await expect(f.page.getByRole('heading', { name: 'Confirm it’s you' })).toBeVisible();
        await expect(f.page.getByText('An account already uses this address')).toBeVisible();
        await expect(f.page.getByText('synthetic@example.test')).toBeVisible();
        await expect(f.page.getByRole('button', { name: /opened the link/ })).toHaveCount(0);
        await expect(f.page.getByText('your old password stops working')).toBeVisible();
        assert.equal(f.calls.filter((c) => c.method === 'POST').length, 0);
        await f.page.getByRole('button', { name: 'Email me a link', exact: true }).click();
        await expect(f.page.getByRole('status')).toContainText('Link sent');
        assert.equal(
            f.calls.find((c) => c.method === 'POST').path,
            '/wp-json/iarf/v1/identity/google/send-email',
        );
    } finally {
        await f.close();
    }
});
test('a challenge that moved on reloads, and an expired one offers Google again', async () => {
    let status = 409;
    const f = await fixture({
        query: 'google',
        session: { phase: 'email_challenge', schema: null },
        reply: (call) =>
            call.method === 'POST'
                ? {
                      status,
                      data: {
                          code:
                              status === 409
                                  ? 'google_identity_conflict'
                                  : 'google_identity_transaction_invalid',
                          message: 'Identity request could not be completed.',
                      },
                  }
                : undefined,
    });
    try {
        await f.page.getByRole('button', { name: 'Email me a link', exact: true }).click();
        await expect
            .poll(() => f.calls.filter((c) => c.method === 'GET').length)
            .toBeGreaterThan(1);
        await expect(f.page.getByRole('alert')).toHaveCount(0);
        status = 401;
        await f.page.getByRole('button', { name: 'Email me a link', exact: true }).click();
        await expect(f.page.getByRole('alert')).toContainText('This sign-in has expired');
        await expect(f.page.getByRole('link', { name: 'Continue with Google' })).toHaveAttribute(
            'href',
            '/google-start',
        );
    } finally {
        await f.close();
    }
});
test('an expired sign-in explains itself and offers Google again', async () => {
    const f = await fixture({
        query: 'google',
        reply: () => ({
            status: 401,
            data: {
                code: 'google_identity_transaction_invalid',
                message: 'Identity request could not be completed.',
            },
        }),
    });
    try {
        await expect(
            f.page.getByRole('heading', { name: 'This sign-in has expired' }),
        ).toBeVisible();
        await expect(f.page.getByText('Identity request could not be completed')).toHaveCount(0);
        const google = f.page.getByRole('link', { name: 'Continue with Google' });
        await expect(google).toHaveAttribute('href', '/google-start');
        await expect(google.locator('img')).toHaveAttribute('alt', '');
        await expect(f.page.getByRole('link', { name: 'Sign in with a password' })).toHaveAttribute(
            'href',
            '/wp-login.php',
        );
    } finally {
        await f.close();
    }
});
test('reloaded submitting transaction exposes exact retry without editable fields', async () => {
    const recorded = session({ phase: 'submitting' });
    const f = await fixture({
        session: recorded,
        reply: (call) =>
            call.method === 'POST'
                ? { data: { success: true, redirect_url: '/finished' } }
                : undefined,
    });
    try {
        await expect(f.page.getByRole('button', { name: 'Retry request' })).toBeVisible();
        await expect(f.page.getByRole('textbox', { name: /Full name/ })).toBeDisabled();
        await f.page.getByRole('button', { name: 'Retry request' }).click();
        await expect(f.page).toHaveURL(origin + '/finished');
        assert.deepEqual(f.calls.find((c) => c.method === 'POST').body, {
            answers: recorded.answers,
            context_revision: recorded.context_revision,
        });
    } finally {
        await f.close();
    }
});
test('a wrong password is reported in the app’s words, not the server’s English', async () => {
    const f = await fixture({
        query: 'view=connections',
        session: { phase: 'authorization', schema: null, identity: null },
        reply: (call) =>
            call.method === 'POST'
                ? {
                      status: 403,
                      data: {
                          code: 'google_identity_local_proof_required',
                          message: 'Identity request could not be completed.',
                          data: { status: 403 },
                      },
                  }
                : undefined,
    });
    try {
        await f.page.getByLabel('Current local password').fill('synthetic-fixture-password');
        await f.page.getByRole('button', { name: 'Connect Google', exact: true }).click();
        await expect(f.page.getByRole('alert')).toHaveText(
            'Your password is not correct. Check it and try again.',
        );
    } finally {
        await f.close();
    }
});
test('a Google connection outcome shows once, then leaves the address', async () => {
    const sentence =
        'This Google account is already connected to another member, so it cannot be connected here.';
    const f = await fixture({
        query: 'view=connections&google_connection=used_elsewhere',
        session: { phase: 'authorization', schema: null, identity: null },
    });
    try {
        await expect(f.page.getByText(sentence)).toBeVisible();
        await f.page.waitForURL((url) => !url.searchParams.has('google_connection'));
        assert.equal(new URL(f.page.url()).searchParams.get('view'), 'connections');
        await f.page.reload();
        await expect(
            f.page.getByRole('button', { name: 'Connect Google', exact: true }),
        ).toBeVisible();
        await expect(f.page.getByText(sentence)).toHaveCount(0);
    } finally {
        await f.close();
    }
});
test('connection password is cleared before an uncertain request finishes', async () => {
    let release;
    const pending = new Promise((resolve) => {
        release = resolve;
    });
    const f = await fixture({
        query: 'view=connections',
        session: { phase: 'authorization', schema: null, identity: null },
        reply: async (call) =>
            call.method === 'POST'
                ? (await pending,
                  {
                      status: 403,
                      data: { message: 'Password proof failed.', data: { status: 403 } },
                  })
                : undefined,
    });
    try {
        const input = f.page.getByLabel('Current local password');
        await input.fill('synthetic-fixture-password');
        await f.page.getByRole('button', { name: 'Connect Google', exact: true }).click();
        await expect(input).toHaveValue('');
        await expect(input).toBeDisabled();
        assert.equal(await f.page.evaluate(() => localStorage.length), 0);
        release();
        await expect(f.page.getByRole('alert')).toContainText(
            'The connection could not be changed. Reload and try again.',
        );
        assert.equal(
            f.calls.find((c) => c.method === 'POST').headers['x-wp-nonce'],
            'synthetic-wp-nonce',
        );
    } finally {
        release();
        await f.close();
    }
});
test('a Google sign-up refusal names each field in the app’s words, not the server’s English', async () => {
    const f = await fixture({
        reply: (call) =>
            call.method === 'POST'
                ? {
                      status: 400,
                      data: {
                          code: 'registration_values_invalid',
                          message: 'Check the highlighted registration fields.',
                          data: {
                              status: 400,
                              errors: { name: 'Enter the name in full.' },
                              codes: { name: 'registration_answer_invalid' },
                          },
                      },
                  }
                : undefined,
    });
    try {
        await f.page.getByRole('button', { name: 'Create account', exact: true }).click();
        await expect(
            f.page.locator('li', { hasText: 'Enter a valid value for this field.' }),
        ).toHaveCount(1);
        assert.equal(await f.page.getByText('Enter the name in full.').count(), 0);
    } finally {
        await f.close();
    }
});

test('access settings expose field requirements while blocking an unconfigured provider', async () => {
    const policy = {
        settings: {
            schema_version: 1,
            approval_mode: 'manual',
            notifications: 'review',
            newsletter_integration: true,
        },
        revision: 'a'.repeat(64),
    };
    const google = {
        settings: {
            schema_version: 1,
            enabled: false,
            required_fields: [],
            apply_to_existing: false,
        },
        revision: 'b'.repeat(64),
        provider: { configured: false, start_url: '/start', callback_url: origin + '/callback' },
    };
    const f = await fixture({
        query: 'view=access',
        reply: (call) => ({
            data: call.path.endsWith('registration-policy')
                ? policy
                : call.path.endsWith('google-identity')
                  ? google
                  : { chosen: [], groups: [], reviewers: [] },
        }),
    });
    try {
        await expect(
            f.page.getByText('OAuth client not configured', { exact: true }),
        ).toBeVisible();
        await expect(f.page.getByRole('checkbox', { name: /Offer Google sign-in/ })).toBeDisabled();
        assert.equal(await f.page.locator('input[type=password]').count(), 0);
        await f.page.getByRole('checkbox', { name: /Country/ }).check();
        await f.page.getByRole('checkbox', { name: /Apply completion requirements/ }).check();
        await f.page.getByRole('button', { name: 'Save Google settings' }).click();
        await expect.poll(() => f.calls.filter((c) => c.method === 'PUT').length).toBe(1);
        assert.deepEqual(f.calls.find((c) => c.method === 'PUT').body, {
            settings: {
                schema_version: 1,
                enabled: false,
                required_fields: ['country'],
                apply_to_existing: true,
            },
            revision: 'b'.repeat(64),
        });
    } finally {
        await f.close();
    }
});
