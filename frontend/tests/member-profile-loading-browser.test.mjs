import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { readFile, writeFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import path from 'node:path';
import { chromium } from 'playwright';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';

// Actual release entry/router/CSS. API and service-worker boundaries stay local.
const root = path.resolve(import.meta.dirname, '..');
const dist = process.env.IARF_BUILD_DIR || path.join(root, 'dist');
const prefix = '/wp-content/plugins/iarf-network/frontend/dist/';
const editorKey = 'src/features/directory/components/member-tabs/MemberEditProfile.tsx';
let browser, server, origin, manifest, styles, manifestHash, state;
const traces = [];
const member = {
    id: 7,
    name: 'Fixture member',
    slug: 'fixture',
    avatar:
        'data:image/svg+xml,' +
        encodeURIComponent(
            '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><rect fill="#bed9ee" width="100" height="100"/></svg>',
        ),
    profile_catalogue_available: true,
    profile_semantics_managed: true,
    profile_catalogue: { catalogue_revision: 'a'.repeat(64), native_signature: 'b'.repeat(64) },
};
const field = (id, key, name, type, kind, value, extra = {}) => ({
    id,
    field_key: `profile.${key}`,
    name,
    type,
    value_kind: kind,
    value,
    raw_value: value,
    is_required: false,
    editable: true,
    archived: false,
    applicable: true,
    validation: { format: 'native' },
    retired_choices: [],
    options: [],
    ...extra,
});
const ownFields = () => [field(10, 'bio', 'Bio', 'textbox', 'text', state.bio)];
const adminFields = () => {
    const saved = state.savedFields ?? {};
    return [
        field(10, 'bio', 'Bio', 'textarea', 'textarea', 'A saved biography\nSecond line'),
        field(11, 'name', 'Display name', 'textbox', 'text', 'Saved member name'),
        field(12, 'country', 'Country', 'selectbox', 'single_choice', 'Japan', {
            options: [
                { id: 101, name: 'Germany' },
                { id: 102, name: 'Japan' },
            ],
        }),
        field(13, 'interests', 'Interests', 'multiselectbox', 'multi_choice', ['Community'], {
            options: [
                { id: 103, name: 'Community' },
                { id: 104, name: 'Travel' },
            ],
        }),
        field(17, 'count', 'Count', 'number', 'number', 0),
        field(18, 'date', 'Date', 'datebox', 'date', '2024-02-29 00:00:00'),
        field(
            20,
            'notes',
            'Notes',
            'textarea',
            'textarea',
            saved['profile.notes'] ?? 'Saved notes',
        ),
        field(22, 'chapter', 'Former chapter', 'selectbox', 'single_choice', 'Legacy chapter', {
            options: [{ id: 110, name: 'Current chapter' }],
        }),
    ];
};
const json = (res, value, status = 200) => {
    res.writeHead(status, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(value));
};
before(async () => {
    const bytes = await readFile(path.join(dist, '.vite/manifest.json'));
    manifestHash = createHash('sha256').update(bytes).digest('hex');
    manifest = JSON.parse(bytes);
    assert.ok(manifest[editorKey], 'The profile editor must be an independent release chunk');
    assert.ok(
        !collectStaticAssets(manifest, 'index.html').javascript.includes(manifest[editorKey].file),
    );
    styles = collectStaticAssets(manifest, 'index.html').css;
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname.startsWith(prefix)) {
                const name = path.basename(url.pathname);
                if (name === path.basename(manifest[editorKey].file) && state.holdEditor)
                    await new Promise((resolve) => (state.releaseEditor = resolve));
                state.assets.push(url.pathname);
                res.setHeader(
                    'Content-Type',
                    name.endsWith('.css')
                        ? 'text/css'
                        : name.endsWith('.js')
                          ? 'text/javascript'
                          : 'application/octet-stream',
                );
                return res.end(await readFile(path.join(dist, url.pathname.slice(prefix.length))));
            }
            if (url.pathname.startsWith('/wp-json/')) {
                let raw = '';
                for await (const chunk of req) raw += chunk;
                const body = raw ? JSON.parse(raw) : undefined;
                state.calls.push({ method: req.method, path: url.pathname, body });
                if (req.method === 'GET') {
                    if (url.pathname === '/wp-json/iarf/v1/members/me/notifications')
                        return json(res, state.preferences);
                    if (url.pathname === '/wp-json/iarf/v1/push/devices')
                        return json(res, { devices: [], limit: 8 });
                    if (url.pathname === '/wp-json/iarf/v1/members/me/calendar/preferences')
                        return json(res, {
                            schema_version: 1,
                            revision: 3,
                            timezone: '',
                            conflict_warnings: true,
                            reminder_defaults: { lead_minutes: 60, channels: ['email'] },
                            default_view_id: '',
                            views: [],
                            updated_at: '',
                        });
                    if (
                        url.pathname === '/wp-json/buddypress/v1/groups' ||
                        url.pathname === '/wp-json/buddypress/v1/notifications' ||
                        url.pathname === '/wp-json/iarf-lms/v1/courses'
                    )
                        return json(res, []);
                    if (url.pathname === '/wp-json/iarf/v1/members/fixture')
                        return json(res, {
                            ...member,
                            xprofile_groups: [
                                {
                                    id: 1,
                                    name: 'Profile',
                                    fields: state.adminPrefill ? adminFields() : ownFields(),
                                },
                            ],
                        });
                    if (url.pathname.endsWith('/capabilities')) return json(res, { actions: {} });
                    if (url.pathname.endsWith('/unread-count')) return json(res, { count: 0 });
                    if (url.pathname.endsWith('/learning-record') || url.pathname.endsWith('/work'))
                        return json(res, { items: [] });
                    if (url.pathname === '/wp-json/iarf-lms/v1/settings')
                        return json(res, {
                            localization_editor_enabled: false,
                            partner_learning_enabled: false,
                        });
                    if (
                        url.pathname.endsWith('/sidebar/groups') ||
                        url.pathname.endsWith('/content-languages') ||
                        url.pathname.endsWith('/languages') ||
                        url.pathname.endsWith('/group-invites') ||
                        url.pathname.endsWith('/friend-requests') ||
                        url.pathname.endsWith('/topic-invitations')
                    )
                        return json(res, []);
                }
                if (
                    req.method === 'POST' &&
                    url.pathname === '/wp-json/iarf/v1/members/me/notifications'
                ) {
                    await new Promise((resolve) => {
                        state.releasePreference = resolve;
                        state.preferenceReceived?.();
                    });
                    state.preferences = { ...state.preferences, ...body };
                    return json(res, { preferences: state.preferences });
                }
                if (req.method === 'POST' && url.pathname.endsWith('/analytics/visit'))
                    return json(res, { success: true });
                if (
                    req.method === 'POST' &&
                    url.pathname === '/wp-json/iarf/v1/members/7/profile'
                ) {
                    if (state.adminPrefill)
                        state.savedFields = { ...state.savedFields, ...body.fields };
                    else state.bio = body.fields['profile.bio'];
                    return json(res, {
                        success: true,
                        updated: Object.keys(body.fields),
                        persisted: Object.keys(body.fields),
                        errors: [],
                    });
                }
                state.unexpected.push(`${req.method} ${url.pathname}`);
                return json(res, { message: 'Unspecified fixture request' }, 501);
            }
            const settings = {
                root: '/wp-json/',
                rest_url: '/wp-json/',
                base_path: '/',
                app_root: '/network',
                user_id: state.adminPrefill ? 9 : 7,
                user_slug: state.adminPrefill ? 'fixture-admin' : 'fixture',
                user_name: state.adminPrefill ? 'Fixture administrator' : 'Fixture member',
                approval_status: 'approved',
                is_site_admin: !!state.adminPrefill,
                locale: 'en',
                initial_groups: [],
                capabilities: { actions: {} },
            };
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="${prefix}${file}">`).join('')}</head><body class="iarf-app-page has-app-sidebar"><main class="content-area"><div id="iarf-network-app-root"></div></main><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};</script><script type="module" src="${prefix}${manifest['index.html'].file}"></script></body></html>`,
            );
        } catch (error) {
            state.unexpected.push(String(error));
            res.writeHead(500).end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    state?.releaseEditor?.();
    state?.releasePreference?.();
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (process.env.IARF_MEMBER_LOADING_RECEIPT)
        await writeFile(
            process.env.IARF_MEMBER_LOADING_RECEIPT,
            JSON.stringify({ manifestHash, dist, traces }, null, 2) + '\n',
        );
});
for (const width of [1280, 390])
    test(`release member ${width}: defer editor, cancel loading and save the changed field`, async () => {
        state = { calls: [], assets: [], unexpected: [], bio: 'Original bio', holdEditor: true };
        const context = await browser.newContext({
            viewport: { width, height: 900 },
            serviceWorkers: 'block',
        });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const errors = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        await context.route('**/*', (route) =>
            route.request().url().startsWith(origin) ? route.continue() : route.abort(),
        );
        try {
            await page.goto(`${origin}/network/members/fixture`);
            await page.getByRole('button', { name: 'Edit Profile', exact: true }).waitFor();
            assert.ok(!state.assets.includes(prefix + manifest[editorKey].file));
            await page.getByRole('button', { name: 'Edit Profile', exact: true }).click();
            await page.getByRole('status').filter({ hasText: 'Loading profile editor' }).waitFor();
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await page.waitForURL((url) => !url.searchParams.has('edit'));
            state.holdEditor = false;
            state.releaseEditor?.();
            assert.equal(state.calls.filter((call) => call.path.endsWith('/profile')).length, 0);
            await page.getByRole('button', { name: 'Edit Profile', exact: true }).click();
            const input = page.getByRole('textbox', { name: 'Bio' });
            await input.waitFor();
            await input.fill('Saved from release entry');
            if (process.env.IARF_EDITOR_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_EDITOR_SCREENSHOTS,
                        `release-profile-${width}.png`,
                    ),
                    fullPage: true,
                    animations: 'disabled',
                });
            await page.getByRole('button', { name: 'Save Changes', exact: true }).click();
            await page.waitForURL((url) => !url.searchParams.has('edit'));
            await page.getByText('Saved from release entry', { exact: true }).waitFor();
            assert.deepEqual(
                state.calls
                    .filter((call) => call.path.endsWith('/profile'))
                    .map((call) => [call.method, call.path, call.body.fields]),
                [
                    [
                        'POST',
                        '/wp-json/iarf/v1/members/7/profile',
                        { 'profile.bio': 'Saved from release entry' },
                    ],
                ],
            );
            assert.deepEqual(state.unexpected, []);
            assert.deepEqual(errors, []);
            traces.push({
                width,
                status: 'passed',
                editorFile: manifest[editorKey].file,
                calls: state.calls,
                assets: state.assets,
            });
        } finally {
            state.releaseEditor?.();
            await context.close();
        }
    });

