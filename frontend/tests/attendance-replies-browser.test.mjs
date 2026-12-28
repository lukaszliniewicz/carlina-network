// Coming, maybe or can't come: what a member sees and sends, and what only an organiser sees.
import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const nodeSetTimeout = globalThis.setTimeout;
const tick = (ms = 20) => new Promise((resolve) => nodeSetTimeout(resolve, ms));

const START = '2027-01-15T12:30:00+00:00';
const base = {
    kind: 'meeting',
    id: 12,
    start_at: START,
    open: true,
    can_answer: true,
    answer: null,
    earlier_answer: null,
    counts: { yes: 2, maybe: 0, no: 1 },
    waiting: null,
    people: null,
};

let dom;
let AttendanceReplies;
let QueryClient;
let QueryClientProvider;
let root = null;
let container = null;
let server;

/** The server: what it answers next, and what it was asked. */
const freshServer = (attendance) => ({ attendance, refusal: null, requests: [], toasts: [] });

const refusal = (status, code) =>
    Object.assign(new Error(code), {
        isAxiosError: true,
        response: { status, data: { code, message: 'English sentence' } },
    });

const answer = async (method, url, body) => {
    server.requests.push({ method, url, body });
    if (server.refusal) throw server.refusal;
    return { data: server.attendance(method, body) };
};

const fixtures = {
    './client': `
        const ask = (method) => (url, body) => window.__attendance.answer(method, url, method === 'put' ? body : undefined);
        export default { get: ask('get'), put: ask('put'), delete: ask('delete') };
        export const getApiFailure = () => ({ kind: 'server' });
    `,
    '@/api/client': 'export const getApiFailure = () => ({ kind: "server" });',
    '@/shared/feedback': `
        export const toast = { error: (message) => window.__attendance.toast(message) };
    `,
    '@/shared/components/Avatar': 'export default function Avatar() { return null; }',
};

/** A request starts when the first act has drawn the page, so its answer is drawn by a second one. */
const settle = () => act(async () => tick(40));

const text = () => container.textContent.replace(/\s+/g, ' ').trim();
const button = (label) =>
    [...container.querySelectorAll('button')].find((item) => item.textContent.trim() === label);
const press = async (label) => {
    const control = button(label);
    assert.ok(control, `there is a button “${label}”`);
    await act(async () => control.click());
    await settle();
};

const unmount = async () => {
    if (!root) return;
    const finished = root;
    root = null;
    await act(async () => finished.unmount());
    container.remove();
};

const show = async (attendance, props = {}, refused = null) => {
    server = freshServer(typeof attendance === 'function' ? attendance : () => attendance);
    server.refusal = refused;
    container = dom.window.document.createElement('div');
    dom.window.document.body.appendChild(container);
    root = createRoot(container);
    // Nothing is thrown away by a timer, which would keep the test running after its end.
    const client = new QueryClient({
        defaultOptions: {
            queries: { retryDelay: 1, gcTime: Infinity },
            mutations: { gcTime: Infinity },
        },
    });
    await act(async () => {
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(AttendanceReplies, {
                    kind: 'meeting',
                    id: 12,
                    shownTime: START.slice(0, 16),
                    timeText: (startAt) => startAt.slice(0, 16),
                    ...props,
                }),
            ),
        );
    });
    await settle();
};

