import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

// Texts that have not been sent yet stay on the device: per member, for two weeks, until they are
// sent, discarded, or the member signs out. The real store and hook over jsdom's localStorage.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const DAY = 24 * 60 * 60 * 1000;
let dom, app;

before(async () => {
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    window.IARF_Settings = { user_id: 8 };
    const compiled = await build({
        stdin: {
            contents: `
                export * from './shared/drafts/draftStore.ts';
                export { useDraftKeeper } from './shared/drafts/useDraftKeeper.ts';
                export { clearOnSignOut, syncBrowserUserBoundary } from './shared/utils/browserPrivacy.ts';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'drafts-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react'],
        alias: { '@': path.join(frontend, 'src') },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
});

beforeEach(() => {
    window.localStorage.clear();
    window.IARF_Settings.user_id = 8;
});
after(() => dom.window.close());

const text = (value) => (typeof value === 'string' ? value : null);
const drafts = () =>
    Object.keys(window.localStorage).filter((key) => key.startsWith('iarf-draft:'));

test('a draft comes back to its member, in its own place only', () => {
    assert.equal(app.keepDraft('message', 'thread:12', "Zażółć 'gęślą' \\ jaźń 🙂\n"), true);
    assert.equal(app.readDraft('message', 'thread:12', text).value, "Zażółć 'gęślą' \\ jaźń 🙂\n");
    assert.equal(app.readDraft('message', 'thread:13', text), null);
    window.IARF_Settings.user_id = 9;
    assert.equal(app.readDraft('message', 'thread:12', text), null);
    app.dropDraft('message', 'thread:12');
    window.IARF_Settings.user_id = 8;
    assert.ok(
        app.readDraft('message', 'thread:12', text),
        "another member's discard leaves it alone",
    );
});

test('what cannot be read, or is two weeks old, is no draft and goes', (t) => {
    app.keepDraft('post', 'feed', { shape: 'of an older release' });
    assert.equal(app.readDraft('post', 'feed', text), null);
    assert.deepEqual(drafts(), []);

    t.mock.timers.enable({ apis: ['Date'], now: Date.UTC(2026, 11, 1) });
    app.keepDraft('post', 'feed', 'old');
    t.mock.timers.setTime(Date.UTC(2026, 11, 1) + 13 * DAY);
    assert.ok(app.readDraft('post', 'feed', text));
    t.mock.timers.setTime(Date.UTC(2026, 11, 1) + 14 * DAY);
    assert.equal(app.readDraft('post', 'feed', text), null);
});

test('an expired session keeps the texts, signing out and another member do not', async () => {
    app.syncBrowserUserBoundary(8);
    app.keepDraft('post', 'feed', 'text');
    app.syncBrowserUserBoundary(0);
    app.syncBrowserUserBoundary(8);
    assert.equal(app.readDraft('post', 'feed', text).value, 'text', 'signed in again');

    app.syncBrowserUserBoundary(9);
    assert.deepEqual(drafts(), [], 'somebody else uses this browser');

    app.keepDraft('post', 'feed', 'text');
    await app.clearOnSignOut();
    assert.deepEqual(drafts(), []);
});

test('a full storage gives up the oldest draft for the text being written', (t) => {
    t.mock.timers.enable({ apis: ['Date'], now: 1_000_000 });
    app.keepDraft('post', 'one', 'oldest');
    t.mock.timers.setTime(2_000_000);
    app.keepDraft('post', 'two', 'newer');
    const { setItem } = window.Storage.prototype;
    t.mock.method(window.Storage.prototype, 'setItem', function limited(key, value) {
        if (drafts().filter((other) => other !== key).length >= 2)
            throw new Error('QuotaExceededError');
        return setItem.call(this, key, value);
    });
    assert.equal(app.keepDraft('post', 'three', 'now'), true);
    assert.equal(app.readDraft('post', 'one', text), null);
    assert.equal(app.readDraft('post', 'two', text).value, 'newer');
    assert.equal(app.readDraft('post', 'three', text).value, 'now');
});

test('an editor keeps its text while it is written and when it closes, and forgets it when sent', async () => {
    const root = createRoot(document.getElementById('root'));
    let keeper;
    const Editor = ({ place, value }) => {
        keeper = app.useDraftKeeper('reply', place, value);
        return null;
    };
    const show = (props) => act(async () => root.render(React.createElement(Editor, props)));

    await show({ place: 'post:1', value: null });
    await show({ place: 'post:1', value: 'first' });
    assert.equal(app.readDraft('reply', 'post:1', text), null, 'not at every keystroke');
    await act(async () => new Promise((resolve) => setTimeout(resolve, 450)));
    assert.equal(app.readDraft('reply', 'post:1', text).value, 'first');

    await show({ place: 'post:1', value: 'first and second' });
    window.dispatchEvent(new window.Event('pagehide'));
    assert.equal(app.readDraft('reply', 'post:1', text).value, 'first and second');

    await show({ place: 'post:1', value: 'third' });
    await show({ place: 'post:2', value: null });
    assert.equal(
        app.readDraft('reply', 'post:1', text).value,
        'third',
        'the place it was written in',
    );
    assert.equal(app.readDraft('reply', 'post:2', text), null);

    await show({ place: 'post:2', value: 'sent' });
    window.dispatchEvent(new window.Event('pagehide'));
    keeper.forget();
    await act(async () => root.unmount());
    assert.equal(
        app.readDraft('reply', 'post:2', text),
        null,
        'closing after sending writes nothing back',
    );
});
