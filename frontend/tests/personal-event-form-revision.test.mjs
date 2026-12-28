import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The private event form opened on an event that has a copy in the cache. Only an answer fetched
// after the form opened may fill it, and saving must send the revision of the copy it shows.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const nodeSetTimeout = globalThis.setTimeout;
const tick = (ms = 10) => new Promise((resolve) => nodeSetTimeout(resolve, ms));
const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');

let dom, root, container, PersonalEventFormModal, createRoot, queryClient;
let mounted = false;

const eventId = 42;
const freshCopy = {
    id: eventId,
    title: 'Dentist moved',
    description: '',
    location: '',
    timezone: 'UTC',
    all_day: false,
    start: '2027-01-10T09:00:00Z',
    end: '2027-01-10T10:00:00Z',
    revision: 5,
};
// The list item the calendar holds for the same event, at the revision of the fresh copy.
const listItem = {
    id: `personal-${eventId}`,
    title: 'Dentist moved',
    description: '',
    location: '',
    timezone: 'UTC',
    all_day: false,
    start: freshCopy.start,
    end: freshCopy.end,
    personal_event_id: eventId,
    owner_actions: { revision: 5 },
};

const fixtures = {
    '@/api/calendar': `
        export const getPersonalCalendarEvent = async (id) => {
            window.__fetched.push(id);
            if (window.__exactFails) throw new Error('offline');
            return window.__exactRecord;
        };
        export const updatePersonalCalendarEvent = async (id, patch) => {
            window.__updated.push({ id, patch });
            return { id, ...patch };
        };
        export const createPersonalCalendarEvent = async (payload) => ({ id: 1, ...payload });
    `,
    '@/shared/components/ScopedPortal': `
        import React from 'react';
        export default function ScopedPortal({ children }) { return React.createElement('div', null, children); }
    `,
    '@/shared/components/TimezoneCombobox': `
        import React from 'react';
        export default function TimezoneCombobox({ value, onChange }) {
            return React.createElement('input', {
                'data-testid': 'timezone',
                value,
                onChange: (event) => onChange(event.target.value),
            });
        }
    `,
    '@/shared/components/Icon': `export default () => null;`,
    '@/shared/components/ui': `
        import React from 'react';
        export const Button = ({ onClick, label, children, disabled, type }) =>
            React.createElement('button', { type: type ?? 'button', onClick, disabled }, label || children);
        export const Heading = ({ children }) => React.createElement('h1', null, children);
    `,
    '@/shared/feedback': `
        export const confirmDialog = async () => true;
        export const toast = { message: () => {}, error: () => {}, success: () => {} };
    `,
};

before(async () => {
    // Query cache timers must not hold the test process open after the last test.
    globalThis.setTimeout = (callback, delay, ...args) => {
        const timer = nodeSetTimeout(callback, delay, ...args);
        if (delay > 60000) timer.unref?.();
        return timer;
    };
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/members/me/calendar',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = { root: '/wp-json/', localeContext: { htmlLang: 'en-GB' } };
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    dom.window.HTMLElement.prototype.detachEvent = () => {};
    dom.window.__fetched = [];
    dom.window.__updated = [];
    dom.window.__exactRecord = freshCopy;
    dom.window.__exactFails = false;
    Object.defineProperties(globalThis, {
        window: { configurable: true, writable: true, value: dom.window },
        document: { configurable: true, writable: true, value: dom.window.document },
        HTMLElement: { configurable: true, writable: true, value: dom.window.HTMLElement },
        Element: { configurable: true, writable: true, value: dom.window.Element },
        // React DOM reads the user agent when it loads, so the navigator must be the DOM's own.
        navigator: { configurable: true, writable: true, value: dom.window.navigator },
        IS_REACT_ACT_ENVIRONMENT: { configurable: true, writable: true, value: true },
    });
    // React DOM reads the DOM globals when it loads. Loaded earlier, it ignores typed input.
    ({ createRoot } = await import('react-dom/client'));

    const compiled = await build({
        stdin: {
            contents: `export { default } from './src/features/calendar/components/PersonalEventFormModal.tsx';`,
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
                name: 'personal-event-form-fixtures',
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
    PersonalEventFormModal = module.exports.default;
    container = dom.window.document.getElementById('root');
});

after(async () => {
    if (mounted) {
        await act(async () => {
            root.unmount();
        });
    }
    queryClient?.clear();
    await tick(30);
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.HTMLElement;
    delete globalThis.Element;
    delete globalThis.navigator;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
    globalThis.setTimeout = nodeSetTimeout;
});

// Opens the form on the list item, with the given copy already in the query cache.
const renderForm = async (cachedCopy, { fails = false } = {}) => {
    if (mounted) {
        await act(async () => {
            root.unmount();
        });
        root = createRoot(container);
    } else {
        root = createRoot(container);
    }
    mounted = true;
    dom.window.__fetched.length = 0;
    dom.window.__updated.length = 0;
    dom.window.__exactFails = fails;
    queryClient?.clear();
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['personal-calendar-event', eventId], cachedCopy);
    await act(async () => {
        root.render(
            React.createElement(
                QueryClientProvider,
                { client: queryClient },
                React.createElement(PersonalEventFormModal, {
                    open: true,
                    timezone: 'UTC',
                    event: listItem,
                    onClose: () => {},
                    onSaved: () => {},
                }),
            ),
        );
    });
};

const waitFor = async (predicate, message) => {
    const deadline = Date.now() + 5000;
    while (!predicate()) {
        assert.ok(Date.now() < deadline, `timed out waiting for ${message}`);
        await act(async () => {
            await tick(10);
        });
    }
};

const titleInput = () => container.querySelector('#personal-event-title');
const saveButton = () =>
    Array.from(container.querySelectorAll('button')).find(
        (button) => button.textContent.trim() === 'Save changes',
    );

test('an edit fills from the fresh copy and saves the revision it shows', async () => {
    await renderForm({ ...freshCopy, title: 'Old title', revision: 4 });
    await waitFor(() => titleInput()?.value === 'Dentist moved', 'the fresh copy to fill the form');
    await waitFor(() => saveButton() && !saveButton().disabled, 'saving to be allowed');

    await act(async () => {
        container.querySelector('form').requestSubmit();
    });
    await waitFor(() => dom.window.__updated.length === 1, 'the save to be sent');

    assert.ok(dom.window.__fetched.includes(eventId), 'the fresh copy was asked for');
    assert.equal(
        dom.window.__updated[0].patch.expected_revision,
        5,
        'the save names the revision that the form shows',
    );
    assert.equal(dom.window.__updated[0].patch.title, 'Dentist moved');
});

test('a cached copy alone neither fills the form nor allows a save', async () => {
    await renderForm({ ...freshCopy, title: 'Old title', revision: 4 }, { fails: true });
    await waitFor(() => container.querySelector('[role="alert"]'), 'the load error to show');

    assert.notEqual(titleInput()?.value, 'Old title', 'the cached title does not fill the form');
    assert.ok(saveButton()?.disabled, 'saving stays off without a fresh copy');
    assert.deepEqual(dom.window.__updated, [], 'nothing is saved from the cached copy');
});
