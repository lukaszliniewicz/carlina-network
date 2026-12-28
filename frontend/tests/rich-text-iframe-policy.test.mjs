import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { loadPageSchema } from './helpers/lms-page-schema.mjs';

// Frames that arrive in the rich-text editor by paste or import: only a trusted https embed
// survives, and the editor shows it sandboxed. The markup that is saved does not change.

const SANDBOX =
    'allow-downloads allow-forms allow-popups allow-presentation allow-same-origin allow-scripts';
const TRUSTED = 'https://www.youtube.com/embed/M7lc1UVf-VE';

let loaded;
let editorElement;

before(async () => {
    loaded = await loadPageSchema();
    globalThis.MutationObserver = loaded.dom.window.MutationObserver;
    globalThis.getComputedStyle = loaded.dom.window.getComputedStyle;
    globalThis.requestAnimationFrame = (callback) => setTimeout(callback, 0);
    globalThis.cancelAnimationFrame = (id) => clearTimeout(id);
    editorElement = document.createElement('div');
    document.body.append(editorElement);
});

after(() => {
    editorElement?.remove();
    loaded?.close();
});

const createEditor = (content, element = null) =>
    new loaded.Editor({
        element,
        extensions: loaded.sharedExtensions.createRichTextExtensions({
            mentionSuggestion: { items: () => [] },
        }),
        content,
    });

test('pasted or imported content keeps only the frames of trusted https embeds', () => {
    const editor = createEditor(
        [
            '<iframe src="javascript:alert(document.cookie)"></iframe>',
            '<iframe src="https://evil.invalid/embed"></iframe>',
            '<iframe src="https://youtube.com.evil.invalid/embed/a"></iframe>',
            '<iframe src="http://www.youtube.com/embed/a"></iframe>',
            `<iframe src="${TRUSTED}"></iframe>`,
        ].join(''),
    );
    try {
        const sources = [];
        editor.state.doc.descendants((node) => {
            if (node.type.name === 'iframe') sources.push(node.attrs.src);
        });

        assert.deepEqual(sources, [TRUSTED]);
    } finally {
        editor.destroy();
    }
});

test('the editor shows a kept frame sandboxed and saves its markup unchanged', () => {
    const editor = createEditor(
        `<iframe src="${TRUSTED}" class="w-full h-full rounded-lg"></iframe>`,
        editorElement,
    );
    try {
        const frame = editorElement.querySelector('iframe');

        assert.equal(frame?.getAttribute('src'), TRUSTED);
        assert.equal(frame?.getAttribute('sandbox'), SANDBOX);
        assert.equal(editor.getHTML().includes('sandbox'), false);
    } finally {
        editor.destroy();
        editorElement.replaceChildren();
    }
});
