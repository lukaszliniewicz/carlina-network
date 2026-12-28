import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A meeting window reads its time against the clock: an ended meeting says so, offers no join or calendar
// button and leads with its minutes and recordings; a running one says Now. It shows the description the
// server cleans, and the stored one when there is none. The real window runs over jsdom.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const group = { id: 7, name: 'Board', slug: 'board', user_status: { is_admin: false } };
const JOIN = 'https://zoom.invalid/j/9';
const MINUTES = 'Minutes of the meeting';
const AGENDA = 'Agenda for March';
const MINUTES_HOUR = 60 * 60 * 1000;

let dom, app, root, container, createRoot, queryClient;

// The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
const nodeSetTimeout = globalThis.setTimeout;

function failure(status) {
    const config = { url: 'iarf/v1/groups/7/meetings/9' };
    const response = { data: {}, status, statusText: '', headers: {}, config, request: {} };
    return new AxiosError('failed', 'ERR_BAD_REQUEST', config, {}, response);
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
const bodyText = () => document.body.textContent || '';
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);

async function render(props) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(app.MeetingDetailModal, {
            group,
            displayTimezone: 'UTC',
            isLoading: false,
            canManage: false,
            types: [],
            onClose: () => {},
            onDelete: () => {},
            ...props,
        }),
    );
    await act(async () => root.render(element));
    await act(async () => tick());
}

async function unmount() {
    await act(async () => root?.unmount());
    queryClient?.clear();
    container?.remove();
    root = null;
    container = null;
}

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
    dom.window.Element.prototype.scrollTo ??= () => {};
    dom.window.Element.prototype.scrollIntoView ??= () => {};
    ({ createRoot } = require('react-dom/client'));
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    window.IARF_Settings = {
        root: 'https://network.invalid/wp-json/',
        nonce: 'aaaaaaaaaa',
        user_id: 8,
    };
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
                export { MeetingDetailModal } from './features/groups/components/meetings/MeetingDetailModal.tsx';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-detail-failed-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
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
});

after(async () => {
    await unmount();
    dom?.window.close();
});

function meeting(overrides) {
    return {
        id: 9,
        group_id: 7,
        title: 'Budget review',
        description: '<p>Agenda items for the year.</p>',
        status: 'scheduled',
        start_at: new Date(Date.now() - 21 * 24 * MINUTES_HOUR).toISOString(),
        timezone: 'UTC',
        duration_minutes: 60,
        zoom_join_url: JOIN,
        zoom_created: true,
        storage_provider: 'local',
        artifacts: [
            {
                id: 1,
                kind: 'agenda',
                title: AGENDA,
                provider: 'local',
                url: 'https://network.invalid/agenda.pdf',
                download_url: 'https://network.invalid/agenda.pdf',
                shared_with_calendar: false,
            },
            {
                id: 2,
                kind: 'minutes',
                title: MINUTES,
                provider: 'local',
                url: 'https://network.invalid/minutes.pdf',
                download_url: 'https://network.invalid/minutes.pdf',
                shared_with_calendar: false,
            },
        ],
        ...overrides,
    };
}

async function showMeeting(value) {
    await render({ meeting: value, isLoading: false, failed: null });
}

const badgeTexts = () =>
    [...document.querySelectorAll('span')].map((node) => node.textContent.trim());
const joinLinks = () =>
    [...document.querySelectorAll('a')].filter((link) => link.getAttribute('href') === JOIN);
const heading = (text) =>
    [...document.querySelectorAll('h4')].find((node) => node.textContent.trim() === text);

test('a meeting that is over says Ended, offers no join or calendar button, and leads with its minutes', async () => {
    await showMeeting(meeting({}));
    try {
        assert.ok(badgeTexts().includes('Ended'), 'the badge says Ended');
        assert.ok(!badgeTexts().includes('Scheduled'), 'the badge does not say Scheduled');
        assert.equal(joinLinks().length, 0, 'no join link is offered');
        assert.ok(!bodyText().includes('Add to your calendar'), 'no calendar section is offered');
        const minutesHeading = heading('Minutes and recordings');
        const aboutHeading = heading('About this meeting');
        assert.ok(minutesHeading && aboutHeading, 'both sections are shown');
        assert.ok(
            (minutesHeading.compareDocumentPosition(aboutHeading) & 4) !== 0,
            'the minutes come before the description',
        );
        const section = minutesHeading.closest('section');
        assert.ok(section.textContent.includes(MINUTES), 'the minutes are listed');
        assert.ok(!section.textContent.includes(AGENDA), 'the agenda is not listed there');
    } finally {
        await unmount();
    }
});

