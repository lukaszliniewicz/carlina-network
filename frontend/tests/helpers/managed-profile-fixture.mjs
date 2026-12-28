import assert from 'node:assert/strict';
import { before, after } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from '@playwright/test';
import { wpI18nStubScript } from './wp-i18n-stub.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

// The profile editor in a browser, against a small stand-in for the save route.
let directory, server, browser, origin;
const entry = `import React,{useState}from'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{MemoryRouter,Routes,Route,Outlet}from'react-router';
import{MemberEditProfile}from'./src/features/directory/components/member-tabs/MemberEditProfile';
import{MemberProfile}from'./src/features/directory/components/member-tabs/MemberProfile';
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
function Surface(){const[member,setMember]=useState(window.fixture.member);const[closed,setClosed]=useState(false);
window.fixture.updateMember=setMember;
if(closed)return <p>Editor closed.</p>;
if(window.fixture.surface==='view')return <MemoryRouter><Routes><Route element={<Outlet context={{member,isEditing:false,setIsEditing:()=>{},canEditProfile:false,isOwnProfile:false,isSiteAdmin:false}}/>}><Route path='*' element={<MemberProfile/>}/></Route></Routes></MemoryRouter>;
return <MemberEditProfile member={member} isOwnProfile={window.fixture.own} onCancel={()=>setClosed(true)}/>;}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><Surface/></QueryClientProvider>);`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-managed-profile-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'managed-profile-entry.tsx',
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
                        contents: `export const confirmDialog=async options=>{window.fixture.confirmations.push(options);return window.fixture.answer!==false;};export const toast={error:message=>window.fixture.notices.push(message),success:()=>{}};`,
                    }));
                },
            },
        ],
    });
    server = createServer(async (request, response) => {
        if (['/main.js', '/main.css'].includes(request.url)) {
            const type = request.url.endsWith('.css') ? 'text/css' : 'text/javascript';
            response.setHeader('Content-Type', type);
            response.end(await readFile(path.join(directory, request.url)));
        } else if (request.url === '/style.css' && process.env.IARF_MANAGER_CSS) {
            response.setHeader('Content-Type', 'text/css');
            response.end(await readFile(process.env.IARF_MANAGER_CSS));
        } else {
            const locale = new URL(request.url, 'http://fixture').searchParams.get('locale') ?? '';
            const settingsLocale = /^[a-z]{2,3}(?:_[A-Z]{2})?$/.test(locale)
                ? `,locale:'${locale}'`
                : '';
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${process.env.IARF_MANAGER_CSS ? '<link rel="stylesheet" href="/style.css">' : ''}<link rel="stylesheet" href="/main.css"></head><body class="iarf-app-page"><main id="root" class="iarf-network iarf-app iarf-app--network" data-iarf-app="network" data-iarf-product="network" data-iarf-appearance="v1" style="padding:20px;max-width:1200px;margin:auto"></main><script>${wpI18nStubScript}window.IARF_Settings={user_id:9,is_site_admin:true,root:'/wp-json/',app_root:'/network'${settingsLocale}};</script><script type="module" src="/main.js"></script></body></html>`,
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

export const field = (id, key, name, kind, value, extra = {}) => ({
    id,
    field_key: key,
    name,
    type: {
        text: 'textbox',
        textarea: 'textarea',
        number: 'number',
        date: 'datebox',
        single_choice: 'selectbox',
        multi_choice: 'multiselectbox',
    }[kind],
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
export const member = () => ({
    id: 7,
    slug: 'fixture-member',
    name: 'Ada Fixture',
    avatar: '',
    profile_catalogue_available: true,
    profile_semantics_managed: true,
    profile_catalogue: { catalogue_revision: 'a'.repeat(64), native_signature: 'b'.repeat(64) },
    xprofile_groups: [
        {
            id: 1,
            name: 'Personal information',
            fields: [
                field(1, 'profile.name', 'Full name', 'text', 'Ada Fixture', {
                    is_required: true,
                    semantic_role: 'display_name',
                }),
                field(
                    2,
                    'profile.bio',
                    'About me',
                    'textarea',
                    'I work with people and not machines.',
                    { semantic_role: 'bio' },
                ),
                field(3, 'profile.count', 'Member number', 'number', 0),
                field(4, 'profile.date', 'Joining date', 'date', '2024-02-29 00:00:00'),
                field(5, 'profile.country', 'Country', 'single_choice', 'US', {
                    options: [
                        { id: 51, name: 'United States' },
                        { id: 52, name: 'Poland' },
                    ],
                }),
                field(
                    6,
                    'profile.interests',
                    'Interests',
                    'multi_choice',
                    ['Reading', 'Old choice'],
                    {
                        options: [
                            { id: 61, name: 'Reading' },
                            { id: 62, name: 'Music' },
                            { id: 63, name: 'Old choice' },
                        ],
                        retired_choices: ['Old choice'],
                    },
                ),
                field(7, 'profile.required', 'Required legacy detail', 'text', '', {
                    is_required: true,
                }),
                field(8, 'profile.archived', 'Old note', 'text', 'Preserved archived information', {
                    editable: false,
                    archived: true,
                }),
                field(
                    9,
                    'profile.staff',
                    'Staff detail',
                    'text',
                    'Preserved inapplicable information',
                    { editable: false, applicable: false },
                ),
                field(10, null, 'Unknown field', 'text', 'Preserved unknown information', {
                    editable: false,
                    value_kind: null,
                }),
            ],
        },
    ],
});

export async function open(options = {}) {
    const data = options.member ?? member();
    const context = await browser.newContext({
        viewport: { width: options.width ?? 1280, height: 900 },
        serviceWorkers: 'block',
    });
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const calls = [],
        errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.addInitScript(
        (input) => {
            window.fixture = { ...input, notices: [], confirmations: [] };
        },
        { member: data, surface: options.surface ?? 'edit', own: options.own ?? false },
    );
    await context.route('**/*', (route) =>
        route.request().url().startsWith(origin) ? route.continue() : route.abort(),
    );
    await context.route('**/wp-json/**', async (route) => {
        const request = route.request();
        assert.equal(request.method(), 'POST');
        assert.equal(new URL(request.url()).pathname, '/wp-json/iarf/v1/members/7/profile');
        const body = request.postDataJSON();
        calls.push(body);
        const response = (await options.respond?.(body, calls.length)) ?? {
            status: 200,
            data: {
                success: true,
                updated: Object.keys(body.fields),
                errors: [],
                persisted: Object.keys(body.fields),
            },
        };
        await route.fulfill({
            status: response.status,
            contentType: 'application/json',
            body: JSON.stringify(response.data),
        });
    });
    await page.goto(options.locale ? `${origin}/?locale=${options.locale}` : origin);
    return { page, context, data, calls, errors };
}
export const save = (page) => page.getByRole('button', { name: 'Save Changes', exact: true });
