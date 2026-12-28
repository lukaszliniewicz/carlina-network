import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The composer as a member sees it: the reply banner, and a paste into the box. The component is the
// real module; the icon, the time dialog and the upload hook are stand-ins that record what they get.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, root, createRoot, ChatComposer;

const standIns = {
    icon: 'export default function Icon() { return null; }',
    dialog: 'export default function LocalTimeEditorDialog() { return null; }',
    upload: `export function useChatAttachmentUpload() {
        return {
            isUploading: false,
            processUpload: (file) => { globalThis.composerUploads.push(file); },
        };
    }`,
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as ChatComposer } from './src/features/messaging/components/ChatComposer.tsx';`,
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
                    builder.onResolve(
                        { filter: /^@\/shared\/time\/LocalTimeEditorDialog$/ },
                        () => ({ path: 'dialog', namespace: 'stand-in' }),
                    );
                    builder.onResolve({ filter: /useChatAttachmentUpload$/ }, () => ({
                        path: 'upload',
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
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/messages',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        DOMParser: dom.window.DOMParser,
        IS_REACT_ACT_ENVIRONMENT: true,
        composerUploads: [],
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    installWpI18nStub();
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ ChatComposer } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    globalThis.composerUploads.length = 0;
    root = createRoot(dom.window.document.getElementById('root'));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const draftWith = (overrides) => ({
    message: '',
    attachment: null,
    replyingTo: null,
    editingMessageId: null,
    retry: null,
    ...overrides,
});
const storeFor = (draft) => ({
    subscribe: () => () => {},
    get: () => draft,
    getBusyScope: () => null,
    patch: () => {},
});
const showComposer = (draft) =>
    act(() =>
        root.render(
            React.createElement(ChatComposer, {
                scope: 'thread:7',
                store: storeFor(draft),
                onSubmit: () => {},
            }),
        ),
    );
const pageText = () => dom.window.document.getElementById('root').textContent;

test('the reply banner shows the quoted text as text, with apostrophes, ampersands and emoji', async () => {
    await showComposer(
        draftWith({
            replyingTo: {
                name: 'Eve',
                content:
                    '<p>It&#8217;s ready <img class="wp-smiley" alt="🎉" src="smile.png"> &amp; more</p>',
            },
        }),
    );
    assert.ok(pageText().includes('"It’s ready 🎉 & more"'), pageText());
});

// A paste as the browser reports it: the text, and any files, on the clipboard.
const clipboardOf = ({ text = '', files = [] }) => ({
    items: [
        ...(text ? [{ kind: 'string', type: 'text/plain', getAsFile: () => null }] : []),
        ...files.map((file) => ({ kind: 'file', type: file.type, getAsFile: () => file })),
    ],
    files,
    getData: (type) => (type === 'text/plain' ? text : ''),
    types: [...(text ? ['text/plain'] : []), ...files.map(() => 'Files')],
});
const pasteInto = async (clipboard) => {
    const event = new dom.window.Event('paste', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'clipboardData', { value: clipboard });
    await act(async () => {
        dom.window.document.querySelector('textarea').dispatchEvent(event);
    });
    return event;
};
const picture = () => new dom.window.File(['png'], 'table.png', { type: 'image/png' });

test('a paste with text beside a picture of it pastes the text, and uploads nothing', async () => {
    await showComposer(draftWith({}));
    const event = await pasteInto(
        clipboardOf({ text: 'A paragraph copied from a document', files: [picture()] }),
    );
    assert.equal(event.defaultPrevented, false, 'the browser pastes the text');
    assert.deepEqual(globalThis.composerUploads, []);
});

test('a clipboard with nothing but a picture uploads it', async () => {
    await showComposer(draftWith({}));
    const file = picture();
    const event = await pasteInto(clipboardOf({ files: [file] }));
    assert.equal(event.defaultPrevented, true);
    assert.deepEqual(globalThis.composerUploads, [file]);
});

test('a file copied in a file manager, which adds its name as text, is uploaded', async () => {
    const file = picture();
    for (const text of ['table.png', 'file:///home/anna/table.png', 'C:\\Pictures\\table.png']) {
        await showComposer(draftWith({}));
        globalThis.composerUploads.length = 0;
        const event = await pasteInto(clipboardOf({ text, files: [file] }));
        assert.equal(event.defaultPrevented, true, text);
        assert.deepEqual(globalThis.composerUploads, [file], text);
    }
});

test('a paste of text alone is left to the browser', async () => {
    await showComposer(draftWith({}));
    const event = await pasteInto(clipboardOf({ text: 'Plain words' }));
    assert.equal(event.defaultPrevented, false);
    assert.deepEqual(globalThis.composerUploads, []);
});
