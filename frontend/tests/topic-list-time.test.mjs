import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// The server sends the time a topic was last active twice: as last_active, a UTC wall clock with no
// zone, and as last_active_iso. A browser outside UTC reads the bare value as local time, so the list
// must take its age from the ISO value. The zone is set away from UTC so that the two readings differ.
process.env.TZ = 'Europe/Berlin';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let TopicList;
let renderToStaticMarkup;

const standIns = {
    '@/shared/i18n/wordpress': `export const __ = (text) => text;
        export const _n = (single, plural, count) => (count === 1 ? single : plural);
        export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
    '@/shared/i18n/locale': `export const displayLocale = () => 'en-GB';`,
    '@tanstack/react-query': `export const useInfiniteQuery = () => ({
            data: { pages: [globalThis.topicFixture] },
            isLoading: false,
        });
        export const useMutation = () => ({ mutate() {}, isPending: false });
        export const useQueryClient = () => ({ invalidateQueries() {} });`,
    '@/api': `export const getActivityTopics = async () => [];
        export const deleteTopic = async () => {};
        export const moveTopicToTheme = async () => {};
        export const toggleTopicNotifyAll = async () => {};`,
    '@/shared/components/ui': `import { createElement } from 'react';
        export const Button = () => null;
        export function HeaderRow({ children }) { return createElement('div', null, children); }`,
    '@/shared/components/SafeHtml': `export default function SafeHtml({ html }) { return html; }`,
    '@/shared/feedback': `export const confirmDialog = async () => true;`,
    '@/shared/query/networkQueryPolicy': `export const NETWORK_QUERY_STALE_TIME = { feed: 0 };
        export const NETWORK_QUERY_GC_TIME = { route: 0 };`,
    '../../../shared/components/Icon': `export default function Icon() { return null; }`,
    '../utils/topicDelete': `export const topicDeleteGroupId = () => null;`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as TopicList } from './src/features/activity/components/TopicList.tsx';`,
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
                    const filter = new RegExp(
                        `^(${Object.keys(standIns)
                            .map((name) => name.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&'))
                            .join('|')})$`,
                    );
                    builder.onResolve({ filter }, (args) => ({
                        path: args.path,
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: standIns[name],
                    }));
                },
            },
        ],
    });
    globalThis.window = { IARF_Settings: {} };
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ TopicList } = module.exports);
    ({ renderToStaticMarkup } = require('react-dom/server'));
});

const React = require('react');

const topicAnHourAgo = () => {
    const instant = new Date(Date.now() - 3_600_000);
    return {
        id: 41,
        title: 'Spring programme',
        post_count: 3,
        author_id: 7,
        author_name: 'Ann',
        author_avatar: { thumb: null },
        root_excerpt: '',
        // The GMT wall clock with no zone, as BuddyPress keeps it, and the same instant as ISO.
        last_active: instant.toISOString().slice(0, 19).replace('T', ' '),
        last_active_iso: instant.toISOString(),
    };
};

test('a topic says how long ago it was active, from the ISO time the server sends', () => {
    globalThis.topicFixture = [topicAnHourAgo()];
    const markup = renderToStaticMarkup(
        React.createElement(TopicList, {
            theme: 'general',
            onSelectTopic() {},
            onNewTopic() {},
        }),
    );
    assert.match(markup, /Spring programme/, 'the topic is listed');
    assert.match(markup, /1 hour ago/, 'the age is one hour, as the ISO time says');
    assert.doesNotMatch(markup, /2 hours ago/, 'the bare UTC value is not read as local time');
});
