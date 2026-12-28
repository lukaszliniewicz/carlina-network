import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// Opening an activity for editing and saving it without a change must not send the body. The body field is the
// real RichTextEditor inside react-hook-form, wired as ActivityEditModal wires it, and the save goes through the
// real payload builder. Stored shapes that the editor cannot keep as they are must not count as a change.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, EditForm, createRoot, root;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `
import { Controller, useForm } from 'react-hook-form';
import RichTextEditor from './src/shared/components/RichTextEditor.tsx';
import { buildActivityEditPayload } from './src/features/activity/utils/activityEditPayload.ts';

export function EditForm({ stored, onEditorChange, onSaved }) {
    const form = useForm({ defaultValues: { content: stored, videoUrls: [] } });
    const save = (data) =>
        onSaved(
            buildActivityEditPayload({
                data,
                isAuthor: true,
                isComment: false,
                editAttachments: [],
                includePoll: false,
                initialBody: { content: stored, videoUrls: [] },
                initialTopic: '',
            }),
        );
    return (
        <form onSubmit={form.handleSubmit(save)}>
            <Controller
                name="content"
                control={form.control}
                render={({ field }) => (
                    <RichTextEditor
                        value={field.value}
                        onChange={(value) => {
                            onEditorChange(value);
                            field.onChange(value);
                        }}
                    />
                )}
            />
            <button type="submit">Save</button>
        </form>
    );
}
`,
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
        loader: { '.css': 'empty', '.scss': 'empty' },
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    const stand = (filter, name) =>
                        builder.onResolve({ filter }, () => ({
                            path: name,
                            namespace: 'stand-in',
                        }));
                    stand(/^\.\/Icon$/, 'icon');
                    stand(/^\.\/ScopedPortal$/, 'portal');
                    stand(/^\.\/mentionSuggestion$/, 'mention');
                    stand(/^@\/shared\/components\/MediaLibraryModal$/, 'empty');
                    stand(/^@\/shared\/members\/UserSearchModal$/, 'empty');
                    stand(/^@\/shared\/mermaid\/MermaidEditorDialog$/, 'empty');
                    stand(/^@\/shared\/time\/LocalTimeEditorDialog$/, 'empty');
                    stand(/^@\/shared\/feedback$/, 'feedback');
                    stand(/^@\/shared\/i18n\/wordpress$/, 'wordpress');
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            icon: `export default function Icon() { return null; }`,
                            portal: `export default function ScopedPortal({ children }) { return children; }`,
                            mention: `export function createMentionSuggestion() {
                                return { char: '@', items: () => [], render: () => ({}) };
                            }`,
                            empty: `export default function Stub() { return null; }`,
                            feedback: `export const toast = { error: (message) => globalThis.toastErrors.push(message) };
                                export async function promptDialog() { return globalThis.typedAddress ?? null; }`,
                            wordpress: `export const __ = (text) => text;
                                export const _n = (single, plural, count) => (count === 1 ? single : plural);
                                export const _x = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    // ProseMirror measures the selection to scroll to it; jsdom has no layout, so the measurements are empty.
    const emptyRect = { x: 0, y: 0, top: 0, left: 0, bottom: 0, right: 0, width: 0, height: 0 };
    dom.window.Range.prototype.getClientRects = () => [];
    dom.window.Range.prototype.getBoundingClientRect = () => emptyRect;
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        getComputedStyle: dom.window.getComputedStyle.bind(dom.window),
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
    ({ EditForm } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    globalThis.toastErrors = [];
    globalThis.typedAddress = null;
    root = createRoot(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    // The editor schedules its last work on timers; the window and its globals go only after they have run.
    await new Promise((resolve) => setTimeout(resolve, 100));
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const flush = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));

/** Opens the edit form on a stored text, optionally makes a change, saves, and reports what was sent. */
async function openAndSave(stored, change) {
    const editorChanges = [];
    const saved = [];
    await act(() =>
        root.render(
            React.createElement(EditForm, {
                stored,
                onEditorChange: (value) => editorChanges.push(value),
                onSaved: (payload) => saved.push(payload),
            }),
        ),
    );
    await flush();
    if (change) await change(dom.window.document.querySelector('.ProseMirror'));
    await act(() => dom.window.document.querySelector('button[type="submit"]').click());
    await flush();
    return { editorChanges, saved };
}

const cases = [
    ['a list without paragraphs', '<ul><li>First point</li><li>Second point</li></ul>'],
    ['an old post with a line break', '<p>First line<br />Second line</p>'],
    [
        'an iframe',
        '<p>Watch the talk:</p><iframe src="https://video.example.invalid/embed/42" width="560" height="315"></iframe>',
    ],
    [
        'a table',
        '<table><tbody><tr><td>Name</td><td>Role</td></tr><tr><td>Ada</td><td>Chair</td></tr></tbody></table>',
    ],
];

for (const [label, stored] of cases) {
    test(`opening and saving ${label} without a change sends no body`, async () => {
        const { editorChanges, saved } = await openAndSave(stored);

        assert.deepEqual(editorChanges, [], 'the editor reports no change while it opens');
        assert.equal(saved.length, 1, 'the form was saved once');
        assert.equal('content' in saved[0], false, 'the stored text is not sent');
    });
}

test('a text the member changes is sent (the control for the cases above)', async () => {
    const { editorChanges, saved } = await openAndSave('<p>Plain words</p>', async (editable) => {
        const text = editable.querySelector('p').firstChild;
        text.data = 'Plain words, changed';
        await act(() => editable.dispatchEvent(new dom.window.Event('input', { bubbles: true })));
    });

    assert.ok(editorChanges.length > 0, 'the editor reports the change');
    assert.match(saved[0].content, /changed/);
});
