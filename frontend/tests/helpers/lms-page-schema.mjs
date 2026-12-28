/**
 * Loads the LMS page schema, the shared editor's extension list and the page HTML
 * sanitiser into Node, on a jsdom window, for the page vocabulary test and the
 * fixture generator. Both must see exactly the same build.
 */
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { wpI18nStubScript } from './wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
export const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
export const repoRoot = path.resolve(frontendRoot, '..');
export const fixturePath = path.join(repoRoot, 'tests/fixtures/lms-page/fixture.html');
export const vocabularyPath = path.join(
    repoRoot,
    'wp-content/plugins/iarf-network/config/lms-page-vocabulary.json',
);

const GLOBALS = ['window', 'document', 'DOMParser', 'Node', 'HTMLElement', 'Element'];

/**
 * Installs a jsdom window as the global DOM and returns the bundled modules:
 * `pageSchema` (features/lms/pages/pageSchema), `sharedExtensions`
 * (shared/editor/richTextExtensions), `sanitizePageHtml`, `isPageEmbedUrl`, `pageVocabulary` and
 * `Editor` (from @tiptap/core, the same copy the schema uses). Call `close()`
 * when done. `serverSettings` is the app settings object the server would send (`IARF_Settings`);
 * the modules read it when they load, so it must be given here.
 */
export async function loadPageSchema({ serverSettings } = {}) {
    const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://network.invalid/',
    });
    if (serverSettings) dom.window.IARF_Settings = serverSettings;
    new Function('window', wpI18nStubScript)(dom.window);
    const previous = Object.fromEntries(GLOBALS.map((name) => [name, globalThis[name]]));
    for (const name of GLOBALS) globalThis[name] = dom.window[name];

    const compiled = await build({
        stdin: {
            contents: [
                "export * as pageSchema from './features/lms/pages/pageSchema';",
                "export * as sharedExtensions from './shared/editor/richTextExtensions';",
                "export { sanitizePageHtml, isPageEmbedUrl } from './shared/security/sanitizePageHtml';",
                "export { pageVocabulary } from './shared/security/pageVocabulary';",
                "export { Editor } from '@tiptap/core';",
            ].join('\n'),
            resolveDir: path.join(frontendRoot, 'src'),
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        tsconfig: path.join(frontendRoot, 'tsconfig.json'),
        logLevel: 'silent',
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );

    return {
        ...module.exports,
        dom,
        close() {
            dom.window.close();
            for (const name of GLOBALS) {
                if (previous[name] === undefined) delete globalThis[name];
                else globalThis[name] = previous[name];
            }
        },
    };
}
