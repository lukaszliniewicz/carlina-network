import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const apiIndex = JSON.stringify(path.join(root, 'src/api/index.ts'));

// The roster screens over stand-ins for the API, feedback and member directory: the components
// are the real ones, and every request they make is recorded in window.fixture.calls.
const entry = `
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createMemoryRouter, Outlet, RouterProvider } from 'react-router';
import GroupRoster from './src/features/groups/pages/GroupRoster.tsx';

const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
const group = { id: 4, slug: 'roster-test', name: 'Roster test group', user_status: { is_admin: window.fixture.isAdmin !== false, is_member: true } };
const router = createMemoryRouter(
    [{ path: '/groups/:slug/roster', element: <Outlet context={{ group }} />, children: [{ index: true, element: <GroupRoster /> }] }],
    { initialEntries: [location.pathname + location.search] },
);
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={client}><RouterProvider router={router} /></QueryClientProvider>,
);
`;

const fixtureApi = `
export * from ${apiIndex};
const state = () => window.fixture;
const record = (name, args) => state().calls.push({ name, args: JSON.parse(JSON.stringify(args ?? null)) });
export const getGroupContainers = async () => state().containers;
export const getRosterMetadata = async (groupId, rosterId) => {
    record('getRosterMetadata', { groupId, rosterId });
    if (state().metadataFailure) throw new Error('Controlled read failure');
    return {
        roster_id: rosterId,
        group_id: groupId,
        description: state().description,
        can_manage: state().canManage !== false,
    };
};
export const updateRosterMetadata = async (groupId, rosterId, description) => {
    record('updateRosterMetadata', { groupId, rosterId, description });
    return { roster_id: rosterId, group_id: groupId, description };
};
export const updateContainer = async (id, data) => {
    record('updateContainer', { id, data });
    return { ...state().containers[0], id, name: data.name };
};
export const createGroupContainer = async (groupId, data) => {
    record('createGroupContainer', { groupId, data });
    return { ...state().containers[0], id: 9, name: data.name };
};
export const deleteContainer = async (id) => { record('deleteContainer', { id }); return { deleted: true }; };
export const getRosterItems = async (rosterId, view, options) => {
    record('getRosterItems', { rosterId, view, token: options?.token ?? null });
    if (state().itemsFailure) throw new Error('Controlled read failure');
    return state().items;
};
export const getRosterItem = async (id) => {
    record('getRosterItem', { id });
    return state().course;
};
export const deleteRosterItem = async (id) => { record('deleteRosterItem', { id }); return { deleted: true }; };
// The server's sentence is translated; the field it refused comes beside it in data.params.
const serverError = (status, message, params) =>
    Object.assign(new Error(message), {
        isAxiosError: true,
        response: { status, data: { code: 'rest_error', message, data: { status, params } } },
    });
const endBeforeStart = () => serverError(400, 'Koniec nie może być przed początkiem.', { end_date: 'before_start' });
export const createRosterItem = async (data) => {
    record('createRosterItem', data);
    if (state().saveFailure) throw endBeforeStart();
    return { id: 99, ...data };
};
export const updateRosterItem = async (id, data) => {
    record('updateRosterItem', { id, data });
    if (state().saveFailure) throw endBeforeStart();
    return { id, ...data };
};
export const volunteerForRosterItem = async (id, action) => {
    record('volunteerForRosterItem', { id, action });
    if (state().volunteerFailure) throw serverError(409, 'This slot is already taken.');
    await new Promise((resolve) => setTimeout(resolve, 150));
    return { id };
};
export const generateRosterBlocks = async (id, data) => { record('generateRosterBlocks', { id, data }); return { message: 'ok' }; };
export default { get: async () => ({ data: [] }) };
const shareError = () => Object.assign(new Error('Not found'), { isAxiosError: true, response: { status: 404 } });
export const getRosterByShareToken = async (token) => {
    record('getRosterByShareToken', { token });
    if (state().shareFailure) throw shareError();
    return state().guestContainer;
};
export const getGuestRosterItem = async (itemId, access) => {
    record('getGuestRosterItem', { id: itemId, access });
    if (state().editFailure) throw shareError();
    return state().guestItem;
};
export const createGuestRosterItem = async (token, data) => {
    record('createGuestRosterItem', { token, data });
    if (state().createFailure) {
        throw serverError(400, 'Ta data jest poza terminem.', { 'date': 'outside_window' });
    }
    return { id: 99 };
};
export const updateGuestRosterItem = async (itemId, access, data) => {
    record('updateGuestRosterItem', { id: itemId, access, data });
    return { id: itemId };
};
export const sendRosterContactMessage = async (rosterId, token, data) => {
    record('sendRosterContactMessage', { rosterId, token, data });
    return {};
};
`;

