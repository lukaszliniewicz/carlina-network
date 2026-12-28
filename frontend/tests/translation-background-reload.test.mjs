import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

/*
 * A background reload behind the translation fields must not take them away. The editors are
 * replaced only while there is no data for the language yet (the first load).
 */
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://network.invalid/network/courses/',
});
const state = { reads: 0, release: null };
let mod;
let rq;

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
    globalThis.__localizationReads = state;
    const built = await build({
        absWorkingDir: frontend,
        entryPoints: [
            path.join(
                frontend,
                'src/features/lms/pages/CourseWizard/components/translationWorkspace/useWorkspaceLocalizations.ts',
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
                name: 'localization-api-stub',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stub',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
                        loader: 'js',
                        contents: `export const getCourseLocalizations = () => {
                            const reads = globalThis.__localizationReads;
                            reads.reads += 1;
                            const body = { content_revision: 3, localizations: [{ entity_type: 'page', entity_id: 11, title: 'Leser', status: 'draft', is_stale: false, revision: 1 }], source_entities: [] };
                            if (reads.reads === 1) return Promise.resolve(body);
                            return new Promise((resolve) => { reads.release = () => resolve(body); });
                        };
                        export const getCourseTranslationWorkspace = async () => ({ units: [], content_revision: 0, total_pages: 1 });`,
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
    mod = module.exports;
    rq = require('@tanstack/react-query');
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.__localizationReads;
});

test('a background reload keeps the translation fields on screen', async () => {
    const client = new rq.QueryClient({ defaultOptions: { queries: { retry: false } } });
    const host = dom.window.document.createElement('div');
    dom.window.document.body.append(host);
    const root = createRoot(host);
    const latest = { value: null };
    function Probe() {
        latest.value = mod.useWorkspaceLocalizations(5, 'de', true);
        return null;
    }
    const settle = () => act(async () => new Promise((resolve) => setTimeout(resolve, 10)));
    try {
        await act(async () =>
            root.render(
                React.createElement(rq.QueryClientProvider, { client }, React.createElement(Probe)),
            ),
        );
        await settle();
        assert.equal(latest.value.localizations.length, 1, 'the first load brings the rows');
        assert.equal(latest.value.isLoading, false);

        await act(async () => {
            void client.invalidateQueries({ queryKey: ['lms-course-localizations', 5, 'de'] });
        });
        await settle();
        assert.equal(state.reads, 2, 'the background reload is under way');
        assert.equal(latest.value.isFetching, true, 'the reload is in flight');
        assert.equal(latest.value.isLoading, false, 'the editors are not taken away');
        assert.equal(
            latest.value.localizations.length,
            1,
            'the rows stay in place during the reload',
        );

        await act(async () => state.release());
        await settle();
        assert.equal(latest.value.isFetching, false);
    } finally {
        await act(async () => root.unmount());
        host.remove();
        client.clear();
    }
});
