import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';

// Exercise the normal production entry, router, query client and actual rows.
const dist = process.env.IARF_BUILD_DIR || path.resolve(import.meta.dirname, '../dist');
const prefix = '/wp-content/plugins/iarf-network/frontend/dist/';
const group = {
    id: 2,
    slug: 'paging-fixture',
    name: 'Paging fixture',
    status: 'public',
    description: '',
    user_status: { is_member: true, is_admin: false, is_mod: false },
    nav_items: [{ id: 1, slug: 'meetings', is_native: true, label: 'Meetings', name: 'Meetings' }],
};
const types = [
    { id: 1, name: 'Type A', slug: 'a', color: '#246FBD' },
    { id: 2, name: 'Type B', slug: 'b', color: '#246FBD' },
];
function rows(scope, count) {
    return Array.from({ length: count }, (_, index) => ({
        id: (scope === 'past' ? 1000 : 2000) + index,
        group_id: 2,
        type_id: (index % 2) + 1,
        type_name: types[index % 2].name,
        type_color: '#246FBD',
        title: `${scope} fixture ${String(index + 1).padStart(3, '0')}`,
        start_at: scope === 'past' ? '2025-01-01T12:00:00Z' : '2030-01-01T12:00:00Z',
        timezone: 'UTC',
        duration_minutes: 60,
        storage_provider: 'local',
        can_manage: false,
    }));
}
let browser, server, origin, state;
const json = (response, value, status = 200) =>
    response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(value));
before(async () => {
    const manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    const styles = collectStaticAssets(manifest, 'index.html').css;
    server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            if (url.pathname.startsWith(prefix)) {
                const asset = path.basename(url.pathname);
                response.setHeader(
                    'Content-Type',
                    asset.endsWith('.css') ? 'text/css' : 'text/javascript',
                );
                response.end(await readFile(path.join(dist, 'assets', asset)));
                return;
            }
            if (url.pathname.startsWith('/wp-json/')) {
                if (url.pathname === '/wp-json/buddypress/v1/groups')
                    return json(response, [
                        {
                            ...group,
                            id: url.searchParams.get('slug') === 'other-paging-fixture' ? 3 : 2,
                            slug: url.searchParams.get('slug') || group.slug,
                            status: state.guest ? 'private' : 'public',
                            user_status: {
                                ...group.user_status,
                                is_member: !state.guest,
                                is_admin: state.manager,
                            },
                        },
                    ]);
                if (/\/iarf\/v1\/groups\/[23]\/settings$/.test(url.pathname))
                    return json(response, {});
                if (/\/iarf\/v1\/groups\/[23]\/meeting-types$/.test(url.pathname))
                    return json(response, types);
                if (/\/iarf\/v1\/groups\/[23]\/meeting-drafts$/.test(url.pathname))
                    return json(response, { items: [], has_more: false, page: 1, per_page: 25 });
                if (
                    /\/iarf\/v1\/groups\/[23]\/meetings\/1000$/.test(url.pathname) &&
                    request.method === 'DELETE'
                ) {
                    state.deleteCalls++;
                    if (state.deleteMode === 'precommit')
                        return json(
                            response,
                            { message: 'Could not verify meeting deletion.' },
                            503,
                        );
                    if (state.deleteMode === 'wrong-scope')
                        return json(
                            response,
                            {
                                message: 'Unrelated deletion outcome.',
                                data: { primary_deleted: true, group_id: 99, meeting_id: 1000 },
                            },
                            503,
                        );
                    state.past = state.past.filter((row) => row.id !== 1000);
                    if (state.deleteMode === 'cleanup')
                        return json(
                            response,
                            {
                                message: 'The meeting was deleted, but cleanup needs attention.',
                                data: { primary_deleted: true, group_id: 2, meeting_id: 1000 },
                            },
                            503,
                        );
                    return json(response, { success: true });
                }
                if (/\/iarf\/v1\/groups\/[23]\/meetings\/1000$/.test(url.pathname))
                    return json(response, {
                        ...state.past[0],
                        can_manage: state.manager,
                        artifacts: [],
                        description: '',
                        announcement: '',
                    });
                if (/\/iarf\/v1\/groups\/[23]\/meetings$/.test(url.pathname)) {
                    const scope = url.searchParams.get('scope') || 'all';
                    const page = Number(url.searchParams.get('page') || 1);
                    const requestedSize = url.searchParams.get('per_page');
                    const size = requestedSize === null ? 0 : Math.min(100, Number(requestedSize));
                    const typeId = Number(url.searchParams.get('type_id'));
                    const all = state[scope].filter((item) => !typeId || item.type_id === typeId);
                    const selected = size ? all.slice((page - 1) * size, page * size) : all;
                    const call = {
                        groupId: Number(url.pathname.split('/')[5]),
                        scope,
                        page,
                        size,
                        typeId,
                        bytes: Buffer.byteLength(JSON.stringify(selected)),
                    };
                    state.calls.push(call);
                    if (state.failScope === scope && state.failPage === page) {
                        return json(response, { message: 'Fixture meeting read failed' }, 503);
                    }
                    if (!state.legacyHeaders)
                        response.setHeader(
                            'X-IARF-Has-More',
                            String(size ? page * size < all.length : false),
                        );
                    return json(response, selected);
                }
                if (url.pathname.endsWith('/capabilities')) return json(response, { actions: {} });
                if (url.pathname.endsWith('/unread-count')) return json(response, { count: 0 });
                if (url.pathname.endsWith('/partner-learning'))
                    return json(response, { status: 'disabled', items: [] });
                if (url.pathname.endsWith('/work') || url.pathname.endsWith('/learning-record'))
                    return json(response, { items: [] });
                if (url.pathname.startsWith('/wp-json/iarf/v1/attendance/'))
                    return json(response, { code: 'attendance_not_found', message: '' }, 404);
                // Empty shell fixtures are independent of the meetings contract.
                return json(response, []);
            }
            const settings = {
                root: '/wp-json/',
                rest_url: '/wp-json/',
                app_root: '/network',
                base_path: '/',
                user_id: 7,
                user_slug: 'fixture',
                user_name: 'Fixture member',
                approval_status: 'approved',
                locale: 'en',
                initial_groups: [],
                capabilities: { actions: {} },
            };
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="${prefix}${file}">`).join('')}</head><body class="iarf-app-page"><div id="iarf-network-app-root"></div><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};</script><script type="module" src="${prefix}${manifest['index.html'].file}"></script></body></html>`,
            );
        } catch (error) {
            response.writeHead(500).end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});
