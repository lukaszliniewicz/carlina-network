import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// Catalogue settings while the settings are still arriving or have failed, from the real panel
// driven by a real query, as the page drives it.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, root, createRoot, App, load;
const clients = [];

const stand = {
    lms: `export const updateLmsSettings = async (payload) => { (globalThis.lmsUpdates ??= []).push(payload); return {}; };`,
    feedback: `export const toast = { success() {}, error() {} };`,
    errors: `export const getApiErrorMessage = (error, fallback) => fallback;`,
    Icon: `export default function Icon() { return null; }`,
    isRefused: `export const isRefused = () => false;`,
    PartnerLearningSettingsPanel: `import * as React from 'react';
export default function PartnerLearningSettingsPanel() { return React.createElement('p', null, 'Partner learning panel'); }`,
    CatalogueGroupingSettingsPanel: `import * as React from 'react';
export default function CatalogueGroupingSettingsPanel() { return React.createElement('p', null, 'Grouping panel'); }`,
};

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/courses/catalogue',
    });
    dom.window.matchMedia = () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import { QueryClientProvider, useQuery } from '@tanstack/react-query';
import React from 'react';
import CatalogueSettingsPanel from './src/features/lms/pages/CourseCatalog/CatalogueSettingsPanel.tsx';
function Panel({ load }) {
    const query = useQuery({ queryKey: ['lms-settings'], queryFn: load, retry: false });
    return React.createElement(CatalogueSettingsPanel, {
        lmsSettings: query.data,
        lmsSettingsQuery: query,
        partnerLearning: undefined,
    });
}
export function App({ client, load }) {
    return React.createElement(QueryClientProvider, { client }, React.createElement(Panel, { load }));
}`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        {
                            filter: /(^|\/)(lms|feedback|errors|Icon|isRefused|PartnerLearningSettingsPanel|CatalogueGroupingSettingsPanel)$/,
                        },
                        (args) => ({ path: args.path.split('/').pop(), namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: stand[name],
                        resolveDir: frontend,
                    }));
                },
            },
        ],
    });
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ App } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.IARF_Settings = { has_free_library: true };
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    for (const client of clients) client.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

const newClient = () => {
    const { QueryClient } = require('@tanstack/react-query');
    const client = new QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0 } },
    });
    clients.push(client);
    return client;
};

const render = async (loader) => {
    const client = newClient();
    load = loader;
    await act(async () => {
        root.render(React.createElement(App, { client, load: () => load() }));
    });
    await act(settle);
};

const text = () => dom.window.document.body.textContent;

const buttons = () => Array.from(dom.window.document.querySelectorAll('button'));

const loadedSettings = (overrides = {}) => ({
    localization_migration_ready: true,
    localization_editor_enabled: false,
    localized_public_reads_enabled: false,
    async_publication_enabled: false,
    share_links_enabled: false,
    share_links_ready: true,
    partner_learning_enabled: false,
    partner_learning_status: 'disabled',
    learning_migration_ready: true,
    course_staff_enabled: false,
    learning_profiles_enabled: false,
    learning_events_enabled: false,
    learning_rollups_enabled: false,
    management_workspace_enabled: false,
    assessments_enabled: false,
    assessment_placements_enabled: false,
    learner_course_work_enabled: false,
    assignments_enabled: false,
    completion_engine_enabled: false,
    certificates_enabled: false,
    ...overrides,
});

test('settings still arriving: a loading line, and no migration warning', async () => {
    let answer;
    await render(() => new Promise((resolve) => (answer = resolve)));
    try {
        const status = dom.window.document.querySelector('[role="status"]');
        assert.ok(status, 'a loading line is shown');
        assert.match(status.textContent, /Loading catalogue settings/);
        assert.doesNotMatch(text(), /migration required/);
    } finally {
        // Let the request finish, so that no pending promise outlives the test.
        await act(async () => {
            answer(loadedSettings());
        });
        await act(settle);
    }
});

test('settings that failed: the failure with Try again, and no migration warning', async () => {
    let calls = 0;
    await render(async () => {
        calls += 1;
        throw new Error('connection lost');
    });
    assert.match(text(), /The catalogue settings could not be loaded\./);
    assert.doesNotMatch(text(), /migration required/);
    const retry = buttons().find((button) => button.textContent.includes('Try again'));
    assert.ok(retry, 'Try again is offered');
    await act(async () => {
        retry.click();
    });
    await act(settle);
    assert.equal(calls, 2, 'Try again asks the server again');
});

test('settings that arrived with the migration still to run: the warning is shown', async () => {
    await render(async () => loadedSettings({ localization_migration_ready: false }));
    assert.match(text(), /Localization migration required/);
});

const courseTextsBox = () =>
    Array.from(dom.window.document.querySelectorAll('strong'))
        .find((strong) => strong.textContent === 'Course texts')
        ?.closest('label')
        ?.querySelector('input[type="checkbox"]');

test('course texts: the switch is on when the course texts are switched on', async () => {
    await render(async () => loadedSettings({ course_structure_enabled: true }));
    assert.equal(courseTextsBox()?.checked, true);
});

test('course texts: the switch is off when the course texts are switched off', async () => {
    await render(async () => loadedSettings({ course_structure_enabled: false }));
    assert.equal(courseTextsBox()?.checked, false);
});

test('settings that arrived with the migration done: no warning', async () => {
    await render(async () => loadedSettings());
    assert.doesNotMatch(text(), /migration required/);
    assert.match(text(), /Partner learning panel/);
});

test('a site without the Library: no Partner Learning, and the loading and failure lines still show', async () => {
    dom.window.IARF_Settings = { has_free_library: false };
    await render(async () => {
        throw new Error('connection lost');
    });
    assert.match(text(), /The catalogue settings could not be loaded\./);
    await act(() => root.unmount());
    root = createRoot(dom.window.document.getElementById('root'));
    await render(async () => loadedSettings());
    assert.doesNotMatch(text(), /Partner learning panel/);
    assert.match(text(), /Platform features/);
});

const learningBox = (label) =>
    Array.from(dom.window.document.querySelectorAll('strong'))
        .find((strong) => strong.textContent === label)
        ?.closest('label')
        ?.querySelector('input[type="checkbox"]');

const clickLearningFeature = async (label) => {
    globalThis.lmsUpdates = [];
    await act(async () => {
        learningBox(label).click();
        await settle();
    });
    return globalThis.lmsUpdates;
};

test('learning features: switching on assignments also switches on the assessments they need, and nothing else', async () => {
    await render(async () => loadedSettings());
    assert.deepEqual(await clickLearningFeature('Assignments'), [
        { assessments_enabled: true, assignments_enabled: true },
    ]);
});

test('learning features: switching on course work also switches on the assessments and placements it needs', async () => {
    await render(async () => loadedSettings());
    assert.deepEqual(await clickLearningFeature('Course work for learners'), [
        {
            learner_course_work_enabled: true,
            assessments_enabled: true,
            assessment_placements_enabled: true,
        },
    ]);
});

test('learning features: switching off assessments also switches off the course work and assignments that need them', async () => {
    await render(async () =>
        loadedSettings({
            assessments_enabled: true,
            assessment_placements_enabled: true,
            learner_course_work_enabled: true,
            assignments_enabled: true,
        }),
    );
    assert.deepEqual(await clickLearningFeature('Assessments'), [
        {
            assessments_enabled: false,
            learner_course_work_enabled: false,
            assignments_enabled: false,
        },
    ]);
});

test('learning features wait for the learning migration: all eleven switches are inside a disabled fieldset', async () => {
    await render(async () => loadedSettings({ learning_migration_ready: false }));
    const boxes = Array.from(dom.window.document.querySelectorAll('input[type="checkbox"]')).filter(
        (box) => box.closest('fieldset'),
    );
    assert.equal(boxes.length, 11);
    assert.ok(boxes.every((box) => box.closest('fieldset')?.disabled === true));
});
