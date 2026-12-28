import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import { expect } from '@playwright/test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import React from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import{BrowserRouter}from'react-router';
import AdminUsers from './src/features/directory/pages/AdminUsers';
import MembersList from './src/features/directory/pages/MembersList';
import ActivityFeed from './src/features/activity/pages/ActivityFeed';
import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
const surface=new URLSearchParams(location.search).get('surface')??'directory';
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><BrowserRouter><RouteLoadingSessionProvider>{surface==='admin'?<AdminUsers/>:surface==='feed'?<ActivityFeed/>:<MembersList/>}</RouteLoadingSessionProvider></BrowserRouter></QueryClientProvider>);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-member-review-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'member-review-entry.tsx',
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
                name: 'review-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({
                        contents: `const notice=(level,message)=>window.fixture.notices.push({level,message});export const toast={error:m=>notice('error',m),success:m=>notice('success',m),warning:m=>notice('warning',m),info:m=>notice('info',m)};export const confirmDialog=async options=>{window.fixture.confirmations.push(options);return window.fixture.confirm;};export const promptDialog=async()=>null;`,
                        loader: 'js',
                    }));
                    b.onLoad({ filter: /undoContextState\.ts$/ }, () => ({
                        contents: 'export const useUndo=()=>({restoredDraft:null});',
                        loader: 'ts',
                    }));
                    b.onLoad({ filter: /(?:ActivityItem|CompactActivityCard)\.tsx$/ }, () => ({
                        contents:
                            'export default function Card({item}){return <article data-feed-card>{item.content}</article>}',
                        loader: 'tsx',
                    }));
                    b.onLoad(
                        {
                            filter: /(?:ForumSidebar|TopicList|ForumBreadcrumbs|NetworkDigestWidget|NetworkDigestSignupModal|ExpandedPostCollapseButton|RecommendationMenu|PostUpdateModal)\.tsx$/,
                        },
                        () => ({
                            contents: 'export default function Boundary(){return null}',
                            loader: 'tsx',
                        }),
                    );
                    b.onLoad({ filter: /CollapsibleActivitySidebar\.tsx$/ }, () => ({
                        contents:
                            'export default function Sidebar({children}){return <aside>{children}</aside>}',
                        loader: 'tsx',
                    }));
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else if (req.url === '/style.css' && process.env.IARF_REVIEW_CSS) {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(process.env.IARF_REVIEW_CSS));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Member review fixture</title>${process.env.IARF_REVIEW_CSS ? '<link rel="stylesheet" href="/style.css">' : ''}</head><body class="iarf-app-page"><main id="root" class="iarf-network iarf-app iarf-app--network" data-iarf-app="network" data-iarf-product="network" data-iarf-appearance="v1" style="padding:20px;max-width:1200px;margin:auto"></main><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,is_site_admin:true,root:'/wp-json/',app_root:'/network'};window.fixture={notices:[],confirmations:[],confirm:false};</script><script type="module" src="/main.js"></script></body></html>`,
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

const account = (id, name = `Member ${id}`) => ({
    id,
    name,
    login: `member${id}`,
    slug: `member-${id}`,
    email: `member${id}@example.test`,
    registered: '2026-10-01 12:00:00',
    approval_status: id <= 2 ? 'pending' : 'approved',
    avatar: '',
});
const alpha = account(1, 'Alpha Applicant');
const beta = account(2, 'Beta Applicant');
const profile = (user) => ({
    ...user,
    account_email: user.email,
    xprofile_groups: [
        {
            id: 1,
            name: 'Registration profile',
            fields: [
                ['Name', 'textbox', user.name],
                ['Bio (required)', 'wp-biography', `<p>${user.name} biography</p>`],
                ['Function', 'textbox', 'Volunteer'],
                ['Country', 'textbox', 'India'],
                ['Phone number', 'telephone', '+48123456789'],
                ['IARF Chapter', 'selectbox', 'British Chapter'],
                ['IARF Member Organisation', 'selectbox', 'ANZUUA'],
                ['Email', 'textbox', 'contact@example.test'],
                ['Last Name', 'textbox', 'Applicant'],
                ['Username', 'textbox', user.login],
                ['Apps', 'multiselectbox', ['WhatsApp', 'Signal']],
                ['Pronouns', 'multiselectbox', ['they/them', 'she/her']],
                ['Optional field', 'textbox', ''],
            ].map(([name, type, value], index) => ({
                id: index + 10,
                name,
                type,
                value: type === 'telephone' && user.id === 2 ? '<a href="tel:"></a>' : value,
                raw_value: type === 'telephone' && user.id === 2 ? '' : value,
                is_required: index === 1,
            })),
        },
    ],
});

/** What a request for members asked for, with every answer of each filter. */
function requested(url) {
    const { searchParams } = new URL(url);
    const filters = {};
    for (const [name, value] of searchParams) {
        const key = /^filters\[([^\]]+)\]\[\d*\]$/.exec(name)?.[1];
        if (key) (filters[key] ??= []).push(value);
    }
    return {
        filters,
        page: searchParams.get('page'),
        search: searchParams.get('search'),
        sort: searchParams.get('sort'),
        memberType: searchParams.get('member_type'),
        include: searchParams.get('include'),
    };
}
/** The menu of one filter, and what is chosen in all of them. */
const menu = (page, label) =>
    page.locator('.filter-menu', { has: page.locator('button', { hasText: label }) });
async function choose(page, label, answer) {
    await menu(page, label).getByRole('button').click();
    await menu(page, label).getByLabel(answer, { exact: false }).click();
    await page.keyboard.press('Escape');
}
const chosen = (page) =>
    page
        .getByRole('list', { name: 'Active filters' })
        .getByRole('button', { name: /^Remove/ })
        .allInnerTexts();

async function open(surface, width = 1280, options = {}) {
    const page = await browser.newPage({ viewport: { width, height: 1000 } });
    page.setDefaultTimeout(8000);
    const requests = [],
        commands = [],
        errors = [];
    let failDetail = false,
        failMembers = false,
        failFeed = options.feedFailure || false;
    const directorySchema = options.directorySchema || {
        schema_version: 1,
        revision: 'fixture-directory',
        filters: [
            {
                field_key: 'iarf.country',
                label: 'Country',
                url_alias: 'country',
                options: ['India', 'Latvia', 'Côte d’Ivoire'].map((value) => ({
                    value,
                    label: value,
                })),
            },
            {
                field_key: 'iarf.chapter',
                label: 'Chapter',
                url_alias: 'chapter',
                options: [{ value: 'British Chapter', label: 'British Chapter' }],
            },
            {
                field_key: 'iarf.organisation',
                label: 'Organisation',
                url_alias: 'organisation',
                options: ['ANZUUA', 'Faith & Peace / Europe'].map((value) => ({
                    value,
                    label: value,
                })),
            },
        ],
        details: [],
        member_types: [
            { slug: 'trustees', label: 'Trustees' },
            { slug: 'council-member', label: 'Council Members' },
            { slug: 'staff', label: 'Staff' },
        ],
        defaults: { sort: 'active', view: 'grid' },
    };
    if (options.lang)
        await page.route(`${origin}/?*`, async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace('lang="en"', `lang="${options.lang}"`);
            await route.fulfill({ response, body });
        });
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request(),
            url = new URL(request.url()),
            pathname = url.pathname;
        requests.push({ method: request.method(), url: url.href });
        const send = (data, status = 200, headers = {}) =>
            route.fulfill({
                status,
                contentType: 'application/json',
                headers,
                body: JSON.stringify(data),
            });
        if (request.method() !== 'GET') {
            if (/\/admin\/users\//.test(pathname)) {
                commands.push({ path: pathname, method: request.method() });
                await new Promise((resolve) => setTimeout(resolve, 250));
                if (options.commandResult) return send({ success: true, ...options.commandResult });
                return send({ message: 'Controlled approval failure' }, 500);
            }
            return send({});
        }
        if (pathname.endsWith('/directory/schema')) return send(directorySchema);
        if (pathname.endsWith('/admin/users')) {
            const pending = url.searchParams.get('status') === 'pending',
                query = url.searchParams.get('search') || '',
                pageNum = Number(url.searchParams.get('page') || 1);
            const all = pending
                ? [alpha, beta]
                : [alpha, beta, ...Array.from({ length: 21 }, (_, i) => account(i + 3))];
            const users = all.filter(
                (user) =>
                    !query ||
                    `${user.name} ${user.email} ${user.login}`
                        .toLowerCase()
                        .includes(query.toLowerCase()),
            );
            return send({
                users: users.slice((pageNum - 1) * 20, pageNum * 20),
                total: users.length,
                page: pageNum,
                per_page: 20,
                total_pages: Math.ceil(users.length / 20),
            });
        }
        const detail = pathname.match(/\/admin\/users\/(\d+)$/);
        if (detail) {
            if (failDetail) return send({ message: 'Controlled profile read failure' }, 500);
            const id = Number(detail[1]);
            return send({
                ...profile(id === 1 ? alpha : id === 2 ? beta : account(id)),
                ...(options.profileOverrides || {}),
            });
        }
        if (pathname.endsWith('/directory/members')) {
            if (failMembers) return send({ message: 'Controlled directory failure' }, 500);
            const includeSchema = url.searchParams.get('include') === 'schema';
            const { filters } = requested(url);
            for (const key of Object.keys(filters))
                if (
                    !directorySchema.filters.some(
                        (entry) => entry.field_key === key || entry.url_alias === key,
                    )
                )
                    return send(
                        { code: 'directory_filter_unavailable', message: 'Filter is unavailable.' },
                        400,
                    );
            const country = (filters['iarf.country'] ?? filters.country ?? ['Latvia'])[0];
            const requestedType = url.searchParams.get('member_type');
            if (
                requestedType &&
                !directorySchema.member_types.some((entry) => entry.slug === requestedType)
            )
                return send(
                    { code: 'directory_invalid_parameter', message: 'Request is invalid.' },
                    400,
                );
            if (url.searchParams.get('search') === 'No matches')
                return send({
                    items: [],
                    total: 0,
                    total_pages: 0,
                    page: 1,
                    per_page: 20,
                    ...(includeSchema ? { schema: directorySchema } : {}),
                });
            const pageNum = Number(url.searchParams.get('page'));
            const users = [
                {
                    ...account(pageNum),
                    name: `Directory result ${pageNum}`,
                    member_types_display: [],
                    directory_badges: [],
                    directory_summary: 'Public biography',
                    directory_details: [
                        {
                            field_key: 'iarf.country',
                            label: 'Country',
                            value: country,
                            icon: 'globe',
                        },
                    ],
                },
            ];
            return send({
                items: users,
                total: 2,
                total_pages: 2,
                page: pageNum,
                per_page: 20,
                ...(includeSchema ? { schema: directorySchema } : {}),
            });
        }
        if (pathname.endsWith('/buddypress/v1/activity')) {
            if (failFeed)
                return route.fulfill({
                    status: 429,
                    contentType: 'text/html',
                    body: '<h1>429 Too Many Requests</h1>',
                });
            return send(
                Array.from({ length: 20 }, (_, i) => ({
                    id: i + 1,
                    type: 'activity_update',
                    component: 'activity',
                    content: `Feed post ${i + 1}`,
                    user_id: 7,
                    date: '2026-10-01T12:00:00Z',
                    comments: [],
                })),
                200,
                { 'x-wp-totalpages': '1' },
            );
        }
        if (pathname.endsWith('/activity/pinned')) return send(null);
        if (pathname.endsWith('/global-settings')) return send({ forum_themes: [] });
        return send([]);
    });
    // The directory is the default: a parameter it does not know would change its first request.
    const query = new URLSearchParams({
        ...options.query,
        ...(surface === 'directory' ? {} : { surface }),
    });
    await page.goto(`${origin}/?${query}`);
    if (process.env.IARF_REVIEW_CSS && surface !== 'feed') {
        const grid = page.locator('#root .grid').first();
        await grid.waitFor();
        assert.equal(await grid.evaluate((element) => getComputedStyle(element).display), 'grid');
    }
    return {
        page,
        requests,
        commands,
        errors,
        failDetails: (value) => {
            failDetail = value;
        },
        failDirectory: (value) => {
            failMembers = value;
        },
        failActivity: (value) => {
            failFeed = value;
        },
    };
}

for (const width of [1280, 390]) {
    test(`directory ${width}: shared URLs restore filters, search, sorting and browser history`, async () => {
        const query = {
            country: 'Côte d’Ivoire',
            chapter: 'British Chapter',
            organisation: 'Faith & Peace / Europe',
            member_type: 'staff',
            search: 'Alpha & Beta',
            sort: 'alphabetical',
            campaign: 'shared-directory',
        };
        const { page, requests, errors } = await open('directory', width, { query });
        const params = () => new URL(page.url()).searchParams;
        const asked = () =>
            requests
                .filter((request) => request.url.includes('/directory/members'))
                .map((request) => requested(request.url));
        const answers = [query.country, query.chapter, query.organisation, 'Staff'];
        try {
            await page.getByText('Directory result 1', { exact: true }).first().waitFor();
            await expect.poll(() => chosen(page)).toEqual(answers);
            assert.equal(
                await page.getByLabel('Search members', { exact: true }).inputValue(),
                query.search,
            );
            assert.equal(await page.getByLabel('Sort members').inputValue(), query.sort);

            // A parameter that may be a filter of this site is settled by the schema first.
            assert.equal(asked().length, 1);
            assert.equal(asked()[0].include, null);
            assert.deepEqual(asked()[0].filters, {
                'iarf.country': [query.country],
                'iarf.chapter': [query.chapter],
                'iarf.organisation': [query.organisation],
            });
            assert.equal(asked()[0].memberType, query.member_type);
            assert.equal(asked()[0].search, query.search);
            assert.equal(asked()[0].sort, query.sort);

            // A second answer to the same question widens the list and joins the address.
            await choose(page, 'Country', 'India');
            await page.waitForURL((url) => url.searchParams.getAll('country').length === 2);
            assert.deepEqual(params().getAll('country'), [query.country, 'India']);
            assert.equal(params().get('organisation'), query.organisation);
            assert.equal(params().get('campaign'), query.campaign);
            await expect
                .poll(() => asked().at(-1).filters['iarf.country'])
                .toEqual([query.country, 'India']);
            await page.reload();
            const both = [query.country, 'India', query.chapter, query.organisation, 'Staff'];
            await expect.poll(() => chosen(page)).toEqual(both);

            await page.goBack();
            await expect.poll(() => chosen(page)).toEqual(answers);
            await page.goForward();
            await expect.poll(() => chosen(page)).toEqual(both);
            await page.getByRole('button', { name: 'Remove Staff' }).click();
            await page.waitForURL((url) => !url.searchParams.has('member_type'));
            await page.goBack();
            await expect.poll(() => chosen(page)).toEqual(both);

            await page.getByRole('button', { name: 'Clear All', exact: true }).click();
            await page.waitForURL((url) => !url.searchParams.has('country'));
            for (const key of ['country', 'chapter', 'organisation', 'member_type'])
                assert.equal(params().has(key), false);
            for (const key of ['search', 'sort', 'campaign'])
                assert.equal(params().get(key), query[key]);
            await expect.poll(() => chosen(page)).toEqual([]);
            await page.goBack();
            await expect.poll(() => chosen(page)).toEqual(both);

            await page.getByLabel('Sort members').selectOption('active');
            await page.waitForURL((url) => !url.searchParams.has('sort'));
            const historyLength = await page.evaluate(() => history.length);
            await page.getByLabel('Search members', { exact: true }).fill('John + Jane');
            await page.waitForURL((url) => url.searchParams.get('search') === 'John + Jane');
            assert.equal(await page.evaluate(() => history.length), historyLength);
            await page.getByLabel('Search members', { exact: true }).fill('');
            await page.waitForURL((url) => !url.searchParams.has('search'));
            await page.getByLabel('Search members', { exact: true }).fill('No matches');
            await page.getByRole('button', { name: 'Reset Filters', exact: true }).click();
            await page.waitForURL((url) => !url.searchParams.has('search'));
            await expect(page.getByLabel('Search members', { exact: true })).toHaveValue('');
            for (const key of ['country', 'chapter', 'organisation', 'member_type', 'search'])
                assert.equal(params().has(key), false);
            assert.equal(params().get('campaign'), query.campaign);
            await page.getByText('Directory result 1', { exact: true }).first().waitFor();
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`directory ${width}: the first page brings the filters along in one request`, async () => {
        const { page, requests, errors } = await open('directory', width, {
            query: { country: 'India', member_type: 'staff' },
        });
        try {
            await page.getByText('Directory result 1', { exact: true }).first().waitFor();
            await expect.poll(() => chosen(page)).toEqual(['India', 'Staff']);
            const [first, ...others] = requests.filter(({ url }) => url.includes('/directory/'));
            assert.deepEqual(others, []);
            assert.deepEqual(requested(first.url), {
                filters: { country: ['India'] },
                page: '1',
                search: null,
                sort: null,
                memberType: 'staff',
                include: 'schema',
            });
            await page.getByRole('button', { name: 'Remove Staff' }).click();
            await expect
                .poll(() => requested(requests.at(-1).url))
                .toMatchObject({
                    filters: { 'iarf.country': ['India'] },
                    memberType: null,
                    include: null,
                });
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`directory ${width}: supported combined filters, totals, paging, search and retry`, async () => {
        const { page, requests, errors, failDirectory } = await open('directory', width);
        try {
            await page.getByText('Directory result 1', { exact: true }).first().waitFor();
            assert.equal(await menu(page, 'Region').count(), 0);
            await choose(page, 'Country', 'India');
            await choose(page, 'Chapter', 'British Chapter');
            await choose(page, 'Organisation', 'ANZUUA');
            await choose(page, 'Member type', 'Staff');
            await expect
                .poll(() => chosen(page))
                .toEqual(['India', 'British Chapter', 'ANZUUA', 'Staff']);
            await page.waitForFunction(() => document.body.textContent.includes('2 members found'));
            const last = () =>
                requested(requests.filter((r) => r.url.includes('/directory/members')).at(-1).url);
            await expect.poll(() => last().memberType).toBe('staff');
            assert.deepEqual(last().filters, {
                'iarf.country': ['India'],
                'iarf.chapter': ['British Chapter'],
                'iarf.organisation': ['ANZUUA'],
            });
            await page.getByRole('button', { name: 'List view', exact: true }).click();
            assert.equal(
                await page.getByRole('button', { name: 'List view' }).getAttribute('aria-pressed'),
                'true',
            );
            await page.getByRole('button', { name: /Load More/i }).click();
            await page.getByText('Directory result 2', { exact: true }).first().waitFor();
            assert.equal(await page.getByRole('button', { name: /Load More/i }).count(), 0);
            const before = requests.filter((r) => r.url.includes('/directory/members')).length;
            for (const request of requests) {
                if (!request.url.includes('/directory/members')) continue;
                const parsed = new URL(request.url);
                const isFirstPage =
                    parsed.searchParams.get('page') === '1' &&
                    parsed.searchParams.get('include') === 'schema';
                assert.equal(
                    parsed.searchParams.get('include'),
                    isFirstPage ? 'schema' : null,
                    'only the first page request includes the schema',
                );
            }
            await page
                .getByLabel('Search members', { exact: true })
                .pressSequentially('Alpha', { delay: 20 });
            await page.waitForFunction(() => document.body.textContent.includes('showing 1'));
            await page.waitForTimeout(380);
            assert.equal(
                requests.filter((r) => r.url.includes('/directory/members')).length,
                before + 1,
            );
            assert.equal(
                new URL(
                    requests.filter((r) => r.url.includes('/directory/members')).at(-1).url,
                ).searchParams.get('include'),
                null,
            );
            failDirectory(true);
            await page.getByLabel('Search members', { exact: true }).fill('Failure');
            await page.getByRole('alert').getByText('Controlled directory failure').waitFor();
            failDirectory(false);
            await page.getByRole('button', { name: 'Try again' }).click();
            await page.getByText('Directory result 1', { exact: true }).first().waitFor();
            assert.deepEqual(errors, []);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            if (process.env.IARF_REVIEW_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(process.env.IARF_REVIEW_SCREENSHOTS, `directory-${width}.png`),
                    fullPage: true,
                });
        } finally {
            await page.close();
        }
    });
    test(`admin ${width}: complete profile, browse/search/page, guarded decisions and read failure`, async () => {
        const { page, requests, commands, errors, failDetails } = await open('admin', width);
        try {
            const review = page.getByRole('region', { name: 'Account review' });
            await review.getByRole('heading', { name: 'Alpha Applicant', exact: true }).waitFor();
            for (const label of [
                'Phone number',
                'Email',
                'Apps',
                'Pronouns',
                'Optional field',
                'IARF Member Organisation',
            ])
                assert.ok((await review.textContent()).includes(label));
            assert.ok((await review.textContent()).includes('they/them, she/her'));
            assert.ok((await review.textContent()).includes('Not provided'));
            if (process.env.IARF_REVIEW_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_REVIEW_SCREENSHOTS,
                        `admin-pending-${width}.png`,
                    ),
                    fullPage: true,
                });
            assert.equal(
                await review.getByRole('link', { name: '+48123456789' }).getAttribute('href'),
                'tel:+48123456789',
            );
            assert.equal(commands.length, 0);
            await review.getByRole('button', { name: 'Reject and delete', exact: true }).click();
            assert.equal(commands.length, 0);
            assert.equal(await page.evaluate(() => window.fixture.confirmations.length), 1);
            await review.getByRole('button', { name: 'Approve account', exact: true }).click();
            await page.waitForFunction(() => window.fixture.notices.length > 0);
            assert.equal(commands.length, 1);
            assert.ok(commands[0].path.endsWith('/users/1/approve'));
            assert.equal(
                await review.getByRole('heading', { name: 'Alpha Applicant', exact: true }).count(),
                1,
            );
            await page.getByRole('button', { name: /Beta Applicant.*Joined/ }).click();
            await review.getByRole('heading', { name: 'Beta Applicant', exact: true }).waitFor();
            await review.getByText(/^Not provided: .*Phone number/).waitFor();
            // The decision stands beside the name, above the profile.
            const top = async (locator) => (await locator.boundingBox()).y;
            assert.ok(
                (await top(review.getByRole('button', { name: 'Approve account' }))) <
                    (await top(review.getByRole('heading', { level: 3 }).first())),
            );
            assert.equal(await review.getByText('11 of 13 fields provided').count(), 1);
            assert.equal(
                await review.getByRole('heading', { name: 'Alpha Applicant', exact: true }).count(),
                0,
            );
            await page.getByRole('button', { name: 'All accounts', exact: true }).click();
            await page.getByText('Page 1 of 2').waitFor();
            await page.getByRole('button', { name: 'Next page', exact: true }).click();
            await page.getByText('Page 2 of 2').waitFor();
            await review.getByRole('heading', { name: 'Member 21', exact: true }).waitFor();
            await page.getByLabel('Search accounts', { exact: true }).fill('Beta');
            await review.getByRole('heading', { name: 'Beta Applicant', exact: true }).waitFor();
            assert.ok(requests.some((r) => /search=Beta/.test(r.url)));
            failDetails(true);
            await page.getByLabel('Search accounts', { exact: true }).fill('Member 23');
            await review.getByRole('heading', { name: 'Could not load this profile' }).waitFor();
            assert.equal(await review.getByRole('button', { name: 'Approve account' }).count(), 0);
            failDetails(false);
            await review.getByRole('button', { name: 'Try again' }).click();
            await review.getByRole('heading', { name: 'Member 23', exact: true }).waitFor();
            assert.deepEqual(errors, []);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            if (process.env.IARF_REVIEW_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(process.env.IARF_REVIEW_SCREENSHOTS, `admin-${width}.png`),
                    fullPage: true,
                });
        } finally {
            await page.close();
        }
    });
}

test('countries and languages are named in the reader’s own language', async () => {
    const answers = (...values) => values.map((value) => ({ value, label: value, count: 1 }));
    const { page, requests, errors } = await open('directory', 1280, {
        lang: 'de-DE',
        directorySchema: {
            schema_version: 1,
            revision: 'names',
            filters: [
                {
                    field_key: 'iarf.country',
                    label: 'Land',
                    url_alias: 'country',
                    options: answers('Austria', 'Latvia'),
                },
                {
                    field_key: 'site.languages',
                    label: 'Sprachen',
                    url_alias: 'languages',
                    options: answers('English', 'German', 'Japanese'),
                },
            ],
            details: [],
            member_types: [],
            defaults: { sort: 'active', view: 'grid' },
        },
        query: { country: 'Latvia', languages: 'German' },
    });
    try {
        await page.getByText('Directory result 1', { exact: true }).first().waitFor();
        await expect.poll(() => chosen(page)).toEqual(['Lettland', 'Deutsch']);
        await expect(page.locator('.member-directory-card').first()).toContainText('Lettland');
        await menu(page, 'Sprachen').getByRole('button').click();
        assert.deepEqual(
            await menu(page, 'Sprachen').locator('label span:first-of-type').allInnerTexts(),
            ['Deutsch', 'Englisch', 'Japanisch'],
        );
        await menu(page, 'Sprachen').getByLabel('Englisch').check();
        await expect
            .poll(() => requested(requests.at(-1).url).filters)
            .toEqual({ 'iarf.country': ['Latvia'], 'site.languages': ['German', 'English'] });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('unaffiliated directory uses configured keys and removes only unavailable selections', async () => {
    const directorySchema = {
        schema_version: 1,
        revision: 'independent-site',
        filters: [
            {
                field_key: 'custom.region',
                label: 'Region',
                url_alias: null,
                options: [{ value: 'north & east', label: 'Northern community' }],
            },
        ],
        details: [],
        member_types: [{ slug: 'volunteer', label: 'Volunteers' }],
        defaults: { sort: 'alphabetical', view: 'list' },
    };
    const { page, requests, errors } = await open('directory', 390, {
        directorySchema,
        query: { 'filter[custom.region]': 'north & east', country: 'Japan', campaign: 'retained' },
    });
    try {
        await expect(page.getByRole('alert')).toContainText('no longer available');
        assert.equal(
            requests.some((request) => request.url.includes('/directory/members')),
            false,
        );
        await page.getByRole('button', { name: 'Remove unavailable filters' }).click();
        await page.getByText('Directory result 1', { exact: true }).first().waitFor();
        await expect.poll(() => chosen(page)).toEqual(['Northern community']);
        assert.equal(await menu(page, 'Country').count(), 0);
        await menu(page, 'Member type').getByRole('button').click();
        assert.deepEqual(await page.getByRole('radio').count(), 1);
        await expect(page.getByRole('radio', { name: 'Volunteers' })).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByLabel('Sort members')).toHaveValue('alphabetical');
        await expect(page.getByRole('button', { name: 'List view', exact: true })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        const request = requested(
            requests.filter((entry) => entry.url.includes('/directory/members')).at(-1).url,
        );
        assert.deepEqual(request.filters, { 'custom.region': ['north & east'] });
        assert.equal(new URL(page.url()).searchParams.get('campaign'), 'retained');
        directorySchema.filters[0].label = 'Community area';
        await page.reload();
        await expect(menu(page, 'Community area')).toHaveCount(1);
        await expect.poll(() => chosen(page)).toEqual(['Northern community']);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('feed honors a full final page and preserves threaded comments', async () => {
    const { page, requests, errors } = await open('feed');
    try {
        await page.locator('[data-feed-card]').nth(19).waitFor();
        assert.equal(await page.getByRole('button', { name: 'Load More' }).count(), 0);
        const url = new URL(
            requests.find((request) => request.url.includes('/buddypress/v1/activity')).url,
        );
        assert.equal(url.searchParams.get('display_comments'), 'threaded');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

for (const width of [1280, 390]) {
    test(`feed ${width}: a throttled request shows an error and can be retried`, async () => {
        const { page, requests, errors, failActivity } = await open('feed', width, {
            feedFailure: true,
        });
        try {
            const alert = page.getByRole('alert');
            await alert.getByText('Could not load the activity feed', { exact: true }).waitFor();
            assert.equal(await page.getByText('No activity found.', { exact: true }).count(), 0);
            assert.equal(await page.locator('[data-feed-card]').count(), 0);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            if (process.env.IARF_REVIEW_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(process.env.IARF_REVIEW_SCREENSHOTS, `feed-error-${width}.png`),
                    fullPage: true,
                });
            failActivity(false);
            await alert.getByRole('button', { name: 'Try again', exact: true }).click();
            await page.locator('[data-feed-card]').nth(19).waitFor();
            assert.equal(await page.getByRole('alert').count(), 0);
            assert.equal(
                requests.filter((request) => request.url.includes('/buddypress/v1/activity'))
                    .length,
                2,
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}

test('saved approval with a mail failure warns the administrator', async () => {
    const f = await open('admin', 1200, { commandResult: { email_sent: false } });
    const review = f.page.getByRole('region', { name: 'Account review' });
    await review.getByRole('button', { name: 'Approve account', exact: true }).click();
    await f.page.waitForFunction(() => window.fixture.notices.some((n) => n.level === 'warning'));
    const notices = await f.page.evaluate(() => window.fixture.notices);
    assert.ok(
        notices.some((n) =>
            n.message.includes('Account approved, but the welcome email could not be sent.'),
        ),
    );
    assert.equal(f.commands.length, 1);
    assert.deepEqual(f.errors, []);
    await f.page.close();
});

test('processing approval mail is described as unconfirmed and can be checked again', async () => {
    const f = await open('admin', 1200, {
        profileOverrides: { approval_status: 'approved', approval_email_status: 'processing' },
        commandResult: { email_sent: false, email_status: 'processing' },
    });
    const review = f.page.getByRole('region', { name: 'Account review' });
    await review
        .getByRole('alert')
        .filter({ hasText: 'Welcome email submission is awaiting confirmation.' })
        .waitFor();
    await review.getByRole('button', { name: 'Retry welcome email' }).click();
    await f.page.waitForFunction(() => window.fixture.notices.some((n) => n.level === 'info'));
    const notices = await f.page.evaluate(() => window.fixture.notices);
    assert.ok(
        notices.some((n) => n.message.includes('Email submission is awaiting confirmation.')),
    );
    assert.equal(f.commands.length, 1);
    assert.deepEqual(f.errors, []);
    await f.page.close();
});

test('an administrator deletes nobody from the directory; a card leads to the account', async () => {
    const { page, errors } = await open('directory');
    try {
        const card = page.locator('.member-directory-card').first();
        await card.getByRole('link', { name: /^Manage the account of / }).waitFor();
        const href = await card
            .getByRole('link', { name: /^Manage the account of / })
            .getAttribute('href');
        assert.match(href, /\/network\/admin\/users\?account=\d+$/);
        assert.equal(await page.getByRole('button', { name: /Delete/ }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a link to one account opens that account, also when the list does not show it', async () => {
    const { page } = await open('admin', 390, { query: { account: 23 } });
    try {
        const review = page.getByRole('region', { name: 'Account review' });
        await review.getByRole('heading', { name: 'Member 23', exact: true }).waitFor();
        assert.equal(
            await page.getByRole('button', { name: 'All accounts' }).getAttribute('aria-pressed'),
            'true',
        );
        await expect
            .poll(() => review.evaluate((box) => Math.round(box.getBoundingClientRect().top)))
            .toBeLessThan(200);
    } finally {
        await page.close();
    }
});
