import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import { htmlToPlainText } from '../src/shared/utils/plainText.ts';

// Two paragraphs, which a topic card once showed without a space between them.
const post =
    '<p>I have just finished a small shelf for the seedling pots, and it left me wondering how ' +
    'other gardeners find the time to build all of theirs.</p><p>What is in your shed at the moment?</p>';

test('without a DOM, tags become spaces and script text is dropped', () => {
    assert.equal(typeof DOMParser, 'undefined');
    assert.equal(htmlToPlainText('<p>One.</p><p>Two.</p>'), 'One. Two.');
    assert.equal(htmlToPlainText('<p>Kept</p><script>alert(1)</script><style>p{}</style>'), 'Kept');
    assert.equal(htmlToPlainText(undefined), '');
    assert.equal(htmlToPlainText(''), '');
});

test('with a DOM, adjacent blocks keep a space and inline markup stays joined', (t) => {
    const { window } = new JSDOM('');
    Object.defineProperty(globalThis, 'DOMParser', { configurable: true, value: window.DOMParser });
    t.after(() => delete (globalThis as { DOMParser?: unknown }).DOMParser);

    assert.equal(
        htmlToPlainText(post),
        'I have just finished a small shelf for the seedling pots, and it left me wondering how other ' +
            'gardeners find the time to build all of theirs. What is in your shed at the moment?',
    );
    assert.equal(
        htmlToPlainText('<p>Kyoto<br>Tokyo<br />Osaka</p><ul><li>Nara</li><li>Kobe</li></ul>'),
        'Kyoto Tokyo Osaka Nara Kobe',
    );
    assert.equal(
        htmlToPlainText('<h3>Before</h3><blockquote>Quoted</blockquote><p>After</p>'),
        'Before Quoted After',
    );
    // A block that follows bare text, and blocks nested inside blocks.
    assert.equal(htmlToPlainText('Hello<div>World</div>'), 'Hello World');
    assert.equal(htmlToPlainText('<blockquote><p>Quoted</p></blockquote>After'), 'Quoted After');
    assert.equal(
        htmlToPlainText('<ul><li>One<ul><li>Inner</li></ul></li><li>Two</li></ul>End'),
        'One Inner Two End',
    );
    assert.equal(
        htmlToPlainText(
            '<p>re<em>ad</em>ing, <strong>bold</strong> and <a href="/x">@demomember</a>.</p>',
        ),
        'reading, bold and @demomember.',
    );
    assert.equal(htmlToPlainText('<p>Tea &amp; cake&nbsp;&nbsp;today</p>'), 'Tea & cake today');
    assert.equal(
        htmlToPlainText(
            '<p>Shown</p><script>alert(1)</script><style>p { color: red }</style><template><p>Hidden</p></template>',
        ),
        'Shown',
    );
});
