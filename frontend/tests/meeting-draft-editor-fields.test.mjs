import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The fields of a meeting draft: saving keeps the fields and the focus where they were, a duration is
// typed freely and checked when the person leaves it, and a time zone change keeps the clock time.
// The real workspace, hook and API client run against a stand-in for WordPress that answers as the server does.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const BASE = 'iarf/v1/groups/7/meeting-drafts';
const group = { id: 7, name: 'Board', slug: 'board' };

let dom, app, root, container, queryClient, createRoot, site;

function reply(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

function resource(payload) {
    return {
        id: 5,
        draft_id: 5,
        group_id: 7,
        revision: site.revision,
        state: 'draft',
        payload,
        publication_operation_id: null,
        published_meeting_id: null,
        updated_at: '2026-12-25 09:00:00',
        updated_by: 8,
    };
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    const body = config.data ? JSON.parse(config.data) : undefined;
    site.calls.push(`${method} ${url}`);
    if (method === 'GET' && url === `${BASE}/5`) return reply(config, 200, resource(site.payload));
    if (method === 'PATCH' && url === `${BASE}/5`) {
        const { expected_revision: _revision, ...payload } = body;
        site.revision += 1;
        site.payload = payload;
        site.saves.push(payload);
        return reply(config, 200, resource(payload));
    }
    return reply(config, 404, {
        code: 'rest_no_route',
        message: `Not in this test: ${method} ${url}`,
    });
}

const socketStub = {
    name: 'socket-stub',
    setup(build) {
        build.onResolve({ filter: /^socket\.io-client$/ }, () => ({
            path: 'socket.io-client',
            namespace: 'socket-stub',
        }));
        build.onLoad({ filter: /.*/, namespace: 'socket-stub' }, () => ({
            contents:
                'export function io() { throw new Error("No realtime socket in this test."); }',
            loader: 'js',
        }));
    },
};

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));

async function waitFor(check, ms = 6000) {
    const until = Date.now() + ms;
    while (Date.now() < until) {
        if (check()) return true;
        await act(async () => tick());
    }
    return check();
}

const bodyText = () => document.body.textContent || '';
const fieldNamed = (text) =>
    [...document.querySelectorAll('label')]
        .find((element) => element.textContent.includes(text))
        ?.querySelector('input, textarea, select') ?? null;
const titleField = () => fieldNamed('Meeting title');
const descriptionField = () => fieldNamed('Description');
const durationField = () => fieldNamed('Duration (minutes)');
const whenField = () => document.querySelector('input[type="datetime-local"]');
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);

async function press(name) {
    await waitFor(() => !!buttonNamed(name) && !buttonNamed(name).disabled);
    await act(async () => {
        buttonNamed(name).click();
    });
}

// Types as the person does: the element's own value setter, then the input event React listens to.
async function setText(element, value) {
    const proto =
        element instanceof window.HTMLTextAreaElement
            ? window.HTMLTextAreaElement.prototype
            : window.HTMLInputElement.prototype;
    const setValue = Object.getOwnPropertyDescriptor(proto, 'value').set;
    await act(async () => {
        setValue.call(element, value);
        element.dispatchEvent(new window.Event('input', { bubbles: true }));
    });
}

async function leave(element) {
    await act(async () => {
        element.dispatchEvent(new window.FocusEvent('focusout', { bubbles: true }));
    });
}

// The time zone choice is the combobox's own: open it, filter it, and pick the option shown.
async function chooseTimezone(label) {
    const input = document.querySelector('input[role="combobox"]');
    await act(async () => input.click());
    await setText(input, label);
    const option = () =>
        [...document.querySelectorAll('[role="option"]')].find((node) =>
            node.textContent.includes(label),
        );
    await waitFor(() => !!option());
    await act(async () => option()?.click());
}

function Host({ draftId }) {
    return React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(app.MeetingDraftWorkspace, {
            group,
            types: [],
            draftId,
            onClose: () => {},
        }),
    );
}

async function mount(draftId) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => root.render(React.createElement(Host, { draftId })));
    await waitFor(() => !!titleField());
}

