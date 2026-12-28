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
let dom, root, container, PersonalCalendar, queryClient, createRoot;

const fixtures = {
    '@/api/calendar': `
        export const getPersonalCalendar = async () => ({
            items: [],
            meta: {
                conflicts: { items: 0, pairs: 0 },
                counts: {},
                preferences: {
                    schema_version: 1,
                    revision: 1,
                    timezone: 'Europe/Warsaw',
                    views: [],
                    default_view_id: '',
                    conflict_warnings: false,
                },
            },
        });
        export const createPersonalCalendarEvent = async (payload) => {
            window.__created.push(payload);
            return { id: window.__created.length, ...payload };
        };
        export const getPersonalCalendarEvent = async () => ({});
        export const updatePersonalCalendarEvent = async () => ({});
        export const deletePersonalCalendarEvent = async () => ({});
        export const exportPersonalCalendar = async () => ({});
        export const savePersonalCalendarEvent = async () => ({});
        export const unsavePersonalCalendarEvent = async () => ({});
    `,
    '@/features/calendar/components/CalendarExportDialog': `export default () => null;`,
    '@/features/calendar/components/CalendarReminderControls': `export default () => null;`,
    '@/features/calendar/components/CalendarWorkspaceControls': `export default () => null;`,
    '@/features/calendar/utils/calendarExport': `export const downloadIcsFile = () => {};`,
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
    '@/shared/components/ProductState': `export default () => null;`,
    '@/shared/components/ui': `
        import React from 'react';
        export const Button = ({ onClick, label, children }) =>
            React.createElement('button', { type: 'button', onClick }, label || children);
        export const Heading = ({ children }) => React.createElement('h1', null, children);
    `,
    '@/shared/feedback': `
        export const confirmDialog = async () => true;
        export const toast = { message: (t) => window.__toasts?.push(t), error: (t) => window.__toasts?.push('ERR:' + t), success: (t) => window.__toasts?.push('OK:' + t) };
    `,
    '@/shared/calendar/networkCalendarTheme': `export default {};`,
    '@fullcalendar/react': `
        import React, { useEffect } from 'react';
        export default function FullCalendar({ datesSet }) {
            useEffect(() => {
                datesSet?.({
                    start: new Date('2026-12-01T00:00:00Z'),
                    end: new Date('2027-01-01T00:00:00Z'),
                    view: { type: 'dayGridMonth' },
                });
            }, []);
            return null;
        }
    `,
    '@fullcalendar/react/daygrid': `export default {};`,
    '@fullcalendar/react/interaction': `export default {};`,
    '@fullcalendar/react/list': `export default {};`,
    '@fullcalendar/react/timegrid': `export default {};`,
    'react-router': `
        export const useLocation = () => ({ search: '', pathname: '/network/members/me/calendar' });
        export const useNavigate = () => () => {};
    `,
};

before(async () => {
    process.env.TZ = 'UTC';
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/members/me/calendar',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = {
        root: '/wp-json/',
        localeContext: { htmlLang: 'en-GB' },
    };
    dom.window.__created = [];
    dom.window.__toasts = [];
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    dom.window.requestAnimationFrame = (callback) => callback(0);
    dom.window.matchMedia = () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
        addListener() {},
        removeListener() {},
    });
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
            contents: `export { default } from './src/features/calendar/pages/PersonalCalendar.tsx';`,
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
                name: 'personal-calendar-fixtures',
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
    PersonalCalendar = module.exports.default;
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

const waitFor = async (predicate) => {
    for (let attempt = 0; attempt < 40 && !predicate(); attempt++) {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 20));
        });
    }
    assert.ok(predicate(), 'expected UI state appeared');
};

const button = (label) =>
    Array.from(container.querySelectorAll('button')).find(
        (item) => item.textContent?.trim() === label,
    );

const setInput = (input, value) => {
    const setter = Object.getOwnPropertyDescriptor(
        dom.window.HTMLInputElement.prototype,
        'value',
    ).set;
    setter.call(input, value);
    input.dispatchEvent(new dom.window.InputEvent('input', { bubbles: true }));
};

test('each opening of Add private event gets a fresh form and idempotency key', async () => {
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client: queryClient },
                React.createElement(PersonalCalendar),
            ),
        ),
    );
    await waitFor(() => Boolean(button('Add private event')));

    await act(() => button('Add private event').click());
    const title = container.querySelector('#personal-event-title');
    assert.ok(title, 'the private event dialog opened');
    assert.equal(
        container.querySelector('[data-testid="timezone"]')?.value,
        'Europe/Warsaw',
        'the first open uses the member saved timezone',
    );

    await act(() => setInput(title, 'First private event'));
    await act(() => container.querySelector('form').requestSubmit());
    await waitFor(() => dom.window.__created.length === 1);

    assert.equal(
        container.querySelector('[role="dialog"]'),
        null,
        'the dialog closed after saving',
    );
    await act(() => button('Add private event').click());
    const secondTitle = container.querySelector('#personal-event-title');
    assert.ok(secondTitle, 'the dialog opened a second time');
    assert.equal(secondTitle.value, '', 'the second open does not reuse the previous form text');
    assert.equal(
        container.querySelector('[data-testid="timezone"]')?.value,
        'Europe/Warsaw',
        'the second open still uses the member saved timezone',
    );

    await act(() => setInput(secondTitle, 'Second private event'));
    await act(() => container.querySelector('form').requestSubmit());
    await waitFor(() => dom.window.__created.length === 2);

    assert.notEqual(
        dom.window.__created[1].idempotency_key,
        dom.window.__created[0].idempotency_key,
        'the second create uses its own idempotency key',
    );
    assert.equal(dom.window.__created[1].timezone, 'Europe/Warsaw');
});