for (const width of [1280, 390])
    test(`release admin editor ${width}: another member's saved values are prefilled`, async () => {
        state = { calls: [], assets: [], unexpected: [], holdEditor: false, adminPrefill: true };
        const context = await browser.newContext({
            viewport: { width, height: 900 },
            serviceWorkers: 'block',
            timezoneId: 'America/Los_Angeles',
        });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const errors = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        await context.route('**/*', (route) =>
            route.request().url().startsWith(origin) ? route.continue() : route.abort(),
        );
        try {
            await page.goto(`${origin}/network/members/fixture?edit=1`);
            await page
                .getByText(
                    "You are updating Fixture member's profile information as an administrator.",
                )
                .waitFor();
            for (const [role, name, value] of [
                ['textbox', 'Bio', 'A saved biography\nSecond line'],
                ['textbox', 'Display name', 'Saved member name'],
                ['combobox', 'Country', 'Japan'],
                ['spinbutton', 'Count', '0'],
                ['textbox', 'Notes', 'Saved notes'],
                ['combobox', 'Former chapter', 'Legacy chapter'],
            ]) {
                const input = page.getByRole(role, { name });
                await input.waitFor();
                assert.equal(await input.inputValue(), value, `Saved field ${name}`);
            }
            assert.equal(await page.getByLabel('Date', { exact: true }).inputValue(), '2024-02-29');
            for (const [name, checked] of [
                ['Community', true],
                ['Travel', false],
            ])
                assert.equal(
                    await page.getByRole('checkbox', { name, exact: true }).isChecked(),
                    checked,
                    name,
                );
            assert.equal(
                await page
                    .getByRole('option', { name: 'Legacy chapter (saved value)', exact: true })
                    .isDisabled(),
                true,
            );
            assert.equal(
                await page.evaluate(
                    () => document.documentElement.scrollWidth > window.innerWidth + 1,
                ),
                false,
            );
            if (process.env.IARF_EDITOR_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_EDITOR_SCREENSHOTS,
                        `release-admin-prefill-${width}.png`,
                    ),
                    fullPage: true,
                    animations: 'disabled',
                });
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await page.waitForURL((url) => !url.searchParams.has('edit'));
            assert.equal(
                state.calls.filter(
                    (call) => call.method !== 'GET' && call.path.endsWith('/profile'),
                ).length,
                0,
            );
            await page.getByRole('button', { name: 'Edit Profile', exact: true }).click();
            const save = page.getByRole('button', { name: 'Save Changes', exact: true });
            await save.waitFor();
            assert.equal(await save.isDisabled(), true);
            await page.getByRole('textbox', { name: 'Notes' }).fill('A changed note');
            await save.click();
            await page.waitForURL((url) => !url.searchParams.has('edit'));
            assert.deepEqual(
                state.calls
                    .filter((call) => call.method === 'POST' && call.path.endsWith('/profile'))
                    .map((call) => [call.path, call.body.fields]),
                [['/wp-json/iarf/v1/members/7/profile', { 'profile.notes': 'A changed note' }]],
            );
            assert.deepEqual(state.savedFields, { 'profile.notes': 'A changed note' });
            assert.deepEqual(state.unexpected, []);
            assert.deepEqual(errors, []);
            traces.push({
                surface: 'admin-prefill',
                width,
                status: 'passed',
                profileWritesAfterCancel: 0,
                profileWritesAfterOneFieldChange: 1,
                calls: state.calls,
            });
        } finally {
            await context.close();
        }
    });

