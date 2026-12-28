import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import { flattenActivityComments } from '../src/shared/utils/flattenThreads.ts';
import type { Activity } from '../src/types/index.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://network.invalid/',
});
Object.assign(globalThis, { document: dom.window.document, DOMParser: dom.window.DOMParser });

// Every HTML string written into an element of the live document goes through this setter.
const liveHtmlWrites: string[] = [];
const innerHtml = Object.getOwnPropertyDescriptor(dom.window.Element.prototype, 'innerHTML');
Object.defineProperty(dom.window.Element.prototype, 'innerHTML', {
    ...innerHtml,
    set(this: Element, value: string) {
        liveHtmlWrites.push(String(value));
        innerHtml?.set?.call(this, value);
    },
});

const reply = (id: number, html: string, comments: Activity[] = []): Activity =>
    ({
        id,
        type: 'activity_comment',
        component: 'activity',
        user_id: id,
        item_id: 1,
        secondary_item_id: 1,
        date: '2026-07-31T00:00:00Z',
        content: { rendered: html },
        comments,
    }) as Activity;

test('the snippet of a reply keeps the words of separate paragraphs apart', () => {
    const flat = flattenActivityComments([reply(2, '<p>Nice</p><p>photo</p>', [reply(3, '')])]);

    assert.equal(flat[1]?.reply_context?.snippet, 'Nice photo');
});

test('reading a reply snippet never writes the comment HTML into the live document', () => {
    liveHtmlWrites.length = 0;

    flattenActivityComments([
        reply(
            2,
            '<p>Nice</p><p>photo <img src="https://example.invalid/a.png" onerror="globalThis.handled = true"></p>',
            [reply(3, '')],
        ),
    ]);

    assert.deepEqual(liveHtmlWrites, []);
});
