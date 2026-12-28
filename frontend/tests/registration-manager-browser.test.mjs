import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium, expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;
const entry =
    "import React from 'react';import{createRoot}from'react-dom/client';" +
    "import{QueryClient,QueryClientProvider}from'@tanstack/react-query';" +
    "import Register from './src/features/directory/pages/Register';" +
    'const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});' +
    "createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><Register/></QueryClientProvider>);";
/** The app settings of the page at a URL: a `/pl/` page is the server's accepted prefixed page. */
function pageSettings(url = '') {
    const prefixed = url.startsWith('/pl/');
    return {
        user_id: 0,
        root: '/wp-json/',
        app_root: '/network',
        login_url: '/wp-login.php',
        home_url: '/blog/',
        ...(prefixed ? { content_language: 'pl', public_content_languages: ['pl'] } : {}),
        ...(prefixed || url.includes('google=1')
            ? {
                  google_identity: {
                      enabled: true,
                      start_url: '/wp-json/iarf/v1/identity/google/start',
                      logo_url: '/google-g.svg',
                  },
              }
            : {}),
    };
}
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-registration-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'registration-entry.tsx',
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
    server = createServer(async (request, response) => {
        if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (request.url === '/style.css' && process.env.IARF_MANAGER_CSS) {
            response.setHeader('Content-Type', 'text/css');
            response.end(await readFile(process.env.IARF_MANAGER_CSS));
        } else {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                '<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">' +
                    (process.env.IARF_MANAGER_CSS
                        ? '<link rel="stylesheet" href="/style.css">'
                        : '') +
                    '</head><body class="iarf-app-page"><div class="iarf-network iarf-app iarf-app--network" data-iarf-app="network"><main id="root" class="iarf-app-content" data-iarf-product="network" data-iarf-appearance="v1" data-iarf-slot="primary-content"></main></div>' +
                    `<script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(pageSettings(request.url))};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = 'http://127.0.0.1:' + server.address().port;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

const field = (id, label, kind = 'profile', valueKind = 'text', overrides = {}) => ({
    id,
    label,
    kind,
    key: id,
    value_kind: valueKind,
    help: '',
    required: false,
    native_required: false,
    when: null,
    required_when: null,
    widget: valueKind,
    choices: [],
    constraints: {},
    ...overrides,
});
const schema = () => ({
    schema_version: 1,
    form_key: 'main',
    title: 'Join the community',
    description: 'Meet people and share ideas.',
    revision: 'a'.repeat(64),
    catalogue_revision: 'b'.repeat(64),
    sections: [
        {
            id: 'account',
            title: 'Your account',
            description: '',
            items: [
                field('login', 'Username', 'account', 'text', { key: 'username', required: true }),
                field('email', 'Account email', 'account', 'email', {
                    key: 'email',
                    required: true,
                }),
                field('password', 'Password', 'account', 'password', {
                    key: 'password',
                    required: true,
                    constraints: { min_length: 6 },
                }),
                field('confirm', 'Confirm password', 'account', 'password', {
                    key: 'confirm_password',
                    required: true,
                }),
            ],
        },
        {
            id: 'profile',
            title: 'Your profile',
            description: 'Tell us a little about yourself.',
            items: [
                field('name', 'Full name', 'profile', 'text', {
                    key: 'custom.name',
                    required: true,
                }),
                field('country', 'Country', 'profile', 'text', {
                    key: 'custom.country',
                    required: true,
                    widget: 'country_picker',
                    choices: ['Japan', 'Germany'].map((value) => ({ value, label: value })),
                }),
                field('number', 'Experience', 'profile', 'number'),
                field('date', 'Date', 'profile', 'date'),
                field('bio', 'Biography', 'profile', 'textarea'),
                field('member', 'Do you belong to an organisation?', 'control', 'boolean', {
                    required: true,
                }),
                field('organisation', 'Organisation', 'control', 'single_choice', {
                    required: true,
                    choices: [{ value: 'Community', label: 'Community' }],
                    when: { item_id: 'member', op: 'eq', value: true },
                }),
            ],
        },
        {
            id: 'preferences',
            title: 'Email preferences',
            description: '',
            items: [
                field('newsletter', 'Send me newsletters', 'consent', 'boolean', {
                    key: 'newsletter',
                    help: 'Optional. Account messages are separate.',
                }),
            ],
        },
    ],
});
async function open(options = {}) {
    const page = await browser.newPage({
        viewport: { width: options.width ?? 1280, height: 1100 },
    });
    page.setDefaultTimeout(8000);
    const requests = [],
        errors = [],
        schemaLangs = [];
    const current = options.schema ?? schema();
    let reads = 0,
        writes = 0,
        release;
    const gate = new Promise((resolve) => {
        release = resolve;
    });
    page.on('pageerror', (error) => errors.push(error.message));
    if (options.init) await page.addInitScript(options.init);
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (pathname.endsWith('/registration-schema')) {
            reads++;
            schemaLangs.push(new URL(request.url()).searchParams.get('lang'));
            if (options.holdSchema && reads === 1) await gate;
            const result = options.onRead?.(reads) ?? { status: 200, body: current };
            return route.fulfill({
                status: result.status,
                contentType: 'application/json',
                body: JSON.stringify(result.body),
            });
        }
        if (pathname.endsWith('/register') && request.method() === 'POST') {
            writes++;
            requests.push({
                body: request.postDataJSON(),
                key: request.headers()['idempotency-key'],
            });
            const result = options.onSubmit?.(writes) ?? {
                status: 200,
                body: { success: true, message: 'Registration complete.' },
            };
            if (options.holdSubmit && writes === 1) await gate;
            return route.fulfill({
                status: result.status,
                contentType: 'application/json',
                body: JSON.stringify(result.body),
            });
        }
        throw new Error('Unexpected API request: ' + request.method() + ' ' + pathname);
    });
    await page.goto(origin + (options.path ?? '/register'));
    return { page, requests, errors, schemaLangs, release, reads: () => reads };
}
async function fill(page, membership = 'false') {
    await page.getByLabel('Username', { exact: false }).fill('fixture-member');
    await page.getByLabel('Account email', { exact: false }).fill('fixture@example.test');
    await page.getByLabel('Password', { exact: false }).first().fill('synthetic-password');
    await page.getByLabel('Confirm password', { exact: false }).fill('synthetic-password');
    await page.getByLabel('Full name', { exact: false }).fill('Fixture Member');
    await page.getByRole('combobox', { name: /Country/ }).fill('Japan');
    await page.getByRole('option', { name: 'Japan', exact: true }).click();
    await page
        .getByLabel('Do you belong to an organisation?', { exact: false })
        .selectOption(membership);
}
async function close(fixture) {
    assert.deepEqual(fixture.errors, []);
    await fixture.page.close();
}
test('schema loading has no inputs or registration effects', async () => {
    const f = await open({ holdSchema: true });
    await expect(f.page.getByRole('status')).toHaveText('Loading registration form…');
    assert.equal(await f.page.locator('input').count(), 0);
    assert.equal(f.requests.length, 0);
    f.release();
    await expect(f.page.getByRole('heading', { name: 'Join the community' })).toBeVisible();
    await close(f);
});
test('a language-prefixed page names its language to the form read and to Google sign-up', async () => {
    const f = await open({ path: '/pl/register' });
    await expect(f.page.getByRole('heading', { name: 'Join the community' })).toBeVisible();
    assert.deepEqual(f.schemaLangs, ['pl']);
    const link = f.page.getByRole('link', { name: 'Sign up with Google' });
    const start = new URL((await link.getAttribute('href')) ?? '', origin);
    assert.equal(start.pathname, '/wp-json/iarf/v1/identity/google/start');
    assert.equal(start.searchParams.get('lang'), 'pl');
    await close(f);
});
test('a bare page names no language', async () => {
    const f = await open({ path: '/register?google=1' });
    await expect(f.page.getByRole('heading', { name: 'Join the community' })).toBeVisible();
    assert.deepEqual(f.schemaLangs, [null]);
    const link = f.page.getByRole('link', { name: 'Sign up with Google' });
    assert.equal(await link.getAttribute('href'), '/wp-json/iarf/v1/identity/google/start');
    await close(f);
});
test('a form that cannot load shows the app sentence, not the server English', async () => {
    const f = await open({
        onRead: (count) =>
            count === 1
                ? {
                      status: 503,
                      body: {
                          code: 'registration_policy_unavailable',
                          message: 'The registration policy could not be read on this server.',
                          data: { status: 503 },
                      },
                  }
                : { status: 200, body: schema() },
    });
    try {
        await expect(f.page.getByRole('alert')).toContainText(
            'The registration form is unavailable. Please try again.',
        );
        assert.equal(
            await f.page.getByText('The registration policy could not be read').count(),
            0,
        );
    } finally {
        await close(f);
    }
});
test('closed schema exposes a read-only retry', async () => {
    const f = await open({
        onRead: (count) =>
            count === 1
                ? {
                      status: 403,
                      body: {
                          code: 'registration_closed',
                          message: 'Registration is currently closed.',
                          data: { status: 403 },
                      },
                  }
                : { status: 200, body: schema() },
    });
    await expect(f.page.getByRole('alert')).toContainText('Registration is currently closed.');
    assert.equal(await f.page.locator('input').count(), 0);
    await f.page.getByRole('button', { name: 'Try again' }).click();
    await expect(f.page.getByRole('heading', { name: 'Join the community' })).toBeVisible();
    assert.equal(f.requests.length, 0);
    await close(f);
});
for (const width of [1280, 390]) {
    test('generic configured fields and optional consent at width ' + width, async () => {
        const f = await open({ width });
        await fill(f.page);
        await f.page.getByLabel('Experience', { exact: false }).fill('9007199254740993');
        await f.page.getByLabel('Date', { exact: true }).fill('2024-02-29');
        await f.page.getByLabel('Biography', { exact: true }).fill('First line\nSecond line');
        await expect(
            f.page.getByRole('checkbox', { name: 'Send me newsletters' }),
        ).not.toBeChecked();
        await expect(f.page.getByLabel('Organisation', { exact: true })).toHaveCount(0);
        assert.equal(
            await f.page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
            true,
        );
        // The step badges ("01") are the numbering; the list must not number them again.
        assert.match(
            await f.page
                .locator('nav[aria-label="Registration sections"] > ol')
                .getAttribute('class'),
            /(^|\s)list-none(\s|$)/,
        );
        if (process.env.IARF_MANAGER_CSS && width >= 1280)
            await expect(
                f.page.getByRole('navigation', { name: 'Registration sections' }),
            ).toBeVisible();
        if (process.env.IARF_REGISTRATION_EVIDENCE_DIR) {
            await mkdir(process.env.IARF_REGISTRATION_EVIDENCE_DIR, { recursive: true });
            for (const mode of ['light', 'dark']) {
                await f.page.evaluate((mode) => {
                    document.documentElement.dataset.iarfMode = mode;
                    window.scrollTo(0, 0);
                }, mode);
                await f.page.screenshot({
                    path: path.join(
                        process.env.IARF_REGISTRATION_EVIDENCE_DIR,
                        `registration-${width}-${mode}.png`,
                    ),
                    fullPage: true,
                });
            }
            await f.page.evaluate(() => {
                document.documentElement.dataset.iarfMode = 'light';
            });
        }
        const guard = f.page.locator('input[name="iarf_registration_guard"]');
        assert.equal(await guard.count(), 1);
        assert.equal(await guard.getAttribute('autocomplete'), 'off');
        assert.equal(await guard.getAttribute('tabindex'), '-1');
        assert.equal(
            await guard.evaluate((node) => node.closest('[hidden][aria-hidden="true"]') !== null),
            true,
        );
        assert.equal(await f.page.locator('input[name="website"]').count(), 0);
        await f.page.getByRole('button', { name: 'Create account' }).click();
        await expect(
            f.page.getByRole('heading', { name: 'Thank you for registering' }),
        ).toBeVisible();
        assert.equal(f.requests.length, 1);
        assert.match(f.requests[0].key, /^[a-f0-9-]{36}$/);
        assert.equal(f.requests[0].body.answers.number, '9007199254740993');
        assert.equal(f.requests[0].body.answers.member, false);
        assert.equal(f.requests[0].body.answers.date, '2024-02-29');
        assert.equal(f.requests[0].body.answers.bio, 'First line\nSecond line');
        assert.equal(f.requests[0].body.schema_revision, 'a'.repeat(64));
        assert.equal(f.requests[0].body.iarf_registration_guard, '');
        assert.equal(Object.hasOwn(f.requests[0].body, 'website'), false);
        assert.equal(await f.page.locator('input[type=password]').count(), 0);
        assert.equal(await f.page.evaluate(() => localStorage.length + sessionStorage.length), 0);
        await close(f);
    });
}
test('missing required fields focus labelled errors before any POST', async () => {
    const f = await open();
    await f.page.getByRole('button', { name: 'Create account' }).click();
    const summary = f.page.getByRole('alert').first();
    await expect(summary).toBeFocused();
    await expect(summary).toContainText('Full name: This field is required.');
    assert.equal(f.requests.length, 0);
    await expect(f.page.getByLabel('Full name', { exact: false })).toBeEnabled();
    await close(f);
});
test('conditional required field is checked, and its hidden saved answer is omitted', async () => {
    const f = await open();
    await fill(f.page, 'true');
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('alert').first()).toContainText(
        'Organisation: This field is required.',
    );
    assert.equal(f.requests.length, 0);
    await f.page.getByLabel('Organisation', { exact: false }).last().selectOption('Community');
    await f.page
        .getByLabel('Do you belong to an organisation?', { exact: false })
        .selectOption('false');
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.equal(Object.hasOwn(f.requests[0].body.answers, 'organisation'), false);
    await close(f);
});
test('the registration outcome offers sign in and the site home address', async () => {
    const f = await open();
    await fill(f.page, 'true');
    await f.page.getByLabel('Organisation', { exact: false }).last().selectOption('Community');
    await f.page
        .getByLabel('Do you belong to an organisation?', { exact: false })
        .selectOption('false');
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    await expect(f.page.getByRole('link', { name: 'Sign in' })).toHaveAttribute(
        'href',
        '/wp-login.php',
    );
    await expect(f.page.getByRole('link', { name: 'Return to the website' })).toHaveAttribute(
        'href',
        '/blog/',
    );
    await close(f);
});
test('a short or mismatched password is refused in the app before anything is sent', async () => {
    const f = await open({ onSubmit: () => ({ status: 200, body: { success: true } }) });
    try {
        await fill(f.page);
        await f.page.getByLabel('Password', { exact: false }).first().fill('short');
        await f.page.getByLabel('Confirm password', { exact: false }).fill('short');
        await f.page.getByRole('button', { name: 'Create account' }).click();
        await expect(f.page.getByRole('alert').first()).toContainText(
            'Use at least 8 characters for your password.',
        );
        await f.page.getByLabel('Password', { exact: false }).first().fill('synthetic-password');
        await f.page.getByLabel('Confirm password', { exact: false }).fill('other-password');
        await f.page.getByRole('button', { name: 'Create account' }).click();
        await expect(f.page.getByRole('alert').first()).toContainText(
            'The two passwords do not match. Type the same password in both boxes.',
        );
        assert.equal(f.requests.length, 0);
    } finally {
        await close(f);
    }
});
test('a used username and a too-frequent sign-up show the app sentences, not the server English', async () => {
    const f = await open({
        onSubmit: (count) =>
            count === 1
                ? {
                      status: 400,
                      body: {
                          code: 'registration_account_unavailable',
                          message: 'This username or email is already in use.',
                          data: { status: 400 },
                      },
                  }
                : {
                      status: 429,
                      body: {
                          code: 'rate_limited',
                          message: 'Too many registration attempts. Please wait.',
                          data: { status: 429 },
                      },
                  },
    });
    try {
        await fill(f.page);
        await f.page.getByRole('button', { name: 'Create account' }).click();
        await expect(f.page.getByRole('alert').first()).toContainText(
            'Sign in instead, or use another username or email address.',
        );
        await f.page.getByRole('button', { name: 'Create account' }).click();
        await expect(f.page.getByRole('alert').first()).toContainText(
            'Too many registration attempts. Wait a minute, then try again.',
        );
        assert.equal(f.requests.length, 2);
    } finally {
        await close(f);
    }
});
test('server field errors preserve entries and allow a corrected new attempt', async () => {
    const f = await open({
        onSubmit: (count) =>
            count === 1
                ? {
                      status: 400,
                      body: {
                          code: 'registration_values_invalid',
                          message: 'Check the highlighted fields.',
                          data: {
                              status: 400,
                              errors: { name: 'Choose a different name.' },
                              codes: { name: 'registration_answer_invalid' },
                          },
                      },
                  }
                : { status: 200, body: { success: true } },
    });
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('alert').first()).toBeFocused();
    await expect(f.page.getByRole('alert').first()).toContainText(
        'Enter a valid value for this field.',
    );
    await expect(f.page.getByText('Choose a different name.')).toHaveCount(0);
    await expect(f.page.getByLabel('Full name', { exact: false })).toHaveValue('Fixture Member');
    await expect(f.page.getByLabel('Full name', { exact: false })).toBeEnabled();
    await f.page.getByLabel('Full name', { exact: false }).fill('Corrected Member');
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.equal(f.requests.length, 2);
    assert.notEqual(f.requests[0].key, f.requests[1].key);
    await close(f);
});
test('uncertain result retries the exact body and key, with entries locked', async () => {
    const f = await open({
        onSubmit: (count) =>
            count === 1
                ? {
                      status: 503,
                      body: {
                          code: 'registration_unavailable',
                          message: 'Please try again.',
                          data: { status: 503 },
                      },
                  }
                : { status: 200, body: { success: true } },
    });
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('button', { name: 'Retry registration' })).toBeVisible();
    await expect(f.page.getByLabel('Full name', { exact: false })).toBeDisabled();
    await f.page.getByRole('button', { name: 'Retry registration' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.deepEqual(f.requests[1], f.requests[0]);
    await close(f);
});
test('an anti-spam tool puts its field in the form, and gets a new token after a refusal', async () => {
    const f = await open({
        // What a tool's own script does: it renders into the place, and renews a token that is used up.
        init: () => {
            let tokens = 0;
            document.addEventListener('iarf:registration-challenge', ({ detail }) => {
                tokens += 1;
                detail.element.innerHTML = `<p>Tool ${detail.reason}</p><input type="hidden" name="tool-response" value="token-${tokens}"><input type="hidden" name="tool-empty" value="">`;
            });
        },
        onSubmit: (count) =>
            count === 1
                ? {
                      status: 400,
                      body: {
                          code: 'registration_refused',
                          message: 'Please confirm that you are a person.',
                          data: { status: 400 },
                      },
                  }
                : { status: 200, body: { success: true } },
    });
    await expect(f.page.getByText('Tool ready')).toBeVisible();
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('alert').first()).toContainText(
        'Please confirm that you are a person.',
    );
    await expect(f.page.getByText('Tool again')).toBeVisible();
    await expect(f.page.getByLabel('Full name', { exact: false })).toHaveValue('Fixture Member');
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.deepEqual(
        f.requests.map(({ body }) => body.challenge),
        [{ 'tool-response': 'token-1' }, { 'tool-response': 'token-2' }],
    );
    assert.notEqual(f.requests[0].key, f.requests[1].key);
    await close(f);
});
test('without a tool the form shows no empty place and sends no field for one', async () => {
    const f = await open();
    const place = f.page.locator('[data-iarf-registration-challenge]');
    await expect(place).toBeAttached();
    assert.equal(await place.evaluate((element) => element.childElementCount), 0);
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.equal(Object.hasOwn(f.requests[0].body, 'challenge'), false);
    await close(f);
});
test('double clicks while submitting make one request', async () => {
    const f = await open({ holdSubmit: true });
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).dblclick({ force: true });
    await expect(f.page.getByRole('button', { name: 'Creating your account…' })).toBeDisabled();
    await expect.poll(() => f.requests.length).toBe(1);
    f.release();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    await close(f);
});
test('changed schema reload preserves matching fields and clears changed identities', async () => {
    const next = schema();
    next.revision = 'c'.repeat(64);
    next.sections[1].items[0].key = 'custom.different-name';
    const f = await open({
        onRead: (count) => ({ status: 200, body: count === 1 ? schema() : next }),
        onSubmit: () => ({
            status: 409,
            body: {
                code: 'registration_attempt_conflict',
                message: 'The form changed.',
                data: { status: 409 },
            },
        }),
    });
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await f.page.getByRole('button', { name: 'Reload registration form' }).click();
    await expect(f.page.getByLabel('Full name', { exact: false })).toBeEnabled();
    await expect(f.page.getByLabel('Full name', { exact: false })).toHaveValue('');
    await expect(f.page.getByLabel('Username', { exact: false })).toHaveValue('fixture-member');
    assert.equal(f.requests.length, 1);
    await close(f);
});
test('incomplete registration stops automatic resubmission', async () => {
    const f = await open({
        onSubmit: () => ({
            status: 409,
            body: {
                code: 'registration_incomplete',
                message: 'Registration did not finish. Your account is not ready to use.',
                data: { status: 409 },
            },
        }),
    });
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('alert').first()).toContainText(
        'Registration did not finish, so your account is not ready to use. Contact the site administrator before trying again.',
    );
    await expect(f.page.getByRole('button', { name: 'Retry registration' })).toHaveCount(0);
    await expect(f.page.getByLabel('Full name', { exact: false })).toBeDisabled();
    assert.equal(f.requests.length, 1);
    await close(f);
});

test('country search rejects invented text and linked errors focus the picker', async () => {
    const f = await open();
    await fill(f.page);
    const country = f.page.getByRole('combobox', { name: /Country/ });
    await country.fill('Atlantis');
    await expect(f.page.getByText('No matching options. Choose a listed value.')).toBeVisible();
    await country.press('Escape');
    await expect(country).toHaveValue('Japan');
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.equal(f.requests[0].body.answers.country, 'Japan');
    await close(f);

    const empty = await open();
    await empty.page.getByRole('combobox', { name: /Country/ }).fill('Atlantis');
    await empty.page.getByRole('button', { name: 'Create account' }).click();
    assert.equal(empty.requests.length, 0);
    await empty.page.getByRole('link', { name: 'Country: This field is required.' }).click();
    await expect(empty.page.getByRole('combobox', { name: /Country/ })).toBeFocused();
    await close(empty);
});

test('country keyboard selection stores the stable value, and passwords can be revealed', async () => {
    const current = schema();
    current.sections[1].items.find((item) => item.id === 'country').choices[0].label = 'Nippon';
    const f = await open({ schema: current });
    await f.page.getByRole('combobox', { name: /Country/ }).fill('Nippon');
    await f.page.getByRole('combobox', { name: /Country/ }).press('Enter');
    await expect(f.page.getByRole('combobox', { name: /Country/ })).toHaveValue('Nippon');
    await f.page.getByRole('button', { name: 'Show password', exact: true }).first().click();
    await expect(f.page.getByLabel('Password', { exact: false }).first()).toHaveAttribute(
        'type',
        'text',
    );
    await f.page.getByRole('button', { name: 'Hide password', exact: true }).click();
    await expect(f.page.getByLabel('Password', { exact: false }).first()).toHaveAttribute(
        'type',
        'password',
    );
    assert.equal(await f.page.locator('main main').count(), 0);
    await close(f);
});

test('exclusive tiles clear conflicts, preserve compatible choices and announce the change', async () => {
    const current = schema();
    current.schema_version = 2;
    current.sections[1].items.push(
        field('modes', 'Membership modes', 'control', 'multi_choice', {
            widget: 'tiles',
            choices: ['Organisation', 'Chapter', 'Individual', 'Guest'].map((value) => ({
                value,
                label: value,
            })),
            selection: {
                min: 1,
                max: 2,
                exclusive_groups: [
                    ['Individual', 'Organisation'],
                    ['Individual', 'Chapter'],
                    ['Guest', 'Organisation'],
                    ['Guest', 'Chapter'],
                    ['Guest', 'Individual'],
                ],
                exclude_when: [],
            },
        }),
    );
    const f = await open({ schema: current });
    await fill(f.page);
    await f.page.getByRole('checkbox', { name: 'Organisation', exact: true }).check();
    await f.page.getByRole('checkbox', { name: 'Chapter', exact: true }).check();
    await expect(f.page.getByRole('checkbox', { name: 'Organisation', exact: true })).toBeChecked();
    await f.page.getByRole('checkbox', { name: 'Individual', exact: true }).check();
    await expect(
        f.page.getByRole('checkbox', { name: 'Organisation', exact: true }),
    ).not.toBeChecked();
    await expect(f.page.getByRole('checkbox', { name: 'Chapter', exact: true })).not.toBeChecked();
    const cleared = "Organisation and Chapter were unticked: they can't be chosen with Individual.";
    await expect(f.page.getByRole('status')).toHaveText(cleared);
    await expect(f.page.locator('[data-field-id="modes"]')).toContainText(cleared);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.deepEqual(f.requests[0].body.answers.modes, ['Individual']);
    await close(f);
});

for (const width of [1280, 390]) {
    test('grouped answers with descriptions and links at width ' + width, async () => {
        const current = schema();
        current.schema_version = 2;
        current.sections[1].items.push(
            field('membership', 'Your connection to IARF', 'control', 'multi_choice', {
                required: true,
                help: 'You can choose a member organisation and a chapter together.',
                choices: [
                    ['org', 'Member organisation'],
                    ['chapter', 'IARF chapter'],
                    ['individual', 'Individual member'],
                    ['values', "I share IARF's values"],
                    ['invited', "I've been invited"],
                ].map(([value, label]) => ({ value, label })),
                selection: {
                    min: 1,
                    max: null,
                    exclusive_groups: [
                        ['org', 'individual', 'values', 'invited'],
                        ['chapter', 'individual', 'values', 'invited'],
                    ],
                    exclude_when: [],
                },
                presentation: {
                    width: 'full',
                    choice_groups: [
                        {
                            title: "I'm an IARF member",
                            description:
                                'This includes everyone who belongs to an IARF member organisation or chapter.',
                            values: ['org', 'chapter', 'individual'],
                        },
                        {
                            title: "I'm not an IARF member",
                            description: '',
                            values: ['values', 'invited'],
                        },
                    ],
                    choice_descriptions: [
                        {
                            value: 'values',
                            description:
                                'Free and liberal religion, religious freedom and human rights. [Our vision and identity](/our-vision-and-identity/)',
                        },
                        {
                            value: 'invited',
                            description:
                                'For example as a speaker, a partner or a guest at an IARF event.',
                        },
                    ],
                },
            }),
        );
        const f = await open({ schema: current, width });
        const question = f.page.getByRole('group', { name: /Your connection to IARF/ });
        const members = question.getByRole('group', { name: "I'm an IARF member" });
        const others = question.getByRole('group', { name: "I'm not an IARF member" });
        await expect(members.getByRole('checkbox')).toHaveCount(3);
        await expect(others.getByRole('checkbox')).toHaveCount(2);
        await expect(members).toHaveAccessibleDescription(
            'This includes everyone who belongs to an IARF member organisation or chapter.',
        );
        // The description is not part of the answer's name, but describes it.
        const values = others.getByRole('checkbox', { name: "I share IARF's values", exact: true });
        await expect(values).toHaveAccessibleDescription(/Free and liberal religion/);
        const link = others.getByRole('link', { name: /Our vision and identity/ });
        await expect(link).toHaveAttribute('href', origin + '/our-vision-and-identity/');
        await expect(link).toHaveAttribute('target', '_blank');
        await expect(link).toHaveAttribute('rel', 'noopener noreferrer');
        // Help comes before the answers, inside the question.
        const order = await question.evaluate((node) => {
            const text = node.textContent;
            return [text.indexOf('You can choose'), text.indexOf('Member organisation')];
        });
        assert.ok(order[0] >= 0 && order[0] < order[1]);
        if (process.env.IARF_MANAGER_CSS) {
            // With the real stylesheet the label's overlay covers the whole tile, so a click on
            // the description lands on the label, while links in descriptions stay on top.
            await others.getByText(/For example as a speaker/).click({ force: true });
            const linkOnTop = await link.evaluate((node) => {
                const box = node.getBoundingClientRect();
                return node.contains(
                    document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2),
                );
            });
            assert.equal(linkOnTop, true);
        } else {
            await others.getByText("I've been invited", { exact: true }).click();
        }
        await expect(others.getByRole('checkbox', { name: "I've been invited" })).toBeChecked();
        await members.getByRole('checkbox', { name: 'Member organisation' }).check();
        await expect(others.getByRole('checkbox', { name: "I've been invited" })).not.toBeChecked();
        await expect(f.page.locator('[data-field-id="membership"]')).toContainText(
            "I've been invited was unticked: it can't be chosen with Member organisation.",
        );
        assert.equal(
            await f.page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
            false,
        );
        assert.deepEqual(f.errors, []);
        await close(f);
    });
}

test("a website question accepts a bare address and shows the answer's own sentence beside it", async () => {
    const websiteSchema = schema();
    websiteSchema.sections[1].items.push(
        field('website', 'Website', 'profile', 'url', { key: 'custom.website' }),
    );
    const f = await open({ schema: websiteSchema });
    await fill(f.page);
    const website = f.page.getByLabel('Website', { exact: false });
    assert.equal(await website.getAttribute('type'), 'text');
    assert.equal(await website.getAttribute('inputmode'), 'url');
    await website.fill('example.org');
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    assert.equal(f.requests[0].body.answers.website, 'example.org');
    await close(f);
    const refused = await open({
        schema: websiteSchema,
        onSubmit: () => ({
            status: 400,
            body: {
                code: 'registration_values_invalid',
                message: 'Check the highlighted fields.',
                data: {
                    status: 400,
                    errors: { website: 'Enter an http or https address.' },
                    codes: { website: 'registration_answer_invalid' },
                },
            },
        }),
    });
    await fill(refused.page);
    await refused.page.getByLabel('Website', { exact: false }).fill('ftp://example.org');
    await refused.page.getByRole('button', { name: 'Create account' }).click();
    await expect(
        refused.page.getByText('Website: Enter a valid value for this field.', { exact: true }),
    ).toBeVisible();
    await expect(
        refused.page.getByText('Enter an http or https address.', { exact: true }),
    ).toHaveCount(0);
    assert.equal(refused.requests.length, 1);
    await close(refused);
});

test('saved account reports a delayed confirmation without asking for duplicate registration', async () => {
    const f = await open({
        onSubmit: () => ({
            status: 200,
            body: { success: true, approval_mode: 'manual', email_sent: false },
        }),
    });
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toBeVisible();
    await expect(f.page.getByRole('alert')).toContainText(
        'Your account was saved, but the confirmation email could not be sent yet.',
    );
    await expect(f.page.getByRole('textbox')).toHaveCount(0);
    assert.equal(f.requests.length, 1);
    await close(f);
});

test('native prerequisite error stays visible and never shows account success', async () => {
    const f = await open({
        onSubmit: () => ({
            status: 503,
            body: {
                code: 'registration_native_unavailable',
                message: 'Registration is unavailable. Please try again.',
                data: { status: 503 },
            },
        }),
    });
    await fill(f.page);
    await f.page.getByRole('button', { name: 'Create account' }).click();
    await expect(f.page.getByRole('alert')).toContainText('Registration could not be completed');
    await expect(f.page.getByRole('alert')).toContainText(
        'Registration is unavailable right now. Please try again in a moment.',
    );
    await expect(
        f.page.getByText('Registration is unavailable. Please try again.', { exact: true }),
    ).toHaveCount(0);
    await expect(f.page.getByRole('alert')).toBeFocused();
    await expect(f.page.getByRole('heading', { name: 'Thank you for registering' })).toHaveCount(0);
    await expect(f.page.getByLabel('Full name', { exact: false })).toHaveValue('Fixture Member');
    assert.equal(f.requests.length, 1);
    await close(f);
});
