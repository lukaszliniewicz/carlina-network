import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The group event form and its details dialog, rendered in jsdom with the real components.
// Tabs are hidden by class, which jsdom does not apply, so "open" means "no hidden ancestor".

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const nodeSetTimeout = globalThis.setTimeout;
const tick = (ms = 10) => new Promise((resolve) => nodeSetTimeout(resolve, ms));
const group = { id: 7, name: 'Trustees' };

let dom, root, container, EventModal, EventDetailModal, QueryClient, QueryClientProvider;
let queryClient, createRoot;
let mounted = false;

const fixtures = {
    '@/api': `
        export const getCalCategories = async () => window.__categories;
        export const getCalOrganiserTypes = async () => [];
        export const createEvent = async (payload) => {
            window.__saved.push({ action: 'create', payload });
            return {};
        };
        export const updateEvent = async (id, payload) => {
            window.__saved.push({ action: 'update', id, payload });
            return {};
        };
        export const deleteEvent = async () => ({});
        export const uploadEventPicture = async () => ({});
    `,
    '@/shared/feedback': `
        export const toast = { message: () => {}, error: () => {}, success: () => {} };
        export const confirmDialog = async () => true;
        export const promptDialog = async () => null;
    `,
    '@/shared/components/RichTextEditor': `
        import React from 'react';
        export default function RichTextEditor({ value, onChange, ariaLabel }) {
            return React.createElement('textarea', {
                'aria-label': ariaLabel,
                value: value ?? '',
                onChange: (event) => onChange(event.target.value),
            });
        }
    `,
    '@/shared/components/SafeHtml': `
        import React from 'react';
        export default function SafeHtml({ html, className }) {
            return React.createElement('div', { className, dangerouslySetInnerHTML: { __html: html || '' } });
        }
    `,
    '@/shared/components/MediaLibraryModal': `export default function MediaLibraryModal() { return null; }`,
    '@/shared/utils/heic': `export const HEIC_ACCEPT = 'image/*'; export const convertHeicToJpeg = async (file) => file;`,
    '../../../shared/components/Icon': `export default function Icon() { return null; }`,
};

