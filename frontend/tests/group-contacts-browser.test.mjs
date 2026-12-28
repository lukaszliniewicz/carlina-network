import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdir, mkdtemp, readdir, readFile, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The Contacts tab against fixtures shaped like src/api/groupContacts.ts. Requests go through the
// real API client and are answered by Playwright, so request URLs and bodies are the real ones.
// IARF_CONTACTS_SCREENS=<dir> also saves review screenshots, styled with the built CSS in dist/.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const screensDir = process.env.IARF_CONTACTS_SCREENS || '';
let directory, server, browser, origin, cssNames;

const entry = `
import React from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createMemoryRouter,Outlet,RouterProvider}from'react-router';
import GroupContacts from './src/features/groups/pages/GroupContacts';
import{mountFeedbackSystem}from'./src/shared/feedback';
mountFeedbackSystem();
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
const group={id:12,slug:'interfaith',name:'Interfaith Dialogue',status:'private',user_status:{is_member:true,is_admin:true,is_mod:false,is_banned:false,is_pending:false,is_invited:false},nav_items:[]};
function Shell(){return <div className="iarf-app-content min-h-screen px-4 py-6 md:px-8" data-iarf-appearance="v1"><div className="mx-auto max-w-6xl"><Outlet context={{group}}/></div></div>}
const start=new URLSearchParams(location.search).get('path')||'';
const router=createMemoryRouter([{path:'/network/groups/:slug/*',element:<Shell/>,children:[{path:'address-book/*',element:<GroupContacts/>}]}],{initialEntries:['/network/groups/interfaith/address-book'+start]});
window.fixtureRouter=router;window.fixtureQueryClient=client;
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><RouterProvider router={router}/></QueryClientProvider>);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-group-contacts-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'group-contacts-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'empty', '.scss': 'empty' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    cssNames = existsSync(assets)
        ? (await readdir(assets)).filter(
              (name) => name.endsWith('.css') && !name.startsWith('shell-'),
          )
        : [];
    if (screensDir)
        assert.ok(cssNames.length, 'build Network CSS (npm run build) before taking screenshots');
    server = createServer(async (req, res) => {
        const url = new URL(req.url, 'http://fixture');
        if (url.pathname === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        if (url.pathname.startsWith('/css/') && cssNames.includes(path.basename(url.pathname))) {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(path.join(assets, path.basename(url.pathname))));
            return;
        }
        const mode = url.searchParams.get('mode') === 'dark' ? 'dark' : 'light';
        const css = url.searchParams.get('css') === '1' ? cssNames : [];
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en-GB" data-iarf-mode="${mode}"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Contacts fixture</title>${css.map((name) => `<link rel="stylesheet" href="/css/${name}">`).join('')}<style>body{margin:0;background:var(--iarf-appearance-canvas,#fff)}</style></head><body class="iarf-app-page"><div id="root" class="iarf-app iarf-app--network iarf-network" data-iarf-app="network" data-iarf-product="network" data-iarf-product-kind="react" data-iarf-appearance="v1" data-iarf-mode="${mode}"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,root:'/wp-json/',app_root:'/network',nonce:'fixture'};</script><script type="module" src="/main.js"></script></body></html>`,
        );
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

const day = (offset) => {
    const date = new Date();
    date.setDate(date.getDate() + offset);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
};

const people = {
    7: { id: 7, name: 'Lena Fischer', member: true },
    8: { id: 8, name: 'Amir Haddad', member: true },
    9: { id: 9, name: 'Jo Mensah', member: false },
};
const RESTRICTED = { id: 21, name: 'Restricted', rank: 1 };
const CONFIDENTIAL = { id: 22, name: 'Confidential', rank: 2 };
const NOBODY = { roles: [], users: [] };
const editorRights = {
    view: true,
    edit: true,
    manage: true,
    loosen: true,
    add_restrictions: true,
    settings: true,
    via: 'app',
};
// Manages contacts but is not a group admin: may loosen, may not change settings or kept flags.
const managerRights = { ...editorRights, settings: false };
// Adds and edits, and may add restrictions, but is no manager: nothing goes down without one.
const plainEditorRights = { ...editorRights, manage: false, loosen: false, settings: false };
const readerRights = {
    view: true,
    edit: false,
    manage: false,
    loosen: false,
    add_restrictions: false,
    settings: false,
    via: 'app',
};
const council = { id: 20, display_name: 'Geneva Riverstone Interfaith Circle' };

const summary = (patch) => ({
    kind: 'person',
    sort_name: patch.display_name,
    stage: 'active',
    affiliation: null,
    primary_email: '',
    labels: [],
    lead_user_id: null,
    next_step_due: null,
    restricted: false,
    level: null,
    updated_at: '2026-11-28 10:00:00',
    deleted_at: null,
    ...patch,
});
const contacts = [
    summary({
        id: 31,
        display_name: 'Amina Haddad',
        sort_name: 'Haddad, Amina',
        affiliation: {
            organisation: { id: 41, display_name: 'Lantern Interfaith Network' },
            role_title: 'Programme officer',
        },
        restricted: true,
        next_step_due: day(-2),
        labels: [3],
    }),
    summary({
        id: 20,
        kind: 'organisation',
        display_name: 'Geneva Riverstone Interfaith Circle',
        stage: 'partner',
        next_step_due: day(12),
    }),
    summary({
        id: 5,
        display_name: 'Maria Rossi',
        sort_name: 'Rossi, Maria',
        affiliation: { organisation: council, role_title: 'Secretary' },
        lead_user_id: 7,
        next_step_due: day(0),
        labels: [4],
    }),
    summary({
        id: 44,
        display_name: 'Tomás Ortega',
        sort_name: 'Ortega, Tomás',
        affiliation: {
            organisation: { id: 45, display_name: 'Universidad de Montealto' },
            role_title: '',
        },
        stage: 'prospect',
        restricted: true,
        level: RESTRICTED,
        labels: [21],
    }),
    summary({
        id: 46,
        kind: 'organisation',
        display_name: 'Meridian Fellowship of Faiths',
        stage: 'partner',
        restricted: true,
        level: CONFIDENTIAL,
        labels: [22],
    }),
];
const listResponse = (items, rights) => ({
    // As the server does: only people who manage contacts are told about agents' changes.
    ...(rights.manage ? { agent_changes_7d: 4 } : {}),
    items,
    total: items.length,
    page: 1,
    per_page: 30,
    has_more: false,
    people,
    rights,
    guidance:
        'Add people we have actually met or written to.\nKeep notes factual and kind.\n\nAsk before adding anyone from a member organisation.',
    stages: [
        { id: 'prospect', label: 'Getting to know' },
        { id: 'active', label: 'Working together' },
        { id: 'partner', label: 'Partner' },
        { id: 'dormant', label: 'Quiet for now' },
    ],
    entry_kinds: ['meeting', 'call', 'email', 'message', 'event', 'note'],
    options: {
        restrict_by: 'editors',
        entry_editing: 'authors',
        include_inherited: true,
        suppression: true,
    },
});
const record = (reader, patch = {}) => ({
    id: 5,
    group_id: 12,
    kind: 'person',
    display_name: 'Maria Rossi',
    sort_name: 'Rossi, Maria',
    stage: 'active',
    parent: null,
    location: 'Geneva',
    country: 'Switzerland',
    website: 'https://example.org/maria',
    emails: [
        { email: 'm.rossi@example.net', label: 'personal', is_primary: false },
        { email: 'maria.rossi@example.org', label: 'work', is_primary: true },
    ],
    phones: [{ number: '+41 22 555 01 23', label: 'office' }],
    web_profiles: [{ url: 'https://social.example/@mrossi', label: 'Mastodon' }],
    languages: ['it', 'fr', 'en'],
    contact_guidance: 'Prefers Signal; not the work address.',
    notes: 'Met at the Geneva interfaith forum in October.\nInterested in the youth exchange.',
    sources: 'Her own email signature, October 2026',
    verified_month: '2026-11',
    known_by: [8],
    lead_user_id: 9,
    next_step: 'Send the youth exchange report',
    next_step_due: day(0),
    labels: [4],
    restricted: false,
    affiliations: [
        {
            id: 11,
            person: { id: 5, display_name: 'Maria Rossi' },
            organisation: council,
            role_title: 'Secretary',
            is_current: true,
            note: '',
        },
        {
            id: 12,
            person: { id: 5, display_name: 'Maria Rossi' },
            organisation: { id: 46, display_name: 'Meridian Fellowship of Faiths' },
            role_title: 'Volunteer',
            is_current: false,
            note: '',
        },
    ],
    restrictions: { view: null, edit: null },
    who_can_see: {
        group: { roles: ['members'], users: [] },
        labels: [],
        record: null,
        managers: { roles: [], users: [7] },
        always: [],
        kept_from_external: false,
        include_inherited: true,
    },
    can: reader
        ? { edit: false, restrict: false, loosen: false }
        : { edit: true, restrict: true, loosen: true },
    revision: 4,
    created_by: 7,
    created_at: '2026-10-02 09:00:00',
    updated_by: 7,
    updated_at: '2026-11-28 10:00:00',
    deleted_by: null,
    deleted_at: null,
    links: [
        {
            id: 70,
            owner_type: 'contact',
            owner_id: 5,
            target_type: 'url',
            label: 'Forum programme',
            url: 'https://example.org/forum',
            title: null,
            available: true,
        },
    ],
    people,
    level: null,
    ...patch,
});
const entries = (reader) => ({
    items: [
        {
            id: 90,
            contact_id: 5,
            occurred_on: '2026-11-21',
            kind: 'call',
            summary: 'Talked about the spring exchange.\nShe will ask her board.',
            participants: [8, 7],
            restricted: null,
            level: null,
            links: [],
            can: { edit: !reader },
            revision: 1,
            created_by: 7,
            created_at: '2026-11-21 10:00:00',
            updated_by: 7,
            updated_at: '2026-11-21 10:00:00',
        },
        {
            id: 89,
            contact_id: 5,
            occurred_on: '2026-10-14',
            kind: 'event',
            summary: 'Geneva interfaith forum\nIntroduced by Amir.',
            participants: [8],
            restricted: { roles: [], users: [7, 8] },
            level: null,
            links: [],
            can: { edit: !reader },
            revision: 1,
            created_by: 8,
            created_at: '2026-10-14 10:00:00',
            updated_by: 8,
            updated_at: '2026-10-14 10:00:00',
        },
        {
            id: 88,
            contact_id: 5,
            occurred_on: '2026-09-30',
            kind: 'meeting',
            summary: 'Gave evidence on the land rights case.',
            participants: [8],
            restricted: null,
            level: CONFIDENTIAL,
            links: [],
            can: { edit: !reader },
            revision: 1,
            created_by: 8,
            created_at: '2026-09-30 10:00:00',
            updated_by: 8,
            updated_at: '2026-09-30 10:00:00',
        },
    ],
    total: 3,
    page: 1,
    per_page: 20,
    has_more: false,
    people,
});
const plainLabelItems = [
    {
        id: 3,
        label: 'Sensitive',
        rank: 0,
        view: { roles: [], users: [8] },
        edit: null,
        kept_from_external: true,
        default_person: false,
        default_organisation: false,
        restricting: true,
        count: 1,
        revision: 2,
    },
    {
        id: 4,
        label: 'Funders',
        rank: 0,
        view: null,
        edit: null,
        kept_from_external: false,
        default_person: false,
        default_organisation: false,
        restricting: false,
        count: 2,
        revision: 1,
    },
    {
        id: 5,
        label: 'Press',
        rank: 0,
        view: null,
        edit: null,
        kept_from_external: false,
        default_person: false,
        default_organisation: false,
        restricting: false,
        count: 0,
        revision: 1,
    },
];
// The two levels "Add sensitivity levels" creates, after Restricted was opened to Amir.
const levelItems = (defaultPerson = false) => [
    {
        id: 21,
        label: 'Restricted',
        rank: 1,
        view: { roles: [], users: [8] },
        edit: null,
        kept_from_external: false,
        default_person: defaultPerson,
        default_organisation: false,
        restricting: true,
        count: 1,
        revision: 3,
    },
    {
        id: 22,
        label: 'Confidential',
        rank: 2,
        view: NOBODY,
        edit: NOBODY,
        kept_from_external: true,
        default_person: false,
        default_organisation: false,
        restricting: true,
        count: 1,
        revision: 1,
    },
];
const labelItems = (levels) =>
    structuredClone([
        ...plainLabelItems,
        ...(levels === 'none' ? [] : levelItems(levels === 'default-person')),
    ]);
const settings = {
    revision: 3,
    configured: true,
    restrict_by: 'editors',
    entry_editing: 'authors',
    include_inherited: true,
    api_access: 'read',
    api_full_until: null,
    api_access_effective: 'read',
    calendar: 'neutral',
    guidance: 'Add people we have actually met or written to.',
    statement: '',
    statement_required: false,
    statement_version: 0,
    audiences: {
        view: { roles: ['members'], users: [] },
        edit: { roles: ['moderators'], users: [8] },
        manage: { roles: [], users: [7] },
    },
    members: [
        { id: 7, name: 'Lena Fischer', role: 'admin', inherited: false },
        { id: 8, name: 'Amir Haddad', role: 'mod', inherited: false },
        { id: 10, name: 'Sara Lindqvist', role: 'member', inherited: true },
    ],
    suppression: { enabled: true, available: true },
    warnings: [
        {
            code: 'contacts_wide_edit',
            message: 'Moderators can edit every contact this group can see.',
        },
    ],
    people,
};
// The suggested statement the settings page offers, as the server would hand it back.
const STATEMENT = [
    'This directory holds the details of people and organisations this group works with. By using it, you agree to the following.',
    'Record only what the work needs, with its source and the date. Leave out private matters such as health, beliefs or politics unless the work requires them, and keep records up to date.',
    'Choose a higher sensitivity level for anyone who could be harmed if their contact with us became known, and for anything said in confidence. When in doubt, choose the higher level. Never record anyone whose safety depends on staying unknown.',
    'Use these details only for the group’s work, and do not copy them elsewhere without the person’s consent or a group admin’s approval. You are responsible for what an AI assistant or app does with them on your behalf.',
    'Tell a group admin straight away if someone asks what we hold about them, or if a record may have reached the wrong people. Group admins and the people who run this site can see every record. Your access ends when you leave the group: do not keep copies.',
].join('\n\n');
const ADDED_PARAGRAPH =
    'Before adding someone, check whether they are already in the directory, and add to their record rather than starting a new one.';
