import assert from 'node:assert/strict';
import test from 'node:test';
import {
    getEditorHtmlIfReady,
    isEditorReady,
} from '../src/shared/components/richTextEditorLifecycle.ts';

test('destroyed editors are never queried for HTML', () => {
    let getHtmlCalls = 0;
    const destroyedEditor = {
        isDestroyed: true,
        getHTML: () => {
            getHtmlCalls += 1;
            throw new Error('A destroyed Tiptap editor has no schema.');
        },
    };

    assert.equal(isEditorReady(destroyedEditor), false);
    assert.equal(getEditorHtmlIfReady(destroyedEditor), null);
    assert.equal(getHtmlCalls, 0);
});

test('live editors still provide their controlled HTML value', () => {
    const liveEditor = {
        isDestroyed: false,
        getHTML: () => '<p>Reply</p>',
    };

    assert.equal(isEditorReady(liveEditor), true);
    assert.equal(getEditorHtmlIfReady(liveEditor), '<p>Reply</p>');
});

test('an editor that has not been created yet is not ready', () => {
    assert.equal(isEditorReady(null), false);
    assert.equal(getEditorHtmlIfReady(undefined), null);
});
