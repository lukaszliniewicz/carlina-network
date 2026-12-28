import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The edit form of a post, from the real ActivityEditModal. Each field is named by its label, so a screen
// reader says what the field is for.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, Harness, root, createRoot;

const stand = {
    '@/shared/i18n/wordpress': `export const __ = (text) => text;
        export const sprintf = (text, ...values) => text.replace(/%s/g, () => values.shift());`,
    '@/shared/feedback': `export const toast = { success() {}, error() {}, info() {} };`,
    '@/shared/components/ui': `import { createElement as h } from 'react';
        export function HeaderRow({ children }) { return h('div', null, children); }
        export function IconButton({ label, onClick }) { return h('button', { type: 'button', 'aria-label': label, onClick }); }`,
    '@/shared/utils/errors': `export function getApiErrorMessage() { return ''; }`,
    '@/shared/media/latePicture': `export const warnOfLatePicture = () => {};`,
    '@/shared/media/pictureFiles': `export const isPicture = () => false;`,
    '@/shared/utils/activityAttachments': `export const mediaItemToActivityAttachment = () => ({});`,
    '@/shared/utils/activityVideo': `export const videoEmbedUrl = () => '';`,
    '@/shared/unsaved/useUnsavedWork': `export function useUnsavedWork() {}`,
    '@/shared/unsaved/unsavedWork': `export async function confirmLeaving() { return true; }`,
    '@/shared/hooks/useDocumentScrollLock': `export default function useDocumentScrollLock() {}`,
    '@/shared/components/ScopedPortal': `export default function Stub({ children }) { return children ?? null; }`,
    '@/api': `export async function uploadMedia() { return {}; }`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `import { useForm } from 'react-hook-form';
import ActivityEditModal from './src/features/activity/components/ActivityEditModal.tsx';
export function Harness({ canAdmin, item }) {
    const editForm = useForm({ defaultValues: { topic: 'Hello', theme: 'news', tags: 'tea', content: '' } });
    return (
        <ActivityEditModal
            item={item}
            editForm={editForm}
            onEdit={() => {}}
            setIsEditing={() => {}}
            canAdmin={canAdmin}
            isAuthor={true}
            availableThemes={[{ slug: 'news', label: 'News' }]}
            editAttachments={[]}
            setEditAttachments={() => {}}
            removeAttachment={() => {}}
        />
    );
}`,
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
                    builder.onResolve(
                        {
                            filter: /^(@\/|\.\.\/\.\.\/\.\.\/shared\/components\/(Icon|VideoField|RichTextEditor|MediaLibraryModal|ActivityFileAttachmentEditor)$)/,
                        },
                        (args) => ({ path: args.path, namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: stand[name] ?? 'export default function Stub() { return null; }',
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    dom.window.matchMedia = () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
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
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ Harness } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    const item = {
        id: 1,
        type: 'activity_update',
        content: { rendered: '' },
        topic: 'Hello',
        iarf_attachments: [],
        iarf_activity_tags: ['tea'],
        iarf_theme: 'news',
    };
    await act(() => root.render(React.createElement(Harness, { canAdmin: true, item })));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** The labels a field is named by, as the browser gives them to a screen reader. */
const namedBy = (name) => {
    const control = dom.window.document.querySelector(`[name="${name}"]`);
    assert.ok(control, `the edit form has a ${name} field`);
    return [...control.labels].map((label) => label.textContent.trim());
};

test('the topic, theme and tags fields of a post are named by their labels', () => {
    assert.deepEqual(namedBy('topic'), ['Topic']);
    assert.deepEqual(namedBy('theme'), ['Theme']);
    assert.deepEqual(namedBy('tags'), ['Tags (optional)']);
});
