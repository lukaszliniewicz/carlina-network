import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// A course text stores a quoted post with its author and without a heading: the reader writes it.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
    url: 'https://members.invalid/network/courses/1',
});
for (const name of ['window', 'document', 'DOMParser', 'Element', 'HTMLElement', 'Node']) {
    Object.defineProperty(globalThis, name, {
        configurable: true,
        writable: true,
        value: name === 'window' ? dom.window : dom.window[name],
    });
}
globalThis.IS_REACT_ACT_ENVIRONMENT = true;
installWpI18nStub();
after(() => dom.window.close());

test('a quote in a course text is shown under the name of the person quoted', async () => {
    const compiled = await build({
        entryPoints: ['src/features/lms/pages/CourseView/texts/CourseTextBody.tsx'],
        absWorkingDir: frontend,
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        { filter: /^@\/shared\/(feedback|components\/Lightbox)$/ },
                        (args) => ({ path: args.path, namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        loader: 'js',
                        contents: 'export const toast = {}; export default () => null;',
                    }));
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
    const root = require('react-dom/client').createRoot(document.getElementById('root'));
    await act(async () => {
        root.render(
            React.createElement(module.exports.default, {
                body:
                    '<blockquote data-activity-id="7" data-author="Sam" class="iarf-rich-quote">' +
                    '<div class="iarf-quote-content"><p>Hello</p></div></blockquote>',
                permalink: '/network/courses/1',
                resolvers: {},
            }),
        );
    });
    assert.equal(document.querySelector('.iarf-quote-header')?.textContent, 'Sam wrote:');
    assert.match(document.querySelector('.iarf-quote-content').textContent, /Hello/);
    await act(async () => root.unmount());
});