const fixtureFeedback = `
const notice = (level, message) => window.fixture.notices.push({ level, message });
export const toast = {
    error: (message) => notice('error', message),
    success: (message) => notice('success', message),
    warning: (message) => notice('warning', message),
    info: (message) => notice('info', message),
};
export const promptDialog = async () => null;
export const confirmDialog = async (options) => {
    window.fixture.confirms.push(options.message);
    return window.fixture.confirmAnswer;
};
`;

const fixtureDirectory = `
export const getDirectorySchema = async () => null;
export const getDirectoryMembers = async () => {
    const items = window.fixture.members;
    return { items, total: items.length, total_pages: 1, page: 1 };
};
`;

let directory, server, browser, origin;

const guestEntry = `
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createMemoryRouter, RouterProvider } from 'react-router';
import GuestRosterPage from './src/features/groups/pages/GuestRosterPage.tsx';

const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
const router = createMemoryRouter(
    [{ path: '/roster/share/:token', element: <GuestRosterPage /> }],
    { initialEntries: [location.pathname + location.search] },
);
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={client}><RouterProvider router={router} /></QueryClientProvider>,
);
`;

const bundleEntry = (contents, outfile) =>
    build({
        stdin: {
            contents,
            sourcefile: 'roster-app-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile,
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'roster-app-stand-ins',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/api\/directory$/ }, () => ({
                        path: 'directory',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        loader: 'js',
                        resolveDir: root,
                        contents:
                            name === 'api'
                                ? fixtureApi
                                : name === 'directory'
                                  ? fixtureDirectory
                                  : fixtureFeedback,
                    }));
                },
            },
        ],
    });

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-roster-app-'));
    await bundleEntry(entry, path.join(directory, 'main.js'));
    await bundleEntry(guestEntry, path.join(directory, 'guest.js'));
    server = createServer(async (req, res) => {
        if (req.url === '/main.js' || req.url === '/guest.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, req.url.slice(1))));
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Roster fixture</title></head><body class="iarf-app-page"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:'7',root:'/wp-json/',app_root:'/network'};</script><script type="module" src="${req.url.startsWith('/roster/share/') ? '/guest.js' : '/main.js'}"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    server?.close();
    if (directory) await rm(directory, { recursive: true, force: true });
});

const schedule = {
    id: 3,
    group_id: 4,
    container_type: 'schedule',
    period_type: null,
    name: 'Sunday Service',
    item_name_singular: 'Session',
    item_name_plural: 'Sessions',
    name_field_label: 'Title',
    role_fields: ['Host', 'Guest'],
    guest_role_map: '',
    one_per_weekend: false,
    enable_courses: false,
    notify_on_submission: false,
    contact_email: '',
    reminder_hours_before: 24,
    share_token: null,
    can_manage: true,
};

async function openPlan(fixture, path = '/groups/roster-test/roster?plan=3', timezoneId = 'UTC') {
    const context = await browser.newContext({ timezoneId });
    const page = await context.newPage();
    await page.addInitScript((state) => {
        window.fixture = {
            calls: [],
            notices: [],
            confirms: [],
            confirmAnswer: true,
            containers: [],
            items: [],
            members: [],
            description: '',
            metadataFailure: false,
            ...state,
        };
    }, fixture);
    await page.goto(`${origin}${path}`);
    return page;
}

const callsNamed = (page, name) =>
    page.evaluate((wanted) => window.fixture.calls.filter((call) => call.name === wanted), name);

test('Settings stay closed while the description cannot be loaded', async () => {
    const page = await openPlan({ containers: [schedule], metadataFailure: true });
    await page.getByRole('heading', { name: 'Sunday Service' }).waitFor();
    assert.equal(await page.getByRole('button', { name: 'Settings' }).isDisabled(), true);
    await page.close();
});

test('saving a renamed plan leaves an unchanged description alone', async () => {
    const page = await openPlan({ containers: [schedule], description: 'Keep the rota fixed.' });
    await page.getByRole('button', { name: 'Settings' }).click();
    await page.getByLabel('Plan Name *').fill('Sunday Service (renamed)');
    await page.getByRole('button', { name: 'Save Settings' }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'updateContainer'),
    );
    await page.getByRole('button', { name: 'Save Settings' }).waitFor({ state: 'detached' });
    assert.equal((await callsNamed(page, 'updateRosterMetadata')).length, 0);
    await page.close();
});

test('an edited description is written with the settings', async () => {
    const page = await openPlan({ containers: [schedule], description: 'Keep the rota fixed.' });
    await page.getByRole('button', { name: 'Settings' }).click();
    const editor = page.getByRole('textbox', { name: 'Description', exact: true });
    await editor.click();
    await editor.press('End');
    await editor.pressSequentially(' Bring a chair.');
    await page.getByRole('button', { name: 'Save Settings' }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'updateRosterMetadata'),
    );
    const [write] = await callsNamed(page, 'updateRosterMetadata');
    assert.match(write.args.description, /Bring a chair\./);
    assert.match(write.args.description, /Keep the rota fixed\./);
    await page.close();
});