for (const width of [1280, 390])
    test(`release photo editor ${width}: cropper waits for a photo and can be cancelled while loading`, async () => {
        state = { calls: [], assets: [], unexpected: [], holdEditor: false, bio: 'Original bio' };
        const cropper = Object.entries(manifest).find(([key]) =>
            key.endsWith('react-easy-crop/index.module.mjs'),
        )?.[1];
        assert.ok(cropper, 'The photo cropper must be a separate release chunk');
        const context = await browser.newContext({
            viewport: { width, height: 900 },
            serviceWorkers: 'block',
        });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        let releaseCropper;
        let cropperRequested = false;
        await context.route('**/*', async (route) => {
            if (!route.request().url().startsWith(origin)) return route.abort();
            if (route.request().url().endsWith(cropper.file)) {
                cropperRequested = true;
                await new Promise((resolve) => (releaseCropper = resolve));
            }
            await route.continue();
        });
        try {
            await page.goto(`${origin}/network/members/fixture`);
            await page.getByRole('button', { name: 'Edit Profile', exact: true }).click();
            await page.getByRole('textbox', { name: 'Bio' }).waitFor();
            assert.equal(cropperRequested, false);
            await page.locator('input[type="file"]').setInputFiles({
                name: 'fixture.png',
                mimeType: 'image/png',
                buffer: Buffer.from(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==',
                    'base64',
                ),
            });
            await page.getByRole('status').filter({ hasText: 'Loading photo cropper' }).waitFor();
            // The notice is drawn as the request leaves; on a busy computer it is seen a moment earlier.
            for (let wait = 0; wait < 100 && !cropperRequested; wait += 1)
                await page.waitForTimeout(50);
            assert.equal(cropperRequested, true);
            assert.equal(
                await page.getByRole('button', { name: 'Save Photo', exact: true }).isDisabled(),
                true,
            );
            await page.getByRole('button', { name: 'Close photo cropper', exact: true }).click();
            await page
                .getByRole('heading', { name: 'Crop Profile Picture', exact: true })
                .waitFor({ state: 'hidden' });
            releaseCropper();
            assert.equal(
                state.calls.filter(
                    (call) => call.method !== 'GET' && /\/(profile|avatar)$/.test(call.path),
                ).length,
                0,
            );
            assert.equal(
                await page.getByRole('textbox', { name: 'Bio' }).inputValue(),
                'Original bio',
            );
        } finally {
            releaseCropper?.();
            await context.close();
        }
    });