const settingsFor = (scenario) => {
    const hour = new Date(Date.now() + 60 * 60 * 1000).toISOString().replace(/\.\d+Z$/, 'Z');
    if (scenario === 'agents-full')
        return {
            ...settings,
            api_access: 'full',
            api_full_until: hour,
            api_access_effective: 'full',
            warnings: [
                ...settings.warnings,
                {
                    code: 'agents_full',
                    message: 'Agents and connected apps can do everything their members may do.',
                },
            ],
        };
    if (scenario === 'agents-ended')
        return {
            ...settings,
            api_access: 'full',
            api_full_until: '2026-12-01T09:00:00Z',
            api_access_effective: 'read_write',
        };
    if (scenario === 'statement-on' || scenario === 'gate-admin')
        return {
            ...settings,
            statement: STATEMENT,
            statement_required: true,
            statement_version: 2,
        };
    return settings;
};
const accessFor = (required) => ({
    levels: [
        { id: 21, rank: 1, name: 'Restricted' },
        { id: 22, rank: 2, name: 'Confidential' },
    ],
    statement_required: required,
    statement_version: required ? 2 : 0,
    members: [
        {
            user_id: 8,
            name: 'Amir Haddad',
            role: 'mod',
            manager: true,
            view_rank: 2,
            edit_rank: 1,
            statement_accepted_at: required ? '2026-12-02T09:00:00Z' : null,
            statement_current: required,
        },
        {
            user_id: 7,
            name: 'Lena Fischer',
            role: 'admin',
            manager: true,
            view_rank: 4,
            edit_rank: 4,
            statement_accepted_at: required ? '2026-12-01T09:00:00Z' : null,
            statement_current: required,
        },
        {
            user_id: 10,
            name: 'Sara Lindqvist',
            role: 'member',
            manager: false,
            view_rank: 0,
            edit_rank: null,
            statement_accepted_at: required ? '2026-10-01T09:00:00Z' : null,
            statement_current: false,
        },
        {
            user_id: 11,
            name: 'Tariq Osei',
            role: 'member',
            manager: false,
            view_rank: null,
            edit_rank: null,
            statement_accepted_at: null,
            statement_current: false,
        },
    ],
    truncated: false,
});
const changes = {
    items: [
        {
            id: 3,
            object_type: 'contact',
            object_id: 5,
            object_name: 'Maria Rossi',
            action: 'update',
            changed_fields: ['notes', 'next_step_due'],
            via: 'app',
            user_id: 8,
            created_at: '2026-11-28 10:00:00',
        },
        {
            id: 2,
            object_type: 'label',
            object_id: 3,
            object_name: 'Sensitive',
            action: 'create',
            changed_fields: ['label'],
            via: 'agent',
            user_id: 41,
            created_at: '2026-11-20 10:00:00',
        },
        {
            id: 1,
            object_type: 'settings',
            object_id: null,
            object_name: null,
            action: 'access_cleared',
            changed_fields: ['audiences'],
            via: 'system',
            user_id: 0,
            created_at: '2026-11-02 10:00:00',
        },
    ],
    total: 3,
    page: 1,
    per_page: 30,
    has_more: false,
    people,
};

// Maria as a mirror of an official record: the source owns her details and her council role.
const officialPatch = () => ({
    official: {
        badge: 'IARF record',
        status: 'linked',
        scopes: ['Member groups', 'Partners'],
        owned: [
            'display_name',
            'emails',
            'phones',
            'website',
            'web_profiles',
            'country',
            'languages',
            'verified_month',
            'affiliations',
        ],
        url: 'https://rm.example/directory/geneva-circle/?from=private',
    },
    affiliations: record(false).affiliations.map((affiliation) =>
        affiliation.id === 11
            ? { ...affiliation, source: 'provider', role_title: 'Programme officer' }
            : { ...affiliation, source: '' },
    ),
});

// A steward of the official group: Maria's official details are written through, and the
// group's own records can be linked to IARF records or added there.
const STEWARD_OFFICIAL = { provider_name: 'IARF records', badge: 'IARF record', writable: true };
const stewardPatch = () => {
    const patch = officialPatch();
    return {
        ...patch,
        official: {
            ...patch.official,
            admin_only: false,
            writable: patch.official.owned.filter((field) => field !== 'affiliations'),
            can_remove: true,
        },
    };
};
const stewardHit = (patch) => ({
    type: 'entity',
    kind: 'organisation',
    organisation_name: '',
    country: 'CH',
    admin_only: false,
    emails: [],
    group: { held: false, sharing: '', sharing_id: null, contact_id: null },
    ...patch,
});
const stewardHits = () => [
    stewardHit({ id: '301', display_name: 'Geneva Riverstone Circle' }),
    stewardHit({
        id: '302',
        display_name: 'Riverstone Congregation',
        admin_only: true,
    }),
    stewardHit({
        id: '303',
        display_name: 'Riverstone Youth Forum',
        group: { held: true, sharing: '', sharing_id: null, contact_id: 46 },
    }),
];
const stewardView = (sharing, mayShare = false) => ({
    role: 'steward',
    may_share_admin_only: mayShare,
    provider_name: 'IARF records',
    badge: 'IARF record',
    writable: true,
    scopes: [
        { id: '7', label: 'UN Advocacy' },
        { id: '9', label: 'Peacebuilding' },
    ],
    reconcile: { status: 'ok', due: false, reconciled_at: '2026-12-07T09:30:00Z' },
    counts: { linked: 12 },
    sharing,
});