test('a meeting under way says Now and offers Join', async () => {
    await showMeeting(meeting({ start_at: new Date(Date.now() - 10 * 60 * 1000).toISOString() }));
    try {
        assert.ok(badgeTexts().includes('Now'), 'the badge says Now');
        assert.ok(!badgeTexts().includes('Ended'), 'the badge does not say Ended');
        assert.ok(joinLinks().length > 0, 'the join link is offered');
    } finally {
        await unmount();
    }
});

test('the phase the server gives decides, not the clock alone', async () => {
    await showMeeting(
        meeting({
            start_at: new Date(Date.now() - 2 * MINUTES_HOUR).toISOString(),
            phase: 'now',
        }),
    );
    try {
        assert.ok(badgeTexts().includes('Now'), 'the server says the meeting is under way');
        assert.ok(joinLinks().length > 0, 'the join link is offered');
    } finally {
        await unmount();
    }
});

test('the window shows the description the server cleans, not the stored one', async () => {
    await showMeeting(
        meeting({
            description: '<p>Raw text</p>',
            description_html: '<p>Cleaned <strong>text</strong></p>',
        }),
    );
    try {
        const about = heading('About this meeting').closest('section');
        assert.ok(about.textContent.includes('Cleaned text'), 'the cleaned description is shown');
        assert.ok(!about.textContent.includes('Raw text'), 'the stored description is not shown');
    } finally {
        await unmount();
    }
});

test('a meeting without a cleaned description shows the stored one', async () => {
    await showMeeting(meeting({ description: '<p>Stored only</p>' }));
    try {
        const about = heading('About this meeting').closest('section');
        assert.ok(about.textContent.includes('Stored only'), 'the stored description is shown');
    } finally {
        await unmount();
    }
});

test('the sections are tabs: the open one is in the tab order, and the arrow keys, Home and End move along them', async () => {
    await showMeeting(meeting({}));
    try {
        const tabs = [...document.querySelectorAll('[role="tab"]')];
        assert.ok(tabs.length >= 2, 'the sections are tabs');
        const open = tabs.find((tab) => tab.getAttribute('aria-selected') === 'true');
        assert.ok(open, 'one section is open');
        assert.equal(open.tabIndex, 0, 'the open section is in the tab order');
        assert.ok(
            tabs.every((tab) => tab === open || tab.tabIndex === -1),
            'the other sections are not',
        );
        const panel = document.getElementById(open.getAttribute('aria-controls') || '');
        assert.ok(
            panel && panel.getAttribute('role') === 'tabpanel',
            'the open section has its panel',
        );
        assert.equal(
            panel.getAttribute('aria-labelledby'),
            open.id,
            'the panel is named by its tab',
        );

        const press = async (target, key) => {
            await act(async () => {
                target.dispatchEvent(
                    new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }),
                );
            });
        };
        tabs[0].focus();
        await press(tabs[0], 'ArrowRight');
        assert.equal(document.activeElement, tabs[1], 'ArrowRight moves to the next section');
        await press(tabs[1], 'ArrowLeft');
        assert.equal(document.activeElement, tabs[0], 'ArrowLeft moves back');
        await press(tabs[0], 'ArrowLeft');
        assert.equal(
            document.activeElement,
            tabs.at(-1),
            'ArrowLeft from the first goes to the last',
        );
        await press(tabs.at(-1), 'Home');
        assert.equal(document.activeElement, tabs[0], 'Home goes to the first section');
        await press(tabs[0], 'End');
        assert.equal(document.activeElement, tabs.at(-1), 'End goes to the last section');
        assert.equal(
            open.getAttribute('aria-selected'),
            'true',
            'moving focus does not open another section',
        );
    } finally {
        await unmount();
    }
});