before(async () => {
    dom = new JSDOM('<html lang="en-GB"><body></body></html>', {
        url: 'https://network.invalid/network/groups/choir/meetings/12',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = { root: '/wp-json/', localeContext: { htmlLang: 'en-GB' } };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        navigator: { language: 'en-GB', languages: ['en-GB'] },
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    // Loaded once there is a window: without one the library takes itself to be on a server.
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    dom.window.__attendance = {
        answer,
        toast: (message) => server.toasts.push(message),
    };
    const compiled = await build({
        stdin: {
            contents: "export { default } from './src/shared/attendance/AttendanceReplies.tsx';",
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        outdir: 'fixture-out',
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query', 'axios'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'attendance-fixtures',
                setup(builder) {
                    for (const [name, contents] of Object.entries(fixtures)) {
                        const filter = new RegExp(
                            `^${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`,
                        );
                        const namespace = `fixture:${name}`;
                        builder.onResolve({ filter }, () => ({ path: name, namespace }));
                        builder.onLoad({ filter: /.*/, namespace }, () => ({
                            loader: 'js',
                            contents,
                        }));
                    }
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    AttendanceReplies = module.exports.default;
});

afterEach(unmount);
after(() => dom.window.close());

test('a member sees three answers and the numbers, and no names', async () => {
    await show(base);
    assert.deepEqual(
        [...container.querySelectorAll('[role="group"] button')].map((item) =>
            item.textContent.trim(),
        ),
        ['Coming', 'Maybe', "Can't come"],
    );
    assert.match(text(), /Are you coming\?/);
    assert.match(text(), /2 coming · 1 can't come/);
    assert.equal(button('Show names'), undefined);
});

test('an answer is sent with the start the member saw, and the same one again takes it back', async () => {
    await show((method, body) => ({ ...base, answer: method === 'put' ? body.answer : null }));
    await press('Maybe');
    assert.deepEqual(server.requests.at(-1), {
        method: 'put',
        url: 'iarf/v1/attendance/meeting/12',
        body: { answer: 'maybe', start_at: START },
    });
    assert.equal(button('Maybe').getAttribute('aria-pressed'), 'true');
    assert.equal(button('Coming').getAttribute('aria-pressed'), 'false');
    await press('Maybe');
    assert.equal(server.requests.at(-1).method, 'delete');
    assert.equal(button('Maybe').getAttribute('aria-pressed'), 'false');
});

test('an organiser can open the names and sees how many have not answered', async () => {
    await show({
        ...base,
        waiting: 4,
        people: [
            { user_id: 7, name: 'Ada', avatar: '', answer: 'yes' },
            { user_id: 8, name: 'Ben', avatar: '', answer: 'no' },
        ],
    });
    assert.match(text(), /4 have not answered/);
    const list = container.querySelector('[id][hidden]');
    assert.ok(list.textContent.includes('Ada'), 'the names wait behind the button');
    await press('Show names');
    assert.equal(list.hidden, false);
    assert.equal(button('Hide names').getAttribute('aria-expanded'), 'true');
});

test('the answer in a mail link is pointed out and not sent by itself', async () => {
    await show((method, body) => ({ ...base, answer: method === 'put' ? body.answer : null }), {
        suggestion: 'no',
    });
    assert.ok(server.requests.every((request) => request.method === 'get'));
    assert.match(text(), /You chose “Can't come” in the mail\. Press it here to send it\./);
    await press('Coming');
    assert.doesNotMatch(text(), /in the mail/);
});

test('after a move the earlier answer is named and none is chosen', async () => {
    await show({ ...base, earlier_answer: 'yes' });
    assert.match(text(), /For the earlier time you said “Coming”\. Please answer again\./);
    assert.equal(container.querySelector('[aria-pressed="true"]'), null);
});

test('a time that changed meanwhile is said in the reader’s words, and the answer is not kept', async () => {
    await show(base);
    server.refusal = refusal(409, 'attendance_moved');
    await press('Coming');
    assert.deepEqual(server.toasts, [
        'The time has changed. Please look at the new time and answer again.',
    ]);
    assert.equal(button('Coming').getAttribute('aria-pressed'), 'false');
});

test('where the window still shows an earlier time, the new one is said before anybody answers for it', async () => {
    const moved = '2027-01-22T12:30:00+00:00';
    await show((method, body) => ({
        ...base,
        start_at: moved,
        answer: method === 'put' ? body.answer : null,
    }));
    assert.match(text(), /The time has changed\. New time: 2027-01-22T12:30/);
    await press("Can't come");
    assert.deepEqual(server.requests.at(-1).body, { answer: 'no', start_at: moved });
    await unmount();
    await show(base);
    assert.doesNotMatch(text(), /New time/);
});

test('where there are no replies nothing is shown; a failure says so and can be tried again', async () => {
    await show(base, {}, refusal(404, 'attendance_not_found'));
    assert.equal(text(), '');
    assert.equal(server.requests.length, 1, 'a refusal is not asked again');
    await unmount();
    await show(base, {}, refusal(500, 'attendance_unavailable'));
    assert.match(text(), /The replies could not be loaded\./);
    server.refusal = null;
    await press('Try again');
    assert.match(text(), /2 coming/);
});

test('an answer that is no attendance costs the reader the replies and not the window', async () => {
    for (const other of ['<!doctype html><title>Hotel Wi-Fi</title>', []]) {
        await show(other);
        assert.match(text(), /The replies could not be loaded\./);
        await unmount();
    }
});

test('once it has started the numbers stay and the buttons go', async () => {
    await show({ ...base, open: false, can_answer: false });
    assert.match(text(), /Who said they were coming/);
    assert.equal(container.querySelector('[role="group"]'), null);
    await unmount();
    await show({ ...base, open: false, can_answer: false, counts: { yes: 0, maybe: 0, no: 0 } });
    assert.equal(text(), '');
});