for (const width of [1280, 390])
    test(`release preferences ${width}: pending controls and canonical partial-save refresh`, async () => {
        state = {
            calls: [],
            assets: [],
            unexpected: [],
            holdEditor: false,
            preferences: {
                network_digest_frequency: 'never',
                email_frequency: 'daily',
                push_enabled: true,
                in_app_enabled: true,
                messages: { email_frequency: 'daily', push_enabled: true },
                groups: {},
                courses: {},
                comment_view_mode: 'flat',
            },
        };
        const context = await browser.newContext({
            viewport: { width, height: 900 },
            serviceWorkers: 'block',
        });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const errors = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        await context.route('**/*', (route) =>
            route.request().url().startsWith(origin) ? route.continue() : route.abort(),
        );
        try {
            // Links in emails already sent keep working: they open the Notifications tab.
            await page.goto(
                `${origin}/network/members/fixture/notifications?view=settings&from=email#topics`,
            );
            await page.waitForURL(
                (url) =>
                    url.pathname === '/network/members/fixture/settings/notifications' &&
                    !url.searchParams.has('view') &&
                    url.searchParams.get('from') === 'email' &&
                    url.hash === '#topics',
            );
            await page.getByRole('heading', { name: 'What you hear about', exact: true }).waitFor();
            await page
                .getByRole('heading', { name: 'Devices for push alerts', exact: true })
                .waitFor();
            const preferencesTab = page.getByRole('button', { name: 'Preferences', exact: true });
            if (!(await preferencesTab.isVisible()))
                await page
                    .locator('.iarf-settings-tabs')
                    .getByRole('button', { name: /^More sections/ })
                    .click();
            await preferencesTab.click();
            await page.waitForURL(
                (url) => url.pathname === '/network/members/fixture/settings/preferences',
            );
            const threaded = page.getByRole('button', { name: 'Threaded', exact: true });
            await threaded.waitFor();
            if (process.env.IARF_EDITOR_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_EDITOR_SCREENSHOTS,
                        `release-preferences-${width}.png`,
                    ),
                    fullPage: true,
                    animations: 'disabled',
                });
            const received = new Promise((resolve) => {
                state.preferenceReceived = resolve;
            });
            await threaded.click();
            await received;
            await page.waitForFunction(
                () =>
                    [...document.querySelectorAll('button')]
                        .find((b) => b.textContent.trim() === 'Threaded')
                        ?.closest('fieldset')
                        ?.getAttribute('aria-busy') === 'true',
            );
            // Busy, and not switched off: the keyboard focus stays on the button just pressed.
            assert.equal(await threaded.isEnabled(), true);
            const endpoint = '/wp-json/iarf/v1/members/me/notifications';
            await page.waitForFunction(
                () =>
                    [...document.querySelectorAll('button')]
                        .find((b) => b.textContent.trim() === 'Threaded')
                        ?.closest('fieldset')
                        ?.getAttribute('aria-busy') === 'true',
            );
            assert.deepEqual(
                state.calls.filter((call) => call.method === 'POST' && call.path === endpoint),
                [{ method: 'POST', path: endpoint, body: { comment_view_mode: 'threaded' } }],
            );
            state.releasePreference();
            await page.waitForFunction(
                () =>
                    [...document.querySelectorAll('button')]
                        .find((b) => b.textContent.trim() === 'Threaded')
                        ?.closest('fieldset')
                        ?.getAttribute('aria-busy') !== 'true' &&
                    [...document.querySelectorAll('button')].some(
                        (b) =>
                            b.textContent.trim() === 'Threaded' &&
                            b.getAttribute('aria-pressed') === 'true',
                    ),
            );
            assert.equal(
                state.calls.filter((call) => call.method === 'GET' && call.path === endpoint)
                    .length,
                2,
            );
            assert.equal(state.preferences.push_enabled, true);
            assert.deepEqual(state.unexpected, []);
            assert.deepEqual(errors, []);
            traces.push({
                surface: 'preferences',
                width,
                status: 'passed',
                calls: state.calls,
                assets: state.assets,
            });
        } catch (error) {
            if (process.env.IARF_MEMBER_LOADING_RECEIPT)
                await writeFile(
                    process.env.IARF_MEMBER_LOADING_RECEIPT + `.failure-${width}.json`,
                    JSON.stringify(
                        {
                            error: String(error),
                            calls: state.calls,
                            preferences: state.preferences,
                            unexpected: state.unexpected,
                            errors,
                            controls: await page.evaluate(() =>
                                [...document.querySelectorAll('fieldset,button')].map((e) => ({
                                    tag: e.tagName,
                                    text: e.textContent.trim(),
                                    disabled: e.disabled,
                                    pressed: e.getAttribute('aria-pressed'),
                                })),
                            ),
                        },
                        null,
                        2,
                    ),
                );
            throw error;
        } finally {
            state.releasePreference?.();
            await context.close();
        }
    });