const warsawTalk = {
    id: 5,
    roster_id: 3,
    name: 'Opening talk',
    item_type: 'single',
    date: '2026-07-01 16:00:00',
    date_local: '2026-07-01 18:00:00',
    end_date: null,
    end_date_local: null,
    timezone: 'Europe/Warsaw',
    status: 'Planned',
    manager_id: 7,
    participants: {},
    notes: '',
    zoom_link: '',
};

const kolkataSession = {
    ...warsawTalk,
    id: 6,
    name: 'Second session',
    date: '2026-07-01 06:30:00',
    date_local: '2026-07-01 12:00:00',
    timezone: 'Asia/Kolkata',
};

for (const [item, local] of [
    [warsawTalk, '2026-07-01T18:00'],
    [kolkataSession, '2026-07-01T12:00'],
]) {
    test(`an item in ${item.timezone} opens on its own local time, and saving it keeps the moment`, async () => {
        const page = await openPlan({ containers: [schedule], items: [item] });
        await page.getByRole('button', { name: `Edit ${item.name}` }).click();
        assert.equal(await page.locator('#roster-item-modal-start-date-time').inputValue(), local);
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await page.waitForFunction(() =>
            window.fixture.calls.some((call) => call.name === 'updateRosterItem'),
        );
        const [save] = await callsNamed(page, 'updateRosterItem');
        assert.equal(save.args.data.date, local);
        assert.equal(save.args.data.timezone, item.timezone);
        await page.close();
    });
}

const anna = { id: 12, name: 'Anna Kowalska', mention_name: 'anna' };
const bogdan = { id: 13, name: 'Bogdan Nowak', mention_name: 'bogdan' };

test('a member picked for a role is saved with the name; a second pick is refused', async () => {
    const page = await openPlan({
        containers: [schedule],
        items: [warsawTalk],
        members: [anna, bogdan],
    });
    await page.getByRole('button', { name: 'Edit Opening talk' }).click();
    await page.getByRole('button', { name: 'Select a member for Host' }).click();
    await page.getByRole('button', { name: /Anna Kowalska/ }).click();
    await page.getByRole('button', { name: /Bogdan Nowak/ }).click();
    await page.getByRole('button', { name: 'Continue' }).click();
    const notices = await page.evaluate(() => window.fixture.notices);
    assert.ok(notices.some((notice) => notice.level === 'warning'));
    assert.equal(
        await page.locator('input[name="participants.Host.name"]').inputValue(),
        'Anna Kowalska',
    );
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'updateRosterItem'),
    );
    const [save] = await callsNamed(page, 'updateRosterItem');
    assert.deepEqual(save.args.data.participants.Host, {
        name: 'Anna Kowalska',
        email: '',
        id: 12,
    });
    await page.close();
});

const duty = {
    ...schedule,
    id: 4,
    container_type: 'duty_roster',
    period_type: 'weekly',
    name: 'Sound desk',
    item_name_singular: 'Block',
    item_name_plural: 'Blocks',
    role_fields: ['Assignee'],
    contact_email: '',
};
const block = (id, participants, managerId = 3) => ({
    id,
    roster_id: 4,
    name: 'Duty Block',
    item_type: 'single',
    date: '2026-07-04 00:00:00',
    end_date: '2026-07-11 00:00:00',
    timezone: 'Europe/Warsaw',
    status: 'Planned',
    manager_id: managerId,
    participants,
    notes: '',
    zoom_link: '',
});
const dutyPath = '/groups/roster-test/roster?plan=4';

test('a volunteer sees Withdraw on their own block, and Withdraw asks the server to leave', async () => {
    const page = await openPlan(
        {
            containers: [schedule, duty],
            items: [block(21, { Assignee: { id: 7, name: 'Luke' } })],
            confirmAnswer: true,
        },
        dutyPath,
    );
    await page.getByRole('button', { name: 'Withdraw' }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'volunteerForRosterItem'),
    );
    const calls = await callsNamed(page, 'volunteerForRosterItem');
    assert.deepEqual(
        calls.map((call) => call.args),
        [{ id: 21, action: 'leave' }],
    );
    await page.close();
});

test('a free block is volunteered once, even when Volunteer is pressed twice', async () => {
    const page = await openPlan({ containers: [schedule, duty], items: [block(22, {})] }, dutyPath);
    await page.getByRole('button', { name: 'Volunteer' }).dblclick();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'volunteerForRosterItem'),
    );
    await page.waitForTimeout(400);
    const calls = await callsNamed(page, 'volunteerForRosterItem');
    assert.deepEqual(
        calls.map((call) => call.args),
        [{ id: 22, action: 'join' }],
    );
    await page.close();
});