async function open(options = {}) {
    const {
        path: start = '',
        width = 1280,
        height = 800,
        scenario = 'editor',
        levels = 'two',
        dark = false,
        css = false,
        // The server's own refusal of an empty required statement, for a client that let it by.
        refuseStatement = false,
        // Whether the official group lets its stewards share member and individual records.
        mayShare = false,
        // Sharing rows the steward view starts with.
        stewardRows = [],
    } = options;
    const page = await browser.newPage({ viewport: { width, height }, locale: 'en-GB' });
    const errors = [];
    const requests = [];
    // Endpoints that answer with an outage while a test has added them.
    const failing = new Set();
    // Set by a test: the next label save is refused because a colleague changed the label first.
    const conflicting = new Set();
    page.on('pageerror', (error) => errors.push(String(error)));
    const reader = scenario === 'reader';
    const steward = scenario === 'steward';
    const rights =
        scenario === 'steward'
            ? { ...editorRights, steward: true }
            : scenario === 'reader'
              ? readerRights
              : scenario === 'manager'
                ? managerRights
                : scenario === 'editor-level'
                  ? plainEditorRights
                  : editorRights;
    // The record an editor raises: Restricted, which only a manager may lower again.
    const recordPatch =
        scenario === 'restricts-only'
            ? { can: { edit: true, restrict: true, loosen: false } }
            : scenario === 'restricts-saved'
              ? {
                    can: { edit: true, restrict: true, loosen: false },
                    restrictions: { view: { roles: ['moderators'], users: [] }, edit: null },
                }
              : scenario === 'editor-level'
                ? {
                      labels: [4, 21],
                      level: RESTRICTED,
                      restricted: true,
                      can: { edit: true, restrict: true, loosen: false },
                  }
                : scenario === 'official'
                  ? officialPatch()
                  : steward
                    ? stewardPatch()
                    : {};
    const official = scenario === 'official' || steward;
    let stewardSharing = [...stewardRows];
    let nextSharingId = 500;
    let proposals = 0;
    let labelState = labelItems(levels);
    let savedSettings = null;
    let statementVersion = ['gate', 'gate-changed', 'gate-admin'].includes(scenario) ? 2 : 0;
    // As the server does for a group admin: settings and access stay open before accepting.
    const openBeforeAccepting = (at) =>
        scenario === 'gate-admin' &&
        (at.endsWith('/contacts/settings') || at.endsWith('/contacts/access'));
    let accepted = 0;
    let creates = 0;
    let nextLabelId = 30;
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        const method = request.method();
        const raw = request.postData();
        const body = raw ? JSON.parse(raw) : null;
        requests.push({ method, url: request.url(), body, headers: request.headers() });
        const outage = {
            code: 'rest_unavailable',
            message: 'The server did not answer.',
            data: { status: 503 },
        };
        if (failing.has('search') && url.pathname.endsWith('/contacts/search'))
            return route.fulfill({ status: 503, json: outage });
        if (
            failing.has('record refused') &&
            method === 'GET' &&
            /\/contacts\/\d+$/.test(url.pathname)
        )
            return route.fulfill({
                status: 404,
                json: {
                    code: 'contact_not_found',
                    message: 'This contact is not available.',
                    data: { status: 404 },
                },
            });
        if (failing.has('record') && method === 'GET' && /\/contacts\/\d+$/.test(url.pathname))
            return route.fulfill({ status: 503, json: outage });
        if (failing.has('trash') && method === 'GET' && url.searchParams.has('trash'))
            return route.fulfill({ status: 503, json: outage });
        if (
            failing.has('labels') &&
            method === 'GET' &&
            url.pathname.endsWith('/groups/12/contact-labels')
        )
            return route.fulfill({ status: 503, json: outage });
        const at = url.pathname.replace('/wp-json/', '');
        const json = (data, status = 200) => route.fulfill({ status, json: data });
        if (scenario === 'missing' && at.startsWith('iarf/v1/groups/12/contacts'))
            return json(
                { code: 'rest_no_route', message: 'No route was found.', data: { status: 404 } },
                404,
            );
        if (at === 'buddypress/v1/groups/12/members')
            return json([
                { id: 8, name: 'Amir Haddad' },
                { id: 10, name: 'Sara Lindqvist' },
            ]);
        if (at === 'iarf/v1/groups/12/contacts/acknowledgement' && method === 'POST') {
            // The statement changed after the page loaded: the first answer carries the new one.
            if (scenario === 'gate-changed' && statementVersion === 2) {
                statementVersion = 3;
                return json(
                    {
                        code: 'contacts_statement_changed',
                        message: 'The statement has changed.',
                        data: {
                            status: 409,
                            statement: `${STATEMENT}\n\n${ADDED_PARAGRAPH}`,
                            version: 3,
                        },
                    },
                    409,
                );
            }
            accepted = body.version;
            return json({ accepted_version: body.version, accepted_at: '2026-12-05T10:00:00Z' });
        }
        if (
            statementVersion > 0 &&
            accepted < statementVersion &&
            at.startsWith('iarf/v1/groups/12/contact') &&
            !openBeforeAccepting(at)
        )
            return json(
                {
                    code: 'contacts_acknowledgement_required',
                    message: 'Accept the statement first.',
                    data: { status: 403, statement: STATEMENT, version: statementVersion },
                },
                403,
            );
        if (at === 'iarf/v1/groups/12/contacts' && method === 'GET') {
            const items = url.searchParams.get('trash')
                ? [
                      summary({
                          id: 60,
                          display_name: 'Old Press Desk',
                          deleted_at: '2026-11-25 09:00:00',
                      }),
                      ...(official
                          ? [
                                summary({
                                    id: 61,
                                    kind: 'organisation',
                                    display_name: 'Lakeside Fellowship',
                                    deleted_at: '2026-12-05 09:00:00',
                                    official: 'departed',
                                }),
                            ]
                          : []),
                  ]
                : official
                  ? contacts.map((item) => (item.id === 5 ? { ...item, official: 'linked' } : item))
                  : contacts;
            return json(
                steward
                    ? { ...listResponse(items, rights), official: STEWARD_OFFICIAL }
                    : listResponse(items, rights),
            );
        }
        if (at === 'iarf/v1/groups/12/contacts/search') {
            const text = String(body.search).toLowerCase();
            const items = contacts.filter(
                (item) =>
                    item.display_name.toLowerCase().includes(text) ||
                    item.affiliation?.organisation.display_name.toLowerCase().includes(text),
            );
            return json(
                listResponse(
                    body.kind ? items.filter((item) => item.kind === body.kind) : items,
                    editorRights,
                ),
            );
        }
        if (steward && at === 'iarf/v1/groups/12/contacts/official') {
            if (failing.has('steward view')) return route.fulfill({ status: 503, json: outage });
            return json(stewardView(stewardSharing, mayShare));
        }
        if (steward && at === 'iarf/v1/groups/12/contacts/official/search')
            // Each hit says how the group shares it now, as the server does.
            return json(
                stewardHits().map((hit) => {
                    const row = stewardSharing.find((item) => item.external_id === hit.id);
                    return row
                        ? { ...hit, group: { ...hit.group, sharing: row.mode, sharing_id: row.id } }
                        : hit;
                }),
            );
        if (steward && at === 'iarf/v1/groups/12/contacts/official/sharing') {
            if (body.contact_id) return json(stewardView(stewardSharing, mayShare));
            const hit = stewardHits().find((item) => item.id === body.external_id);
            stewardSharing = [
                ...stewardSharing,
                {
                    id: nextSharingId++,
                    mode: body.mode,
                    type: body.type,
                    external_id: body.external_id,
                    display_name: hit?.display_name ?? '',
                    linked: false,
                    admin_only: !!hit?.admin_only,
                    steward_shared: mayShare && !!hit?.admin_only && body.mode !== 'request',
                    reviewed_by: null,
                    reviewed_at: null,
                    created_by: { id: 1, name: 'Lena Fischer' },
                    created_at: '2026-12-07T10:00:00Z',
                    decided_by: null,
                    decided_at: null,
                    contact_id: null,
                },
            ];
            return json(stewardView(stewardSharing, mayShare));
        }
        const sharingAt = at.match(/^iarf\/v1\/groups\/12\/contacts\/official\/sharing\/(\d+)$/);
        if (steward && sharingAt && method === 'DELETE') {
            stewardSharing = stewardSharing.filter((row) => row.id !== Number(sharingAt[1]));
            return json(stewardView(stewardSharing, mayShare));
        }
        if (steward && at === 'iarf/v1/groups/12/contacts/20/official/link')
            return json({ ...record(false), id: 20, ...stewardPatch() });
        if (steward && at === 'iarf/v1/groups/12/contacts/20/official/propose') {
            proposals += 1;
            if (!body.confirm_new)
                return json(
                    {
                        code: 'contacts_official_duplicate',
                        message: 'IARF records may already have this record.',
                        data: { status: 409, matches: [stewardHits()[0]] },
                    },
                    409,
                );
            return json({ ...record(false), id: 20, ...stewardPatch() });
        }
        if (at === 'iarf/v1/groups/12/contacts/matches')
            return json({
                matches:
                    request.postDataJSON()?.name === 'Sam Okafor'
                        ? [{ id: 5, display_name: 'Sam Okafor', affiliation: null }]
                        : [],
                unavailable: false,
            });
        if (at === 'iarf/v1/groups/12/meetings') {
            const query = url.searchParams;
            const meeting = (id, title, start_at) => ({ id, title, start_at });
            const older = query.get('page') === '2';
            return route.fulfill({
                status: 200,
                contentType: 'application/json',
                headers: { 'X-IARF-Has-More': String(query.get('scope') === 'past' && !older) },
                body: JSON.stringify(
                    query.get('scope') === 'upcoming'
                        ? [meeting(901, 'Spring meeting', '2099-03-01T10:00:00Z')]
                        : older
                          ? [meeting(701, 'First meeting', '2019-03-01T10:00:00Z')]
                          : [meeting(801, 'Autumn meeting', '2026-10-01T10:00:00Z')],
                ),
            });
        }
        if (at === 'iarf/v1/groups/12/contacts/access')
            return json(accessFor(!!(savedSettings ?? settingsFor(scenario)).statement_required));
        if (at === 'iarf/v1/groups/12/contacts/settings') {
            if (method !== 'GET' && refuseStatement)
                return json(
                    {
                        code: 'contacts_statement_empty',
                        message: 'A required statement may not be empty.',
                        data: { status: 400 },
                    },
                    400,
                );
            // As the server does: a later read returns what was saved, at the new revision.
            if (method !== 'GET') {
                const current = savedSettings ?? settingsFor(scenario);
                const until =
                    body.api_full_for === 'hour'
                        ? new Date(Date.now() + 3600e3).toISOString()
                        : body.api_full_for === 'day'
                          ? new Date(Date.now() + 86400e3).toISOString()
                          : null;
                savedSettings = {
                    ...current,
                    revision: current.revision + 1,
                    guidance: body.guidance ?? current.guidance,
                    ...(body.api_access
                        ? {
                              api_access: body.api_access,
                              api_full_until: body.api_access === 'full' ? until : null,
                              api_access_effective: body.api_access,
                          }
                        : {}),
                    statement: body.statement ?? current.statement,
                    statement_required: body.statement_required ?? current.statement_required,
                    statement_version:
                        current.statement_version + (body.statement_ask_again ? 1 : 0),
                };
                if (body.statement_required === false) statementVersion = 0;
            }
            return json(savedSettings ?? settingsFor(scenario));
        }
        if (at === 'iarf/v1/groups/12/contacts' && method === 'POST') {
            creates += 1;
            if (scenario === 'create-retry' && creates === 1)
                return json(
                    {
                        code: 'contacts_storage_unavailable',
                        message: 'Contacts could not be saved just now.',
                        data: { status: 503 },
                    },
                    503,
                );
            return json({ id: 77, revision: 1, visible: true, record: null, notice: null });
        }
        if (at === 'iarf/v1/groups/12/contacts/5/entries' && method === 'POST')
            return json({
                ...entries(false).items[0],
                ...body,
                id: 95,
                level: body.level === 21 ? RESTRICTED : body.level === 22 ? CONFIDENTIAL : null,
            });
        if (at === 'iarf/v1/groups/12/contacts/5/entries') return json(entries(reader));
        if (/^iarf\/v1\/groups\/12\/contacts\/\d+\/entries$/.test(at))
            return json({ ...entries(reader), items: [], total: 0 });
        if (at === 'iarf/v1/groups/12/contacts/5' && method === 'PATCH') {
            if (scenario === 'conflict')
                return json(
                    {
                        code: 'contacts_conflict',
                        message: 'This contact has changed.',
                        data: { status: 409 },
                    },
                    409,
                );
            if (scenario === 'location-refused' && 'location' in body)
                return json(
                    {
                        code: 'contacts_invalid',
                        message: 'This place name is too long to keep.',
                        data: { status: 400, field: 'location' },
                    },
                    400,
                );
            if (scenario === 'address-refused' && body.emails)
                return json(
                    {
                        code: 'contacts_address_unavailable',
                        message:
                            'This address cannot be added here. A manager of this group’s contacts can tell you more.',
                        data: { status: 409 },
                    },
                    409,
                );
            return json({ ...record(false, recordPatch), ...body, revision: 5 });
        }
        if (/^iarf\/v1\/groups\/12\/contacts\/\d+$/.test(at)) {
            const id = Number(at.split('/').pop());
            if (id === 5) return json(record(reader, recordPatch));
            const item = contacts.find((contact) => contact.id === id);
            if (!item)
                return json(
                    {
                        code: 'contacts_not_found',
                        message: 'This does not exist, or you cannot see it.',
                        data: { status: 404 },
                    },
                    404,
                );
            const level = labelState.find((label) => label.id === item.level?.id);
            return json({
                ...record(reader),
                ...item,
                id,
                kind: item.kind,
                display_name: item.display_name,
                affiliations: [],
                emails: [],
                phones: [],
                web_profiles: [],
                languages: [],
                notes: '',
                contact_guidance: '',
                next_step: '',
                known_by: [],
                lead_user_id: null,
                links: [],
                sources: '',
                verified_month: '',
                website: '',
                location: '',
                country: '',
                who_can_see: {
                    ...record(reader).who_can_see,
                    labels: level ? [{ id: level.id, label: level.label, ...level.view }] : [],
                    kept_from_external: !!level?.kept_from_external,
                },
            });
        }
        const labelAt = at.match(/^iarf\/v1\/groups\/12\/contact-labels\/(\d+)$/);
        if (labelAt && method === 'DELETE') return json({ id: Number(labelAt[1]), deleted: true });
        // A delete answers the revision a restore needs. A restore brings the entry back.
        const entryAt = url.pathname.match(/\/contact-entries\/(\d+)(\/restore)?$/);
        if (entryAt && method === 'DELETE')
            return json({
                id: Number(entryAt[1]),
                deleted: true,
                revision: Number(body.expected_revision) + 1,
            });
        if (entryAt && method === 'POST' && entryAt[2])
            return json({ id: Number(entryAt[1]), revision: Number(body.expected_revision) + 1 });
        if (
            conflicting.has('entry') &&
            method === 'PATCH' &&
            /\/contact-entries\/\d+$/.test(url.pathname)
        ) {
            conflicting.delete('entry');
            return json(
                {
                    code: 'contacts_conflict',
                    message: 'Someone else changed this entry meanwhile.',
                    data: { status: 409 },
                },
                409,
            );
        }
        if (labelAt && method === 'PATCH') {
            const label = labelState.find((item) => item.id === Number(labelAt[1]));
            if (conflicting.has('taken'))
                return json(
                    {
                        code: 'contacts_label_exists',
                        message: 'This group already has a label with that name.',
                        data: { status: 409 },
                    },
                    409,
                );
            const conflict = {
                code: 'contacts_conflict',
                message: 'Someone else changed this label meanwhile.',
                data: { status: 409 },
            };
            if (conflicting.has('label')) {
                conflicting.delete('label');
                labelState = labelState.map((item) =>
                    item.id === label.id
                        ? {
                              ...item,
                              label: 'Press, as edited elsewhere',
                              revision: item.revision + 1,
                          }
                        : item,
                );
                return json(conflict, 409);
            }
            if (body.expected_revision !== label.revision) return json(conflict, 409);
            return json({ ...label, ...body, revision: label.revision + 1 });
        }
        if (at === 'iarf/v1/groups/12/contacts/61/restore' && method === 'POST')
            return json({
                ...record(false),
                id: 61,
                kind: 'organisation',
                display_name: 'Lakeside Fellowship',
                official: { ...officialPatch().official, status: 'remembered', owned: [] },
                notice: 'Restored as the group’s own record. Its official details were removed.',
            });
        if (at === 'iarf/v1/groups/12/contacts/60/restore' && method === 'POST')
            return json({ ...record(false), id: 60, display_name: 'Old Press Desk' });
        if (at === 'iarf/v1/groups/12/contact-labels' && method === 'POST') {
            const created = {
                rank: 0,
                view: null,
                edit: null,
                kept_from_external: false,
                default_person: false,
                default_organisation: false,
                ...body,
                id: nextLabelId++,
                count: 0,
                revision: 1,
            };
            created.restricting = !!(created.view || created.edit || created.kept_from_external);
            labelState = [...labelState, created];
            return json(created);
        }
        if (at === 'iarf/v1/groups/12/contact-labels') return json({ items: labelState, people });
        if (at === 'iarf/v1/groups/12/contact-changes') {
            const via = url.searchParams.get('via');
            return json(
                via === 'external'
                    ? {
                          ...changes,
                          items: changes.items.filter((item) =>
                              ['agent', 'api'].includes(item.via),
                          ),
                          total: 1,
                      }
                    : changes,
            );
        }
        return json({ code: 'rest_no_route', message: 'No route.', data: { status: 404 } }, 404);
    });
    await page.goto(
        `${origin}/?path=${encodeURIComponent(start)}&mode=${dark ? 'dark' : 'light'}&css=${css ? 1 : 0}`,
    );
    return { page, errors, requests, failing, conflicting };
}

const sent = (requests, method, ending) =>
    requests.filter(
        (request) => request.method === method && request.url.split('?')[0].endsWith(ending),
    );