async function inDraft(check, draftId = 5) {
    await mount(draftId);
    try {
        await check();
    } finally {
        await unmount();
    }
}

async function unmount() {
    await act(async () => root?.unmount());
    queryClient?.clear();
    container?.remove();
    root = null;
    container = null;
}

// The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
const nodeSetTimeout = globalThis.setTimeout;
before(async () => {
    globalThis.setTimeout = (callback, delay, ...args) => {
        const timer = nodeSetTimeout(callback, delay, ...args);
        if (delay > 60000) timer.unref?.();
        return timer;
    };
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.requestAnimationFrame = (callback) => dom.window.requestAnimationFrame(callback);
    globalThis.cancelAnimationFrame = (id) => dom.window.cancelAnimationFrame(id);
    // The time zone list scrolls its own box, which jsdom does not lay out.
    dom.window.Element.prototype.scrollTo ??= () => {};
    dom.window.Element.prototype.scrollIntoView ??= () => {};
    ({ createRoot } = require('react-dom/client'));
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'HTMLTextAreaElement',
        'HTMLSelectElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    window.IARF_Settings = { root: ROOT, nonce: 'aaaaaaaaaa', user_id: 8 };
    window.wp = {
        i18n: {
            __: (text) => text,
            _x: (text) => text,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { MeetingDraftWorkspace } from './features/groups/components/meetings/drafts/MeetingDraftWorkspace.tsx';
                export { emptyMeetingEditor } from './features/groups/components/meetings/drafts/meetingDraftValues.ts';
                export { focusDraftField } from './features/groups/components/meetings/drafts/focusDraftField.ts';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-draft-editor-fields-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        plugins: [socketStub],
        external: ['react', 'react-dom', 'axios'],
        alias: { '@': path.join(frontend, 'src') },
        loader: { '.css': 'empty' },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
    app.client.defaults.adapter = adapter;
});

after(async () => {
    await unmount();
    dom?.window.close();
});

function savedDraft(changes) {
    return {
        revision: 1,
        payload: { ...app.emptyMeetingEditor(), title: 'Board planning', ...changes },
        calls: [],
        saves: [],
    };
}

test('saving a draft keeps the fields and their text where they are, and the focus off the title', async () => {
    site = savedDraft({ description: 'Agenda to follow' });
    await inDraft(async () => {
        const description = descriptionField();
        description.focus();
        await setText(description, 'Agenda: budget, then the summer events');
        await press('Save draft');
        assert.ok(await waitFor(() => bodyText().includes('Revision 2')), 'the save is confirmed');
        assert.ok(descriptionField() === description, 'the field is the same element after saving');
        assert.equal(description.value, 'Agenda: budget, then the summer events');
        assert.ok(document.activeElement !== titleField(), 'the focus does not move to the title');
    });
});

test('a cleared duration stays empty while it is typed, and the new number is saved', async () => {
    site = savedDraft({});
    await inDraft(async () => {
        assert.equal(durationField().value, '60');
        await setText(durationField(), '');
        assert.equal(durationField().value, '', 'the field does not snap back to 60');
        await setText(durationField(), '90');
        await press('Save draft');
        assert.ok(await waitFor(() => bodyText().includes('Revision 2')), 'the save is confirmed');
        assert.equal(site.saves.at(-1).duration_minutes, 90);
    });
});

test('a duration over a day is refused when the field is left, and is not saved', async () => {
    site = savedDraft({});
    await inDraft(async () => {
        await setText(durationField(), '6090');
        await leave(durationField());
        assert.ok(
            bodyText().includes('Enter a whole number of minutes from 1 to 1440.'),
            'the field says what is allowed',
        );
        assert.equal(buttonNamed('Save draft').disabled, true, 'the draft cannot be saved');
        assert.equal(buttonNamed('Review and publish').disabled, true, 'nor published');
        assert.deepEqual(
            site.calls.filter((call) => call.startsWith('PATCH')),
            [],
        );
    });
});

test('a problem found by the check leads to the field it is in, whichever part of the draft that is', async () => {
    site = savedDraft({ schedule_mode: 'poll', export_to_calendar: true });
    await inDraft(async () => {
        const fields = {
            title: 'title',
            schedule_mode: 'schedule_mode',
            'poll.poll_options.0': 'poll',
            participant_user_ids: 'participant_user_ids',
            gdrive_parent_id: 'gdrive_parent_id',
            create_agenda: 'create_agenda',
            'reminders.audience': 'reminders',
            calendar_category_id: 'calendar_category_id',
        };
        for (const [field, name] of Object.entries(fields)) {
            await act(async () => document.activeElement?.blur());
            await act(async () => app.focusDraftField(field));
            const part = document.querySelector(`[data-draft-field~="${name}"]`);
            assert.ok(part, `${field} has a place in the editor`);
            assert.ok(part.contains(document.activeElement), `${field} receives the focus`);
        }
        const category = document.querySelector('[data-draft-field="calendar_category_id"]');
        assert.ok(category.closest('details').open, 'a folded part is opened first');
        assert.equal(app.focusDraftField(''), false, 'no field, no jump');
    });
});

test('changing the time zone of a dated draft keeps the clock time that was entered', async () => {
    site = savedDraft({
        timezone: 'Europe/Warsaw',
        schedule_mode: 'date',
        start_at: '2027-03-10T14:00:00.000Z',
    });
    await inDraft(async () => {
        assert.equal(whenField().value, '2027-03-10T15:00');
        await chooseTimezone('New York');
        assert.equal(whenField().value, '2027-03-10T15:00', 'the clock time stays');
        await press('Save draft');
        assert.ok(await waitFor(() => bodyText().includes('Revision 2')), 'the save is confirmed');
        assert.equal(site.saves.at(-1).timezone, 'America/New_York');
        assert.equal(site.saves.at(-1).start_at, '2027-03-10T20:00:00.000Z');
    });
});

test('a meeting can be planned for several dates, a date left out, and the repeat taken away again', async () => {
    site = savedDraft({
        schedule_mode: 'date',
        start_at: '2027-02-21T15:00:00+00:00',
        timezone: 'Europe/Warsaw',
    });
    const field = () => document.querySelector('[data-draft-field="repeat"]');
    const [rhythm, number] = [0, 1].map((index) => () => field().querySelectorAll('select')[index]);
    const choose = async (select, value) => {
        const { set } = Object.getOwnPropertyDescriptor(
            window.HTMLSelectElement.prototype,
            'value',
        );
        await act(async () => {
            set.call(select, value);
            select.dispatchEvent(new window.Event('change', { bubbles: true }));
        });
    };
    const days = () => [...field().querySelectorAll('li')].map((item) => item.textContent.trim());
    await inDraft(async () => {
        assert.equal(rhythm().value, '', 'a meeting takes place once unless somebody says more');
        assert.equal(number(), undefined);
        await choose(rhythm(), 'monthly');
        assert.equal(days().length, 5, 'six meetings in all to begin with');
        await choose(number(), '4');
        assert.equal(days().length, 3);

        await act(async () => field().querySelectorAll('li button')[1].click());
        await press('Save draft');
        assert.ok(await waitFor(() => bodyText().includes('Revision 2')), 'the save is confirmed');
        assert.deepEqual(site.saves.at(-1).repeat, {
            rhythm: 'monthly',
            // The third Sundays of March and May, at four in the afternoon in Warsaw both times.
            also_at: ['2027-03-21T15:00:00.000Z', '2027-05-16T14:00:00.000Z'],
        });

        await setText(document.querySelector('[data-draft-field="start_at"]'), '2027-02-22T18:00');
        await choose(rhythm(), 'weekly');
        await press('Save draft');
        assert.ok(await waitFor(() => bodyText().includes('Revision 3')));
        assert.deepEqual(site.saves.at(-1).repeat, {
            rhythm: 'weekly',
            also_at: ['2027-03-01T17:00:00.000Z', '2027-03-08T17:00:00.000Z'],
        });

        await choose(rhythm(), '');
        await press('Save draft');
        assert.ok(await waitFor(() => bodyText().includes('Revision 4')));
        assert.equal(site.saves.at(-1).repeat, null, 'the server is told that it takes place once');
    });
});