test('the manager of a block may edit it, whatever their role in the group', async () => {
    const page = await openPlan(
        { containers: [schedule, duty], isAdmin: false, items: [block(23, {}, 7)] },
        dutyPath,
    );
    assert.equal(await page.getByRole('button', { name: 'Edit Duty Block' }).count(), 1);
    await page.close();
});

const clockIn = (zone) =>
    new Intl.DateTimeFormat('en-US', { hour: 'numeric', minute: '2-digit', timeZone: zone }).format(
        new Date('2026-07-01T16:00:00Z'),
    );
const pageText = async (page) => {
    await page.getByRole('button', { name: 'Edit Opening talk' }).waitFor();
    return page.evaluate(() => document.body.textContent);
};

test('a schedule shows the reader time with its zone, and the item time where the zones differ', async () => {
    const page = await openPlan(
        { containers: [schedule], items: [warsawTalk] },
        '/groups/roster-test/roster?plan=3',
        'America/New_York',
    );
    const text = await pageText(page);
    assert.ok(text.includes(`${clockIn('America/New_York')} America/New York`), text);
    assert.ok(text.includes(`Event time: ${clockIn('Europe/Warsaw')} Europe/Warsaw`), text);
    await page.close();
});

test('a reader in the item zone sees its time once, without a second line', async () => {
    const page = await openPlan(
        { containers: [schedule], items: [warsawTalk] },
        '/groups/roster-test/roster?plan=3',
        'Europe/Warsaw',
    );
    const text = await pageText(page);
    assert.ok(text.includes(`${clockIn('Europe/Warsaw')} Europe/Warsaw`), text);
    assert.equal(text.includes('Event time:'), false);
    await page.close();
});

test('the fields of an item and of a plan have names a screen reader can announce', async () => {
    const page = await openPlan({ containers: [schedule], items: [warsawTalk] });
    await page.getByRole('button', { name: 'Edit Opening talk' }).click();
    assert.equal(await page.getByLabel('Host', { exact: true }).count(), 1);
    assert.equal(await page.getByRole('button', { name: 'Select a member for Host' }).count(), 1);
    await page.close();
    const settings = await openPlan({ containers: [schedule] });
    await settings.getByRole('button', { name: 'Settings' }).click();
    assert.equal(await settings.getByRole('textbox', { name: 'Role Name' }).count(), 2);
    assert.equal(
        await settings.getByRole('textbox', { name: 'Description', exact: true }).count(),
        1,
    );
    await settings.close();
});

test('a list that cannot be loaded says so, instead of saying it is empty', async () => {
    const page = await openPlan({ containers: [schedule], itemsFailure: true });
    await page.getByRole('alert').waitFor();
    assert.equal(await page.getByText('The list could not be loaded.').count(), 1);
    assert.equal(await page.getByText('No upcoming Sessions found.').count(), 0);
    await page.close();
});

test('a reader who may not edit sees the items without edit or delete controls', async () => {
    const page = await openPlan({
        containers: [schedule],
        isAdmin: false,
        items: [{ ...warsawTalk, manager_id: 3 }],
    });
    await page.getByText('Opening talk', { exact: true }).waitFor();
    assert.equal(await page.getByRole('button', { name: 'Edit Opening talk' }).count(), 0);
    assert.equal(await page.getByRole('button', { name: 'Delete Opening talk' }).count(), 0);
    await page.close();
});

// A course of two lessons; the second keeps a time zone of its own.
const lessonOne = {
    ...warsawTalk,
    id: 61,
    name: 'Lesson one',
    course_id: 60,
    course_name: 'Autumn course',
    manager_id: 3,
};
const lessonTwo = {
    ...lessonOne,
    id: 62,
    name: 'Lesson two',
    timezone: 'America/New_York',
    date_local: null,
};
const course = {
    ...lessonOne,
    id: 60,
    name: 'Autumn course',
    item_type: 'course',
    course_id: null,
    manager_id: 3,
    course_items: [lessonOne, lessonTwo],
};
const openCourseWindow = async (patch = {}) => {
    const page = await openPlan({
        containers: [{ ...schedule, enable_courses: true }],
        items: [lessonOne, lessonTwo],
        course,
        ...patch,
    });
    await page
        .getByRole('button', { name: /Autumn course/ })
        .first()
        .click();
    return page;
};

