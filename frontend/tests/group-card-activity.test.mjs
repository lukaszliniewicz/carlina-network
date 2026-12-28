import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// A group card says how long ago the group was last active, from the GMT time the server sends, and says
// nothing when the server sends no activity. The card is rendered from the real component.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let GroupCard;
let renderToStaticMarkup;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GroupCard } from './src/features/groups/components/GroupCard.tsx';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', 'react-dom/server'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        { filter: /^@\/shared\/components\/(Icon|SafeHtml)$/ },
                        (args) => ({
                            path: args.path,
                            namespace: 'stand-in',
                        }),
                    );
                    builder.onResolve(
                        { filter: /^@\/shared\/i18n\/(wordpress|locale|interpolate)$/ },
                        (args) => ({
                            path: args.path,
                            namespace: 'stand-in',
                        }),
                    );
                    builder.onResolve({ filter: /^\.\.\/membership\/JoinGroupButton$/ }, () => ({
                        path: 'join-button',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^react-router$/ }, () => ({
                        path: 'router',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            '@/shared/components/Icon':
                                'export default function Icon() { return null; }',
                            '@/shared/components/SafeHtml':
                                'export default function SafeHtml({ html }) { return html; }',
                            '@/shared/i18n/wordpress': `export const __ = (text) => text;
                                export const _n = (single, plural, count) => (count === 1 ? single : plural);
                                export const _x = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
                            '@/shared/i18n/locale': `export const displayLocale = () => 'en-GB';`,
                            '@/shared/i18n/interpolate': `export const interpolate = (text) => text;`,
                            'join-button':
                                'export default function JoinGroupButton() { return null; }',
                            router: `import { createElement } from 'react';
                                export function Link({ to, children, ...rest }) { return createElement('a', { href: to, ...rest }, children); }`,
                        }[name],
                    }));
                },
            },
        ],
    });
    // The card reads the settings the page sets up, and renders server-side without a DOM.
    globalThis.window = { IARF_Settings: {} };
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ GroupCard } = module.exports);
    ({ renderToStaticMarkup } = require('react-dom/server'));
});

const React = require('react');

/** The GMT wall-clock time BuddyPress sends: no zone, and a T between date and time. */
const gmtAgo = (days) => new Date(Date.now() - days * 86_400_000).toISOString().slice(0, 19);

const group = (fields) => ({
    id: 7,
    name: 'Women and Leadership',
    slug: 'women-and-leadership',
    status: 'public',
    total_member_count: 12,
    ...fields,
});

test('a card shows how long ago the group was last active, from the time the server sends', () => {
    for (const viewMode of ['grid', 'list']) {
        const markup = renderToStaticMarkup(
            React.createElement(GroupCard, {
                group: group({ last_activity_gmt: gmtAgo(3) }),
                viewMode,
            }),
        );
        assert.match(markup, /Active 3 days ago/, `${viewMode} card names the activity`);
        assert.equal(markup.includes('recently'), false, `${viewMode} card does not say recently`);
    }
});

test('a card with no activity from the server says nothing about activity', () => {
    for (const viewMode of ['grid', 'list']) {
        const markup = renderToStaticMarkup(
            React.createElement(GroupCard, { group: group({}), viewMode }),
        );
        assert.equal(markup.includes('Active'), false, `${viewMode} card has no activity text`);
        assert.equal(markup.includes('•'), false, `${viewMode} card has no separator for it`);
    }
});

test('a card reads the server time as UTC, so five minutes ago reads as five minutes ago', () => {
    const justNow = new Date(Date.now() - 5 * 60_000).toISOString().slice(0, 19);
    const markup = renderToStaticMarkup(
        React.createElement(GroupCard, {
            group: group({ last_activity_gmt: justNow }),
            viewMode: 'grid',
        }),
    );
    assert.match(markup, /Active [0-9]+ minutes ago/);
});
