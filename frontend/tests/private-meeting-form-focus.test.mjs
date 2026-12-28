import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, root, container, MemberMeetings, createRoot, queryClient;

const fixtures = {
    '@/api': `
        export const getMemberPlannedMeetings = async () => ({ items: globalThis.plannedMeetings ?? [], meta: { has_more: false } });
        export const getPersonalCalendarPreferences = async () => globalThis.calendarPreferences ?? { timezone: '', revision: 0 };
        export const getPersonalMeeting = async () => ({});
        export const createPersonalMeeting = async () => ({});
        export const updatePersonalMeeting = async () => ({});
        export const deletePersonalMeeting = async () => {};
        export const replacePersonalMeetingParticipants = async () => ({});
    `,
    '@/shared/members/UserSearchModal': `export default () => null;`,
    '@/shared/components/Icon': `export default () => null;`,
    '@/shared/components/ProductState': `export default () => null;`,
    '@/shared/components/ScopedPortal': `
        import React from 'react';
        export default function ScopedPortal({ children }) { return React.createElement('div', null, children); }
    `,
    '@/shared/components/TimezoneCombobox': `
        import React from 'react';
        export default function TimezoneCombobox({ value }) {
            return React.createElement('input', { 'data-testid': 'timezone', value, readOnly: true });
        }
    `,
    '@/shared/components/ui': `
        import React from 'react';
        export const Button = ({ onClick, label, children, disabled, ...props }) =>
            React.createElement('button', {
                type: 'button', onClick, disabled,
                'aria-label': props['aria-label'],
            }, label || children);
        export const HeaderRow = ({ children, actions }) =>
            React.createElement('div', null, children, actions);
        export const Heading = ({ children, id }) => React.createElement('h2', { id }, children);
    `,
    '@/shared/feedback': `
        export const confirmDialog = async () => true;
        export const toast = { message: () => {}, error: () => {}, success: () => {} };
    `,
    'react-router': `
        import React from 'react';
        export const Link = ({ to, children }) => React.createElement('a', { href: to }, children);
        export const useOutletContext = () => ({ isOwnProfile: true });
    `,
};

before(async () => {
    process.env.TZ = 'Europe/Warsaw';
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/members/me/',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = {
        root: '/wp-json/',
        app_root: '/network',
        user_id: 7,
        capabilities: { actions: { create_personal_meetings: { allowed: true } } },
    };
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    Object.defineProperties(globalThis, {
        window: { configurable: true, writable: true, value: dom.window },
        document: { configurable: true, writable: true, value: dom.window.document },
        HTMLElement: { configurable: true, writable: true, value: dom.window.HTMLElement },
        navigator: {
            configurable: true,
            writable: true,
            value: { language: 'en-GB', languages: ['en-GB'], userAgent: 'node' },
        },
        IS_REACT_ACT_ENVIRONMENT: { configurable: true, writable: true, value: true },
    });
    // React decides how to listen for typing when it loads, so the window has to exist first.
    ({ createRoot } = require('react-dom/client'));

    const compiled = await build({
        stdin: {
            contents: `export { default } from './src/features/directory/components/member-tabs/MemberMeetings.tsx';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        outdir: 'fixture-out',
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'member-meetings-fixtures',
                setup(builder) {
                    for (const [filter, contents] of Object.entries(fixtures)) {
                        const namespace = `fixture:${filter}`;
                        builder.onResolve(
                            {
                                filter: new RegExp(
                                    '^' + filter.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$',
                                ),
                            },
                            () => ({ path: filter, namespace }),
                        );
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
    MemberMeetings = module.exports.default;
    container = dom.window.document.getElementById('root');
    root = createRoot(container);
});

after(async () => {
    await act(() => root?.unmount());
    queryClient?.clear();
    dom?.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.HTMLElement;
    delete globalThis.navigator;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
    process.env.TZ = undefined;
});

const opener = () =>
    Array.from(container.querySelectorAll('button')).find(
        (item) => item.textContent?.trim() === 'Add private meeting' && !item.disabled,
    );

const typeInto = async (input, character) => {
    const setter = Object.getOwnPropertyDescriptor(
        dom.window.HTMLInputElement.prototype,
        'value',
    ).set;
    await act(() => {
        setter.call(input, input.value + character);
        input.dispatchEvent(new dom.window.InputEvent('input', { bubbles: true }));
    });
};

const until = async (check) => {
    for (let attempt = 0; attempt < 100 && !check(); attempt += 1) {
        await act(() => new Promise((resolve) => setTimeout(resolve, 20)));
    }
};

test(
    'typing in the private meeting dialog keeps focus in the field, and Escape restores the opener',
    { timeout: 10000 },
    async () => {
        queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        await act(async () => {
            root.render(
                React.createElement(
                    QueryClientProvider,
                    { client: queryClient },
                    React.createElement(MemberMeetings),
                ),
            );
            await new Promise((resolve) => setTimeout(resolve, 20));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 20));
        });
        const trigger = opener();
        assert.ok(trigger, 'the Add private meeting button is rendered');
        await act(() => trigger.focus());
        await act(() => trigger.click());

        const title =
            container.querySelector('input[id^=":"], input[name="title"]') ||
            Array.from(container.querySelectorAll('input')).find(
                (item) => item.type === 'text' && !item.readOnly,
            );
        assert.ok(title, 'the title field is rendered');
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        assert.equal(
            document.activeElement,
            title,
            'the dialog focuses the title field on opening',
        );
        assert.equal(document.body.style.overflow, 'hidden', 'background scrolling is locked');

        for (const character of 'Board retreat') {
            await typeInto(title, character);
            assert.equal(
                document.activeElement,
                title,
                `focus stays in the title field after typing "${character}"`,
            );
        }
        assert.equal(title.value, 'Board retreat', 'the whole title was typed');

        await act(() => {
            document.dispatchEvent(
                new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
            );
        });
        assert.equal(container.querySelector('[role="dialog"]'), null, 'Escape closes the dialog');
        assert.equal(document.activeElement, trigger, 'focus returns to the opener button');
        assert.equal(document.body.style.overflow, '', 'background scrolling is restored');
    },
);

test(
    'meeting times and a new meeting use the zone chosen under Preferences, not this device’s',
    { timeout: 10000 },
    async () => {
        globalThis.calendarPreferences = { timezone: 'Asia/Tokyo', revision: 1 };
        globalThis.plannedMeetings = [
            {
                key: 'personal:1',
                meeting_id: 1,
                kind: 'personal',
                title: 'Board retreat',
                status: 'scheduled',
                start_at: '2026-12-27T12:00:00Z',
                timezone: 'Europe/Warsaw',
                duration_minutes: 60,
                access: 'private_owner',
                can_manage: true,
                group: null,
                scheduling_poll_id: null,
            },
        ];
        try {
            // The earlier test's client keeps cache timers that would hold the process open.
            await act(() => root.render(null));
            queryClient?.clear();
            queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
            await act(() => {
                root.render(
                    React.createElement(
                        QueryClientProvider,
                        { client: queryClient },
                        React.createElement(MemberMeetings),
                    ),
                );
            });
            await until(() => container.textContent.includes('21:00'));
            assert.match(container.textContent, /21:00/, 'the meeting is shown in Tokyo time');
            assert.doesNotMatch(container.textContent, /13:00/, 'the device zone is not used');
            await act(() => opener().click());
            assert.equal(
                container.querySelector('[data-testid="timezone"]').value,
                'Asia/Tokyo',
                'a new meeting starts in the chosen zone',
            );
        } finally {
            delete globalThis.calendarPreferences;
            delete globalThis.plannedMeetings;
        }
    },
);