test('the list renders and searches by POST, never with the search text in a URL', async () => {
    const { page, errors, requests } = await open();
    try {
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toBeVisible();
        await expect(page.getByText('5 contacts', { exact: true })).toBeVisible();
        await expect(
            page.getByRole('link', { name: /Amina Haddad/ }).getByText('Limited to some people'),
        ).toHaveCount(1);
        await page
            .getByPlaceholder('Search by name, organisation, email, role or label')
            .fill('Geneva');
        await expect(page.getByText('2 contacts match', { exact: true })).toBeVisible();
        const search = requests.find((request) => request.url.includes('/contacts/search'));
        assert.equal(search.method, 'POST');
        assert.equal(search.body.search, 'Geneva');
        assert.ok(
            requests.every((request) => !/geneva/i.test(request.url)),
            'no search text in any URL',
        );
        await expect(page.getByRole('link', { name: /Tomás Ortega/ })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a record shows its sections and who can see it', async () => {
    const { page, errors } = await open({ path: '/5' });
    try {
        await expect(page.getByRole('heading', { name: 'Maria Rossi' })).toBeVisible();
        for (const name of [
            'Get in touch',
            'Follow-up',
            'Notes',
            'Organisations',
            'Labels',
            'History',
            'Links',
            'Sources',
            'Who can see this',
        ])
            await expect(page.getByRole('heading', { name, exact: true })).toBeVisible();
        await expect(page.getByText('Everyone in this group who can see contacts.')).toBeVisible();
        await expect(
            page.getByText(
                'Group admins and contacts managers always see everything, and so can site administrators.',
            ),
        ).toBeVisible();
        await expect(page.getByText('(former member)')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Choose a new lead' })).toBeVisible();
        await expect(page.getByText('Talked about the spring exchange.')).toBeVisible();
        const sections = await page.locator('article section h3').allTextContents();
        assert.equal(sections.at(-1), 'Who can see this');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('quick add posts a first entry in the member’s words, and a retry keeps its key', async () => {
    const { page, errors, requests } = await open({ scenario: 'create-retry' });
    try {
        await page.getByRole('button', { name: 'Add contact' }).click();
        await page.getByRole('menuitem', { name: 'Quick add' }).click();
        const name = page.getByLabel('Name', { exact: true });
        await expect(name).toBeFocused();
        await name.fill('Noor Rahman');
        await page.getByRole('combobox', { name: 'Organisation' }).fill('Geneva');
        await page.getByRole('option', { name: 'Geneva Riverstone Interfaith Circle' }).click();
        await page.getByLabel('Where you met').fill('Geneva interfaith forum');
        await page.getByLabel('Note').fill('Runs the youth choir');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByText('Contacts could not be saved just now.')).toBeVisible();
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/77'),
        );
        const creates = requests.filter(
            (request) =>
                request.method === 'POST' &&
                request.url.split('?')[0].endsWith('/groups/12/contacts'),
        );
        assert.equal(creates.length, 2);
        assert.deepEqual(creates[1].body, {
            kind: 'person',
            display_name: 'Noor Rahman',
            affiliations: [{ organisation_id: 20, is_current: true }],
            first_entry: {
                occurred_on: creates[1].body.first_entry.occurred_on,
                kind: 'event',
                summary: 'Geneva interfaith forum\nRuns the youth choir',
            },
        });
        assert.match(creates[0].headers['idempotency-key'], /^[0-9a-f-]{36}$/);
        assert.equal(creates[1].headers['idempotency-key'], creates[0].headers['idempotency-key']);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('editing sends only the changed fields with the revision', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit' });
    try {
        const notes = page.getByRole('textbox', { name: 'Notes' });
        await notes.fill(
            'Met at the Geneva interfaith forum in October.\nWants the spring report.',
        );
        await page.getByRole('button', { name: 'Save changes' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/address-book/5'),
        );
        const patch = requests.find((request) => request.method === 'PATCH');
        assert.deepEqual(patch.body, {
            notes: 'Met at the Geneva interfaith forum in October.\nWants the spring report.',
            expected_revision: 4,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a refusal for a field with no line of its own is said in the footer', async () => {
    const { page, errors } = await open({ path: '/5/edit', scenario: 'location-refused' });
    try {
        await page.getByRole('textbox', { name: 'Location' }).fill('Lausanne, Vaud, Switzerland');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(
            page.getByText('This place name is too long to keep.', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Some details need another look.', { exact: true }),
        ).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('text fields stop at the length the server keeps', async () => {
    const { page, errors } = await open({ path: '/5/edit' });
    try {
        await expect(page.getByRole('textbox', { name: 'Location' })).toHaveAttribute(
            'maxlength',
            '190',
        );
        await expect(page.getByRole('textbox', { name: 'Notes' })).toHaveAttribute(
            'maxlength',
            '20000',
        );
        await expect(page.getByRole('textbox', { name: 'Email address' }).first()).toHaveAttribute(
            'maxlength',
            '190',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the month of the last check is chosen from a month and a year', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit' });
    try {
        await page.getByRole('combobox', { name: 'Month' }).selectOption('03');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/address-book/5'),
        );
        const patch = requests.find((request) => request.method === 'PATCH');
        assert.deepEqual(patch.body, { verified_month: '2026-03', expected_revision: 4 });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an address that cannot be recorded is said under the addresses, not as a conflict', async () => {
    const { page, errors, requests } = await open({
        path: '/5/edit',
        scenario: 'address-refused',
    });
    try {
        await page
            .getByRole('textbox', { name: 'Email address' })
            .first()
            .fill('new.address@example.org');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(
            page.getByText('This address cannot be added here.', { exact: false }),
        ).toBeVisible();
        await expect(
            page.getByText('Someone else changed this contact', { exact: false }),
        ).toHaveCount(0);
        assert.equal(requests.filter((request) => request.method === 'PATCH').length, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a typed organisation that was not picked stops the save, and the field says so', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit' });
    try {
        await page
            .getByRole('button', { name: 'Change Geneva Riverstone Interfaith Circle' })
            .click();
        await page.getByRole('combobox', { name: 'Organisation' }).fill('Meridian');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(
            page.getByRole('alert').filter({
                hasText: 'Pick a name from the list before saving, or clear the field.',
            }),
        ).toBeVisible();
        assert.equal(requests.filter((request) => request.method === 'PATCH').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('abandoning a change of organisation keeps the one on the record', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit' });
    try {
        await page.getByRole('textbox', { name: 'Notes' }).fill('Kept the same organisation.');
        await page
            .getByRole('button', { name: 'Change Geneva Riverstone Interfaith Circle' })
            .click();
        await page.getByRole('combobox', { name: 'Organisation' }).press('Escape');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect.poll(() => requests.filter((r) => r.method === 'PATCH').length).toBe(1);
        // The organisation was never changed, so the save does not send the affiliations at all.
        assert.deepEqual(requests.find((r) => r.method === 'PATCH').body, {
            notes: 'Kept the same organisation.',
            expected_revision: 4,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an organisation picked from the list is saved on the affiliation', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit' });
    try {
        await page
            .getByRole('button', { name: 'Change Geneva Riverstone Interfaith Circle' })
            .click();
        await page.getByRole('combobox', { name: 'Organisation' }).fill('Meridian');
        await page.getByRole('option', { name: 'Meridian Fellowship of Faiths' }).click();
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect.poll(() => requests.filter((r) => r.method === 'PATCH').length).toBe(1);
        const body = requests.find((r) => r.method === 'PATCH').body;
        assert.equal(body.affiliations.find((item) => item.id === 11).organisation_id, 46);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a lead typed but not picked stops the save, and the field says so', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit' });
    try {
        // A single picker that holds a person shows the person, so the lead is removed before typing.
        await page
            .getByRole('list', { name: 'Lead' })
            .getByRole('button', { name: /^Remove /u })
            .click();
        await page.getByRole('combobox', { name: 'Lead' }).fill('Meridian');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(
            page.getByRole('alert').filter({
                hasText: 'Pick a name from the list before saving, or clear the field.',
            }),
        ).toBeVisible();
        assert.equal(requests.filter((request) => request.method === 'PATCH').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a participant typed but not picked stops the save of a history entry', async () => {
    const { page, errors, requests } = await open({ path: '/5' });
    try {
        await page
            .locator('li')
            .filter({ hasText: 'Talked about the spring exchange.' })
            .first()
            .getByRole('button', { name: 'Edit', exact: true })
            .click();
        await page.getByRole('combobox', { name: 'Members who took part' }).fill('Meridian');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page.getByRole('alert').filter({
                hasText: 'Pick a name from the list before saving, or clear the field.',
            }),
        ).toBeVisible();
        assert.equal(
            requests.filter(
                (request) =>
                    request.method === 'PATCH' && request.url.includes('/contact-entries/90'),
            ).length,
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a contact changed and not saved asks before the form is left', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit' });
    try {
        const notes = page.getByRole('textbox', { name: 'Notes' });
        await notes.fill('Not saved yet.');
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog.getByText('Your changes have not been saved.')).toBeVisible();
        // Staying keeps the form and the words in it.
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(notes).toHaveValue('Not saved yet.');
        assert.ok(
            await page.evaluate(() =>
                window.fixtureRouter.state.location.pathname.endsWith('/5/edit'),
            ),
        );
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        await dialog.getByRole('button', { name: 'Leave without saving', exact: true }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/address-book/5'),
        );
        assert.equal(requests.filter((request) => request.method === 'PATCH').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an entry changed and not saved asks before Cancel discards it', async () => {
    const { page, errors } = await open({ path: '/5' });
    try {
        await page
            .locator('li')
            .filter({ hasText: 'Talked about the spring exchange.' })
            .first()
            .getByRole('button', { name: 'Edit', exact: true })
            .click();
        const what = page.getByRole('textbox', { name: 'What happened' });
        await what.fill('Half written thought');
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog.getByText('Your changes have not been saved.')).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(what).toHaveValue('Half written thought');
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        await dialog.getByRole('button', { name: 'Leave without saving', exact: true }).click();
        await expect(page.getByRole('textbox', { name: 'What happened' })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('closing a quick add with a name typed in it asks first', async () => {
    const { page, errors, requests } = await open({});
    try {
        await page.getByRole('button', { name: 'Add contact' }).click();
        await page.getByRole('menuitem', { name: 'Quick add' }).click();
        const name = page.getByLabel('Name', { exact: true });
        await name.fill('Noor Rahman');
        await page.getByRole('button', { name: 'Close', exact: true }).click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog.getByText('Your changes have not been saved.')).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(name).toHaveValue('Noor Rahman');
        assert.equal(requests.filter((request) => request.method === 'POST').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('quick add points to somebody of the same name who is already there', async () => {
    const { page, errors } = await open({});
    try {
        await page.getByRole('button', { name: 'Add contact' }).click();
        await page.getByRole('menuitem', { name: 'Quick add' }).click();
        const form = page.getByRole('region', { name: 'Quick add' });
        await form.getByLabel('Name', { exact: true }).fill('Noor Rahman');
        await expect(form.getByText('Already in contacts?')).toHaveCount(0);
        await form.getByLabel('Name', { exact: true }).fill('Sam Okafor');
        await expect(form.getByText('Already in contacts?')).toBeVisible();
        await expect(form.getByRole('link', { name: 'Sam Okafor' })).toHaveAttribute(
            'href',
            /\/address-book\/5$/,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a contact can be linked to an upcoming meeting and to one from years ago', async () => {
    const { page, errors, requests } = await open({ path: '/5' });
    try {
        await page.getByRole('button', { name: 'Add a link' }).click();
        await page.getByLabel('Link to', { exact: true }).selectOption('meeting');
        const meetings = page.getByLabel('Meeting', { exact: true });
        await expect(meetings.locator('option')).toHaveText([
            'Choose a meeting',
            /^Spring meeting/,
            /^Autumn meeting/,
        ]);
        await page.getByRole('button', { name: 'Load older meetings' }).click();
        await expect(meetings.locator('option').last()).toHaveText(/^First meeting/);
        await expect(page.getByRole('button', { name: 'Load older meetings' })).toHaveCount(0);
        await meetings.selectOption('701');
        await page.getByRole('button', { name: 'Add link', exact: true }).click();
        await expect
            .poll(() => requests.find((request) => request.method === 'POST')?.body)
            .toMatchObject({ target_type: 'meeting', target_ref: '701' });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Add to history from the top of a record puts the cursor in the new entry', async () => {
    const { page, errors } = await open({ path: '/5' });
    try {
        await page.getByRole('button', { name: 'Add to history', exact: true }).first().click();
        await expect(page.getByLabel('Date', { exact: true })).toBeFocused();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('widening who can add and edit asks first; Cancel sends nothing and Save sends it', async () => {
    const { page, errors, requests } = await open({ path: '/settings' });
    const writes = () =>
        requests.filter(
            (request) => request.method !== 'GET' && request.url.includes('/contacts/settings'),
        );
    try {
        await page
            .getByRole('group', { name: 'Who can add and edit' })
            .getByRole('checkbox', { name: 'All members who can see contacts' })
            .check();
        await page.getByRole('button', { name: 'Save settings' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog.getByText('Let more people in?', { exact: true })).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(dialog).toHaveCount(0);
        assert.equal(writes().length, 0);

        await page.getByRole('button', { name: 'Save settings' }).click();
        await dialog.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByText('Settings saved.')).toBeVisible();
        assert.equal(writes().length, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a new organisation is offered once the search has run, and Enter does not pick it', async () => {
    const { page, errors } = await open({});
    try {
        await page.getByRole('button', { name: 'Add contact' }).click();
        await page.getByRole('menuitem', { name: 'Quick add' }).click();
        const organisation = page.getByRole('combobox', { name: 'Organisation' });
        await organisation.fill('Meridian Peace Lab');
        const offer = page.getByRole('option', {
            name: "Add 'Meridian Peace Lab' as a new organisation",
        });
        await expect(page.getByText('Nothing matches.')).toBeVisible();
        await expect(offer).toBeVisible();
        await organisation.press('Enter');
        await expect(page.getByText('(new organisation)')).toHaveCount(0);
        await organisation.press('ArrowDown');
        await organisation.press('Enter');
        await expect(
            page.getByText('Meridian Peace Lab (new organisation)', { exact: true }),
        ).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a steward who cannot be offered the options for IARF records is told so, and can try again', async () => {
    const { page, errors, failing } = await open({ path: '/20', scenario: 'steward' });
    try {
        failing.add('steward view');
        await page.getByRole('button', { name: 'More actions' }).click();
        await page.getByRole('menuitem', { name: 'Add to IARF records…' }).click();
        const failure = page.getByRole('alert').filter({
            hasText: 'The options for proposing a record could not be loaded.',
        });
        await expect(failure).toBeVisible();
        failing.delete('steward view');
        await failure.getByRole('button', { name: 'Try again' }).click();
        await expect(failure).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a language that is not in a short list can be chosen by its name', async () => {
    const { page, errors } = await open({ path: '/5/edit' });
    try {
        const languages = page.getByLabel('Languages', { exact: true });
        await languages.fill('Hausa');
        await languages.press('Enter');
        await expect(page.getByText('Hausa', { exact: true })).toBeVisible();
        await expect(
            page.getByText('Choose a language from the list', { exact: false }),
        ).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a search that could not be run says so, and offers no new organisation', async () => {
    const { page, failing } = await open({});
    try {
        await page.getByRole('button', { name: 'Add contact' }).click();
        await page.getByRole('menuitem', { name: 'Quick add' }).click();
        failing.add('search');
        await page.getByRole('combobox', { name: 'Organisation' }).fill('Meridian Peace Lab');
        await expect(
            page.getByText('The search could not be run. Try typing the name again.'),
        ).toBeVisible();
        await expect(page.getByText('Nothing matches.')).toHaveCount(0);
        await expect(page.getByRole('option', { name: /as a new organisation/ })).toHaveCount(0);
    } finally {
        await page.close();
    }
});

test('a search that fails keeps the list and the search text on screen', async () => {
    const { page, errors, failing } = await open();
    try {
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toBeVisible();
        failing.add('search');
        const box = page.getByPlaceholder('Search by name, organisation, email, role or label');
        await box.fill('Geneva');
        await expect(page.getByText('The server did not answer.', { exact: true })).toBeVisible();
        await expect(box).toHaveValue('Geneva');
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toBeVisible();
        await expect(page.getByText('Something went wrong', { exact: true })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a record that fails to reload stays on screen, with the failure above it', async () => {
    const { page, errors, failing } = await open({ path: '/5' });
    try {
        const record = page.locator('article').getByText('Maria Rossi');
        await expect(record.first()).toBeVisible();
        failing.add('record');
        await page.evaluate(() => window.fixtureQueryClient.invalidateQueries());
        await expect(page.getByText('The server did not answer.', { exact: true })).toBeVisible();
        await expect(record.first()).toBeVisible();
        await expect(page.getByText('Something went wrong', { exact: true })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a record the server no longer shows to this member leaves the screen', async () => {
    const { page, errors, failing } = await open({ path: '/5' });
    try {
        await expect(page.locator('article').getByText('Maria Rossi').first()).toBeVisible();
        failing.add('record refused');
        await page.evaluate(() => window.fixtureQueryClient.invalidateQueries());
        await expect(page.getByText('This contact is not available.')).toBeVisible();
        await expect(page.locator('article')).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a trash that fails to reload stays on screen, with the failure above it', async () => {
    const { page, errors, failing } = await open({ path: '/trash' });
    try {
        await expect(page.getByText('Old Press Desk')).toBeVisible();
        failing.add('trash');
        await page.evaluate(() => window.fixtureQueryClient.invalidateQueries());
        await expect(page.getByText('The server did not answer.', { exact: true })).toBeVisible();
        await expect(page.getByText('Old Press Desk')).toBeVisible();
        await expect(page.getByText('Something went wrong', { exact: true })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('labels that fail to reload stay on screen, with the failure above them', async () => {
    const { page, errors, failing } = await open({ path: '/labels' });
    try {
        await expect(page.getByRole('heading', { name: 'Labels', exact: true })).toBeVisible();
        failing.add('labels');
        await page.evaluate(() => window.fixtureQueryClient.invalidateQueries());
        await expect(page.getByText('The server did not answer.', { exact: true })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Labels', exact: true })).toBeVisible();
        await expect(page.getByText('Something went wrong', { exact: true })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a conflict keeps what the member typed', async () => {
    const { page, errors } = await open({ path: '/5/edit', scenario: 'conflict' });
    try {
        const notes = page.getByRole('textbox', { name: 'Notes' });
        await notes.fill('My unsaved words');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(
            page.getByText('Someone else changed this contact while you were editing.', {
                exact: false,
            }),
        ).toBeVisible();
        await expect(notes).toHaveValue('My unsaved words');
        assert.ok(
            await page.evaluate(() =>
                window.fixtureRouter.state.location.pathname.endsWith('/5/edit'),
            ),
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('after a conflict, a label opens again with the current name and revision', async () => {
    const { page, errors, requests, conflicting } = await open({ path: '/labels' });
    const saves = () =>
        requests.filter(
            (request) =>
                request.method === 'PATCH' &&
                request.url.split('?')[0].endsWith('/contact-labels/5'),
        );
    try {
        conflicting.add('label');
        await page.getByRole('button', { name: /^Press/ }).click();
        await page.getByRole('checkbox', { name: 'Apply to every new person' }).check();
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page.getByText('Someone else changed this label meanwhile.', { exact: false }),
        ).toBeVisible();
        // Close it and open it again, as the message asks: the list now shows the colleague's name.
        await page.getByRole('button', { name: /^Press/ }).click();
        await page.getByRole('button', { name: /as edited elsewhere/ }).click();
        await page.getByRole('checkbox', { name: 'Apply to every new person' }).check();
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect.poll(() => saves().length).toBe(2);
        assert.equal(saves()[1].body.expected_revision, 2);
        await expect(
            page.getByText('Someone else changed this label meanwhile.', { exact: false }),
        ).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a label name already in use is said under the name, not as a conflict', async () => {
    const { page, errors, conflicting } = await open({ path: '/labels' });
    try {
        conflicting.add('taken');
        await page.getByRole('button', { name: /^Press/ }).click();
        await page.getByRole('textbox', { name: 'Name' }).fill('Donors');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page.getByText('This group already has a label with that name.', { exact: false }),
        ).toBeVisible();
        await expect(
            page.getByText('Someone else changed this label', { exact: false }),
        ).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

const contactReads = (requests) =>
    requests.filter(
        (request) => request.method === 'GET' && request.url.split('?')[0].endsWith('/contacts/5'),
    ).length;

test('a conflict on the details fetches the contact again and keeps the typed words', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit', scenario: 'conflict' });
    try {
        const notes = page.getByRole('textbox', { name: 'Notes' });
        await notes.fill('My unsaved words');
        const before = contactReads(requests);
        await page.getByRole('button', { name: 'Save changes' }).click();
        await expect(
            page.getByText('Someone else changed this contact while you were editing.', {
                exact: false,
            }),
        ).toBeVisible();
        await expect.poll(() => contactReads(requests)).toBeGreaterThan(before);
        await expect(notes).toHaveValue('My unsaved words');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a limit a non-manager has not saved yet can be taken off again', async () => {
    const { page, errors } = await open({ path: '/5', scenario: 'restricts-only' });
    try {
        await page.getByRole('button', { name: 'Limit who can see or edit this contact' }).click();
        const see = page.getByRole('checkbox', { name: 'Only some people can see this contact' });
        await see.check();
        await expect(see).toBeEnabled();
        await expect(page.getByText('Only a manager can undo this.', { exact: true })).toHaveCount(
            0,
        );
        await see.uncheck();
        await expect(see).not.toBeChecked();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a limit already saved can only be changed by a manager', async () => {
    const { page, errors } = await open({ path: '/5', scenario: 'restricts-saved' });
    try {
        await expect(
            page.getByRole('button', { name: 'Limit who can see or edit this contact' }),
        ).toHaveCount(0);
        await expect(
            page.getByText('Only a manager can change or lift this limit.', { exact: true }),
        ).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a conflict on the limits fetches the contact again', async () => {
    const { page, errors, requests } = await open({ path: '/5', scenario: 'conflict' });
    try {
        await page.getByRole('button', { name: 'Limit who can see or edit this contact' }).click();
        await page.getByRole('checkbox', { name: 'Only some people can see this contact' }).check();
        const before = contactReads(requests);
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page.getByText('Someone else changed this contact meanwhile.', { exact: false }),
        ).toBeVisible();
        await expect.poll(() => contactReads(requests)).toBeGreaterThan(before);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a conflict on a history entry fetches the contact again and keeps the typed text', async () => {
    const { page, errors, requests, conflicting } = await open({ path: '/5' });
    try {
        conflicting.add('entry');
        await page
            .locator('li')
            .filter({ hasText: 'Talked about the spring exchange.' })
            .first()
            .getByRole('button', { name: 'Edit', exact: true })
            .click();
        const what = page.getByRole('textbox', { name: 'What happened' });
        await what.fill('My unsaved words');
        const before = contactReads(requests);
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page.getByText('Someone else changed this entry while you were editing.', {
                exact: false,
            }),
        ).toBeVisible();
        await expect.poll(() => contactReads(requests)).toBeGreaterThan(before);
        await expect(what).toHaveValue('My unsaved words');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a deleted history entry comes back with Undo, sent with the revision the delete gave', async () => {
    const { page, errors, requests } = await open({ path: '/5' });
    try {
        await page
            .locator('li')
            .filter({ hasText: 'Talked about the spring exchange.' })
            .first()
            .getByRole('button', { name: 'Delete', exact: true })
            .click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Delete', exact: true })
            .click();
        await expect(page.getByText('History entry deleted.', { exact: true })).toBeVisible();
        const removal = sent(requests, 'DELETE', '/contact-entries/90')[0];
        assert.deepEqual(removal.body, { expected_revision: 1 });

        const before = contactReads(requests);
        await page.getByRole('button', { name: 'Undo', exact: true }).click();
        await expect
            .poll(() => sent(requests, 'POST', '/contact-entries/90/restore').length)
            .toBe(1);
        assert.deepEqual(sent(requests, 'POST', '/contact-entries/90/restore')[0].body, {
            expected_revision: 2,
        });
        await expect.poll(() => contactReads(requests)).toBeGreaterThan(before);
        await expect(page.getByText('The entry could not be restored.')).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a member who may only read sees no edit controls', async () => {
    const { page, errors } = await open({ path: '/5', scenario: 'reader' });
    try {
        await expect(page.getByRole('heading', { name: 'Maria Rossi' })).toBeVisible();
        await expect(page.getByText('Talked about the spring exchange.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add contact' })).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Edit' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Add to history' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Edit' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Add a link' })).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Choose a new lead' })).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Limit who can see or edit this contact' }),
        ).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a manager who is not a group admin cannot delete a label kept from agents', async () => {
    const { page, errors, requests } = await open({ path: '/labels', scenario: 'manager' });
    try {
        await page.getByRole('button', { name: /^Sensitive/ }).click();
        await expect(page.getByText('Only a group admin can change this.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Delete label' })).toHaveCount(0);
        await page.getByRole('button', { name: /^Funders/ }).click();
        await page.getByRole('button', { name: 'Delete label' }).click();
        const dialog = page.getByRole('alertdialog');
        await expect(
            dialog.getByText('The label is removed from every contact that has it.'),
        ).toBeVisible();
        await dialog.getByRole('button', { name: 'Delete label' }).click();
        await expect
            .poll(() =>
                requests.find(
                    (request) =>
                        request.method === 'DELETE' &&
                        request.url.split('?')[0].endsWith('/contact-labels/4'),
                ),
            )
            .toBeTruthy();
        const removal = requests.find(
            (request) =>
                request.method === 'DELETE' &&
                request.url.split('?')[0].endsWith('/contact-labels/4'),
        );
        assert.deepEqual(removal.body, { expected_revision: 1 });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a label edit sends only the changed rules and says who is left with nobody chosen', async () => {
    const { page, errors, requests } = await open({ path: '/labels' });
    try {
        await page.getByRole('button', { name: /^Press/ }).click();
        await page.getByRole('checkbox', { name: 'Only these people can edit them' }).check();
        await expect(
            page.getByText('With nobody chosen, only managers can edit them.'),
        ).toBeVisible();
        await page.getByRole('checkbox', { name: 'Apply to every new person' }).check();
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect
            .poll(() =>
                requests.find(
                    (request) =>
                        request.method === 'PATCH' &&
                        request.url.split('?')[0].endsWith('/contact-labels/5'),
                ),
            )
            .toBeTruthy();
        const save = requests.find(
            (request) =>
                request.method === 'PATCH' &&
                request.url.split('?')[0].endsWith('/contact-labels/5'),
        );
        assert.deepEqual(save.body, {
            edit: { roles: [], users: [] },
            default_person: true,
            expected_revision: 1,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the trash restores a contact', async () => {
    const { page, errors, requests } = await open({ path: '/trash' });
    try {
        await expect(page.getByText('Old Press Desk')).toBeVisible();
        await page.getByRole('button', { name: 'Restore' }).click();
        await expect(page.getByText('Restored.', { exact: true })).toBeVisible();
        assert.ok(
            requests.some(
                (request) =>
                    request.method === 'POST' &&
                    request.url.split('?')[0].endsWith('/contacts/60/restore'),
            ),
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the settings form sends its revision', async () => {
    const { page, errors, requests } = await open({ path: '/settings' });
    try {
        await expect(
            page.getByText('Moderators can edit every contact this group can see.'),
        ).toBeVisible();
        await page
            .getByRole('textbox', { name: 'Guidance for contributors' })
            .fill('Only people we have met.');
        await page.getByRole('radio', { name: /^Add and edit/ }).check();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByText('Settings saved.')).toBeVisible();
        // The settings are read again at the new revision; the confirmation stays.
        await expect
            .poll(
                () =>
                    requests.filter(
                        (request) =>
                            request.method === 'GET' && request.url.includes('/contacts/settings'),
                    ).length,
            )
            .toBeGreaterThan(1);
        await page.waitForTimeout(300);
        await expect(page.getByText('Settings saved.')).toBeVisible();
        const patch = requests.find((request) => request.method === 'PATCH');
        assert.equal(patch.body.expected_revision, 3);
        assert.equal(patch.body.guidance, 'Only people we have met.');
        assert.equal(patch.body.api_access, 'read_write');
        assert.deepEqual(patch.body.audiences.edit, { roles: ['moderators'], users: [8] });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a 404 from the list shows that contacts are not available', async () => {
    const { page, errors } = await open({ scenario: 'missing' });
    try {
        await expect(
            page.getByRole('heading', { name: 'Contacts are not available here.' }),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add contact' })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('list rows carry their level, with the lock for a level kept from agents', async () => {
    const { page, errors } = await open();
    try {
        const tomas = page.getByRole('link', { name: /Tomás Ortega/ });
        await expect(tomas.getByText('Restricted', { exact: true })).toBeVisible();
        // The level already says the record is limited, so the generic lock is not repeated.
        await expect(tomas.getByText('Limited to some people')).toHaveCount(0);
        await expect(tomas.getByText('Kept from agents and connected apps')).toHaveCount(0);
        const council = page.getByRole('link', { name: /Meridian Fellowship of Faiths/ });
        await expect(council.getByText('Confidential', { exact: true })).toBeVisible();
        await expect(council.getByText('Kept from agents and connected apps')).toHaveCount(1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a record names its level by the title and in who can see it', async () => {
    const { page, errors } = await open({ path: '/46' });
    try {
        const title = page.getByRole('heading', {
            name: /Meridian Fellowship of Faiths/,
            level: 2,
        });
        await expect(title.getByText('Confidential', { exact: true })).toBeVisible();
        await expect(page.getByText('Sensitivity: Confidential.')).toBeVisible();
        await expect(
            page.getByText(
                'Each level includes the one below: someone who cannot see Restricted records cannot see Confidential ones either.',
            ),
        ).toBeVisible();
        // The level is not listed again among the ordinary labels.
        await expect(page.getByRole('heading', { name: 'Labels', exact: true })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a new person starts at the default level, and lower levels are closed', async () => {
    const { page, errors, requests } = await open({ path: '/new', levels: 'default-person' });
    try {
        const control = page.getByRole('radiogroup', { name: 'Sensitivity' });
        await expect(control.getByRole('radio', { name: 'Restricted' })).toBeChecked();
        await expect(control.getByRole('radio', { name: 'General' })).toBeDisabled();
        await expect(control.getByRole('radio', { name: 'Confidential' })).toBeEnabled();
        await expect(page.getByText('New people start at Restricted in this group.')).toBeVisible();
        await expect(
            page.getByText("Only Amir Haddad and the group's admins and managers will see this."),
        ).toBeVisible();
        // Organisations have no default here: General opens, and returning to a person restores it.
        await page.getByRole('radio', { name: 'An organisation' }).check();
        await expect(control.getByRole('radio', { name: 'General' })).toBeChecked();
        await expect(page.getByText('New people start at Restricted in this group.')).toHaveCount(
            0,
        );
        await page.getByRole('radio', { name: 'A person' }).check();
        await expect(control.getByRole('radio', { name: 'Restricted' })).toBeChecked();
        // Ranked labels are never offered as ordinary labels.
        await expect(page.getByRole('checkbox', { name: /^Restricted/ })).toHaveCount(0);
        await page.getByLabel('Name', { exact: true }).fill('Noor Rahman');
        await page.locator('form').getByRole('button', { name: 'Add contact' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/77'),
        );
        // The default is the server's to apply, even for someone who may not apply it.
        assert.deepEqual(sent(requests, 'POST', '/groups/12/contacts')[0].body, {
            kind: 'person',
            display_name: 'Noor Rahman',
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a new person at a higher level sends that level in its labels', async () => {
    const { page, errors, requests } = await open({ path: '/new', levels: 'default-person' });
    try {
        await page.getByLabel('Name', { exact: true }).fill('Noor Rahman');
        await page.getByRole('checkbox', { name: 'Funders' }).check();
        await page
            .getByRole('radiogroup', { name: 'Sensitivity' })
            .getByRole('radio', { name: 'Confidential' })
            .check();
        await expect(
            page.getByText(
                "Only the group's admins and managers will see this. Kept from agents and connected apps.",
            ),
        ).toBeVisible();
        await page.locator('form').getByRole('button', { name: 'Add contact' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/77'),
        );
        assert.deepEqual(sent(requests, 'POST', '/groups/12/contacts')[0].body, {
            kind: 'person',
            display_name: 'Noor Rahman',
            labels: [4, 22],
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an editor raises a level with the arrow keys but cannot lower it', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit', scenario: 'editor-level' });
    try {
        const control = page.getByRole('radiogroup', { name: 'Sensitivity' });
        const restricted = control.getByRole('radio', { name: 'Restricted' });
        await expect(restricted).toBeChecked();
        await expect(control.getByRole('radio', { name: 'General' })).toBeDisabled();
        await expect(page.getByText('Only a manager can lower the level.')).toBeVisible();
        await restricted.focus();
        await page.keyboard.press('ArrowRight');
        await expect(control.getByRole('radio', { name: 'Confidential' })).toBeChecked();
        // The arrows skip what cannot be chosen.
        await page.keyboard.press('ArrowRight');
        await expect(control.getByRole('radio', { name: 'General' })).not.toBeChecked();
        await expect(control.getByRole('radio', { name: 'Restricted' })).toBeChecked();
        await page.keyboard.press('ArrowRight');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/address-book/5'),
        );
        assert.deepEqual(sent(requests, 'PATCH', '/contacts/5')[0].body, {
            labels: [4, 22],
            expected_revision: 4,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a history entry can sit above the record’s level', async () => {
    const { page, errors, requests } = await open({ path: '/5' });
    try {
        const evidence = page.getByRole('listitem').filter({ hasText: 'Gave evidence' });
        await expect(evidence.getByText('Confidential', { exact: true })).toBeVisible();
        await expect(
            page.getByRole('listitem').filter({ hasText: 'spring exchange' }).getByText('General'),
        ).toHaveCount(0);
        await page.getByRole('button', { name: 'Add to history' }).first().click();
        const control = page.getByRole('radiogroup', { name: 'Sensitivity of this entry' });
        await expect(
            control.getByRole('radio', { name: 'Same as the record (General)' }),
        ).toBeChecked();
        await expect(page.getByText('Everyone who can see this contact.')).toBeVisible();
        await control.getByRole('radio', { name: 'Restricted' }).check();
        await page.getByLabel('What happened').fill('Shared the draft submission.');
        await page.locator('form').getByRole('button', { name: 'Add to history' }).click();
        await expect.poll(() => sent(requests, 'POST', '/contacts/5/entries').length).toBe(1);
        const body = sent(requests, 'POST', '/contacts/5/entries')[0].body;
        assert.deepEqual(body, {
            occurred_on: body.occurred_on,
            kind: 'meeting',
            summary: 'Shared the draft submission.',
            participants: [],
            level: 21,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an editor cannot lower an entry’s level', async () => {
    const { page, errors } = await open({ path: '/5', scenario: 'editor-level' });
    try {
        await page
            .getByRole('listitem')
            .filter({ hasText: 'Gave evidence' })
            .getByRole('button', { name: 'Edit' })
            .click();
        const control = page.getByRole('radiogroup', { name: 'Sensitivity of this entry' });
        await expect(control.getByRole('radio', { name: 'Confidential' })).toBeChecked();
        await expect(
            control.getByRole('radio', { name: 'Same as the record (Restricted)' }),
        ).toBeDisabled();
        await expect(page.getByText('Only a manager can lower the level.')).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('"Add sensitivity levels" creates Restricted and Confidential, then opens Restricted', async () => {
    const { page, errors, requests } = await open({ path: '/labels', levels: 'none' });
    try {
        await expect(page.getByRole('heading', { name: 'Sensitivity levels' })).toBeVisible();
        await page.getByRole('button', { name: 'Add sensitivity levels' }).click();
        await expect(page.getByRole('textbox', { name: 'Name' })).toHaveValue('Restricted');
        assert.deepEqual(
            sent(requests, 'POST', '/contact-labels').map((request) => request.body),
            [
                { label: 'Restricted', rank: 1, view: NOBODY },
                {
                    label: 'Confidential',
                    rank: 2,
                    view: NOBODY,
                    edit: NOBODY,
                    kept_from_external: true,
                },
            ],
        );
        await expect(
            page.getByText(
                'Each level includes the one below: someone who cannot see Restricted records cannot see Confidential ones either.',
            ),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add sensitivity levels' })).toHaveCount(0);
        // The ordinary labels stay in their own list.
        await expect(page.getByRole('button', { name: /^Funders/ })).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a manager who is not a group admin adds levels without keeping one from agents', async () => {
    const { page, errors, requests } = await open({
        path: '/labels',
        levels: 'none',
        scenario: 'manager',
    });
    try {
        await page.getByRole('button', { name: 'Add sensitivity levels' }).click();
        await expect(
            page.getByText(
                'A group admin can keep Confidential from agents and connected apps by opening it here.',
            ),
        ).toBeVisible();
        assert.deepEqual(sent(requests, 'POST', '/contact-labels')[1].body, {
            label: 'Confidential',
            rank: 2,
            view: NOBODY,
            edit: NOBODY,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a reader sees the levels explained but cannot add them', async () => {
    const { page, errors } = await open({ path: '/labels', levels: 'none', scenario: 'reader' });
    try {
        await expect(page.getByText('A manager can add them.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add sensitivity levels' })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('agents can be given everything for a period', async () => {
    const { page, errors, requests } = await open({ path: '/settings' });
    try {
        await page.getByRole('radio', { name: /^Everything the member may do/ }).check();
        await expect(page.getByRole('radio', { name: 'For one hour' })).toBeChecked();
        await page.getByRole('radio', { name: 'For 24 hours' }).check();
        await expect(
            page.getByText(
                'Where some contacts are kept from agents, they still cannot loosen anything.',
            ),
        ).toBeVisible();
        await expect(page.getByText('Whatever the setting, agents never:')).toBeVisible();
        await expect(
            page.getByRole('listitem').filter({
                hasText:
                    /^loosen anything, restore from the trash, or change who belongs to this group, while it keeps contacts from agents$/,
            }),
        ).toHaveCount(1);
        await expect(
            page.getByText(
                'An agent that uses your signed-in browser counts as you, and none of this applies to it.',
            ),
        ).toBeVisible();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByText('Settings saved.')).toBeVisible();
        assert.deepEqual(sent(requests, 'PATCH', '/contacts/settings')[0].body, {
            audiences: settings.audiences,
            restrict_by: 'editors',
            entry_editing: 'authors',
            include_inherited: true,
            calendar: 'neutral',
            guidance: 'Add people we have actually met or written to.',
            api_access: 'full',
            api_full_for: 'day',
            expected_revision: 3,
        });
        // Read back: on until a moment a day from now.
        await expect(page.getByText(/^Until \d/)).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('saving other settings leaves a running period alone, and an ended one says so', async () => {
    const running = await open({ path: '/settings', scenario: 'agents-full' });
    try {
        await expect(running.page.getByText(/^Until \d/)).toBeVisible();
        await expect(running.page.getByRole('radio', { name: 'For one hour' })).not.toBeChecked();
        await running.page
            .getByRole('textbox', { name: 'Guidance for contributors' })
            .fill('Only people we have met.');
        await running.page.getByRole('button', { name: 'Save settings' }).click();
        await expect(running.page.getByText('Settings saved.')).toBeVisible();
        const body = sent(running.requests, 'PATCH', '/contacts/settings')[0].body;
        assert.equal('api_access' in body, false);
        assert.equal('api_full_for' in body, false);
        assert.deepEqual(running.errors, []);
    } finally {
        await running.page.close();
    }
    const ended = await open({ path: '/settings', scenario: 'agents-ended' });
    try {
        await expect(
            ended.page.getByText(/^Ended .*Agents now work as with “Add and edit”\.$/),
        ).toBeVisible();
        assert.deepEqual(ended.errors, []);
    } finally {
        await ended.page.close();
    }
});

test('the statement can ask everyone to accept a changed text again', async () => {
    const { page, errors, requests } = await open({ path: '/settings', scenario: 'statement-on' });
    try {
        await expect(page.getByText('Version 2. 2 of 4 members have accepted it.')).toBeVisible();
        await expect(
            page.getByRole('checkbox', { name: 'Members accept this before they see contacts' }),
        ).toBeChecked();
        await expect(
            page.getByRole('checkbox', { name: 'Ask everyone to accept it again' }),
        ).toHaveCount(0);
        await page.getByRole('textbox', { name: 'Statement' }).fill(`${STATEMENT}\n\nAsk first.`);
        const again = page.getByRole('checkbox', { name: 'Ask everyone to accept it again' });
        await expect(again).not.toBeChecked();
        await expect(page.getByText('Leave this off for small corrections.')).toBeVisible();
        await again.check();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByText('Settings saved.')).toBeVisible();
        const body = sent(requests, 'PATCH', '/contacts/settings')[0].body;
        assert.equal(body.statement, `${STATEMENT}\n\nAsk first.`);
        assert.equal(body.statement_ask_again, true);
        assert.equal('statement_required' in body, false);
        await expect(page.getByText(/^Version 3\./)).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

// How the table stacks on a phone needs the built CSS: see the review screenshots.
test('an empty statement can start from the suggested one, which never replaces text', async () => {
    const { page, errors, requests } = await open({ path: '/settings' });
    try {
        const statement = page.getByRole('textbox', { name: 'Statement' });
        const suggest = page.getByRole('button', { name: 'Start from a suggested statement' });
        await expect(statement).toHaveValue('');
        await suggest.click();
        await expect(statement).toHaveValue(STATEMENT);
        await expect(statement).toBeFocused();
        await expect(suggest).toHaveCount(0);
        // Emptied again, it is offered again; nothing is sent until Save.
        await statement.fill('');
        await expect(suggest).toBeVisible();
        assert.equal(sent(requests, 'PATCH', '/contacts/settings').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }

    const written = await open({ path: '/settings', scenario: 'statement-on' });
    try {
        await expect(written.page.getByRole('textbox', { name: 'Statement' })).toHaveValue(
            STATEMENT,
        );
        await expect(
            written.page.getByRole('button', { name: 'Start from a suggested statement' }),
        ).toHaveCount(0);
        assert.deepEqual(written.errors, []);
    } finally {
        await written.page.close();
    }
});

test('a required statement may not be empty, in the form and from the server', async () => {
    const { page, errors, requests } = await open({ path: '/settings', scenario: 'statement-on' });
    try {
        const message = 'Write the statement before asking members to accept it.';
        const statement = page.getByRole('textbox', { name: 'Statement' });
        const save = page.getByRole('button', { name: 'Save settings' });
        const required = page.getByRole('checkbox', {
            name: 'Members accept this before they see contacts',
        });
        await expect(page.getByText(message)).toHaveCount(0);
        await statement.fill('   \n  ');
        await expect(page.getByText(message)).toBeVisible();
        await expect(statement).toHaveAttribute('aria-invalid', 'true');
        await expect(save).toBeDisabled();
        await required.uncheck();
        await expect(page.getByText(message)).toHaveCount(0);
        await expect(save).toBeEnabled();
        await required.check();
        await expect(save).toBeDisabled();
        await statement.fill('Be kind, and ask first.');
        await expect(page.getByText(message)).toHaveCount(0);
        await expect(save).toBeEnabled();
        assert.equal(sent(requests, 'PATCH', '/contacts/settings').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }

    const refused = await open({
        path: '/settings',
        scenario: 'statement-on',
        refuseStatement: true,
    });
    try {
        const { page } = refused;
        const statement = page.getByRole('textbox', { name: 'Statement' });
        await statement.fill(`${STATEMENT}\n\nAsk first.`);
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(
            page.getByText('Write the statement before asking members to accept it.'),
        ).toBeVisible();
        await expect(statement).toBeFocused();
        await expect(page.getByText('Settings saved.')).toHaveCount(0);
        assert.equal(sent(refused.requests, 'PATCH', '/contacts/settings').length, 1);
        assert.deepEqual(refused.errors, []);
    } finally {
        await refused.page.close();
    }
});

test('the access table lists each member with role, levels and acceptance', async () => {
    const { page, errors } = await open({ path: '/settings', scenario: 'statement-on' });
    try {
        await expect(
            page.getByText('3 members can open contacts. 2 can see Confidential records.'),
        ).toBeVisible();
        const amir = page.getByRole('row', { name: /Amir Haddad/ });
        await expect(amir.getByRole('cell').nth(0)).toContainText('Moderator, manager');
        await expect(amir.getByRole('cell').nth(1)).toContainText('Confidential');
        await expect(amir.getByRole('cell').nth(2)).toContainText('Restricted');
        await expect(amir.getByRole('cell').nth(3)).toContainText('Accepted');
        const sara = page.getByRole('row', { name: /Sara Lindqvist/ });
        await expect(sara.getByRole('cell').nth(1)).toContainText('General');
        await expect(sara.getByRole('cell').nth(2)).toContainText('Cannot edit');
        await expect(sara.getByRole('cell').nth(3)).toContainText('Not yet');
        const tariq = page.getByRole('row', { name: /Tariq Osei/ });
        await expect(tariq.getByRole('cell').nth(1)).toContainText('No access');
        await expect(tariq.getByRole('cell').nth(2)).toContainText('No access');
        await expect(page.getByRole('columnheader', { name: 'Statement' })).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the statement comes first, and accepting it opens the contacts', async () => {
    const { page, errors, requests } = await open({ scenario: 'gate' });
    try {
        await expect(
            page.getByRole('heading', { name: 'Before you open this group’s contacts' }),
        ).toBeVisible();
        await expect(
            page.getByText(
                'This group’s admins ask everyone who uses its contacts to read and accept how they are handled.',
                { exact: false },
            ),
        ).toBeVisible();
        await expect(
            page.getByText('Never record anyone whose safety depends', { exact: false }),
        ).toBeVisible();
        await expect(
            page.getByText('Your acceptance is recorded with the date, and the group’s admins', {
                exact: false,
            }),
        ).toBeVisible();
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toHaveCount(0);
        await page.waitForLoadState('networkidle');
        await expect(page.getByRole('link', { name: 'Change the statement' })).toHaveCount(0);
        await page.getByRole('button', { name: 'I have read and accept this' }).click();
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toBeVisible();
        assert.deepEqual(
            sent(requests, 'POST', '/contacts/acknowledgement').map((request) => request.body),
            [{ version: 2 }],
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a group admin can open the settings and change the statement before accepting it', async () => {
    const gated = await open({ scenario: 'gate-admin' });
    try {
        const { page, errors } = gated;
        const gate = page.getByRole('heading', { name: 'Before you open this group’s contacts' });
        await expect(gate).toBeVisible();
        await page.getByRole('link', { name: 'Change the statement' }).click();
        await expect(page.getByRole('heading', { name: 'Contacts settings' })).toBeVisible();
        await expect(gate).toHaveCount(0);
        await expect(page.getByRole('textbox', { name: 'Statement' })).toHaveValue(STATEMENT);
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toHaveCount(0);
        await page.getByRole('link', { name: 'Back to the statement' }).click();
        await expect(gate).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await gated.page.close();
    }

    // Straight to the settings: they open, and switching the statement off opens the contacts
    // without losing the page or its confirmation.
    const { page, errors, requests } = await open({ path: '/settings', scenario: 'gate-admin' });
    try {
        await expect(page.getByRole('heading', { name: 'Contacts settings' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'More' })).toHaveCount(0);
        await page
            .getByRole('checkbox', { name: 'Members accept this before they see contacts' })
            .uncheck();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByText('Settings saved.')).toBeVisible();
        assert.equal(
            sent(requests, 'PATCH', '/contacts/settings')[0].body.statement_required,
            false,
        );
        await expect(page.getByRole('button', { name: 'More' })).toBeVisible();
        await expect(page.getByText('Settings saved.')).toBeVisible();
        await page.getByRole('link', { name: 'All contacts' }).click();
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toBeVisible();
        assert.equal(sent(requests, 'POST', '/contacts/acknowledgement').length, 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }

    // A member who may not change the settings meets the statement there too.
    const member = await open({ path: '/settings', scenario: 'gate' });
    try {
        await expect(
            member.page.getByRole('heading', { name: 'Before you open this group’s contacts' }),
        ).toBeVisible();
        await expect(member.page.getByRole('heading', { name: 'Contacts settings' })).toHaveCount(
            0,
        );
        assert.deepEqual(member.errors, []);
    } finally {
        await member.page.close();
    }
});

test('a statement that changed while it was read is shown again', async () => {
    const { page, errors, requests } = await open({ scenario: 'gate-changed' });
    try {
        await page.getByRole('button', { name: 'I have read and accept this' }).click();
        await expect(
            page.getByText(
                'The statement changed while you were reading. Please read the new version.',
            ),
        ).toBeVisible();
        await expect(page.getByText(ADDED_PARAGRAPH, { exact: false })).toBeVisible();
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toHaveCount(0);
        await page.getByRole('button', { name: 'I have read and accept this' }).click();
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toBeVisible();
        assert.deepEqual(
            sent(requests, 'POST', '/contacts/acknowledgement').map((request) => request.body),
            [{ version: 2 }, { version: 3 }],
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('managers see what agents changed and can review it in the change log', async () => {
    const { page, errors, requests } = await open();
    try {
        await expect(
            page.getByText('Agents and connected apps made 4 changes in the last 7 days.'),
        ).toBeVisible();
        await page.getByRole('link', { name: 'Review them' }).click();
        await expect(page.getByRole('radio', { name: 'By agents and apps' })).toBeChecked();
        await expect(page.getByText('Maria Rossi')).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Sensitive' })).toBeVisible();
        // The API client adds its own _locale to every request.
        const reads = () =>
            sent(requests, 'GET', '/contact-changes').map((request) =>
                [...new URL(request.url).searchParams].filter(([key]) => key !== '_locale'),
            );
        assert.deepEqual(reads(), [
            [
                ['page', '1'],
                ['via', 'external'],
            ],
        ]);
        await page.getByRole('radio', { name: 'All changes' }).check();
        await expect(page.getByRole('link', { name: 'Maria Rossi' })).toBeVisible();
        assert.deepEqual(reads(), [
            [
                ['page', '1'],
                ['via', 'external'],
            ],
            [['page', '1']],
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('people who do not manage contacts are not told about agents', async () => {
    const { page, errors } = await open({ scenario: 'reader' });
    try {
        await expect(page.getByRole('link', { name: /Maria Rossi/ })).toBeVisible();
        await expect(
            page.getByText('Agents and connected apps made', { exact: false }),
        ).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

// Each screen in light and dark, at desktop width and on a 390 px phone, named
// <screen>-<light|dark>-<desktop|phone>.png.
test('an official record shows its source, and leaves the group only through an administrator', async () => {
    const { page, errors } = await open({ path: '/5', scenario: 'official' });
    try {
        await expect(page.getByRole('heading', { name: 'Maria Rossi' })).toBeVisible();
        await expect(page.getByText('IARF record', { exact: true })).toBeVisible();
        await expect(page.getByText('Member groups and Partners', { exact: true })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Open the official record' })).toHaveAttribute(
            'href',
            'https://rm.example/directory/geneva-circle/?from=private',
        );
        await expect(
            page.getByText(
                'Its details are kept in step with the official record and are changed there, not here.',
            ),
        ).toBeVisible();
        const council = page
            .getByRole('listitem')
            .filter({ hasText: 'Geneva Riverstone Interfaith Circle' });
        await expect(council.getByText('from the official record')).toBeVisible();
        // No trash for a linked record: an administrator keeps it out of the group instead.
        await expect(page.getByRole('button', { name: 'More actions' })).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the list marks a record kept in step with the official records', async () => {
    const { page, errors } = await open({ scenario: 'official' });
    try {
        await expect(
            page.getByRole('link', { name: /Maria Rossi/ }).getByText('Official', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: /Amina Haddad/ }).getByText('Official', { exact: true }),
        ).toHaveCount(0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('editing an official record shows its details read-only and never sends them', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit', scenario: 'official' });
    try {
        await expect(
            page.getByText('Some details are kept in step with the official record.', {
                exact: false,
            }),
        ).toBeVisible();
        const name = page.getByLabel('Name', { exact: true });
        await expect(name).toHaveAttribute('readonly', '');
        await expect(page.getByText('maria.rossi@example.org, m.rossi@example.net')).toBeVisible();
        await expect(page.getByRole('textbox', { name: 'Email address' })).toHaveCount(0);
        await expect(
            page.getByText('Geneva Riverstone Interfaith Circle, Programme officer'),
        ).toBeVisible();
        await page.getByRole('textbox', { name: 'Notes' }).fill('Asked for the spring report.');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/address-book/5'),
        );
        const patch = requests.find((request) => request.method === 'PATCH');
        assert.deepEqual(patch.body, {
            notes: 'Asked for the spring report.',
            expected_revision: 4,
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a record no longer shared is restored as the group’s own after a warning', async () => {
    const { page, errors, requests } = await open({ path: '/trash', scenario: 'official' });
    try {
        const row = page.getByRole('listitem').filter({ hasText: 'Lakeside Fellowship' });
        await expect(row.getByText(/no longer shared from the official records/)).toBeVisible();
        await row.getByRole('button', { name: 'Restore' }).click();
        const dialog = page.getByRole('dialog', { name: 'Restore as the group’s own record?' });
        await expect(dialog.getByText(/official details .* are removed/)).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        assert.equal(sent(requests, 'POST', '/contacts/61/restore').length, 0);
        await row.getByRole('button', { name: 'Restore' }).click();
        await dialog.getByRole('button', { name: 'Restore' }).click();
        await expect(
            page.getByText(
                'Restored as the group’s own record. Its official details were removed.',
                { exact: true },
            ),
        ).toBeVisible();
        assert.equal(sent(requests, 'POST', '/contacts/61/restore').length, 1);
        // The ordinary record still restores without a question.
        await page
            .getByRole('listitem')
            .filter({ hasText: 'Old Press Desk' })
            .getByRole('button', { name: 'Restore' })
            .click();
        await expect(page.getByText('Restored.', { exact: true })).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a steward changes an official record’s details, which are saved in the source too', async () => {
    const { page, errors, requests } = await open({ path: '/5/edit', scenario: 'steward' });
    try {
        await expect(
            page.getByText(
                'This record is kept in step with IARF records. Changes to its name and contact details are saved there too',
                { exact: false },
            ),
        ).toBeVisible();
        const name = page.getByLabel('Name', { exact: true });
        await expect(name).not.toHaveAttribute('readonly', '');
        await expect(page.getByRole('textbox', { name: 'Email address' })).toHaveCount(2);
        // The organisation stays with the source: shown, never edited.
        await expect(
            page.getByText('Geneva Riverstone Interfaith Circle, Programme officer'),
        ).toBeVisible();
        await page.getByRole('button', { name: 'Add an email address' }).click();
        await expect(page.getByRole('textbox', { name: 'Email address' })).toHaveCount(3);
        await expect(
            page.getByText('IARF records keeps at most three email addresses for a record.'),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Add an email address' })).toHaveCount(0);
        await page.getByRole('textbox', { name: 'Email address' }).nth(2).fill('maria@example.com');
        await name.fill('Maria Rossi-Bauer');
        await page.getByRole('button', { name: 'Save changes' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/address-book/5'),
        );
        const patch = requests.find((request) => request.method === 'PATCH');
        assert.equal(patch.body.display_name, 'Maria Rossi-Bauer');
        assert.equal(patch.body.expected_revision, 4);
        assert.equal(patch.body.emails.length, 3);
        assert.equal('affiliations' in patch.body, false);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a steward removes a linked record from the group after a question', async () => {
    const { page, errors, requests } = await open({ path: '/5', scenario: 'steward' });
    try {
        await expect(
            page.getByText('When you change them here, the official record changes too.', {
                exact: false,
            }),
        ).toBeVisible();
        await page.getByRole('button', { name: 'More actions' }).click();
        await expect(page.getByRole('menuitem', { name: 'Move to trash' })).toHaveCount(0);
        await page.getByRole('menuitem', { name: 'Remove from this group' }).click();
        const dialog = page.getByRole('dialog', { name: 'Remove from this group?' });
        await expect(dialog.getByText(/IARF records keeps the record/)).toBeVisible();
        await dialog.getByRole('button', { name: 'Remove' }).click();
        await page.waitForFunction(() =>
            window.fixtureRouter.state.location.pathname.endsWith('/address-book'),
        );
        assert.deepEqual(sent(requests, 'POST', '/contacts/official/sharing')[0].body, {
            contact_id: 5,
            mode: 'exclude',
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a steward links the group’s own record to one in IARF records', async () => {
    const { page, errors, requests } = await open({ path: '/20', scenario: 'steward' });
    try {
        await page.getByRole('button', { name: 'More actions' }).click();
        await page.getByRole('menuitem', { name: 'Link to a record in IARF records…' }).click();
        const panel = page.getByRole('region', { name: 'Link to a record in IARF records' });
        await expect(panel.getByRole('searchbox')).toHaveValue(
            'Geneva Riverstone Interfaith Circle',
        );
        await panel.getByRole('button', { name: 'Search' }).click();
        const hits = panel.getByRole('listitem');
        await expect(hits).toHaveCount(3);
        await expect(
            hits.filter({ hasText: 'Riverstone Congregation' }).getByRole('button'),
        ).toHaveCount(0);
        await expect(
            hits
                .filter({ hasText: 'Riverstone Congregation' })
                .getByText('only a site administrator can link it', { exact: false }),
        ).toBeVisible();
        await expect(
            hits
                .filter({ hasText: 'Riverstone Youth Forum' })
                .getByText('Already in this group as another record.'),
        ).toBeVisible();
        await hits
            .filter({ hasText: 'Geneva Riverstone Circle' })
            .getByRole('button', { name: 'Link' })
            .click();
        const dialog = page.getByRole('dialog', { name: 'Link these records?' });
        await dialog.getByRole('button', { name: 'Link' }).click();
        await expect(
            page.getByText('Linked. Its details now come from IARF records.', { exact: true }),
        ).toBeVisible();
        const search = sent(requests, 'POST', '/contacts/official/search')[0];
        assert.deepEqual(search.body, {
            text: 'Geneva Riverstone Interfaith Circle',
            kind: 'organisation',
        });
        assert.deepEqual(sent(requests, 'POST', '/contacts/20/official/link')[0].body, {
            type: 'entity',
            external_id: '301',
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('adding a record to IARF records offers a likely duplicate before a new one', async () => {
    const { page, errors, requests } = await open({ path: '/20', scenario: 'steward' });
    try {
        await page.getByRole('button', { name: 'More actions' }).click();
        await page.getByRole('menuitem', { name: 'Add to IARF records…' }).click();
        const panel = page.getByRole('region', { name: 'Add to IARF records' });
        const add = panel.getByRole('button', { name: 'Add to IARF records' });
        // Two categories: one must be chosen.
        await expect(add).toBeDisabled();
        await panel.getByRole('radio', { name: 'Peacebuilding' }).check();
        await add.click();
        await expect(
            panel.getByText('IARF records may already have this record.', { exact: false }),
        ).toBeVisible();
        await expect(
            panel.getByRole('listitem').filter({ hasText: 'Geneva Riverstone Circle' }),
        ).toBeVisible();
        await panel.getByRole('button', { name: 'Add as a new record' }).click();
        await expect(
            page.getByText('Added to IARF records and linked.', { exact: true }),
        ).toBeVisible();
        const sentBodies = sent(requests, 'POST', '/contacts/20/official/propose').map(
            (request) => request.body,
        );
        assert.deepEqual(sentBodies, [
            { scope_id: '9', confirm_new: false },
            { scope_id: '9', confirm_new: true },
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the stewards’ page finds records, includes one and asks for a member record', async () => {
    const { page, errors, requests } = await open({ scenario: 'steward' });
    try {
        await page.getByRole('button', { name: 'More', exact: true }).click();
        await page.getByRole('menuitem', { name: 'IARF records' }).click();
        await expect(page.getByRole('heading', { name: 'IARF records' })).toBeVisible();
        await expect(
            page.getByText('12 records from IARF records are in the group.'),
        ).toBeVisible();
        await page.getByRole('searchbox').fill('river');
        await page.getByRole('button', { name: 'Search' }).click();
        const hits = page.getByRole('listitem');
        const member = hits.filter({ hasText: 'Riverstone Congregation' });
        await expect(member.getByRole('button', { name: 'Ask to include' })).toBeVisible();
        await expect(member.getByRole('button', { name: 'Include', exact: true })).toHaveCount(0);
        await expect(
            hits
                .filter({ hasText: 'Riverstone Youth Forum' })
                .getByRole('button', { name: 'Keep out' }),
        ).toBeVisible();
        await member.getByRole('button', { name: 'Ask to include' }).click();
        await expect(
            page.getByText('Asked. A site administrator will see the request in Admin > Contacts.'),
        ).toBeVisible();
        const waiting = page.getByRole('list', { name: 'Waiting for a site administrator' });
        await expect(waiting.getByText('Riverstone Congregation')).toBeVisible();
        await expect(waiting.getByText(/Asked by Lena Fischer on/)).toBeVisible();
        await waiting.getByRole('button', { name: 'Withdraw request' }).click();
        await expect(waiting).toHaveCount(0);
        assert.deepEqual(sent(requests, 'POST', '/contacts/official/sharing')[0].body, {
            type: 'entity',
            external_id: '302',
            mode: 'request',
        });
        assert.equal(sent(requests, 'DELETE', '/contacts/official/sharing/500').length, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('where stewards may share, a steward includes a member record without asking', async () => {
    const { page, errors, requests } = await open({ scenario: 'steward', mayShare: true });
    try {
        await page.getByRole('button', { name: 'More', exact: true }).click();
        await page.getByRole('menuitem', { name: 'IARF records' }).click();
        await expect(
            page.getByText(
                /members’ and individuals’ records included\. Site administrators are told/,
            ),
        ).toBeVisible();
        await page.getByRole('searchbox').fill('river');
        await page.getByRole('button', { name: 'Search' }).click();
        const member = page.getByRole('listitem').filter({ hasText: 'Riverstone Congregation' });
        await expect(member.getByRole('button', { name: 'Ask to include' })).toHaveCount(0);
        await member.getByRole('button', { name: 'Include', exact: true }).click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Include', exact: true })
            .click();
        await expect(
            page.getByText(
                'Included. The record appears in the group’s contacts within a minute or two, and site administrators are told.',
            ),
        ).toBeVisible();
        const included = page.getByRole('list', { name: 'Also included' });
        const row = included.getByRole('listitem').filter({ hasText: 'Riverstone Congregation' });
        await expect(row.getByText(/Not yet reviewed by a site administrator$/)).toBeVisible();
        await expect(row.getByRole('button', { name: 'Stop including' })).toBeVisible();
        assert.deepEqual(sent(requests, 'POST', '/contacts/official/sharing')[0].body, {
            type: 'entity',
            external_id: '302',
            mode: 'include',
        });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a site administrator’s exclude of a member record stays theirs, even where stewards may share', async () => {
    const adminExclude = {
        id: 41,
        mode: 'exclude',
        type: 'entity',
        external_id: '302',
        display_name: 'Riverstone Congregation',
        linked: false,
        admin_only: true,
        steward_shared: false,
        reviewed_by: null,
        reviewed_at: null,
        created_by: { id: 3, name: 'Site Admin' },
        created_at: '2026-12-06T10:00:00Z',
        decided_by: null,
        decided_at: null,
        contact_id: null,
        can_remove: false,
    };
    const stewardExclude = {
        ...adminExclude,
        id: 42,
        external_id: '301',
        type: 'entity',
        display_name: 'Geneva Riverstone Circle',
        admin_only: false,
        created_by: { id: 1, name: 'Lena Fischer' },
        can_remove: true,
    };
    const { page, errors } = await open({
        scenario: 'steward',
        mayShare: true,
        stewardRows: [adminExclude, stewardExclude],
    });
    try {
        await page.getByRole('button', { name: 'More', exact: true }).click();
        await page.getByRole('menuitem', { name: 'IARF records' }).click();
        const kept = page.getByRole('list', { name: 'Kept out of this group' });
        await expect(
            kept
                .getByRole('listitem')
                .filter({ hasText: 'Riverstone Congregation' })
                .getByRole('button'),
        ).toHaveCount(0);
        await expect(
            kept
                .getByRole('listitem')
                .filter({ hasText: 'Geneva Riverstone Circle' })
                .getByRole('button', { name: 'Let it back in' }),
        ).toBeVisible();
        await page.getByRole('searchbox').fill('river');
        await page.getByRole('button', { name: 'Search' }).click();
        const hit = page
            .getByRole('listitem')
            .filter({ hasText: 'Riverstone Congregation' })
            .filter({ hasText: 'Kept out' });
        await expect(hit.getByRole('button', { name: 'Let it back in' })).toHaveCount(0);
        await expect(
            hit.getByText('Only a site administrator can change how this record is shared.'),
        ).toBeVisible();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

const screenViews = [
    { mode: 'light', device: 'desktop', width: 1280, height: 860, dark: false },
    { mode: 'dark', device: 'desktop', width: 1280, height: 860, dark: true },
    { mode: 'light', device: 'phone', width: 390, height: 844, dark: false },
    { mode: 'dark', device: 'phone', width: 390, height: 844, dark: true },
];

const toTop = (locator) =>
    locator.evaluate((element) => element.scrollIntoView({ block: 'start' }));

test(
    'review screenshots',
    { skip: !screensDir && 'set IARF_CONTACTS_SCREENS to save them' },
    async () => {
        await mkdir(screensDir, { recursive: true });
        const shots = [
            ['record-form', { path: '/new', levels: 'default-person' }, 'form'],
            ['record-edit', { path: '/5/edit', scenario: 'editor-level' }, 'edit'],
            ['quick-add', {}, 'quick'],
            ['list', {}, null],
            ['record', { path: '/46' }, null],
            ['entry', { path: '/5' }, 'entry'],
            ['labels-levels', { path: '/labels' }, null],
            ['labels-empty', { path: '/labels', levels: 'none' }, null],
            ['settings-agents', { path: '/settings', scenario: 'agents-full' }, 'agents'],
            ['settings-statement', { path: '/settings', scenario: 'statement-on' }, 'statement'],
            ['settings-access', { path: '/settings', scenario: 'statement-on' }, 'access'],
            ['gate', { scenario: 'gate' }, null],
            ['gate-admin', { scenario: 'gate-admin' }, null],
            ['settings-gated', { path: '/settings', scenario: 'gate-admin' }, null],
            ['changes', { path: '/changes' }, null],
            ['official-record', { path: '/5', scenario: 'official' }, null],
            ['official-edit', { path: '/5/edit', scenario: 'official' }, 'contact-details'],
            ['official-trash', { path: '/trash', scenario: 'official' }, null],
            ['steward-page', { path: '/official', scenario: 'steward' }, 'steward-search'],
            ['steward-edit', { path: '/5/edit', scenario: 'steward' }, 'contact-details'],
            ['steward-propose', { path: '/20', scenario: 'steward' }, 'propose'],
            ['steward-link', { path: '/20', scenario: 'steward' }, 'link'],
        ];
        // With the built CSS: every segmented control is one row, or one choice per row.
        const assertWholeRows = async (page, label) => {
            for (const group of await page.getByRole('radiogroup').all()) {
                const boxes = await group
                    .locator('label')
                    .evaluateAll((labels) =>
                        labels.map((item) => item.getBoundingClientRect().toJSON()),
                    );
                if (boxes.length < 2) continue;
                const rows = new Set(boxes.map((box) => Math.round(box.top))).size;
                assert.ok(
                    rows === 1 || rows === boxes.length,
                    `${label}: ${rows} rows for ${boxes.length} choices`,
                );
                if (rows > 1)
                    assert.equal(
                        new Set(boxes.map((box) => Math.round(box.width))).size,
                        1,
                        `${label}: stacked choices of unequal width`,
                    );
            }
        };
        const ready = async (page, action) => {
            await page.waitForLoadState('networkidle');
            if (action === 'form' || action === 'edit') {
                if (action === 'form')
                    await page.getByLabel('Name', { exact: true }).fill('Noor Rahman');
                await toTop(page.getByRole('heading', { name: 'Who', exact: true }));
            }
            if (action === 'contact-details')
                await toTop(page.getByRole('heading', { name: 'Contact details', exact: true }));
            if (action === 'quick') {
                await page.getByRole('button', { name: 'Add contact' }).click();
                await page.getByRole('menuitem', { name: 'Quick add' }).click();
                await page.getByLabel('Name', { exact: true }).fill('Noor Rahman');
                await page.getByLabel('Where you met').fill('Geneva interfaith forum');
                // With the built CSS a segment's label covers its radio, as a pointer meets it.
                const control = page.getByRole('radiogroup', { name: 'Sensitivity' });
                await control.getByText('Restricted', { exact: true }).click();
                await control.evaluate((element) => element.scrollIntoView({ block: 'center' }));
            }
            if (action === 'entry') {
                await page.getByRole('button', { name: 'Add to history' }).first().click();
                await page
                    .getByRole('radiogroup', { name: 'Sensitivity of this entry' })
                    .getByText('Restricted', { exact: true })
                    .click();
                await page.getByLabel('What happened').fill('Shared the draft submission.');
                await toTop(page.getByRole('heading', { name: 'History', exact: true }));
            }
            if (action === 'agents')
                await toTop(
                    page.getByRole('heading', { name: 'Agents and connected apps', exact: true }),
                );
            if (action === 'statement') {
                await page
                    .getByRole('textbox', { name: 'Statement' })
                    .fill(`${STATEMENT}\n\nAsk the person before you add them.`);
                await toTop(page.getByRole('heading', { name: 'Statement', exact: true }));
            }
            if (action === 'access')
                await toTop(page.getByRole('heading', { name: 'Who has access', exact: true }));
            if (action === 'steward-search') {
                await page.getByRole('searchbox').fill('river');
                await page.getByRole('button', { name: 'Search' }).click();
                await page.getByRole('listitem').first().waitFor();
            }
            if (action === 'propose' || action === 'link') {
                await page.getByRole('button', { name: 'More actions' }).click();
                await page
                    .getByRole('menuitem', {
                        name:
                            action === 'propose'
                                ? 'Add to IARF records…'
                                : 'Link to a record in IARF records…',
                    })
                    .click();
                if (action === 'link') {
                    await page.getByRole('button', { name: 'Search' }).click();
                    await page.getByRole('button', { name: 'Link' }).first().waitFor();
                }
            }
            await page.waitForTimeout(250);
        };
        for (const view of screenViews)
            for (const [name, options, action] of shots) {
                const { page, errors } = await open({
                    ...options,
                    width: view.width,
                    height: view.height,
                    dark: view.dark,
                    css: true,
                });
                await ready(page, action);
                await assertWholeRows(page, `${name}-${view.mode}-${view.device}`);
                await page.screenshot({
                    path: path.join(screensDir, `${name}-${view.mode}-${view.device}.png`),
                    fullPage: false,
                });
                assert.deepEqual(errors, []);
                await page.close();
            }
    },
);
