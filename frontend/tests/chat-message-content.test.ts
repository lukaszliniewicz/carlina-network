import test from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import {
    constructMessageHtml,
    editSourceOf,
    readMessageForEdit,
} from '../src/features/messaging/chatMessageContent.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

// The thread and the edit box read the stored markup the way a browser does.
const parse = (html: string) =>
    new JSDOM(`<!doctype html><body>${html}</body>`).window.document.body;
globalThis.DOMParser ??= new JSDOM('').window.DOMParser;

const typedHostile = [
    '<anna@example.org>',
    'a<b and c>d',
    '<img src=x onerror=alert(1)>',
    '<script>alert(1)</script>',
    '"><svg onload=alert(1)>',
    'Tom & Jerry &amp; &lt;x&gt;',
];

for (const typed of typedHostile) {
    test(`typed text reaches the thread and the edit box as typed: ${typed}`, () => {
        const body = parse(constructMessageHtml(typed, null, null));
        assert.equal(body.textContent, typed);
        assert.equal(body.querySelector('img, script, svg'), null);
    });
}

test('a local time command still becomes a time element beside escaped text', () => {
    const body = parse(constructMessageHtml('Meet <here> /time 12-12-2026 12:30 UTC', null, null));
    assert.ok(body.querySelector('time.iarf-local-time'));
    assert.match(body.textContent ?? '', /^Meet <here> /);
});

test('a quoted name is stored escaped as the author, and the quote keeps its markup', () => {
    const html = constructMessageHtml(
        'Reply',
        { id: 1, name: 'Eve <script>x</script>', content: '<p>Said &lt;this&gt;</p>' },
        null,
    );
    const body = parse(html);
    assert.equal(body.querySelector('script'), null);
    assert.equal(
        body.querySelector('.iarf-chat-quote')?.getAttribute('data-author'),
        'Eve <script>x</script>',
    );
    assert.equal(
        body.querySelector('strong'),
        null,
        'the heading is written when the reply is shown',
    );
    assert.equal(body.querySelector('div p')?.textContent, 'Said <this>');
});

test('a legacy image keeps its address and name as attribute values', () => {
    const url = 'https://example.org/a.jpg?x="1"&y=2';
    const name = '"><img src=x onerror=alert(1)>';
    const body = parse(constructMessageHtml('', null, { type: 'image', url, name, legacy: true }));
    const images = body.querySelectorAll('img');
    assert.equal(images.length, 1);
    assert.equal(images[0].getAttribute('src'), url);
    assert.equal(images[0].getAttribute('alt'), name);
});

test('a legacy file link keeps its name as text', () => {
    const body = parse(
        constructMessageHtml('', null, {
            type: 'file',
            url: 'https://example.org/f.pdf',
            name: 'Plan <final>.pdf',
            legacy: true,
        }),
    );
    const link = body.querySelector('a');
    assert.equal(link?.getAttribute('href'), 'https://example.org/f.pdf');
    assert.equal(link?.textContent, '📎 Plan <final>.pdf');
});

// What the composer stores, and what an edit reads back. Reading the stored markup, editing without a
// change and saving again must store the same markup: paragraphs, emoji, backslashes, brackets, links,
// mentions and apostrophes all come back as typed.
const editSamples: Record<string, string> = {
    'plain text': 'Hello there',
    'several paragraphs': 'First paragraph.\n\nSecond one,\nwith a line break.',
    'an emoji and a skin tone': 'Great news 🎉 👍🏽',
    'a backslash': 'C:\\Users\\Ann\\notes and \\o/',
    'angle brackets and an ampersand': 'a < b & c > d, &amp; <anna@example.org>',
    'a link': 'Plans at https://example.org/a?x=1&y=2 today',
    'a mention': '@ann thanks for this',
    'quotes and an apostrophe': `It's "ready", isn't it?`,
};

test('typed angle brackets and ampersands are stored escaped', () => {
    assert.equal(constructMessageHtml('a < b & c', null, null), 'a &lt; b &amp; c');
});

for (const [name, typed] of Object.entries(editSamples)) {
    test(`an edit without a change stores the same markup again: ${name}`, () => {
        const stored = constructMessageHtml(typed, null, null);
        const edit = readMessageForEdit(stored, false);
        assert.equal(edit.text, typed);
        assert.equal(
            constructMessageHtml(edit.text, edit.replyingTo, edit.legacyAttachment),
            stored,
        );
    });
}

test('a quoted reply keeps its quoted text and the reply text through an edit', () => {
    const stored = constructMessageHtml(
        'Yes, & "well"',
        { id: 3, name: 'Eve', content: '<p>It&#8217;s ready 🎉</p>' },
        null,
    );
    const edit = readMessageForEdit(stored, false);
    assert.equal(edit.text, 'Yes, & "well"');
    assert.equal(edit.replyingTo?.name, 'Eve');
    assert.equal(parse(edit.replyingTo?.content ?? '').textContent, 'It’s ready 🎉');
});

// The thread shows a message after the display filters: emoji become images, and paragraphs get line
// breaks between them. The server sends the author the stored markup as `raw`; an edit starts from it.
const renderedAsShown = (typed: string) =>
    constructMessageHtml(typed, null, null)
        .split('\n\n')
        .map((paragraph) => `<p>${paragraph.replace('🎉', '<img class="wp-smiley" alt="🎉">')}</p>`)
        .join('\n');

test('an author edits the stored text of her message, with its emoji and paragraphs', () => {
    const typed = 'Great news 🎉\n\nSee you there';
    const message = {
        message: { rendered: renderedAsShown(typed), raw: constructMessageHtml(typed, null, null) },
    };
    assert.equal(readMessageForEdit(editSourceOf(message), false).text, typed);
});

test('an edit of a message without its stored text starts from the rendered text', () => {
    const message = { message: { rendered: '<p>Hello</p>' } };
    assert.equal(editSourceOf(message), '<p>Hello</p>');
    assert.equal(editSourceOf({ message: 'Plain' }), 'Plain');
});

test('a legacy image keeps its text and its attachment through an edit', () => {
    const attachment = {
        type: 'image',
        url: 'https://example.org/a.jpg',
        name: 'Lake',
        legacy: true,
    };
    const stored = constructMessageHtml('See the lake', null, attachment);
    const edit = readMessageForEdit(stored, false);
    assert.equal(edit.text, 'See the lake');
    assert.deepEqual(edit.legacyAttachment, attachment);
    assert.equal(constructMessageHtml(edit.text, edit.replyingTo, edit.legacyAttachment), stored);
});
