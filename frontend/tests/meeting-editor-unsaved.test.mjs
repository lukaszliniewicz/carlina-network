import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A meeting editor holds what has been typed and not saved: a link, Back, a reload or closing the
// page asks first. The editor runs over jsdom with the page's shared guard installed.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const meeting = {
    id: 5,
    group_id: 7,
    title: 'Board meeting',
    type_id: null,
    announcement: '',
    description: '',
};
let dom, app, root, container, createRoot;

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));

function closingPage() {
    const event = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
}

function editor(current) {
    return React.createElement(app.MeetingOverviewEditor, {
        meeting: current,
        types: [],
        isSaving: false,
        onSave() {},
        onCancel() {},
    });
}

async function show(current) {
    await act(async () => root.render(current ? editor(current) : null));
    await tick();
}

async function typeTitle(value) {
    const label = [...document.querySelectorAll('label')].find((element) =>
        element.textContent.includes('Title'),
    );
    const input = label.nextElementSibling;
    const setValue = Object.getOwnPropertyDescriptor(
        window.HTMLInputElement.prototype,
        'value',
    ).set;
    await act(async () => {
        setValue.call(input, value);
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
    });
}

before(async () => {
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.requestAnimationFrame = (callback) => dom.window.requestAnimationFrame(callback);
    globalThis.cancelAnimationFrame = (id) => dom.window.cancelAnimationFrame(id);
    ({ createRoot } = require('react-dom/client'));
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'HTMLTextAreaElement',
        'HTMLSelectElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    window.IARF_Settings = { root: 'https://network.invalid/wp-json/', nonce: 'aaaaaaaaaa' };
    window.wp = {
        i18n: {
            __: (text) => text,
            _x: (text) => text,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { MeetingOverviewEditor } from './features/groups/components/meetings/MeetingEditors.tsx';
                export { installUnsavedWorkGuard } from './shared/unsaved/unsavedWork.ts';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-editor-unsaved-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'react-dom', 'axios'],
        alias: { '@': path.join(frontend, 'src') },
        loader: { '.css': 'empty' },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
    app.installUnsavedWorkGuard();
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

beforeEach(async () => {
    await show(null);
});

after(async () => {
    await act(async () => root.unmount());
    await tick();
    dom.window.close();
});

test('typed edits that are not saved hold the page, and a clean editor does not', async () => {
    await show(meeting);
    assert.equal(closingPage(), false, 'an editor with nothing typed does not hold the page');
    await typeTitle('Board agenda');
    assert.equal(closingPage(), true, 'the typed title holds the page');
});

test('once the saved meeting comes back, the page is free to leave again', async () => {
    await show(meeting);
    await typeTitle('Board agenda');
    assert.equal(closingPage(), true, 'the typed title holds the page before saving');
    await show({ ...meeting, title: 'Board agenda' });
    assert.equal(closingPage(), false, 'the saved title no longer holds the page');
});

test('an editor that closes lets go of its unsaved edits', async () => {
    await show(meeting);
    await typeTitle('Board agenda');
    await show(null);
    assert.equal(closingPage(), false, 'a closed editor does not hold the page');
});