test('a course is renamed and gets another lesson, and untouched lessons send no time', async () => {
    const page = await openCourseWindow();
    await page.getByRole('button', { name: 'Edit course' }).click();
    const editor = page.getByRole('dialog', { name: 'Edit course' });
    await editor.getByLabel('Course Name').fill('Winter course');
    assert.equal(await editor.getByLabel('Zoom / Online Link').count(), 0);
    assert.equal(await editor.getByRole('button', { name: 'Remove item' }).count(), 0);
    await editor.getByRole('button', { name: 'Add Item' }).click();
    await editor
        .getByRole('textbox', { name: /^Item name/ })
        .last()
        .fill('Lesson three');
    await editor.getByLabel('Start Date & Time *').last().fill('2027-01-10T18:00');
    assert.equal(await editor.getByRole('button', { name: 'Remove item' }).count(), 1);
    await editor.getByRole('button', { name: 'Save', exact: true }).click();
    await editor.waitFor({ state: 'detached' });
    const [save] = await callsNamed(page, 'updateRosterItem');
    assert.equal(save.args.id, 60);
    assert.equal(save.args.data.name, 'Winter course');
    assert.equal(save.args.data.is_course, true);
    assert.deepEqual(save.args.data.items, [
        { id: 61 },
        { id: 62 },
        { name: 'Lesson three', date: '2027-01-10T18:00' },
    ]);
    assert.deepEqual(save.args.data.known_ids, [61, 62]);
    await page.close();
});

test('a cleared time stops the save, instead of deleting that time', async () => {
    const parts = [
        { ...lessonOne, id: 71, name: 'EU', item_type: 'session' },
        { ...lessonOne, id: 72, name: 'US', item_type: 'session' },
    ];
    const lesson = { ...lessonOne, item_type: 'parent', sessions: parts };
    const page = await openCourseWindow({
        items: [lesson],
        course: { ...course, course_items: [lesson] },
    });
    await page.getByRole('button', { name: 'Edit course' }).click();
    const editor = page.getByRole('dialog', { name: 'Edit course' });
    await editor.getByLabel('Start Date & Time *').last().fill('');
    await editor.getByRole('button', { name: 'Save', exact: true }).click();
    assert.equal(await editor.locator('input:invalid').count(), 1);
    assert.deepEqual(await callsNamed(page, 'updateRosterItem'), []);
    await editor.getByRole('button', { name: 'Remove date' }).last().click();
    await editor.getByRole('button', { name: 'Save', exact: true }).click();
    await editor.waitFor({ state: 'detached' });
    const [save] = await callsNamed(page, 'updateRosterItem');
    assert.deepEqual(save.args.data.items, [{ id: 61, sessions: [{ id: 71 }] }]);
    assert.deepEqual(save.args.data.known_ids, [61, 71, 72]);
    await page.close();
});

test('a course is deleted as a whole, after a question', async () => {
    const page = await openCourseWindow();
    await page.getByRole('button', { name: 'Delete course' }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'deleteRosterItem'),
    );
    assert.deepEqual((await callsNamed(page, 'deleteRosterItem'))[0].args, { id: 60 });
    assert.match((await page.evaluate(() => window.fixture.confirms))[0], /past ones too/);
    await page.close();
});

test('a member who does not manage a course sees it without controls', async () => {
    const page = await openCourseWindow({ isAdmin: false });
    await page.getByRole('dialog').getByText('Lesson one').waitFor();
    for (const name of ['Edit course', 'Delete course', 'Edit Lesson one'])
        assert.equal(await page.getByRole('dialog').getByRole('button', { name }).count(), 0, name);
    await page.close();
});

test('a recurring series is offered when an item is created, never when one is edited', async () => {
    const page = await openPlan({ containers: [schedule], items: [warsawTalk] });
    await page.getByRole('button', { name: 'Edit Opening talk' }).click();
    assert.equal(await page.getByLabel('Recurring series').count(), 0);
    await page.close();
});

test('an item keeps its zoom link and notes when it is saved', async () => {
    const page = await openPlan({ containers: [schedule], items: [warsawTalk] });
    await page.getByRole('button', { name: 'Edit Opening talk' }).click();
    await page.getByLabel('Zoom / Online Link').fill('https://example.test/room-7');
    await page.getByLabel('Notes / Description').fill('Bring the slides.');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'updateRosterItem'),
    );
    const [save] = await callsNamed(page, 'updateRosterItem');
    assert.equal(save.args.data.zoom_link, 'https://example.test/room-7');
    assert.equal(save.args.data.notes, 'Bring the slides.');
    await page.close();
});

test('a name typed for a role without picking a member is saved as typed', async () => {
    const page = await openPlan({ containers: [schedule], items: [warsawTalk] });
    await page.getByRole('button', { name: 'Edit Opening talk' }).click();
    await page.locator('input[name="participants.Host.name"]').fill('Visiting speaker');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'updateRosterItem'),
    );
    const [save] = await callsNamed(page, 'updateRosterItem');
    assert.deepEqual(save.args.data.participants.Host, {
        name: 'Visiting speaker',
        email: '',
        id: 0,
    });
    await page.close();
});

