import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

// The search results of the member picker as the page renders them. A screen reader hears a
// result as pressed or not, so the state has to be in the markup, not only in its colour.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

const compiled = await build({
    stdin: {
        contents: `export { default as MemberResults } from './src/shared/members/MemberResults.tsx';`,
        resolveDir: frontend,
        loader: 'tsx',
    },
    bundle: true,
    write: false,
    platform: 'node',
    format: 'cjs',
    jsx: 'automatic',
    external: ['react', 'react/jsx-runtime', 'react-dom'],
    logLevel: 'silent',
    plugins: [
        {
            name: 'stand-ins',
            setup(builder) {
                builder.onResolve({ filter: /^@\/shared\/components\/Icon$/ }, () => ({
                    path: 'icon',
                    namespace: 'stand-in',
                }));
                builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                    loader: 'js',
                    contents: `export default function Icon() { return null; }`,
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
const { MemberResults } = module.exports;

const members = [
    { id: 11, name: 'Ada Lovelace', mention_name: 'ada', avatar_urls: {} },
    { id: 12, name: 'Ben Okafor', mention_name: 'ben', avatar_urls: {} },
];

test('each search result says whether it is picked', () => {
    const html = renderToStaticMarkup(
        React.createElement(MemberResults, {
            members,
            selected: [{ ...members[1], id: '12' }],
            onToggle() {},
        }),
    );
    const buttons = [...new JSDOM(html).window.document.querySelectorAll('button')];
    assert.deepEqual(
        buttons.map((button) => [button.textContent.trim(), button.getAttribute('aria-pressed')]),
        [
            ['Ada Lovelace@ada', 'false'],
            ['Ben Okafor@ben', 'true'],
        ],
    );
});