// Bundles one component with the fixtures above, as the group page test does.
const bundleComponent = async (entry) => {
    const compiled = await build({
        stdin: {
            contents: `export { default } from './src/features/groups/components/${entry}';`,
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
                name: 'group-event-form-fixtures',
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
    return module.exports.default;
};

before(async () => {
    // Query cache timers must not hold the test process open after the last test.
    globalThis.setTimeout = (callback, delay, ...args) => {
        const timer = nodeSetTimeout(callback, delay, ...args);
        if (delay > 60000) timer.unref?.();
        return timer;
    };
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/groups/trustees/events',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = { root: '/wp-json/', localeContext: { htmlLang: 'en-GB' } };
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    dom.window.HTMLElement.prototype.detachEvent = () => {};
    dom.window.__categories = [{ id: 3, name: 'Meeting' }];
    dom.window.__saved = [];
    dom.window.__closed = 0;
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

    EventModal = await bundleComponent('EventModal.tsx');
    EventDetailModal = await bundleComponent('EventDetailModal.tsx');
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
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

const mount = async (element) => {
    if (mounted) {
        await act(async () => {
            root.unmount();
        });
    }
    dom.window.__saved.length = 0;
    dom.window.__closed = 0;
    queryClient?.clear();
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    root = createRoot(container);
    mounted = true;
    await act(async () => {
        root.render(React.createElement(QueryClientProvider, { client: queryClient }, element));
    });
};

const renderModal = () =>
    mount(
        React.createElement(EventModal, {
            group,
            event: null,
            onClose: () => {
                dom.window.__closed += 1;
            },
        }),
    );

const detailEvent = {
    id: 11,
    group_id: 7,
    title: 'Board call',
    description: 'Agenda',
    event_type: 'parent',
    start_date: '2027-01-10 10:00:00',
    end_date: '2027-01-10 11:00:00',
    event_timezone: 'UTC',
    all_day: 0,
    location_type: 'online',
    online_link: 'https://join.example.org/board',
    sessions: [],
};

const renderDetail = () =>
    mount(
        React.createElement(EventDetailModal, {
            event: detailEvent,
            onClose: () => {},
            onEdit: () => {},
            canEdit: true,
            displayTimezone: 'UTC',
            onCopyLink: () => {},
        }),
    );

const waitUntil = async (condition, message) => {
    const deadline = Date.now() + 5000;
    while (!condition()) {
        assert.ok(Date.now() < deadline, `timed out waiting for ${message}`);
        await act(async () => {
            await tick(10);
        });
    }
};

const setValue = (element, value) => {
    const { window } = dom;
    const isSelect = element instanceof window.HTMLSelectElement;
    const prototype = isSelect
        ? window.HTMLSelectElement.prototype
        : element instanceof window.HTMLTextAreaElement
          ? window.HTMLTextAreaElement.prototype
          : window.HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(prototype, 'value').set.call(element, value);
    act(() => {
        element.dispatchEvent(new window.Event(isSelect ? 'change' : 'input', { bubbles: true }));
    });
};

const clickElement = async (element) => {
    await act(async () => {
        element.click();
    });
};

const buttonWithText = (text) =>
    Array.from(dom.window.document.querySelectorAll('button')).find(
        (button) => button.textContent.trim() === text,
    );

const tabButton = (label) =>
    Array.from(dom.window.document.querySelectorAll('button')).find((button) =>
        button.textContent.trim().startsWith(label),
    );

const field = (name) => dom.window.document.querySelector(`[name="${name}"]`);

const waitForCategories = () =>
    waitUntil(
        () => dom.window.document.querySelector('select[name="category_id"] option[value="3"]'),
        'the categories load',
    );

// Fills the details tab and the online link, so that only the field under test can fail.
const fillRequiredDetails = () => {
    setValue(field('title'), 'Board call');
    setValue(dom.window.document.querySelector('textarea'), 'Agenda');
    setValue(field('category_id'), '3');
    setValue(field('online_link'), 'https://join.example.org/board');
};

const assertShownWithMessage = (element) => {
    assert.ok(element, 'the field is on the page');
    // A boolean, not the element: a failing assert.equal would print the whole jsdom window.
    assert.ok(element.closest('.hidden') === null, 'the field sits on the tab that is open');
    assert.match(element.parentElement.textContent, /Required/);
};

test('a missing start date opens the time tab, marks it and focuses the start date', async () => {
    await renderModal();
    await waitForCategories();
    fillRequiredDetails();
    await clickElement(buttonWithText('Save Event'));

    await waitUntil(
        () => dom.window.document.activeElement?.name === 'start_date',
        'the start date to take focus',
    );
    assertShownWithMessage(field('start_date'));
    assert.match(tabButton('Time & Place').textContent, /Needs attention/);
    assert.doesNotMatch(tabButton('Details').textContent, /Needs attention/);
    assert.deepEqual(dom.window.__saved, [], 'nothing is saved while a field is missing');
});

test('a required registration link opens the registration tab and focuses the link', async () => {
    await renderModal();
    await waitForCategories();
    fillRequiredDetails();
    setValue(field('start_date'), '2027-01-10T10:00');
    await clickElement(field('requires_registration'));
    await waitUntil(() => field('registration_link'), 'the registration link field');
    await clickElement(buttonWithText('Save Event'));

    await waitUntil(
        () => dom.window.document.activeElement?.name === 'registration_link',
        'the registration link to take focus',
    );
    assertShownWithMessage(field('registration_link'));
    assert.match(tabButton('Registration and options').textContent, /Needs attention/);
    assert.doesNotMatch(tabButton('Time & Place').textContent, /Needs attention/);
    assert.deepEqual(dom.window.__saved, [], 'nothing is saved while a field is missing');
});

test('a session without a title opens the time tab and focuses the session title', async () => {
    await renderModal();
    await waitForCategories();
    fillRequiredDetails();
    await clickElement(field('has_sessions'));
    await clickElement(buttonWithText('Add Session'));
    await waitUntil(() => field('sessions.0.title'), 'the first session row');
    await clickElement(buttonWithText('Save Event'));

    await waitUntil(
        () => dom.window.document.activeElement?.name === 'sessions.0.title',
        'the session title to take focus',
    );
    assertShownWithMessage(field('sessions.0.title'));
    assert.match(tabButton('Time & Place').textContent, /Needs attention/);
    assert.deepEqual(dom.window.__saved, [], 'nothing is saved while a field is missing');
});

// A control is named by its own label, an aria-label, or an aria-labelledby reference.
const controlHasName = (control) =>
    Boolean(
        control.getAttribute('aria-label') ||
        control.getAttribute('aria-labelledby') ||
        (control.labels && control.labels.length > 0),
    );

// Checks the whole form in its current state. Every tab counts, including the ones hidden until
// chosen. A file input is opened by its button and is never focused itself, so it is left out.
const assertFormNamed = (expectedGroups) => {
    const { document } = dom.window;
    const frame = document.querySelector('[role="dialog"]');
    assert.ok(frame, 'the form is a dialog');
    const formControls = Array.from(
        frame.querySelectorAll('input:not([type="hidden"]), select, textarea'),
    ).filter((control) => control.type !== 'file');
    assert.ok(formControls.length > 10, 'the form has its controls on the page');
    const unnamed = formControls
        .filter((control) => !controlHasName(control))
        .map((control) => control.name || control.id || control.type);
    assert.deepEqual(unnamed, [], 'controls without a name');

    const groups = Array.from(frame.querySelectorAll('[role="group"], [role="radiogroup"]'));
    assert.equal(groups.length, expectedGroups, 'the groups of choices on the form');
    const unnamedGroups = groups.filter((group) => {
        const labelId = group.getAttribute('aria-labelledby');
        return !labelId || !document.getElementById(labelId)?.textContent?.trim();
    });
    assert.equal(unnamedGroups.length, 0, 'every group of choices names itself');
};

test('every control of the event form has a name, and every group names itself', async () => {
    await renderModal();
    await waitForCategories();
    // Recurrence and session rows are alternatives in the form, so check each state in turn.
    await clickElement(field('is_recurring'));
    await waitUntil(() => field('recurrence_end_date'), 'the recurrence end date');
    assertFormNamed(3);

    await clickElement(field('has_sessions'));
    await clickElement(buttonWithText('Add Session'));
    await waitUntil(() => field('sessions.0.end_date'), 'the first session row');
    assertFormNamed(2);
});

test('the event form is a named dialog that closes on Escape', async () => {
    await renderModal();
    const { document } = dom.window;
    await waitUntil(() => document.querySelector('[role="dialog"]'), 'the dialog');
    const dialog = document.querySelector('[role="dialog"]');
    assert.equal(dialog.getAttribute('aria-modal'), 'true');
    const title = document.getElementById(dialog.getAttribute('aria-labelledby') ?? '');
    assert.equal(title?.textContent?.trim(), 'New Group Event');

    await act(async () => {
        (document.activeElement ?? document.body).dispatchEvent(
            new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
    });
    await waitUntil(() => dom.window.__closed === 1, 'the dialog to close on Escape');
});

test('the icon buttons in the event details are named', async () => {
    await renderDetail();
    const { document } = dom.window;
    await waitUntil(() => document.querySelector('[role="dialog"]'), 'the details dialog');
    assert.ok(
        document.querySelector('button[aria-label="Copy Link"]'),
        'the copy link button has a name',
    );
    assert.ok(
        document.querySelector('button[aria-label="Delete event"]'),
        'the delete button has a name',
    );
});

const categoryScreen =
    'https://network.invalid/wp-admin/admin.php?page=iarf-calendar-taxonomies&tab=categories';
const addCategoryLink = (document) =>
    [...document.querySelectorAll('a')].find((link) => link.textContent.trim() === 'Add category');

test('a person who may add categories gets a link to the category screen by the field', async () => {
    dom.window.IARF_Settings.calendar_categories_url = categoryScreen;
    try {
        await renderModal();
        const { document } = dom.window;
        await waitUntil(() => document.querySelector('[role="dialog"]'), 'the dialog');
        const link = addCategoryLink(document);
        assert.ok(link, 'the add category link is shown');
        assert.equal(link.getAttribute('href'), categoryScreen);
        assert.equal(link.getAttribute('target'), '_blank', 'the form keeps its work in this tab');
        assert.ok(
            document.getElementById('event-modal-category').parentElement.contains(link),
            'the link sits by the category field',
        );
    } finally {
        delete dom.window.IARF_Settings.calendar_categories_url;
    }
});

test('a person who may not add categories sees no link', async () => {
    delete dom.window.IARF_Settings.calendar_categories_url;
    await renderModal();
    const { document } = dom.window;
    await waitUntil(() => document.querySelector('[role="dialog"]'), 'the dialog');
    assert.ok(document.getElementById('event-modal-category'), 'the category field is shown');
    assert.equal(addCategoryLink(document), undefined);
});