async function open({
    width = 1280,
    past = 113,
    upcoming = 100,
    legacyHeaders = false,
    failScope,
    failPage,
    guest = false,
    manager = false,
    deleteMode,
} = {}) {
    state = {
        past: rows('past', past),
        upcoming: rows('upcoming', upcoming),
        calls: [],
        legacyHeaders,
        failScope,
        failPage,
        guest,
        manager,
        deleteMode,
        deleteCalls: 0,
    };
    const context = await browser.newContext({
        viewport: { width, height: 900 },
        serviceWorkers: 'block',
    });
    await context.route('**/*', (route) =>
        route
            .request()
            .url()
            .startsWith(origin + '/')
            ? route.continue()
            : route.abort(),
    );
    const page = await context.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${origin}/network/groups/paging-fixture/meetings${guest ? '/1000' : ''}`);
    const pastSection = page.locator('section[aria-labelledby="past-meetings-heading"]');
    const upcomingSection = page.locator('section[aria-labelledby="upcoming-meetings-heading"]');
    if (!guest) await pastSection.waitFor();
    return { page, context, errors, pastSection, upcomingSection };
}
const meetingRows = (section) =>
    section.getByRole('button').filter({ has: section.page().locator('h4') });
async function countRows(section, count) {
    await section
        .page()
        .waitForFunction(
            ({ id, count }) =>
                document.querySelectorAll(`section[aria-labelledby="${id}"] button h4`).length ===
                count,
            { id: await section.getAttribute('aria-labelledby'), count },
        );
    assert.equal(await meetingRows(section).count(), count);
}

for (const width of [1280, 390]) {
    test(`real meeting pages reach history beyond 100 and retain bounded upcoming requests (${width}px)`, async () => {
        const fixture = await open({ width });
        const { page, context, errors, pastSection, upcomingSection } = fixture;
        try {
            await countRows(pastSection, 5);
            await countRows(upcomingSection, 25);
            if (process.env.IARF_MEETING_EVIDENCE_DIR) {
                await page.screenshot({
                    path: path.join(process.env.IARF_MEETING_EVIDENCE_DIR, `meetings-${width}.png`),
                    fullPage: true,
                });
            }
            const initialCalls = state.calls.map((call) => ({ ...call }));
            for (let count = 10; count <= 110; count += 5) {
                await pastSection
                    .getByRole('button', { name: 'Load 5 more past meetings' })
                    .click();
                await countRows(pastSection, count);
            }
            await pastSection.getByRole('button', { name: 'Load 5 more past meetings' }).click();
            await countRows(pastSection, 113);
            assert.equal(
                await pastSection
                    .getByRole('button', { name: 'Load 5 more past meetings' })
                    .count(),
                0,
            );
            await pastSection
                .getByRole('heading', { name: 'past fixture 113', exact: true })
                .waitFor();
            for (const count of [50, 75, 100]) {
                await upcomingSection
                    .getByRole('button', { name: 'Load 25 more upcoming meetings' })
                    .click();
                await countRows(upcomingSection, count);
            }
            assert.equal(
                await upcomingSection
                    .getByRole('button', { name: 'Load 25 more upcoming meetings' })
                    .count(),
                0,
                'Exact full final page does not need an empty probe',
            );
            const pastCalls = state.calls.filter((call) => call.scope === 'past');
            assert.deepEqual(
                pastCalls.map((call) => call.page),
                Array.from({ length: 23 }, (_, i) => i + 1),
            );
            assert.ok(pastCalls.every((call) => call.size === 5));
            assert.ok(
                state.calls
                    .filter((call) => call.scope === 'upcoming')
                    .every((call) => call.size === 25),
            );
            assert.equal(new Set(await meetingRows(pastSection).allTextContents()).size, 113);
            assert.deepEqual(errors, []);
            console.log(
                JSON.stringify({
                    measurement: 'meeting-production-paging',
                    width,
                    initialCalls,
                    calls: state.calls,
                    displayedPast: 113,
                    displayedUpcoming: 100,
                }),
            );
            await page.getByRole('button', { name: 'Type A', exact: true }).click();
            await countRows(pastSection, 5);
            await countRows(upcomingSection, 25);
            assert.deepEqual(
                state.calls
                    .slice(-2)
                    .map(({ scope, page, size, typeId }) => ({ scope, page, size, typeId }))
                    .sort((a, b) => a.scope.localeCompare(b.scope)),
                [
                    { scope: 'past', page: 1, size: 5, typeId: 1 },
                    { scope: 'upcoming', page: 1, size: 25, typeId: 1 },
                ],
            );
            const nextGroupResponses = Promise.all(
                ['past', 'upcoming'].map((scope) =>
                    page.waitForResponse((response) => {
                        const url = new URL(response.url());
                        return (
                            url.pathname.endsWith('/groups/3/meetings') &&
                            url.searchParams.get('scope') === scope
                        );
                    }),
                ),
            );
            await page.evaluate(() => {
                history.pushState(null, '', '/network/groups/other-paging-fixture/meetings');
                window.dispatchEvent(new PopStateEvent('popstate'));
            });
            await nextGroupResponses;
            await page.waitForFunction(() => location.pathname.includes('other-paging-fixture'));
            await countRows(pastSection, 5);
            await countRows(upcomingSection, 25);
            assert.ok(
                state.calls
                    .slice(-2)
                    .every((call) => call.groupId === 3 && call.typeId === 0 && call.page === 1),
                'Group-local type selection and pages do not carry into another group',
            );
        } finally {
            await context.close();
        }
    });
}
test('failed next page preserves rows and retries the same page', async () => {
    const { context, pastSection, errors } = await open({
        past: 8,
        upcoming: 0,
        failScope: 'past',
        failPage: 2,
    });
    try {
        await countRows(pastSection, 5);
        await pastSection.getByRole('button', { name: 'Load 5 more past meetings' }).click();
        await pastSection.getByRole('alert').waitFor();
        await countRows(pastSection, 5);
        state.failScope = undefined;
        await pastSection.getByRole('button', { name: 'Retry loading meetings' }).click();
        await countRows(pastSection, 8);
        assert.equal(await pastSection.getByRole('alert').count(), 0);
        assert.equal(
            await pastSection.getByRole('button', { name: 'Load 5 more past meetings' }).count(),
            0,
        );
        assert.ok(
            state.calls
                .filter((call) => call.scope === 'past')
                .slice(1)
                .every((call) => call.page === 2),
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
test('initial read failure is visible and does not claim empty history', async () => {
    const { context, pastSection } = await open({ failScope: 'past', failPage: 1 });
    try {
        await pastSection.getByRole('alert').waitFor();
        assert.equal(
            await pastSection.getByText('No past meetings have been recorded yet.').count(),
            0,
        );
        state.failScope = undefined;
        await pastSection.getByRole('button', { name: 'Retry loading meetings' }).click();
        await countRows(pastSection, 5);
    } finally {
        await context.close();
    }
});
test('old server without lookahead headers remains traversable', async () => {
    const { context, pastSection } = await open({ past: 10, upcoming: 0, legacyHeaders: true });
    try {
        await countRows(pastSection, 5);
        await pastSection.getByRole('button', { name: 'Load 5 more past meetings' }).click();
        await countRows(pastSection, 10);
        await pastSection.getByRole('button', { name: 'Load 5 more past meetings' }).click();
        await pastSection
            .getByRole('button', { name: 'Load 5 more past meetings' })
            .waitFor({ state: 'detached' });
        await countRows(pastSection, 10);
        assert.deepEqual(
            state.calls.filter((call) => call.scope === 'past').map((call) => call.page),
            [1, 2, 3],
        );
    } finally {
        await context.close();
    }
});

test('meeting invitation opens its exact record without rendering group-wide collections', async () => {
    const { context, page, errors } = await open({ guest: true });
    try {
        await page.getByRole('heading', { name: 'past fixture 001', exact: true }).waitFor();
        assert.equal(
            await page
                .locator(
                    'section[aria-labelledby="past-meetings-heading"], section[aria-labelledby="upcoming-meetings-heading"]',
                )
                .count(),
            0,
        );
        assert.deepEqual(state.calls, [], 'No group-wide list is requested by the meeting guest');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

for (const width of [1280, 390]) {
    for (const deleteMode of ['success', 'precommit', 'cleanup', 'wrong-scope']) {
        test(`meeting deletion reconciles ${deleteMode} without a second request (${width}px)`, async () => {
            const { page, context, errors, pastSection } = await open({
                width,
                past: 2,
                upcoming: 0,
                manager: true,
                deleteMode,
            });
            try {
                await countRows(pastSection, 2);
                await meetingRows(pastSection).filter({ hasText: 'past fixture 001' }).click();
                const details = page.getByRole('dialog', { name: 'past fixture 001', exact: true });
                await details.getByRole('tab', { name: 'Settings', exact: true }).click();
                await details.getByRole('button', { name: 'Delete meeting', exact: true }).click();
                const confirmation = page.getByRole('alertdialog', {
                    name: 'Delete meeting?',
                    exact: true,
                });
                await confirmation
                    .getByRole('button', { name: 'Delete meeting', exact: true })
                    .click();

                if (deleteMode === 'success' || deleteMode === 'cleanup') {
                    await page.waitForFunction(() => location.pathname.endsWith('/meetings'));
                    await countRows(pastSection, 1);
                    await details.waitFor({ state: 'detached' });
                    assert.equal(await details.count(), 0);
                    assert.equal(
                        await pastSection
                            .getByRole('heading', { name: 'past fixture 001', exact: true })
                            .count(),
                        0,
                    );
                } else {
                    await page
                        .getByText(
                            deleteMode === 'precommit'
                                ? 'Could not verify meeting deletion.'
                                : 'Unrelated deletion outcome.',
                            { exact: true },
                        )
                        .waitFor();
                    assert.equal(
                        await details.count(),
                        1,
                        'Unconfirmed or unrelated deletion cannot close this record',
                    );
                    assert.ok(new URL(page.url()).pathname.endsWith('/meetings/1000'));
                    await details
                        .getByRole('button', { name: 'Close meeting', exact: true })
                        .click();
                    await countRows(pastSection, 2);
                }
                if (deleteMode === 'cleanup') {
                    await page
                        .getByText('The meeting was deleted, but cleanup needs attention.', {
                            exact: true,
                        })
                        .waitFor();
                    if (process.env.IARF_MEETING_EVIDENCE_DIR) {
                        await page
                            .locator('section', {
                                hasText: 'The meeting was deleted, but cleanup needs attention.',
                            })
                            .last()
                            .evaluate(async (element) => {
                                await Promise.all(
                                    element.getAnimations().map((animation) => animation.finished),
                                );
                            });
                        await page.screenshot({
                            path: path.join(
                                process.env.IARF_MEETING_EVIDENCE_DIR,
                                `deletion-cleanup-${width}.png`,
                            ),
                            fullPage: true,
                        });
                    }
                }
                assert.equal(state.deleteCalls, 1);
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        });
    }
}
