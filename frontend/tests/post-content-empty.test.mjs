import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';

// One question for every composer and reply form: is there anything in the post a reader sees?
// The module reads the markup with DOMParser, so the test provides the one the browser has.

const { window } = new JSDOM('');
globalThis.DOMParser = window.DOMParser;
const { hasPostContent } = await import('../src/shared/utils/postContent.ts');

test('a picture, an embed, a table or a figure is content without any text', () => {
    assert.equal(hasPostContent('<p><img src="https://example.test/a.jpg" alt=""></p>'), true);
    assert.equal(
        hasPostContent(
            '<div class="aspect-video"><iframe src="https://www.youtube.com/embed/abc"></iframe></div>',
        ),
        true,
    );
    assert.equal(hasPostContent('<table><tr><td></td></tr></table>'), true);
    assert.equal(hasPostContent('<figure class="iarf-mermaid"></figure>'), true);
});

test('text is content', () => {
    assert.equal(hasPostContent('<p>Hello</p>'), true);
});

test('a body with no text and no media is empty, whatever markup wraps it', () => {
    for (const html of ['', '<p></p>', '<p>&nbsp;</p>', '<p><br></p>', '<p> </p>']) {
        assert.equal(hasPostContent(html), false, JSON.stringify(html));
    }
});