test('a duty block is generated with the time zone of the plan', async () => {
    const page = await openPlan({ containers: [schedule, duty], items: [] }, dutyPath);
    await page.getByRole('button', { name: 'Generate Blocks' }).click();
    await page.getByLabel('Start Date *').fill('2026-07-06');
    await page.getByRole('button', { name: 'Generate', exact: true }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'generateRosterBlocks'),
    );
    const [generate] = await callsNamed(page, 'generateRosterBlocks');
    assert.equal(generate.args.id, 4);
    assert.equal(generate.args.data.start_date, '2026-07-06');
    assert.ok(generate.args.data.timezone, 'a time zone is sent');
    await page.close();
});

test('a member whom the server does not admit to generating periods is not offered Generate Blocks', async () => {
    const page = await openPlan(
        {
            containers: [schedule, duty],
            items: [],
            isAdmin: false,
            canManage: false,
            description: 'Rota notes',
        },
        dutyPath,
    );
    await page.getByText('Rota notes', { exact: true }).first().waitFor();
    assert.equal(await page.getByRole('button', { name: 'Generate Blocks' }).count(), 0);
    await page.close();
});

test('a moderator whom the server admits to generating periods is offered Generate Blocks', async () => {
    const page = await openPlan(
        {
            containers: [schedule, duty],
            items: [],
            isAdmin: false,
            canManage: true,
            description: 'Rota notes',
        },
        dutyPath,
    );
    await page.getByText('Rota notes', { exact: true }).first().waitFor();
    assert.equal(await page.getByRole('button', { name: 'Generate Blocks' }).count(), 1);
    await page.close();
});

test('declining to withdraw from a duty sends nothing to the server', async () => {
    const page = await openPlan(
        {
            containers: [schedule, duty],
            items: [block(21, { Assignee: { id: 7, name: 'Luke' } })],
            confirmAnswer: false,
        },
        dutyPath,
    );
    await page.getByRole('button', { name: 'Withdraw' }).click();
    await page.waitForFunction(() => window.fixture.confirms.length > 0);
    assert.equal((await callsNamed(page, 'volunteerForRosterItem')).length, 0);
    await page.close();
});

const shareToken = 'abc123';
const ownEditToken = 'own-token';
const guestSchedule = {
    ...schedule,
    group_name: 'Roster test group',
    guest_role_map: 'Host',
    guest_start_date: '2026-06-01',
    guest_end_date: '2026-08-31',
    share_token: shareToken,
    can_manage: false,
};
const guestItem = {
    ...warsawTalk,
    id: 21,
    participants: { Host: { id: 0, name: 'Visitor Vera' } },
    zoom_link: 'https://example.test/room-7',
    notes: 'Bring slides',
};

test('an invalid roster link says so and offers nothing else', async () => {
    const page = await openPlan({ shareFailure: true }, '/roster/share/nope');
    await page.getByRole('alert').waitFor();
    assert.equal(
        await page.getByText('This link is not valid, or the roster is no longer shared.').count(),
        1,
    );
    assert.equal(await page.getByRole('heading').count(), 0);
    assert.equal(await page.getByRole('button').count(), 0);
    await page.close();
});

test('a visitor sees the schedule, its group, and only what they may do', async () => {
    const page = await openPlan(
        { guestContainer: guestSchedule, items: [warsawTalk] },
        `/roster/share/${shareToken}`,
    );
    await page.getByRole('heading', { name: 'Sunday Service' }).waitFor();
    assert.equal(await page.getByText('Roster test group', { exact: true }).count(), 1);
    await page.getByText('Opening talk', { exact: true }).waitFor();
    assert.equal(await page.getByRole('button', { name: 'Edit Opening talk' }).count(), 0);
    assert.equal(await page.getByRole('button', { name: 'Propose Session' }).count(), 1);
    assert.equal(await page.getByRole('button', { name: 'Write to the organisers' }).count(), 1);
    const [read] = await callsNamed(page, 'getRosterItems');
    assert.deepEqual(read.args, { rosterId: 3, view: 'upcoming', token: shareToken });
    await page.close();
});

test('a schedule without a guest role offers no proposal, but still takes messages', async () => {
    const page = await openPlan(
        { guestContainer: { ...guestSchedule, guest_role_map: null } },
        `/roster/share/${shareToken}`,
    );
    await page.getByRole('heading', { name: 'Sunday Service' }).waitFor();
    assert.equal(await page.getByRole('button', { name: 'Propose Session' }).count(), 0);
    assert.equal(await page.getByRole('button', { name: 'Write to the organisers' }).count(), 1);
    await page.close();
});

