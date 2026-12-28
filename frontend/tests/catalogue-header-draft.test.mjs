import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import { runInNewContext } from 'node:vm';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

let dom,
    root,
    useDraft,
    draft,
    sequence = 0;
const previousGlobals = new Map();
const header = () => ({
    title: 'Learning together',
    imageAttachmentId: 101,
    imageUrl: '/cover.webp',
    imagePosition: { x: 50, y: 50 },
    overlayColor: '#000000',
    overlayIntensity: 80,
});
function Harness() {
    draft = useDraft();
    return null;
}
before(async () => {
    const compiled = await build({
        entryPoints: ['src/features/lms/pages/CourseCatalog/useCatalogueIntroDraft.ts'],
        bundle: true,
        platform: 'node',
        format: 'cjs',
        write: false,
        external: ['react'],
        logLevel: 'silent',
    });
    const module = { exports: {} };
    runInNewContext(compiled.outputFiles[0].text, {
        module,
        exports: module.exports,
        require: createRequire(import.meta.url),
    });
    useDraft = module.exports.useCatalogueIntroDraft;
    dom = new JSDOM('<div id="root"></div>');
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    root = createRoot(dom.window.document.getElementById('root'));
});
after(async () => {
    await act(() => root?.unmount());
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});
async function begin() {
    await act(() => root.render(React.createElement(Harness, { key: sequence++ })));
    await act(() => draft.begin('<p>Introduction</p>', header()));
    return { session: draft.session, value: draft.value, header: draft.header };
}

test('a late save cannot discard newer header or description changes', async () => {
    for (const edit of [
        () => draft.changeHeader({ title: 'A newer title' }),
        () => draft.changeHeader({ imageAttachmentId: 102, imageUrl: '/replacement.webp' }),
        () => draft.changeHeader({ imagePosition: { x: 20, y: 80 } }),
        () => draft.changeHeader({ overlayColor: '#14283a' }),
        () => draft.changeHeader({ overlayIntensity: 45 }),
        () => draft.change('<p>A newer description</p>'),
    ]) {
        const submitted = await begin();
        await act(edit);
        const newer = { value: draft.value, header: draft.header };
        await act(() => draft.acknowledge(submitted.session, submitted.value, submitted.header));
        assert.equal(draft.editing, true);
        assert.equal(draft.value, newer.value);
        assert.deepEqual(draft.header, newer.header);
    }
});
test('a cancelled and reopened header is isolated from the previous save', async () => {
    const submitted = await begin();
    await act(() => draft.cancel());
    assert.equal(draft.header, null);
    await act(() => draft.begin('Reopened', { ...header(), title: 'New session' }));
    await act(() => draft.acknowledge(submitted.session, submitted.value, submitted.header));
    assert.equal(draft.editing, true);
    assert.equal(draft.header.title, 'New session');
    assert.equal(draft.value, 'Reopened');
});
test('a matching save closes the editor without resetting the chosen edit mode', async () => {
    const submitted = await begin();
    await act(() => draft.changeMode('code'));
    await act(() => draft.acknowledge(submitted.session, submitted.value, submitted.header));
    assert.equal(draft.editing, false);
    assert.equal(draft.value, null);
    assert.equal(draft.header, null);
    assert.equal(draft.mode, 'code');
});
