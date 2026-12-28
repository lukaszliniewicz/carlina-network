import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A half-written reply survives a switch of editors: the reply form, the second form and the Focus view all
// keep their text in one draft per place (see src/shared/drafts/). This test mounts two editors on the same
// place, the way the thread's two reply forms and the Focus view take turns, and checks the text carries over.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let ReplyEditor, replyPlace, createRoot, root, dom;

const installDom = () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
};

before(async () => {
    installDom();
    const compiled = await build({
        stdin: {
            contents: `import { useState } from 'react';
import { useDraftKeeper } from './src/shared/drafts/useDraftKeeper.ts';
import { useLoadedReplyDraft } from './src/shared/drafts/useLoadedReplyDraft.ts';
export { replyPlace } from './src/shared/drafts/replyDraft.ts';
const empty = { content: '', notificationSubject: '', notificationAudience: null, attachments: [], youtubeUrl: '', publishKey: null };
export function ReplyEditor({ place }) {
    const [draft, setDraft] = useState(empty);
    useLoadedReplyDraft(place, (loaded) => setDraft(loaded));
    useDraftKeeper('reply', place, draft.content.trim() ? draft : null);
    return <textarea aria-label="Reply" value={draft.content} onChange={(event) => setDraft({ ...draft, content: event.target.value })} />;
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
    });
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ ReplyEditor, replyPlace } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    dom.window.localStorage.clear();
    // Drafts are kept for a signed-in member only.
    dom.window.IARF_Settings = { user_id: 7 };
    root = createRoot(dom.window.document.getElementById('root'));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const mount = async (place) => {
    await act(() => root.render(React.createElement(ReplyEditor, { place })));
    return dom.window.document.querySelector('textarea');
};

const unmount = async () => {
    await act(() => root.render(React.createElement('div')));
};

const type = async (textarea, text) => {
    await act(async () => {
        Object.getOwnPropertyDescriptor(dom.window.HTMLTextAreaElement.prototype, 'value').set.call(
            textarea,
            text,
        );
        textarea.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
};

test('a reply typed under the post is still there after the editor is closed and opened again, straight away', async () => {
    const place = replyPlace(12);
    await type(await mount(place), 'Half a thought');
    await unmount();
    const again = await mount(place);
    assert.equal(again.value, 'Half a thought');
});

test('a reply to a comment keeps its own draft, apart from the reply to the post', async () => {
    await type(await mount(replyPlace(12, 30)), 'About the comment');
    await unmount();
    assert.equal((await mount(replyPlace(12))).value, '', 'the reply to the post starts empty');
    await unmount();
    assert.equal((await mount(replyPlace(12, 30))).value, 'About the comment');
});
