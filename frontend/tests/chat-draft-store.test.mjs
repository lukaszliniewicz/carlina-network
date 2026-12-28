import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

// What a member has written and not sent is kept on this device. The real store module runs over
// jsdom's localStorage. Each load of the bundle is a new page, so its module state starts empty.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const PREFIX = 'iarf-draft:1:';
let dom, compiled;

const loadPage = () => {
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled)(require, module, module.exports);
    return module.exports;
};
const keysKept = () =>
    Array.from({ length: window.localStorage.length }, (_, index) =>
        window.localStorage.key(index),
    ).filter((key) => key?.startsWith(PREFIX));

before(async () => {
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    const bundle = await build({
        stdin: {
            contents: "export * from './features/messaging/chatDraftStore.ts';",
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'chat-draft-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        alias: { '@': path.join(frontend, 'src') },
    });
    compiled = bundle.outputFiles[0].text;
});

after(() => {
    dom?.window.close();
});

beforeEach(() => {
    window.localStorage.clear();
    window.IARF_Settings = { user_id: 8 };
});

test('a half-written message is still there after the page is reloaded', () => {
    const first = loadPage().chatDraftStoreForMember();
    first.patch('thread:12', { message: 'Half written' });

    const reloaded = loadPage().chatDraftStoreForMember();
    assert.equal(reloaded.get('thread:12').message, 'Half written');
});

test('the quick window and the Messages page share one store for the member', () => {
    const page = loadPage();
    const quickWindow = page.chatDraftStoreForMember();
    const messagesPage = page.chatDraftStoreForMember();
    assert.equal(quickWindow, messagesPage);

    quickWindow.patch('draft:3,5', { message: 'Typed in the window' });
    assert.equal(messagesPage.get('draft:3,5').message, 'Typed in the window');
});

test('a draft is kept with its reply context and its retry identity', () => {
    const reply = { id: 77, name: 'Anna', content: '<p>Earlier</p>' };
    const retry = { signature: 'sig-1', key: 'message-key-0001' };
    loadPage()
        .chatDraftStoreForMember()
        .patch('thread:12', { message: 'Reply', replyingTo: reply, retry });

    const draft = loadPage().chatDraftStoreForMember().get('thread:12');
    assert.deepEqual(draft.replyingTo, reply);
    assert.deepEqual(draft.retry, retry);
});

test('an edit of a sent message is not kept on the device', () => {
    loadPage()
        .chatDraftStoreForMember()
        .patch('thread:12', { message: 'Changed wording', editingMessageId: 55 });

    const draft = loadPage().chatDraftStoreForMember().get('thread:12');
    assert.equal(draft.message, '');
    assert.equal(draft.editingMessageId, null);
    assert.deepEqual(keysKept(), []);
});

test('an emptied draft leaves nothing on the device', () => {
    const store = loadPage().chatDraftStoreForMember();
    store.patch('thread:12', { message: 'Soon gone' });
    assert.equal(keysKept().length, 1);

    store.patch('thread:12', { message: '' });
    assert.deepEqual(keysKept(), []);
});

test('another member on the same device does not see the draft', () => {
    loadPage().chatDraftStoreForMember().patch('thread:12', { message: 'Private to member 8' });

    window.IARF_Settings = { user_id: 9 };
    const other = loadPage().chatDraftStoreForMember();
    assert.equal(other.get('thread:12').message, '');
});

test('a draft moves with its conversation when the new thread is created', () => {
    const store = loadPage().chatDraftStoreForMember();
    store.patch('draft:3,5', { message: 'First line' });
    store.adoptThread('draft:3,5', 'thread:91');

    const reloaded = loadPage().chatDraftStoreForMember();
    assert.equal(reloaded.get('draft:3,5').message, '');
    assert.equal(reloaded.get('thread:91').message, 'First line');
});

const unsentEntry = (id, fields = {}) => ({
    id,
    message: `Text ${id}`,
    attachment: null,
    replyingTo: null,
    editingMessageId: null,
    retry: { signature: `signature-${id}`, key: `key-${id}-000000000000` },
    ...fields,
});

test('a send the server did not confirm stays on the device until it is sent again', () => {
    loadPage().chatDraftStoreForMember().addUnsent('thread:12', unsentEntry('first'));

    const [entry] = loadPage().chatDraftStoreForMember().get('thread:12').unsent;
    assert.equal(entry.id, 'first');
    assert.equal(entry.message, 'Text first');
    assert.deepEqual(entry.retry, { signature: 'signature-first', key: 'key-first-000000000000' });
});

test('two unsent sends keep the order they were made in', () => {
    const store = loadPage().chatDraftStoreForMember();
    store.addUnsent('thread:12', unsentEntry('earlier'));
    store.addUnsent('thread:12', unsentEntry('later'));

    const reloaded = loadPage().chatDraftStoreForMember();
    assert.deepEqual(
        reloaded.get('thread:12').unsent.map((entry) => entry.id),
        ['earlier', 'later'],
    );
});

test('an unsent edit of a sent message is not kept on the device', () => {
    loadPage()
        .chatDraftStoreForMember()
        .addUnsent('thread:12', unsentEntry('edit', { editingMessageId: 55 }));

    assert.deepEqual(loadPage().chatDraftStoreForMember().get('thread:12').unsent, []);
    assert.deepEqual(keysKept(), []);
});

test('an unsent send goes back into an empty box, and not over a conflicting one', () => {
    const store = loadPage().chatDraftStoreForMember();
    const attachment = {
        url: 'https://network.invalid/a.pdf',
        type: 'application/pdf',
        name: 'a.pdf',
    };
    store.addUnsent('thread:12', unsentEntry('plain'));
    store.addUnsent('thread:12', unsentEntry('file', { attachment }));
    store.addUnsent('thread:12', unsentEntry('edit', { editingMessageId: 55 }));
    assert.equal(store.canPutBack('thread:12', 'plain'), true);
    assert.equal(store.canPutBack('thread:12', 'edit'), true);

    store.patch('thread:12', { message: 'Typed meanwhile' });
    assert.equal(store.canPutBack('thread:12', 'plain'), true);
    assert.equal(store.canPutBack('thread:12', 'edit'), false);

    store.patch('thread:12', { attachment });
    assert.equal(store.canPutBack('thread:12', 'file'), false);
});

test('an unsent send moves with its conversation when the conversation is created', () => {
    const store = loadPage().chatDraftStoreForMember();
    store.patch('draft:3,5', { message: 'First line' });
    store.addUnsent('draft:3,5', unsentEntry('failed'));
    store.adoptThread('draft:3,5', 'thread:91');

    const reloaded = loadPage().chatDraftStoreForMember();
    assert.deepEqual(reloaded.get('draft:3,5').unsent, []);
    assert.deepEqual(
        reloaded.get('thread:91').unsent.map((entry) => entry.id),
        ['failed'],
    );
});
