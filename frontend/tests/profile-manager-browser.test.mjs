import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';
import { build } from 'esbuild';
import { chromium, expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const digest = (value) => createHash('sha256').update(JSON.stringify(value)).digest('hex');
const clone = (value) => structuredClone(value);
const entry = `import React from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{BrowserRouter}from'react-router';
import AdminProfiles from './src/features/directory/pages/AdminProfiles';
import{installUnsavedWorkGuard}from'./src/shared/unsaved/unsavedWork';
installUnsavedWorkGuard();
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><BrowserRouter><AdminProfiles/></BrowserRouter></QueryClientProvider>);`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-profile-manager-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'profile-manager-entry.tsx',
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
                name: 'feedback-boundary',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({
                        loader: 'js',
                        contents: `export const confirmDialog=async options=>{window.fixture.confirmations.push(options);return window.fixture.confirm;};export const toast={error:()=>{},success:()=>{}};`,
                    }));
                },
            },
        ],
    });
    server = createServer(async (request, response) => {
        if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (request.url === '/style.css' && process.env.IARF_MANAGER_CSS) {
            response.setHeader('Content-Type', 'text/css');
            response.end(await readFile(process.env.IARF_MANAGER_CSS));
        } else {
            const admin = !request.url.includes('nonadmin');
            const flag = new URL(request.url, 'http://localhost').searchParams.get('flag');
            const flags = {
                boolean_true: true,
                boolean_false: false,
                numeric_one: 1,
                numeric_zero: 0,
                string_zero: '0',
                empty: '',
                missing: undefined,
            };
            const adminFlag = flag === null ? (admin ? '1' : '') : flags[flag];
            const settings = {
                user_id: admin ? '7' : '8',
                is_site_admin: adminFlag,
                root: '/wp-json/',
                app_root: '/network',
            };
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${process.env.IARF_MANAGER_CSS ? '<link rel="stylesheet" href="/style.css">' : ''}</head><body class="iarf-app-page"><main id="root" class="iarf-network iarf-app iarf-app--network" data-iarf-app="network" data-iarf-product="network" data-iarf-appearance="v1"></main><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};window.fixture={confirm:true,confirmations:[]};</script><script type="module" src="/main.js"></script></body></html>`,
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

const policy = () => ({
    enabled: true,
    archived: false,
    edit_contexts: ['registration', 'profile', 'admin'],
    validation: { format: 'native' },
    retired_choices: [],
});
const field = (key, id, name, overrides = {}) => ({
    field_key: key,
    semantic_role: key === 'country' ? 'country' : null,
    source: { provider: 'buddypress', field_id: id },
    name,
    description: '',
    group: { id: 1, name: 'Registration profile', order: 0 },
    order: id,
    native_type: 'textbox',
    kind: 'text',
    native_required: false,
    supports_required: true,
    supports_options: false,
    choices: [],
    visibility: { default_visibility: 'adminsonly', allow_custom_visibility: 'allowed' },
    member_types: [],
    wp_user_key: null,
    policy: policy(),
    ...overrides,
});
const initialFields = () => ({
    full_name: field('full_name', 1, 'Full name', { native_required: true }),
    country: field('country', 15, 'Country', {
        description: 'Where you live',
        visibility: { default_visibility: 'loggedin', allow_custom_visibility: 'allowed' },
    }),
    pronouns: field('pronouns', 40, 'Pronouns', {
        native_type: 'multiselectbox',
        kind: 'multi_choice',
        supports_options: true,
        member_types: ['null'],
        choices: [
            { id: 41, value: 'they/them', label: 'they/them', order: 1, is_default: false },
            { id: 42, value: 'she/her', label: 'she/her', order: 2, is_default: true },
        ],
    }),
    old_note: field('old_note', 60, 'Old note', {
        native_type: 'textarea',
        kind: 'textarea',
        group: { id: 2, name: 'Personal details', order: 1 },
        policy: { ...policy(), archived: true },
    }),
});
const composition = () => ({
    schema_version: 1,
    form_key: 'main',
    title: 'Join our community',
    description: 'A place to meet.',
    sections: [
        {
            id: 'details',
            title: 'Your details',
            description: '',
            items: [
                ...['username', 'email', 'password', 'confirm_password'].map((account_key) => ({
                    id: `account-${account_key}`,
                    kind: 'account',
                    account_key,
                })),
                { id: 'name', kind: 'profile', field_key: 'full_name', required: true },
            ],
        },
    ],
});

async function open(options = {}) {
    const page = await browser.newPage({
        viewport: { width: options.width ?? 1280, height: 1000 },
        timezoneId: 'America/Los_Angeles',
    });
    page.setDefaultTimeout(8000);
    const requests = [],
        errors = [];
    let counter = 0,
        failUpdate = options.failUpdate ?? false,
        googleRequired = options.googleRequiredField ?? false,
        previewGate = null;
    const state = {
        fields: initialFields(),
        draft: composition(),
        active: null,
        enabled: false,
        configuration_revision: digest('configuration'),
        native_signature: digest('native'),
        history: [],
        directory: {
            schema_version: 1,
            filters: [],
            details: [],
            summary_field: null,
            member_types: [],
            defaults: { sort: 'active', view: 'grid' },
            value_rules: [],
        },
    };
    let failDirectorySave = options.failDirectorySave || false;
    if (options.directory) {
        state.fields.country.choices = ['India', 'Latvia'].map((value, index) => ({
            id: 200 + index,
            value,
            label: value,
            order: index,
            is_default: false,
        }));
        state.fields['custom.region'] = field('custom.region', 90, 'Community area', {
            kind: 'single_choice',
            native_type: 'selectbox',
            supports_options: true,
            visibility: { default_visibility: 'public', allow_custom_visibility: 'allowed' },
            choices: [{ id: 91, value: 'north', label: 'North', order: 0, is_default: false }],
        });
        if (options.unbound) {
            state.fields['buddypress.90'] = {
                ...state.fields['custom.region'],
                field_key: 'buddypress.90',
            };
            delete state.fields['custom.region'];
        }
    }
    if (options.biography)
        state.fields['custom.about'] = field('custom.about', 95, 'About me', {
            kind: 'textarea',
            native_type: 'wp-biography',
            wp_user_key: 'description',
            visibility: { default_visibility: 'public', allow_custom_visibility: 'disabled' },
        });
    const registry = {
        choice_sources: { 'core.languages': ['Dutch', 'Igbo', 'Polish'] },
        controls: {
            experience: { label: 'Years of experience', help: '', kind: 'number', choices: [] },
            membership: {
                label: 'Membership status',
                help: '',
                kind: 'multi_choice',
                choices: [
                    { value: 'org', label: 'Member organisation' },
                    { value: 'chapter', label: 'IARF chapter' },
                    { value: 'individual', label: 'Individual member' },
                ],
            },
        },
        consents: {
            newsletter: { label: 'Receive the newsletter', help: 'Optional email updates.' },
        },
    };
    // Domain acceptance runs separately against Native WordPress. This stub only supplies UI DTOs.
    const compile = (draft) => ({
        ok: true,
        error_code: null,
        errors: {},
        schema: {
            ...clone(draft),
            revision: digest(draft),
            catalogue_revision: digest(state.fields),
            sections: draft.sections.map((section) => ({
                ...section,
                items: section.items.map((item) => {
                    const definition =
                        item.kind === 'profile'
                            ? state.fields[item.field_key]
                            : item.kind === 'control'
                              ? registry.controls[item.control_key]
                              : item.kind === 'consent'
                                ? registry.consents[item.consent_key]
                                : null;
                    const accountLabel = {
                        username: 'Username',
                        email: 'Account email',
                        password: 'Password',
                        confirm_password: 'Confirm password',
                    };
                    return {
                        id: item.id,
                        kind: item.kind,
                        key:
                            item.field_key ??
                            item.control_key ??
                            item.consent_key ??
                            item.account_key,
                        label:
                            item.label ??
                            definition?.name ??
                            definition?.label ??
                            accountLabel[item.account_key],
                        help: item.help ?? definition?.description ?? definition?.help ?? '',
                        value_kind:
                            definition?.kind ??
                            (item.kind === 'consent'
                                ? 'boolean'
                                : item.account_key?.includes('password')
                                  ? 'password'
                                  : 'text'),
                        required:
                            item.kind === 'account' ||
                            definition?.native_required === true ||
                            item.required === true,
                        native_required: definition?.native_required === true,
                        widget: item.widget ?? 'default',
                        when: item.when ?? null,
                        required_when: item.required_when ?? null,
                        choices: definition?.policy
                            ? definition.choices.filter(
                                  (choice) =>
                                      !definition.policy.retired_choices.includes(choice.value),
                              )
                            : (definition?.choices ?? []).map((choice) =>
                                  typeof choice === 'string'
                                      ? { value: choice, label: choice }
                                      : choice,
                              ),
                        constraints: definition?.policy?.validation ?? {},
                        ...(draft.schema_version === 2
                            ? {
                                  selection: item.selection ?? {
                                      min: null,
                                      max: null,
                                      exclusive_groups: [],
                                      exclude_when: [],
                                  },
                                  presentation: item.presentation ?? { width: 'full' },
                              }
                            : {}),
                    };
                }),
            })),
        },
    });
    const emptyCompilation = {
        ok: false,
        schema: null,
        error_code: 'registration_form_missing',
        errors: {},
    };
    const adminState = () => ({
        configuration_revision: state.configuration_revision,
        native_signature: state.native_signature,
        catalogue_revision: digest(state.fields),
        enabled: state.enabled,
        draft: clone(state.draft),
        draft_compilation: compile(state.draft),
        active_revision: state.active ? digest(state.active) : null,
        active_composition: clone(state.active),
        active_compilation: state.active ? compile(state.active) : emptyCompilation,
        history: state.history,
    });
    const management = () => ({
        catalogue: {
            configuration_revision: state.configuration_revision,
            native_signature: state.native_signature,
            catalogue_revision: digest(state.fields),
            fields: clone(state.fields),
        },
        groups: [
            { id: 1, name: 'Registration profile', order: 0 },
            { id: 2, name: 'Personal details', order: 1 },
        ],
        visibility_levels: [
            { id: 'adminsonly', label: 'Admins only' },
            { id: 'loggedin', label: 'Logged-in members' },
            { id: 'public', label: 'Everyone' },
        ],
        semantic_roles: [
            ['country', 'Country'],
            ['languages', 'Languages'],
            ['link.website', 'Website'],
            ['link.linkedin', 'LinkedIn'],
        ].map(([role, label]) => ({
            role,
            label,
            field_key:
                Object.values(state.fields).find((item) => item.semantic_role === role)
                    ?.field_key ?? null,
        })),
        member_types: [{ id: 'member', label: 'Members' }],
        integrations: registry,
    });
    const managedField = (key) => {
        const data = state.fields[key];
        return {
            field_key: key,
            configuration_revision: state.configuration_revision,
            native_signature: state.native_signature,
            policy: clone(data.policy),
            definition: {
                id: data.source.field_id,
                group_id: data.group.id,
                native_type: data.native_type,
                name: data.name,
                description: data.description,
                native_required: data.native_required,
                order: data.order,
                choices: data.choices.map((choice) => ({
                    id: choice.id,
                    value: choice.value,
                    order: choice.order,
                    default: choice.is_default,
                })),
                visibility: data.visibility,
                member_types: data.member_types,
                can_delete: data.source.field_id !== 1,
                supports_required: data.supports_required,
                supports_options: data.supports_options,
                wp_user_key: data.wp_user_key,
                management_revision: digest(data),
            },
        };
    };
    const bump = (native = false, change = null) => {
        change?.(state.draft);
        state.configuration_revision = digest(`config-${++counter}`);
        if (native) state.native_signature = digest(`native-${counter}`);
    };
    const result = (key) => ({
        success: true,
        field_key: key,
        field_id: state.fields[key].source.field_id,
        configuration_revision: state.configuration_revision,
        native_signature: state.native_signature,
        catalogue_revision: digest(state.fields),
        impact: {
            token: digest('impact'),
            requires_confirmation: false,
            active_form_items: [],
            summary: [],
        },
    });
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request(),
            url = new URL(request.url());
        const payload = request.postData() ? request.postDataJSON() : null;
        requests.push({
            path: url.pathname,
            method: request.method(),
            body: clone(payload),
            key: request.headers()['idempotency-key'],
        });
        const send = (body, status = 200) =>
            route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
        const fieldPath = '/wp-json/iarf/v1/admin/profile-fields',
            formPath = '/wp-json/iarf/v1/admin/registration-form';
        if (url.pathname === fieldPath && request.method() === 'GET') return send(management());
        if (url.pathname === formPath && request.method() === 'GET') return send(adminState());
        const directoryState = () => ({
            configuration_revision: state.configuration_revision,
            native_signature: state.native_signature,
            catalogue_revision: digest(state.fields),
            source: 'configured',
            composition: clone(state.directory),
            eligibility: Object.values(state.fields).map((value) => ({
                field_key: value.field_key,
                filter:
                    !value.field_key.startsWith('buddypress.') &&
                    value.choices.length > 0 &&
                    value.kind !== 'multi_choice' &&
                    ['public', 'loggedin'].includes(value.visibility.default_visibility) &&
                    value.member_types.length === 0 &&
                    !value.policy.archived,
                detail:
                    !value.field_key.startsWith('buddypress.') &&
                    ['public', 'loggedin'].includes(value.visibility.default_visibility) &&
                    value.member_types.length === 0 &&
                    !value.policy.archived,
                reason:
                    value.visibility.default_visibility === 'adminsonly'
                        ? 'visibility_restricted'
                        : null,
            })),
        });
        if (url.pathname === '/wp-json/iarf/v1/admin/directory' && request.method() === 'GET')
            return send(directoryState());
        if (url.pathname === '/wp-json/iarf/v1/admin/directory/preview' && state.directoryErrors)
            return send({ compatible: false, errors: state.directoryErrors });
        if (url.pathname === '/wp-json/iarf/v1/admin/directory/preview')
            return send({
                compatible: true,
                errors: {},
                configuration_revision: state.configuration_revision,
                native_signature: state.native_signature,
                impact_token: digest(payload.composition),
                schema: {
                    schema_version: 1,
                    revision: digest(payload.composition),
                    filters: payload.composition.filters.map((value) => ({
                        ...value,
                        label: value.label || state.fields[value.field_key].name,
                        url_alias: null,
                        options: clone(state.fields[value.field_key].choices),
                    })),
                    details: payload.composition.details.map((value) => ({
                        ...value,
                        label: value.label || state.fields[value.field_key].name,
                    })),
                    member_types: clone(payload.composition.member_types),
                    defaults: clone(payload.composition.defaults),
                },
            });
        if (url.pathname === '/wp-json/iarf/v1/admin/directory' && request.method() === 'PUT') {
            if (
                payload.configuration_revision !== state.configuration_revision ||
                payload.native_signature !== state.native_signature
            )
                return send(
                    {
                        code: 'profile_configuration_conflict',
                        message: 'Profile settings changed. Reload settings and try again.',
                    },
                    409,
                );
            if (failDirectorySave) {
                failDirectorySave = false;
                return send({ message: 'Controlled directory save failure' }, 503);
            }
            state.directory = clone(payload.composition);
            bump();
            return send({ ...directoryState(), success: true });
        }
        if (url.pathname.startsWith(`${fieldPath}/`)) {
            const key = url.pathname.slice(fieldPath.length + 1).split('/')[0];
            if (request.method() === 'GET') return send(managedField(key));
            if (googleRequired && url.pathname.endsWith('/preview'))
                return send(
                    {
                        code: 'google_required_field',
                        message:
                            'This field is required by Google sign-in and cannot be archived, disabled or restricted to administrators.',
                    },
                    409,
                );
            if (url.pathname.endsWith('/preview'))
                return send({
                    compatible: true,
                    errors: {},
                    impact: {
                        token: digest('impact'),
                        requires_confirmation: true,
                        summary: ['This changes profile field settings.'],
                        active_form_items: [],
                    },
                });
            if (request.method() === 'PUT') {
                if (failUpdate) {
                    failUpdate = false;
                    return send(
                        {
                            code: 'profile_configuration_unavailable',
                            message: 'The save outcome could not be verified.',
                            data: { status: 503 },
                        },
                        503,
                    );
                }
                const data = state.fields[key];
                if (payload.definition)
                    Object.assign(data, {
                        name: payload.definition.name,
                        description: payload.definition.description,
                        native_required: payload.definition.native_required,
                        order: payload.definition.order,
                        visibility: payload.definition.visibility,
                        member_types: payload.definition.member_types,
                        choices: payload.definition.choices.map((choice) => ({
                            ...choice,
                            label: choice.value,
                            is_default:
                                data.choices.find((old) => old.id === choice.id)?.is_default ??
                                false,
                        })),
                    });
                data.policy = payload.policy;
                if ('semantic_role' in payload) data.semantic_role = payload.semantic_role;
                let savedKey = key;
                if (key.startsWith('buddypress.')) {
                    savedKey = 'custom.bound-region';
                    state.fields[savedKey] = { ...data, field_key: savedKey };
                    delete state.fields[key];
                }
                bump(true);
                return send(result(savedKey));
            }
        }
        if (url.pathname === fieldPath && request.method() === 'POST') {
            const key = 'custom.new-field',
                definition = payload.definition;
            state.fields[key] = field(key, 100, definition.name, {
                semantic_role: payload.semantic_role ?? null,
                description: definition.description,
                native_type: definition.native_type,
                group: management().groups.find((group) => group.id === definition.group_id),
                policy: payload.policy,
                kind: definition.native_type === 'selectbox' ? 'single_choice' : 'text',
                order: definition.order,
                choices: definition.choices.map((choice, index) => ({
                    id: 101 + index,
                    value: choice.value,
                    label: choice.value,
                    order: index + 1,
                    is_default: false,
                })),
            });
            bump(true);
            return send(result(key), 201);
        }
        if (url.pathname === `${formPath}/preview`) {
            await previewGate;
            return send(compile(payload.composition));
        }
        if (url.pathname === `${formPath}/draft`) {
            state.draft = clone(payload.composition);
            bump();
            return send({ success: true, state: adminState() });
        }
        if (url.pathname === `${formPath}/publish`) {
            state.active = clone(state.draft);
            bump();
            return send({ success: true, state: adminState() });
        }
        if (url.pathname === `${formPath}/enabled`) {
            state.enabled = payload.enabled;
            bump();
            return send({ success: true, state: adminState() });
        }
        return send(
            {
                code: 'unexpected_fixture_request',
                message: 'Unexpected fixture request.',
                data: { status: 500 },
            },
            500,
        );
    });
    const query = new URLSearchParams();
    if (options.nonadmin) query.set('nonadmin', '1');
    if (options.flag) query.set('flag', options.flag);
    await page.goto(`${origin}/?${query}`);
    if (!options.nonadmin)
        await expect(
            page.getByRole('heading', { name: 'Profiles and registration' }),
        ).toBeVisible();
    // Holds the next preview answer until the returned function is called.
    const holdPreviews = () => {
        let release = () => {};
        previewGate = new Promise((resolve) => {
            release = resolve;
        });
        return () => release();
    };
    return { page, requests, errors, state, bump, holdPreviews };
}

test('non-admin does not fetch profile-management data', async () => {
    const { page, requests, errors } = await open({ nonadmin: true });
    try {
        await expect(page.getByRole('alert')).toContainText('administrator access');
        assert.equal(requests.length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
for (const width of [1280, 390]) {
    test(`directory settings ${width}: configure, preview, retry and preserve closed registration`, async () => {
        const { page, requests, errors, state } = await open({
            width,
            directory: true,
            failDirectorySave: true,
        });
        try {
            await page.getByRole('tab', { name: 'Directory', exact: true }).click();
            await page.getByRole('heading', { name: 'Member directory', exact: true }).waitFor();
            await expect(
                page.getByLabel('Directory filter: Full name', { exact: true }),
            ).toBeDisabled();
            await page.getByLabel('Directory filter: Community area', { exact: true }).check();
            await page.getByLabel('Directory detail: Community area', { exact: true }).check();
            await page.getByLabel('Filter label: Community area', { exact: true }).fill('Area');
            await page.getByLabel('Directory shortcut: Members', { exact: true }).check();
            await page.getByLabel('Default view', { exact: true }).selectOption('list');
            await page.getByLabel('Default sorting', { exact: true }).selectOption('newest');
            await page.getByText('Historical values and badges', { exact: true }).click();
            await page
                .getByLabel('Add compatibility rules for a field')
                .selectOption('custom.region');
            await page.getByRole('button', { name: 'Exclude an answer', exact: true }).click();
            await page
                .getByLabel('Excluded answer 1 for Community area', { exact: true })
                .fill('none');
            await page
                .getByRole('button', { name: 'Label a historical answer', exact: true })
                .click();
            await page
                .getByLabel('Historical answer 1 for Community area', { exact: true })
                .fill('north');
            await page
                .getByLabel('Historical label 1 for Community area', { exact: true })
                .fill('Northern District');
            await page
                .getByRole('button', { name: 'Show an answer as a badge', exact: true })
                .click();
            await page
                .getByLabel('Badge answer 1 for Community area', { exact: true })
                .fill('north');
            await page
                .getByLabel('Badge identifier 1 for Community area', { exact: true })
                .fill('9north');
            await page
                .getByLabel('Badge label 1 for Community area', { exact: true })
                .fill('North badge');
            await page.getByRole('button', { name: 'Preview changes', exact: true }).click();
            await expect(page.getByRole('region', { name: 'Directory preview' })).toContainText(
                'Example member',
            );
            const preview = requests.find((request) =>
                request.path.endsWith('/admin/directory/preview'),
            );
            assert.equal(preview.body.composition.filters[0].field_key, 'custom.region');
            await page.getByRole('button', { name: 'Save directory', exact: true }).click();
            await expect(page.getByRole('alert')).toContainText(
                'Controlled directory save failure',
            );
            await page.getByRole('button', { name: 'Save directory', exact: true }).click();
            await expect(page.getByRole('status')).toContainText('Directory settings saved');
            const saves = requests.filter(
                (request) => request.path.endsWith('/admin/directory') && request.method === 'PUT',
            );
            assert.equal(saves.length, 2);
            assert.ok(saves[0].key);
            assert.equal(saves[0].key, saves[1].key);
            assert.deepEqual(state.directory.defaults, { sort: 'newest', view: 'list' });
            assert.equal(state.directory.filters[0].label, 'Area');
            assert.deepEqual(state.directory.value_rules[0].excluded_values, ['none']);
            assert.equal(state.directory.value_rules[0].badges[0].id, '9north');
            assert.equal(state.enabled, false);
            assert.equal(
                requests.some(
                    (request) =>
                        request.path.includes('/profile-fields') && request.method !== 'GET',
                ),
                false,
            );
            assert.deepEqual(errors, []);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            if (process.env.IARF_MANAGER_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_MANAGER_SCREENSHOTS,
                        `directory-settings-${width}.png`,
                    ),
                    fullPage: true,
                });
        } finally {
            await page.close();
        }
    });
}

test('an existing native field can be bound without editing its answers or privacy', async () => {
    const { page, state, errors, requests } = await open({ directory: true, unbound: true });
    try {
        await page.getByRole('tab', { name: 'Directory', exact: true }).click();
        await expect(
            page.getByLabel('Directory filter: Community area', { exact: true }),
        ).toBeDisabled();
        await page.getByRole('tab', { name: /Profile fields/ }).click();
        await page.getByRole('button', { name: 'Edit Community area', exact: true }).click();
        await expect(
            page.getByRole('button', { name: 'Review and save field', exact: true }),
        ).toBeEnabled();
        await page.getByRole('button', { name: 'Review and save field', exact: true }).click();
        await expect(page.getByRole('status')).toContainText('Profile field saved');
        assert.ok(state.fields['custom.bound-region']);
        const update = requests.find(
            (request) => request.method === 'PUT' && request.path.includes('/profile-fields/'),
        );
        assert.deepEqual(update.body.definition.visibility, {
            default_visibility: 'public',
            allow_custom_visibility: 'allowed',
        });
        await page.getByRole('tab', { name: 'Directory', exact: true }).click();
        await page.getByRole('button', { name: 'Reload directory settings', exact: true }).click();
        await expect(
            page.getByLabel('Directory filter: Community area', { exact: true }),
        ).toBeEnabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the biography WordPress keeps can only change who sees it', async () => {
    const { page, state, errors, requests } = await open({ biography: true });
    try {
        await page.getByRole('tab', { name: /Profile fields/ }).click();
        await page.getByRole('button', { name: 'Edit About me', exact: true }).click();
        await expect(page.getByLabel('Field name')).toBeDisabled();
        const memberChoice = page.getByLabel('Members can choose their own privacy');
        await expect(memberChoice).not.toBeChecked();
        await expect(page.getByText(/answer follows the default/)).toBeVisible();
        await memberChoice.check();
        await page.getByLabel('Default visibility').selectOption('loggedin');
        await page.getByRole('button', { name: 'Review and save field', exact: true }).click();
        await expect(page.getByRole('status')).toContainText('Profile field saved');
        const { definition } = requests.find((request) => request.method === 'PUT').body;
        assert.deepEqual(definition.visibility, {
            default_visibility: 'loggedin',
            allow_custom_visibility: 'allowed',
        });
        assert.equal(definition.name, 'About me');
        assert.equal(state.fields['custom.about'].visibility.default_visibility, 'loggedin');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a refused directory layout names the row to change, in words', async () => {
    const { page, state, errors } = await open({ directory: true });
    try {
        await page.getByRole('tab', { name: 'Directory', exact: true }).click();
        state.directoryErrors = {
            'filters.0.field_key': 'Directory configuration is invalid.',
            'details.1.icon': 'Directory configuration is invalid.',
            'references.custom.region': 'Directory field is disabled or archived.',
        };
        await page.getByRole('button', { name: 'Preview changes', exact: true }).click();
        const alert = page.getByRole('alert').filter({ hasText: 'Filter 1' });
        await expect(alert).toContainText('Filter 1 needs a field that can be used as a filter.');
        await expect(alert).toContainText('Detail 2 needs a valid icon.');
        await expect(alert).toContainText(
            'is no longer available in the directory. Remove it from the layout',
        );
        await expect(page.getByText('Directory configuration is invalid.')).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('directory settings rejects a concurrent profile change and can reload', async () => {
    const { page, state, bump, requests, errors } = await open({ directory: true });
    try {
        await page.getByRole('tab', { name: 'Directory', exact: true }).click();
        await page.getByRole('button', { name: 'Preview changes', exact: true }).click();
        bump(true);
        await page.getByRole('button', { name: 'Save directory', exact: true }).click();
        await expect(page.getByRole('alert')).toContainText('Profile settings changed');
        assert.equal(state.directory.filters.length, 0);
        const before = requests.length;
        await page.getByRole('button', { name: 'Reload directory settings', exact: true }).click();
        await expect.poll(() => requests.length).toBeGreaterThan(before);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the page reload refreshes directory settings, so a stale directory can be edited again', async () => {
    const { page, bump, errors } = await open({ directory: true });
    try {
        await page.getByRole('tab', { name: 'Directory', exact: true }).click();
        await page.getByRole('heading', { name: 'Member directory', exact: true }).waitFor();
        bump(true);
        await page.getByRole('button', { name: 'Reload settings', exact: true }).click();
        await expect(page.getByText('Profile settings changed', { exact: false })).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Preview changes', exact: true }),
        ).toBeEnabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a directory draft with unsaved edits survives the page reload and must be checked again', async () => {
    const { page, bump, errors } = await open({ directory: true });
    try {
        await page.getByRole('tab', { name: 'Directory', exact: true }).click();
        await page.getByRole('heading', { name: 'Member directory', exact: true }).waitFor();
        await page.getByLabel('Directory shortcut: Members', { exact: true }).check();
        bump(true);
        await page.getByRole('button', { name: 'Reload settings', exact: true }).click();
        await expect(
            page.getByRole('button', { name: 'Preview changes', exact: true }),
        ).toBeEnabled();
        await expect(page.getByText('Profile settings changed', { exact: false })).toHaveCount(0);
        await expect(page.getByLabel('Directory shortcut: Members', { exact: true })).toBeChecked();
        await expect(
            page.getByRole('button', { name: 'Save directory', exact: true }),
        ).toBeDisabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

for (const flag of ['boolean_true', 'numeric_one'])
    test(`administrator localization ${flag} loads the catalogue`, async () => {
        const { page, requests, errors } = await open({ flag });
        try {
            await expect(
                page.getByRole('button', { name: 'Edit Country', exact: true }),
            ).toBeVisible();
            assert.equal(requests.length, 2);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
for (const flag of ['boolean_false', 'numeric_zero', 'string_zero', 'empty', 'missing'])
    test(`non-admin localization ${flag} does not fetch management data`, async () => {
        const { page, requests, errors } = await open({ flag, nonadmin: true });
        try {
            await expect(page.getByRole('alert')).toContainText('administrator access');
            assert.equal(requests.length, 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
for (const width of [1280, 390])
    test(`field catalogue and prefilled settings render at ${width}px`, async () => {
        const { page, requests, errors } = await open({ width });
        try {
            await expect(
                page.getByRole('button', { name: 'Edit Country', exact: true }),
            ).toBeVisible();
            assert.equal(requests.length, 2);
            await page.getByLabel('Find a field').fill('Country');
            await expect(
                page.getByRole('button', { name: 'Edit Country', exact: true }),
            ).toBeVisible();
            assert.equal(
                await page.getByRole('button', { name: 'Edit Pronouns', exact: true }).count(),
                0,
            );
            await page.getByRole('button', { name: 'Edit Country', exact: true }).click();
            await expect(page.getByLabel('Field name', { exact: true })).toHaveValue('Country');
            await expect(page.getByLabel('Help text', { exact: true })).toHaveValue(
                'Where you live',
            );
            await expect(page.getByLabel('Default visibility')).toHaveValue('loggedin');
            await expect(
                page.getByRole('button', { name: 'Review and save field' }),
            ).toBeDisabled();
            if (process.env.IARF_MANAGER_SCREENSHOTS) {
                await mkdir(process.env.IARF_MANAGER_SCREENSHOTS, { recursive: true });
                await page.screenshot({
                    path: path.join(process.env.IARF_MANAGER_SCREENSHOTS, `fields-${width}.png`),
                    fullPage: true,
                });
            }
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            assert.equal(
                await page.getByRole('heading', { name: 'Edit profile field' }).count(),
                0,
            );
            assert.equal(requests.filter((request) => request.method !== 'GET').length, 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
test('a field Google sign-in requires is refused in the app words, not the server English', async () => {
    const { page, requests, errors } = await open({ googleRequiredField: true });
    try {
        await page.getByRole('button', { name: 'Edit Pronouns', exact: true }).click();
        await page.getByLabel('Field name', { exact: true }).fill('Your pronouns');
        await page.getByRole('button', { name: 'Review and save field' }).click();
        await expect(
            page.getByText(
                'Google sign-in needs this field, so it must stay on and open to members.',
            ),
        ).toBeVisible();
        await expect(page.getByText('required by Google sign-in and cannot')).toHaveCount(0);
        assert.equal(requests.filter((request) => request.method === 'PUT').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('field update previews impact and keeps exact request/key for uncertain retry', async () => {
    const { page, requests, errors } = await open({ failUpdate: true });
    try {
        await page.getByRole('button', { name: 'Edit Pronouns', exact: true }).click();
        await expect(page.getByLabel('Field name', { exact: true })).toHaveValue('Pronouns');
        await page.getByLabel('Field name', { exact: true }).fill('Your pronouns');
        await page.getByLabel('Retired', { exact: true }).first().check();
        await page.getByRole('checkbox', { name: 'Members without a type', exact: true }).click();
        await expect(page.getByLabel('Available to')).toHaveValue('none');
        await page.getByRole('button', { name: 'Review and save field' }).click();
        await expect(page.getByRole('button', { name: 'Save it again' })).toBeVisible();
        await expect(page.getByLabel('Field name', { exact: true })).toBeDisabled();
        await expect(
            page.getByRole('tab', { name: 'Registration form', exact: true }),
        ).toBeDisabled();
        await page.getByRole('button', { name: 'Save it again' }).click();
        await expect(
            page.getByRole('button', { name: 'Edit Your pronouns', exact: true }),
        ).toBeVisible();
        const updates = requests.filter((request) => request.method === 'PUT');
        assert.equal(updates.length, 2);
        assert.equal(updates[0].key, updates[1].key);
        assert.ok(updates[0].key);
        assert.deepEqual(updates[0].body, updates[1].body);
        assert.deepEqual(updates[0].body.definition.member_types, ['_none']);
        assert.deepEqual(updates[0].body.policy.retired_choices, ['they/them']);
        assert.deepEqual(
            updates[0].body.definition.choices.map((choice) => choice.id),
            [41, 42],
        );
        assert.equal('actor' in updates[0].body, false);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('saying what a new field is fills in what it needs, once per site', async () => {
    const { page, requests, errors } = await open();
    try {
        const purpose = page.getByLabel('What is this field?');
        const create = page.getByRole('button', { name: 'Create field', exact: true });
        await page.getByRole('button', { name: 'Add profile field', exact: true }).click();
        await expect(
            purpose.getByRole('option', { name: 'Country (used by Country)' }),
        ).toBeDisabled();
        await purpose.selectOption('link.linkedin');
        await expect(page.getByLabel('Field name', { exact: true })).toHaveValue('LinkedIn');
        await expect(page.getByLabel('Field type')).toHaveValue('url');
        await expect(page.getByLabel('Field type')).toBeDisabled();
        await create.click();
        await expect(
            page.getByRole('button', { name: 'Edit LinkedIn', exact: true }),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Add profile field', exact: true }).click();
        await page.getByLabel('Field name', { exact: true }).fill('Languages I speak');
        await purpose.selectOption('languages');
        await expect(page.getByLabel('Field name', { exact: true })).toHaveValue(
            'Languages I speak',
        );
        await expect(page.getByText('which has 3 answers')).toBeVisible();
        await expect(page.getByLabel('Choice 1', { exact: true })).toHaveCount(0);
        await create.click();
        await expect(
            page.getByRole('button', { name: 'Edit Languages I speak', exact: true }),
        ).toBeVisible();

        const [link, languages] = requests
            .filter((request) => request.method === 'POST')
            .map((request) => request.body);
        assert.equal(link.semantic_role, 'link.linkedin');
        assert.deepEqual(link.definition.choices, []);
        assert.equal(languages.semantic_role, 'languages');
        assert.equal(languages.definition.native_type, 'multiselectbox');
        assert.deepEqual(languages.policy.choice_source, {
            kind: 'catalogue',
            key: 'core.languages',
        });
        assert.deepEqual(
            languages.definition.choices.map(({ value }) => value),
            ['Dutch', 'Igbo', 'Polish'],
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a shared list that grew offers its new answers, and the role is sent only when it changes', async () => {
    const { page, state, requests, errors } = await open();
    try {
        Object.assign(state.fields.pronouns, {
            name: 'Languages',
            member_types: [],
            choices: ['Dutch', 'Polish'].map((value, index) => ({
                id: 41 + index,
                value,
                label: value,
                order: index + 1,
                is_default: false,
            })),
            policy: { ...policy(), choice_source: { kind: 'catalogue', key: 'core.languages' } },
        });
        await page.reload();
        await page.getByRole('button', { name: 'Edit Languages', exact: true }).click();
        // A link has to be a web address, so this field cannot become one.
        await expect(page.getByRole('option', { name: 'LinkedIn' })).toHaveCount(0);
        await expect(page.getByText('This field does not offer Igbo yet.')).toBeVisible();
        await page.getByRole('button', { name: 'Add it', exact: true }).click();
        await page.getByRole('button', { name: 'Review and save field', exact: true }).click();
        await expect(page.getByRole('status')).toContainText('Profile field saved');
        const { body } = requests.find((request) => request.method === 'PUT');
        assert.deepEqual(body.definition.choices, [
            { id: 41, value: 'Dutch', order: 1 },
            { id: 42, value: 'Polish', order: 2 },
            { id: 0, value: 'Igbo', order: 3 },
        ]);
        assert.equal('semantic_role' in body, false);

        await page.getByRole('button', { name: 'Edit Languages', exact: true }).click();
        await page.getByLabel('What is this field?').selectOption('languages');
        await page.getByRole('button', { name: 'Review and save field', exact: true }).click();
        await expect(page.getByRole('status')).toContainText('Profile field saved');
        const updates = requests.filter((request) => request.method === 'PUT');
        assert.equal(updates.at(-1).body.semantic_role, 'languages');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('custom choice field creation uses the fixed optional/private envelope', async () => {
    const { page, requests, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Add profile field', exact: true }).click();
        await page.getByLabel('Field name', { exact: true }).fill('Interests');
        await page.getByLabel('Field type').selectOption('selectbox');
        await page.getByRole('button', { name: 'Add choice', exact: true }).click();
        await page.getByLabel('Choice 1', { exact: true }).fill('Music');
        await page.getByRole('button', { name: 'Add choice', exact: true }).click();
        await page.getByLabel('Choice 2', { exact: true }).fill('Reading');
        await page.getByRole('checkbox', { name: 'Registration form', exact: true }).check();
        await page.getByRole('button', { name: 'Create field', exact: true }).click();
        await expect(
            page.getByRole('button', { name: 'Edit Interests', exact: true }),
        ).toBeVisible();
        const creation = requests.find((request) => request.method === 'POST');
        assert.deepEqual(Object.keys(creation.body).sort(), [
            'configuration_revision',
            'definition',
            'native_signature',
            'policy',
        ]);
        assert.equal(creation.body.definition.native_type, 'selectbox');
        assert.equal('native_required' in creation.body.definition, false);
        assert.equal('visibility' in creation.body.definition, false);
        assert.deepEqual(creation.body.definition.choices, [
            { value: 'Music' },
            { value: 'Reading' },
        ]);
        assert.ok(creation.key);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('a new choice field keeps its choices when it changes between one choice and several', async () => {
    const { page, requests, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Add profile field', exact: true }).click();
        await page.getByLabel('Field name', { exact: true }).fill('Interests');
        await page.getByLabel('Field type').selectOption('selectbox');
        await page.getByRole('button', { name: 'Add choice', exact: true }).click();
        await page.getByLabel('Choice 1', { exact: true }).fill('Music');
        await page.getByLabel('Field type').selectOption('multiselectbox');
        await expect(page.getByLabel('Choice 1', { exact: true })).toHaveValue('Music');
        await page.getByRole('button', { name: 'Create field', exact: true }).click();
        await expect(
            page.getByRole('button', { name: 'Edit Interests', exact: true }),
        ).toBeVisible();
        const creation = requests.find((request) => request.method === 'POST');
        assert.equal(creation.body.definition.native_type, 'multiselectbox');
        assert.deepEqual(creation.body.definition.choices, [{ value: 'Music' }]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

for (const width of [1280, 390])
    test(`registration draft survives tabs/status changes and publishes at ${width}px`, async () => {
        const { page, requests, errors, state } = await open({ width });
        try {
            await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
            await expect(
                page.getByRole('button', { name: 'Save draft', exact: true }),
            ).toBeDisabled();
            await page.getByLabel('Form title', { exact: true }).fill('Join us today');
            await page.getByLabel('Add field to section 1').selectOption('profile:country');
            await page.getByLabel('Required on registration', { exact: true }).check();
            await page.getByRole('tab', { name: /Profile fields/ }).click();
            await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
            await expect(page.getByLabel('Form title', { exact: true })).toHaveValue(
                'Join us today',
            );
            await expect(
                page.getByRole('button', { name: 'Save draft', exact: true }),
            ).toBeEnabled();
            if (process.env.IARF_MANAGER_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(process.env.IARF_MANAGER_SCREENSHOTS, `builder-${width}.png`),
                    fullPage: true,
                });
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            await page.getByRole('button', { name: 'Save draft', exact: true }).click();
            await expect(page.getByRole('button', { name: 'Publish', exact: true })).toBeEnabled();
            await page.getByRole('button', { name: 'Publish', exact: true }).click();
            await expect(
                page.getByRole('button', { name: 'Open registration', exact: true }),
            ).toBeEnabled();
            await page.getByRole('button', { name: 'Open registration', exact: true }).click();
            await expect(page.getByText('Registration is open', { exact: true })).toBeVisible();
            await page.getByLabel('Form title', { exact: true }).fill('Unsaved title');
            await page.getByRole('button', { name: 'Close registration', exact: true }).click();
            await expect(page.getByText('Registration is closed', { exact: true })).toBeVisible();
            await expect(page.getByLabel('Form title', { exact: true })).toHaveValue(
                'Unsaved title',
            );
            assert.equal(state.draft.title, 'Join us today');
            assert.equal(
                state.draft.sections[0].items.find((item) => item.field_key === 'country').required,
                true,
            );
            assert.equal(requests.filter((request) => /\/draft$/.test(request.path)).length, 1);
            assert.equal(requests.filter((request) => /\/publish$/.test(request.path)).length, 1);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
test('foreign refresh keeps the local draft, checks it against the saved form and saves it', async () => {
    const { page, errors, bump, state, requests } = await open();
    try {
        await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
        await page.getByLabel('Form title', { exact: true }).fill('My unsaved draft');
        bump();
        const revision = state.configuration_revision;
        await page.getByRole('button', { name: 'Reload settings', exact: true }).click();
        await expect(
            page.getByText('The saved form changed while you were editing.', { exact: false }),
        ).toBeVisible();
        await expect(page.getByText('Another administrator changed')).toHaveCount(0);
        await expect(page.getByLabel('Form title', { exact: true })).toHaveValue(
            'My unsaved draft',
        );
        await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeEnabled();
        await page.getByRole('button', { name: 'Save draft', exact: true }).click();
        await expect(page.getByText('Draft saved.', { exact: true })).toBeVisible();
        const saved = requests.filter((request) => /\/draft$/.test(request.path)).at(-1);
        assert.equal(saved.body.configuration_revision, revision);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('foreign refresh shows a clean registration draft as the saved form, without a warning', async () => {
    const { page, errors, bump } = await open();
    try {
        await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
        bump(false, (draft) => {
            draft.title = 'Changed by another administrator';
        });
        await page.getByRole('button', { name: 'Reload settings', exact: true }).click();
        await expect(page.getByLabel('Form title', { exact: true })).toHaveValue(
            'Changed by another administrator',
        );
        await expect(page.getByText('Another administrator changed')).toHaveCount(0);
        await expect(page.getByText('The saved form changed', { exact: false })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeDisabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the last preview stays on screen while a new one is prepared, and Save waits for it', async () => {
    const { page, errors, holdPreviews } = await open();
    try {
        await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
        const description = page.getByRole('paragraph').filter({ hasText: 'A place to meet.' });
        await expect(description).toBeVisible();
        const release = holdPreviews();
        const previewSent = page.waitForRequest((request) =>
            /\/registration-form\/preview$/.test(new URL(request.url()).pathname),
        );
        await page.getByLabel('Form title', { exact: true }).fill('A new title');
        await previewSent;
        await expect(page.getByText('Updating preview…')).toBeVisible();
        await expect(description).toBeVisible();
        await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeDisabled();
        release();
        await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeEnabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('keyboard tabs and numeric-zero conditions reach the preview with their types intact', async () => {
    const { page, requests, errors } = await open();
    try {
        const fieldsTab = page.getByRole('tab', { name: /Profile fields/ });
        await fieldsTab.focus();
        await fieldsTab.press('ArrowRight');
        await expect(
            page.getByRole('tab', { name: 'Registration form', exact: true }),
        ).toBeFocused();
        await expect(page.getByLabel('Form title', { exact: true })).toBeVisible();
        await page.getByLabel('Add field to section 1').selectOption('profile:country');
        await page.getByLabel('Add field to section 1').selectOption('control:experience');
        await page.getByRole('button', { name: /^Country/ }).click();
        const visibility = page.getByRole('group', { name: 'Show this field when', exact: true });
        await visibility.getByRole('button', { name: 'Add condition', exact: true }).click();
        const controller = await page.evaluate(() => {
            const select = document.querySelector('[aria-label="Condition field"]');
            return [...select.options].find(
                (option) => option.textContent === 'Years of experience',
            ).value;
        });
        await visibility.getByLabel('Condition field').selectOption(controller);
        await expect(visibility.getByLabel('Condition value')).toHaveValue('0');
        await expect
            .poll(
                () =>
                    requests
                        .filter((request) => /\/preview$/.test(request.path))
                        .at(-1)
                        ?.body?.composition?.sections[0]?.items.find(
                            (item) => item.field_key === 'country',
                        )?.when?.value,
            )
            .toBe(0);
        await expect(page.getByRole('textbox', { name: 'Country', exact: true })).toHaveCount(0);
        await page.getByRole('spinbutton', { name: 'Years of experience', exact: true }).fill('0');
        await expect(page.getByRole('textbox', { name: 'Country', exact: true })).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a control with labelled choices opens its settings and lists the labels', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
        await page.getByLabel('Add field to section 1').selectOption('control:membership');
        await page.getByRole('button', { name: /^Membership status/ }).click();
        await page.getByRole('button', { name: 'Add a set', exact: true }).click();
        const set = page.getByRole('group', { name: 'Set 1', exact: true });
        assert.deepEqual(
            await set
                .getByRole('checkbox')
                .evaluateAll((boxes) => boxes.map((box) => box.parentElement.textContent)),
            ['Member organisation', 'IARF chapter', 'Individual member'],
        );
        await expect(set.getByText('Tick at least two answers.')).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('sections can be added, named, filled, moved and removed without losing fields', async () => {
    const { page, state, errors } = await open();
    try {
        await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
        await page.getByRole('button', { name: 'Add section', exact: true }).click();
        const added = page.getByRole('region', { name: 'Form section 2', exact: true });
        await expect(added.getByLabel('Section title')).toBeFocused();
        await added.getByLabel('Section title').fill('Contact');
        await expect(added.getByRole('heading', { name: 'Contact', exact: true })).toBeVisible();
        await page.getByLabel('Add field to section 2').selectOption('profile:country');
        await page.getByRole('button', { name: 'Move section 2 up', exact: true }).click();
        const first = page.getByRole('region', { name: 'Form section 1', exact: true });
        await expect(first.getByLabel('Section title')).toHaveValue('Contact');
        await first.getByLabel('Section title').fill('');
        await expect(first.getByText('Enter a section title.')).toBeVisible();
        await expect(first.getByLabel('Section title')).toHaveAccessibleDescription(
            'Enter a section title.',
        );
        await first.getByLabel('Section title').fill('Contact');
        await page.getByRole('button', { name: 'Remove section 1', exact: true }).click();
        assert.deepEqual(await page.evaluate(() => window.fixture.confirmations.at(-1)), {
            title: 'Remove “Contact”?',
            message: 'Its field moves to “Your details”. Nothing is deleted from member profiles.',
            confirmLabel: 'Remove section',
        });
        await expect(page.getByRole('region', { name: 'Form section 2' })).toHaveCount(0);
        await expect(
            page
                .getByRole('region', { name: 'Form section 1' })
                .getByRole('button', { name: /^Country/ }),
        ).toBeVisible();
        await page.getByRole('button', { name: 'Save draft', exact: true }).click();
        await expect.poll(() => state.draft.sections[0].items[0]?.field_key).toBe('country');
        assert.equal(state.draft.sections.length, 1);
        await page.getByRole('button', { name: 'Publish', exact: true }).click();
        await expect(
            page.getByText('The published form already matches the saved draft.'),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Publish', exact: true })).toBeDisabled();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('answer groups, descriptions and links are edited in the builder and previewed', async () => {
    const { page, requests, errors } = await open();
    try {
        await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
        await page.getByLabel('Add field to section 1').selectOption('control:membership');
        const settings = page.getByRole('region', { name: 'Selected field settings' });
        await settings.getByRole('button', { name: 'Add group', exact: true }).click();
        await settings.getByRole('button', { name: 'Add group', exact: true }).click();
        const groups = [
            settings.getByRole('region', { name: 'Answer group 1', exact: true }),
            settings.getByRole('region', { name: 'Answer group 2', exact: true }),
        ];
        await expect(groups[0].getByText('Enter a title for this group.')).toBeVisible();
        await groups[0].getByLabel('Title', { exact: true }).fill("I'm an IARF member");
        await groups[0]
            .getByLabel('Description (optional)')
            .fill('Everyone in a member organisation or chapter.');
        await groups[1].getByLabel('Title', { exact: true }).fill("I'm not an IARF member");
        await settings
            .getByLabel('Group for Member organisation')
            .selectOption({ label: "I'm an IARF member" });
        await settings
            .getByLabel('Group for IARF chapter')
            .selectOption({ label: "I'm an IARF member" });
        await expect(
            groups[1].getByText('Choose this group for at least one answer below.'),
        ).toBeVisible();
        await settings
            .getByLabel('Group for Individual member')
            .selectOption({ label: "I'm not an IARF member" });
        const description = settings.getByLabel('Description for Individual member');
        await description.fill('See [the rules](http://example.org/rules)');
        await expect(settings.getByText('Check the link.', { exact: false })).toBeVisible();
        await description.fill('See [the rules](/rules/).');
        await expect(settings.getByText('Check the link.', { exact: false })).toHaveCount(0);
        await description.fill('Write <your name> here');
        await expect(description).toHaveAccessibleDescription(/reads as HTML/);
        await description.fill('See [the rules](/rules/).');
        const firstTitle = groups[0].getByLabel('Title', { exact: true });
        await firstTitle.fill("I'm an IARF member, see [the rules](/rules/)");
        await expect(firstTitle).toHaveAttribute('aria-invalid', 'true');
        await expect(firstTitle).toHaveAccessibleDescription(/Titles are plain text/);
        await firstTitle.fill("I'm an IARF member");
        await expect
            .poll(
                () =>
                    requests
                        .filter((request) => /\/preview$/.test(request.path))
                        .at(-1)
                        ?.body?.composition?.sections[0]?.items.at(-1)?.presentation,
            )
            .toEqual({
                width: 'full',
                choice_groups: [
                    {
                        title: "I'm an IARF member",
                        description: 'Everyone in a member organisation or chapter.',
                        values: ['org', 'chapter'],
                    },
                    { title: "I'm not an IARF member", description: '', values: ['individual'] },
                ],
                choice_descriptions: [
                    { value: 'individual', description: 'See [the rules](/rules/).' },
                ],
            });
        const preview = page.getByRole('group', { name: "I'm an IARF member", exact: true });
        await expect(preview.getByRole('checkbox')).toHaveCount(2);
        await expect(page.getByRole('link', { name: /the rules/ })).toHaveAttribute(
            'href',
            new URL('/rules/', page.url()).href,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

// A link out of the page, as the app's menu has. The shared guard sees every link alike.
async function addLinkAway(page) {
    await page.evaluate((href) => {
        const link = document.createElement('a');
        link.id = 'link-away';
        link.href = href;
        link.textContent = 'Away';
        document.body.append(link);
    }, `${origin}/elsewhere`);
    return page.locator('#link-away');
}
// The fixture records each question the page asks and answers it with `window.fixture.confirm`.
const answerQuestions = (page, leave) =>
    page.evaluate((value) => {
        window.fixture.confirm = value;
    }, leave);
const askedTitle = (page) => page.evaluate(() => window.fixture.confirmations.at(-1)?.title);

test('unsaved field settings ask before a link leaves the page', async () => {
    const { page } = await open();
    try {
        const away = await addLinkAway(page);
        await page.getByRole('button', { name: 'Add profile field', exact: true }).click();
        const editor = page.getByRole('region', { name: 'Profile field settings', exact: true });
        await editor.getByLabel('Field name', { exact: true }).fill('Languages I speak');

        await answerQuestions(page, false);
        await away.click();
        await expect.poll(() => askedTitle(page)).toBe('Discard field settings?');
        assert.equal(new URL(page.url()).pathname, '/');
        await expect(editor.getByLabel('Field name', { exact: true })).toHaveValue(
            'Languages I speak',
        );

        await answerQuestions(page, true);
        await away.click();
        await expect(page).toHaveURL(`${origin}/elsewhere`);
    } finally {
        await page.close();
    }
});

test('the Cancel button of field settings asks before it closes them', async () => {
    const { page } = await open();
    try {
        await page.getByRole('button', { name: 'Add profile field', exact: true }).click();
        const editor = page.getByRole('region', { name: 'Profile field settings', exact: true });
        await editor.getByLabel('Field name', { exact: true }).fill('Languages I speak');

        await answerQuestions(page, false);
        await editor.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect.poll(() => askedTitle(page)).toBe('Discard field settings?');
        await expect(editor).toBeVisible();

        await answerQuestions(page, true);
        await editor.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(editor).toBeHidden();
    } finally {
        await page.close();
    }
});

test('an unsaved registration form asks before a link leaves the page', async () => {
    const { page } = await open();
    try {
        const away = await addLinkAway(page);
        await page.getByRole('tab', { name: 'Registration form', exact: true }).click();
        await page.getByRole('button', { name: 'Add section', exact: true }).click();

        await answerQuestions(page, false);
        await away.click();
        await expect.poll(() => askedTitle(page)).toBe('Leave without saving?');
        assert.equal(new URL(page.url()).pathname, '/');

        await answerQuestions(page, true);
        await away.click();
        await expect(page).toHaveURL(`${origin}/elsewhere`);
    } finally {
        await page.close();
    }
});

test('unsaved directory settings ask before a link leaves the page', async () => {
    const { page } = await open({ directory: true });
    try {
        const away = await addLinkAway(page);
        await page.getByRole('tab', { name: 'Directory', exact: true }).click();
        await page.getByLabel('Default view').selectOption('list');

        await answerQuestions(page, false);
        await away.click();
        await expect.poll(() => askedTitle(page)).toBe('Leave without saving?');
        assert.equal(new URL(page.url()).pathname, '/');

        await answerQuestions(page, true);
        await away.click();
        await expect(page).toHaveURL(`${origin}/elsewhere`);
    } finally {
        await page.close();
    }
});