test("a proposal is sent with the share token, the visitor's zone and their name", async () => {
    const page = await openPlan(
        { guestContainer: guestSchedule, items: [] },
        `/roster/share/${shareToken}`,
        'Europe/Warsaw',
    );
    await page.getByRole('button', { name: 'Propose Session' }).click();
    await page.getByRole('dialog', { name: 'Propose Session' }).waitFor();
    assert.equal(await page.getByLabel('Time zone').inputValue(), 'Europe/Warsaw');
    await page.getByLabel('Title').fill('Lunch talk');
    await page.getByLabel('Date and time').fill('2026-07-08T12:30');
    await page.getByLabel('Your name').fill('Vera');
    await page.getByLabel('Your email').fill('vera@example.test');
    await page.getByRole('button', { name: 'Send Proposal' }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'createGuestRosterItem'),
    );
    const [sent] = await callsNamed(page, 'createGuestRosterItem');
    assert.equal(sent.args.token, shareToken);
    assert.equal(sent.args.data.roster_id, 3);
    assert.equal(sent.args.data.name, 'Lunch talk');
    assert.equal(sent.args.data.date, '2026-07-08T12:30');
    assert.equal(sent.args.data.timezone, 'Europe/Warsaw');
    assert.deepEqual(sent.args.data.participants, {
        Host: { name: 'Vera', email: 'vera@example.test' },
    });
    assert.equal(sent.args.data.guest_email, 'vera@example.test');
    await page.close();
});

test('a visitor is asked for their name before a proposal leaves the page', async () => {
    const page = await openPlan({ guestContainer: guestSchedule }, `/roster/share/${shareToken}`);
    await page.getByRole('button', { name: 'Propose Session' }).click();
    await page.getByRole('dialog', { name: 'Propose Session' }).waitFor();
    await page.getByLabel('Title').fill('Lunch talk');
    await page.getByLabel('Date and time').fill('2026-07-08T12:30');
    await page.getByRole('button', { name: 'Send Proposal' }).click();
    assert.equal(
        await page.getByLabel('Your name').evaluate((field) => field.validity.valueMissing),
        true,
    );
    assert.equal((await callsNamed(page, 'createGuestRosterItem')).length, 0);
    await page.close();
});

test('a proposal link opens that proposal for changing, and saves it with its own token', async () => {
    const page = await openPlan(
        { guestContainer: guestSchedule, items: [guestItem], guestItem },
        `/roster/share/${shareToken}?edit_item=21&token=${ownEditToken}`,
        'Europe/Warsaw',
    );
    await page.getByRole('dialog', { name: 'Change Your Proposal' }).waitFor();
    assert.equal(await page.getByLabel('Notes').count(), 0, 'a change has no notes field');
    assert.equal(await page.getByLabel('Title').inputValue(), 'Opening talk');
    assert.equal(await page.getByLabel('Date and time').inputValue(), '2026-07-01T18:00');
    assert.equal(await page.getByLabel('Time zone').inputValue(), 'Europe/Warsaw');
    assert.equal(await page.getByLabel('Your name').inputValue(), 'Visitor Vera');
    assert.equal(
        await page.getByLabel('Your email').count(),
        0,
        'the server never sends the address back, so a change does not ask for it',
    );
    await page.getByLabel('Title').fill('Opening talk, revised');
    await page.getByRole('button', { name: 'Save Changes' }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'updateGuestRosterItem'),
    );
    const [saved] = await callsNamed(page, 'updateGuestRosterItem');
    assert.equal(saved.args.id, 21);
    assert.deepEqual(saved.args.access, { token: shareToken, itemToken: ownEditToken });
    assert.equal(saved.args.data.name, 'Opening talk, revised');
    assert.equal('notes' in saved.args.data, false, 'a change sends no notes');
    assert.equal(
        'id' in saved.args.data.participants.Host,
        false,
        'a guest is named by name alone',
    );
    assert.equal(
        'email' in saved.args.data.participants.Host || 'guest_email' in saved.args.data,
        false,
        'an address that is not shown must not be sent empty',
    );
    await page.close();
});

test('an expired proposal link says so, and opens nothing to change', async () => {
    const page = await openPlan(
        { guestContainer: guestSchedule, editFailure: true },
        `/roster/share/${shareToken}?edit_item=21&token=old-token`,
    );
    await page.getByRole('alert').waitFor();
    assert.equal(await page.getByText('This link can no longer change the proposal.').count(), 1);
    assert.equal(await page.getByRole('dialog').count(), 0);
    await page.close();
});

