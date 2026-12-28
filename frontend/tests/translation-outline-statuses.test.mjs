import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const dom = new JSDOM('<!doctype html><html><body><div id="root"></div></body></html>', {
    url: 'https://network.invalid/network/courses/',
});
const calls = { headings: [], perText: 0 };
let useWorkspaceTexts;
let queryClientModule;

before(async () => {
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        writable: true,
        value: dom.window,
    });
    Object.defineProperty(globalThis, 'document', {
        configurable: true,
        writable: true,
        value: dom.window.document,
    });
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.__outlineCalls = calls;
    const built = await build({
        absWorkingDir: frontend,
        entryPoints: [
            path.join(
                frontend,
                'src/features/lms/pages/CourseWizard/components/translationWorkspace/useWorkspaceTexts.ts',
            ),
        ],
        bundle: true,
        write: false,
        format: 'cjs',
        platform: 'node',
        external: ['react', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        alias: { '@': path.join(frontend, 'src') },
        plugins: [
            {
                name: 'outline-api-stubs',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api\/lms\/structure$/ }, () => ({
                        path: 'structure',
                        namespace: 'stub',
                    }));
                    builder.onResolve({ filter: /^@\/api\/lms\/pages$/ }, () => ({
                        path: 'pages',
                        namespace: 'stub',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
                        loader: 'js',
                        contents:
                            args.path === 'structure'
                                ? `export const getSectionHeadingTranslations = async (courseId, language, pageIds) => {
                                       globalThis.__outlineCalls.headings.push({ courseId, language, pageIds });
                                       return {
                                           course_id: courseId,
                                           content_revision: 3,
                                           language,
                                           sections: [{ id: 1, status: 'ready' }, { id: 2, status: null }],
                                           texts: [
                                               { page_id: 11, status: 'ready', stale: false },
                                               { page_id: 12, status: 'draft', stale: true },
                                           ],
                                       };
                                   };`
                                : `export const listPageTranslations = async () => {
                                       globalThis.__outlineCalls.perText += 1;
                                       return { translations: [] };
                                   };`,
                    }));
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', built.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    useWorkspaceTexts = module.exports.useWorkspaceTexts;
    queryClientModule = require('@tanstack/react-query');
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.__outlineCalls;
});

const course = (extra = {}) => ({
    id: 5,
    feature_flags: { course_structure: true },
    structure: {
        pages: [
            { id: 11, title: 'Reading', syllabus_id: 1 },
            { id: 12, title: 'Practice', syllabus_id: 1 },
            { id: 13, title: 'Recap', syllabus_id: 2 },
        ],
    },
    ...extra,
});

/** Renders the hook and returns its latest value, once the outline read has settled. */
async function mount(courseValue, language) {
    const client = new queryClientModule.QueryClient({
        defaultOptions: { queries: { retry: false } },
    });
    const host = dom.window.document.createElement('div');
    dom.window.document.body.append(host);
    const root = createRoot(host);
    const latest = { value: null };
    function Probe() {
        latest.value = useWorkspaceTexts(courseValue, language, null);
        return null;
    }
    await act(async () =>
        root.render(
            React.createElement(
                queryClientModule.QueryClientProvider,
                { client },
                React.createElement(Probe),
            ),
        ),
    );
    for (
        let attempt = 0;
        attempt < 20 && !latest.value.textRows.some((row) => row.status !== 'unknown');
        attempt += 1
    ) {
        await act(async () => new Promise((resolve) => setTimeout(resolve, 5)));
    }
    return {
        latest,
        close: async () => {
            await act(async () => root.unmount());
            host.remove();
            client.clear();
        },
    };
}

test("the outline reads every text's status in one request", async () => {
    calls.headings.length = 0;
    calls.perText = 0;
    const view = await mount(course(), 'de');
    try {
        assert.equal(calls.perText, 0, 'no text is read on its own');
        assert.equal(calls.headings.length, 1, 'the outline asks once');
        assert.deepEqual(calls.headings[0], { courseId: 5, language: 'de', pageIds: [11, 12, 13] });
    } finally {
        await view.close();
    }
});

test('each text carries its own status, staleness, or missing when it has no translation', async () => {
    const view = await mount(course(), 'de');
    try {
        assert.deepEqual(
            view.latest.value.textRows.map(({ id, status, stale }) => ({ id, status, stale })),
            [
                { id: 11, status: 'ready', stale: false },
                { id: 12, status: 'draft', stale: true },
                { id: 13, status: 'missing', stale: false },
            ],
        );
        assert.equal(view.latest.value.headingsSummary.total, 2);
        assert.equal(view.latest.value.headingsSummary.ready, 1);
    } finally {
        await view.close();
    }
});

test('a course without the course structure asks for nothing', async () => {
    calls.headings.length = 0;
    const view = await mount(course({ feature_flags: {} }), 'de');
    try {
        assert.equal(calls.headings.length, 0);
        assert.deepEqual(view.latest.value.textRows, []);
    } finally {
        await view.close();
    }
});
