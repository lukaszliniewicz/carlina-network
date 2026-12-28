import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The forum themes of a group, from the real GroupManageThemes. Each theme row's fields are named by
// their labels, so a screen reader announces what a field is for.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, GroupManageThemes, root, createRoot, client, QueryClient, QueryClientProvider;
// What the stand-ins saw, and what they answer, reset before each case.
const saves = () => globalThis.themeSaves;
const toasts = () => globalThis.themeToasts;

const group = {
    id: 7,
    slug: 'board',
    name: 'Board',
    iarf_settings: {
        forum_themes: [
            { slug: 'news', label: 'News', description: 'Announcements', color: '#123456' },
        ],
    },
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GroupManageThemes } from './src/features/groups/components/GroupManageThemes.tsx';`,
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
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve(
                        { filter: /(^@\/shared\/i18n|\.\.\/i18n)\/wordpress(\.ts)?$/ },
                        () => ({ path: 'wordpress', namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            api: `export async function moveGroupForumTheme(id, slug) {
                                    globalThis.themeMoves.push(slug);
                                    return { updated: 0 };
                                }
                                export async function updateGroupSettings(id, payload) {
                                    globalThis.themeSaves.push({ id, payload });
                                    return globalThis.themeSaveAnswer;
                                }`,
                            feedback: `export const toast = {
                                    success(message) { globalThis.themeToasts.push(['success', message]); },
                                    error(message) { globalThis.themeToasts.push(['error', message]); },
                                };
                                export async function confirmDialog() { return globalThis.themeConfirm; }`,
                            wordpress: `export const __ = (text) => text;
                                export const _n = (single, plural, count) => (count === 1 ? single : plural);
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/groups/board/manage/themes',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        HTMLInputElement: dom.window.HTMLInputElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ GroupManageThemes } = module.exports);
});

beforeEach(async () => {
    globalThis.themeSaves = [];
    globalThis.themeMoves = [];
    globalThis.themeToasts = [];
    globalThis.themeSaveAnswer = { success: true, forum_posts_moved: 0, forum_themes: [] };
    globalThis.themeConfirm = true;
    await act(() => root?.unmount());
    client?.clear();
    client = new QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0 } },
    });
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(GroupManageThemes, { group }),
            ),
        ),
    );
});

after(() => {
    client?.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** The labels a field is named by, as the browser gives them to a screen reader. */
const namedBy = (name) => {
    const control = dom.window.document.querySelector(`[name="${name}"]`);
    assert.ok(control, `the themes form has a ${name} field`);
    return [...control.labels].map((label) => label.textContent.trim());
};

test('a theme row names its name and description fields by their labels, and its slug is not a field', () => {
    // The server makes the slug when the theme is first saved, so the form holds it without showing it.
    assert.deepEqual(namedBy('themes.0.label'), ['Theme Name']);
    assert.equal(dom.window.document.querySelector('[name="themes.0.slug"]').type, 'hidden');
    assert.deepEqual(namedBy('themes.0.description'), ['Description']);
});

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));
const text = () => dom.window.document.body.textContent;
const button = (label) => {
    const found = [...dom.window.document.querySelectorAll('button')].find(
        (item) => item.textContent.trim() === label || item.title === label,
    );
    assert.ok(found, `a button labelled "${label}"`);
    return found;
};
const clickButton = (label) => act(() => button(label).click());
const typeInto = (selector, value) => {
    const control = dom.window.document.querySelector(selector);
    return act(() => {
        Object.getOwnPropertyDescriptor(dom.window.HTMLInputElement.prototype, 'value').set.call(
            control,
            value,
        );
        control.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
};
const saveThemes = () =>
    act(() =>
        dom.window.document
            .querySelector('form')
            .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true })),
    );

test('a theme taken off waits for the save, and can be restored until then', async () => {
    await clickButton('Delete Theme');
    await settle();
    assert.match(text(), /Removed when you save/);
    assert.equal(saves().length, 0, 'nothing is saved before the list is');
    assert.deepEqual(globalThis.themeMoves, [], 'no posts move before the list is saved');
    await clickButton('Restore');
    await settle();
    assert.equal(text().includes('Removed when you save'), false);
    assert.equal(dom.window.document.querySelector('[name="themes.0.label"]').value, 'News');
});

test('saving sends the themes that stay, and says how many posts the save moved to General', async () => {
    globalThis.themeSaveAnswer = {
        success: true,
        forum_posts_moved: 2,
        forum_themes: [{ slug: 'prayer', label: 'Prayer', color: '#246FBD', description: '' }],
    };
    await clickButton('Delete Theme');
    await settle();
    await clickButton('Add New Theme');
    await settle();
    await typeInto('[name="themes.0.label"]', 'Prayer');
    await saveThemes();
    await settle();
    assert.equal(saves().length, 1);
    assert.deepEqual(
        saves()[0].payload.forum_themes.map((theme) => theme.label),
        ['Prayer'],
        'the removed theme is not sent',
    );
    assert.equal(
        saves()[0].payload.forum_themes[0].slug,
        '',
        'a new theme has no slug: the server makes it',
    );
    assert.deepEqual(toasts(), [['success', 'Discussion themes saved. 2 posts moved to General.']]);
    assert.equal(
        text().includes('Removed when you save'),
        false,
        'the removed theme is gone once saved',
    );
});

test('a new theme with no name is named as required, and nothing is saved', async () => {
    await clickButton('Add New Theme');
    await settle();
    await saveThemes();
    await settle();
    assert.equal(saves().length, 0);
    assert.match(text(), /Give the theme a name\./);
});