test('a message to the organisers goes to the roster with the share token', async () => {
    const page = await openPlan({ guestContainer: guestSchedule }, `/roster/share/${shareToken}`);
    await page.getByRole('button', { name: 'Write to the organisers' }).click();
    await page.getByRole('dialog', { name: 'Write to the organisers' }).waitFor();
    await page.getByLabel('Your name').fill('Vera');
    await page.getByLabel('Your email').fill('vera@example.test');
    await page.getByLabel('Message').fill('Can we swap the Sunday talk?');
    await page.getByRole('button', { name: 'Send Message' }).click();
    await page.waitForFunction(() =>
        window.fixture.calls.some((call) => call.name === 'sendRosterContactMessage'),
    );
    const [message] = await callsNamed(page, 'sendRosterContactMessage');
    assert.deepEqual(message.args, {
        rosterId: 3,
        token: shareToken,
        data: { name: 'Vera', email: 'vera@example.test', message: 'Can we swap the Sunday talk?' },
    });
    await page.close();
});

test('a visitor sees the days they may propose for under the date field', async () => {
    const page = await openPlan({ guestContainer: guestSchedule }, `/roster/share/${shareToken}`);
    await page.getByRole('button', { name: 'Propose Session' }).click();
    await page.getByRole('dialog', { name: 'Propose Session' }).waitFor();
    const [from, until] = await page.evaluate(() => {
        const day = (iso) =>
            new Intl.DateTimeFormat(undefined, {
                day: 'numeric',
                month: 'long',
                year: 'numeric',
                timeZone: 'UTC',
            }).format(new Date(`${iso}T00:00:00Z`));
        return [day('2026-06-01'), day('2026-08-31')];
    });
    assert.equal(
        await page
            .getByText(`You can propose dates from ${from} to ${until}.`, { exact: true })
            .count(),
        1,
    );
    assert.equal(
        await page.getByLabel('Date and time').evaluate((field) => field.min),
        '2026-06-01T00:00',
    );
    assert.equal(
        await page.getByLabel('Date and time').evaluate((field) => field.max),
        '2026-08-31T23:59',
    );
    await page.close();
});

test("a date outside the dates is said at the date field, in the form's own words", async () => {
    const page = await openPlan(
        { guestContainer: guestSchedule, createFailure: true },
        `/roster/share/${shareToken}`,
    );
    await page.getByRole('button', { name: 'Propose Session' }).click();
    await page.getByRole('dialog', { name: 'Propose Session' }).waitFor();
    await page.getByLabel('Title').fill('Lunch talk');
    // Inside the dates, so the browser sends it: the server still refuses it, as it may at a boundary.
    await page.getByLabel('Date and time').fill('2026-07-08T12:30');
    await page.getByLabel('Your name').fill('Vera');
    await page.getByRole('button', { name: 'Send Proposal' }).click();
    await page
        .getByText('Choose a date and time within the dates shown above.', { exact: true })
        .waitFor();
    assert.equal(await page.getByLabel('Date and time').getAttribute('aria-invalid'), 'true');
    assert.equal(await page.getByText('That date is outside', { exact: false }).count(), 0);
    await page.close();
});

test('a date after the last day is stopped in the form, and nothing is sent', async () => {
    const page = await openPlan({ guestContainer: guestSchedule }, `/roster/share/${shareToken}`);
    await page.getByRole('button', { name: 'Propose Session' }).click();
    await page.getByRole('dialog', { name: 'Propose Session' }).waitFor();
    await page.getByLabel('Title').fill('Lunch talk');
    await page.getByLabel('Date and time').fill('2027-01-08T12:30');
    await page.getByLabel('Your name').fill('Vera');
    await page.getByRole('button', { name: 'Send Proposal' }).click();
    assert.equal(
        await page.getByLabel('Date and time').evaluate((field) => field.validity.rangeOverflow),
        true,
    );
    assert.equal((await callsNamed(page, 'createGuestRosterItem')).length, 0);
    await page.close();
});

test('a taken slot is said so, and the duty list is loaded again', async () => {
    const page = await openPlan(
        { containers: [schedule, duty], items: [block(22, {})], volunteerFailure: true },
        dutyPath,
    );
    const before = (await callsNamed(page, 'getRosterItems')).length;
    await page.getByRole('button', { name: 'Volunteer' }).click();
    await page.waitForFunction(() =>
        window.fixture.notices.some((notice) => notice.message === 'This slot is already taken.'),
    );
    await page.waitForFunction(
        (count) =>
            window.fixture.calls.filter((call) => call.name === 'getRosterItems').length > count,
        before,
    );
    await page.close();
});

test("an end before the start is said at the end field, in the form's own words", async () => {
    const page = await openPlan(
        { containers: [schedule, duty], items: [block(23, {})], saveFailure: true },
        dutyPath,
    );
    await page.getByRole('button', { name: 'Edit Duty Block' }).click();
    await page.getByLabel('End Date & Time').fill('2026-07-06T08:00');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await page.getByText('The end must be after the start.', { exact: true }).waitFor();
    assert.equal(
        await page.getByText('The end must not be before the start.', { exact: false }).count(),
        0,
    );
    await page.close();
});
