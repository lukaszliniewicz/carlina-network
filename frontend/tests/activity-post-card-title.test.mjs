import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

// The blog-post card of the activity feed, from the real ActivityCardFactory. Its fallback title
// and link come from the post's own rendered title, which must be read without writing that HTML
// into the page: the markup's image handlers would otherwise run.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
const innerHtmlWrites = [];
let dom, root, createRoot, act, React, QueryClient, QueryClientProvider, ActivityCardFactory;

const STAND_INS = {
    wordpress: `export const __ = (text) => text;
        export const sprintf = (text, ...values) => text.replace(/%s/g, () => values.shift());`,
    networkIdentity: `export const networkShortName = () => 'Network';`,
    locale: `export const displayLocale = () => 'en-GB';`,
    api: `const api = { get: () => new Promise(() => {}) };
        export default api;
        export const downloadMeetingIcs = () => Promise.resolve();
        export const getCourse = () => Promise.resolve(null);`,
    feedback: `export const toast = { success() {}, error() {} };`,
    empty: `export default function Empty() { return null; }`,
    coverPosition: `export const coverObjectPosition = () => '';`,
    catalogueImage: `export const resolveCatalogueCardImage = () => '';`,
};

const STAND_IN_MODULES = [
    [/^@\/shared\/i18n\/wordpress$/, 'wordpress'],
    [/^@\/shared\/utils\/networkIdentity$/, 'networkIdentity'],
    [/^@\/shared\/i18n\/locale$/, 'locale'],
    [/^@\/api$/, 'api'],
    [/^@\/shared\/feedback$/, 'feedback'],
    [/^@\/features\/polls\/components\/SchedulingPollCard$/, 'empty'],
    [/^\.\/RecommendationCard$/, 'empty'],
    [/^\.\/TaskBoardActivityCard$/, 'empty'],
    [/^\.\/Icon$/, 'empty'],
    [/^\.\/SafeHtml$/, 'empty'],
    [/^@\/features\/activity\/components\/ActivityAttachments$/, 'empty'],
    [/^@\/shared\/media\/coverPosition$/, 'coverPosition'],
    [/^@\/features\/lms\/utils\/catalogueImage$/, 'catalogueImage'],
];

before(async () => {
    const compiled = await build({
        stdin: {
            contents:
                "export { default as ActivityCardFactory } from './src/shared/components/ActivityCardFactory.tsx';",
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        tsconfig: path.join(frontend, 'tsconfig.json'),
        external: [
            'react',
            'react/jsx-runtime',
            'react-dom',
            'react-dom/client',
            '@tanstack/react-query',
        ],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    for (const [filter, key] of STAND_IN_MODULES) {
                        builder.onResolve({ filter }, () => ({ path: key, namespace: 'stand-in' }));
                    }
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: key }) => ({
                        loader: 'js',
                        contents: STAND_INS[key],
                    }));
                },
            },
        ],
    });

    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    const liveWrite = Object.getOwnPropertyDescriptor(dom.window.Element.prototype, 'innerHTML');
    Object.defineProperty(dom.window.Element.prototype, 'innerHTML', {
        ...liveWrite,
        set(value) {
            innerHtmlWrites.push(String(value));
            liveWrite.set.call(this, value);
        },
    });

    const globals = {
        window: dom.window,
        document: dom.window.document,
        DOMParser: dom.window.DOMParser,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }

    ({ act } = require('react'));
    ({ createRoot } = require('react-dom/client'));
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    React = require('react');
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ ActivityCardFactory } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    innerHtmlWrites.length = 0;
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

test('a blog post card takes its title and link from the post HTML without loading that HTML into the page', async () => {
    const activity = {
        id: 9,
        type: 'new_blog_post',
        component: 'blogs',
        user_id: 3,
        secondary_item_id: 0,
        date: '2026-12-01T10:00:00Z',
        title: {
            rendered:
                '<a href="https://network.invalid/news/spring">Spring news</a><img src="https://tracker.invalid/p.gif" onerror="globalThis.handled = true">',
        },
        content: { rendered: '' },
        comments: [],
    };
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client: queryClient },
                React.createElement(ActivityCardFactory, { activity }),
            ),
        ),
    );

    assert.deepEqual(
        innerHtmlWrites.filter((html) => html.includes('onerror')),
        [],
    );
    assert.match(dom.window.document.body.textContent, /Spring news/);
    assert.ok(
        dom.window.document.querySelector('a[href="https://network.invalid/news/spring"]'),
        'the card links to the post',
    );
});
