import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { createRequire } from 'node:module';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The conversation list as the server answers it (see tests/messaging_thread_list_answer_test.php),
// rendered by ThreadItem, and read as text the way a member reads it.

const frontendRoot = path.resolve(import.meta.dirname, '..');
const dom = new JSDOM('<!doctype html><body></body>');
globalThis.window = dom.window;
globalThis.DOMParser = dom.window.DOMParser;
dom.window.IARF_Settings = { user_id: 7 };
installWpI18nStub();

const answer = JSON.parse(
    await readFile(
        path.join(frontendRoot, 'tests/fixtures/messaging-thread-list-answer.json'),
        'utf8',
    ),
);

const entry = `
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ThreadItem from '@/features/messaging/components/ThreadItem';

export const render = (thread) =>
    renderToStaticMarkup(React.createElement(ThreadItem, { thread, isActive: false, onClick: () => {} }));
`;
const bundle = await build({
    stdin: {
        contents: entry,
        resolveDir: path.join(frontendRoot, 'src'),
        sourcefile: 'thread-item-entry.tsx',
        loader: 'tsx',
    },
    bundle: true,
    format: 'cjs',
    platform: 'node',
    jsx: 'automatic',
    write: false,
    logLevel: 'silent',
    tsconfig: path.join(frontendRoot, 'tsconfig.json'),
    define: { 'process.env.NODE_ENV': '"test"' },
});
const loaded = { exports: {} };
new Function('module', 'exports', 'require', bundle.outputFiles[0].text)(
    loaded,
    loaded.exports,
    createRequire(import.meta.url),
);
const { render } = loaded.exports;

// What a member reads in the conversation row: the markup's text, without the tags.
const readAsMember = (thread) => {
    const body = new dom.window.DOMParser().parseFromString(render(thread), 'text/html').body;
    return body.textContent.replace(/\s+/g, ' ').trim();
};
const threadWith = (id) => {
    const thread = answer.find((row) => row.id === id);
    assert.ok(thread, `the server answer has conversation ${id}`);
    return thread;
};

test('a row whose last entry is a departure shows the sentence, not the stored notice', () => {
    const text = readAsMember(threadWith(41));
    assert.match(text, /Ann left the conversation/);
    assert.doesNotMatch(text, /iarf-notice|departure|values/);
});

test('a rename, an attachment and a member message read as the member wrote them', () => {
    assert.match(readAsMember(threadWith(40)), /Bo named the conversation "Team & more"/);
    assert.match(readAsMember(threadWith(39)), /Sent an attachment/);
    assert.match(readAsMember(threadWith(38)), /Lunch & tea\?/);
});

test('every row of the answer reads without stored notice data', () => {
    for (const thread of answer) {
        assert.doesNotMatch(readAsMember(thread), /iarf-notice/, `conversation ${thread.id}`);
    }
});
