import assert from 'node:assert/strict';
import test from 'node:test';
import { activityVideoHtml } from '../src/shared/utils/activityVideo.ts';
import { replyEmbedCode, replyVideoHtml } from '../src/shared/drafts/replyDraft.ts';

// The video a reply or an edit can carry. One helper decides what embeds; a link that does not embed stays
// in the post as a link, so nothing the member typed is dropped without a word.

test('the shorts, live and private Vimeo addresses are embedded like the others', () => {
    assert.match(
        replyEmbedCode('https://www.youtube.com/shorts/abcdefghijk'),
        /embed\/abcdefghijk"/,
    );
    assert.match(
        replyEmbedCode('https://www.youtube.com/live/abcdefghijk?si=x'),
        /embed\/abcdefghijk"/,
    );
    assert.match(
        replyEmbedCode('https://vimeo.com/123456789/0f1e2d3c4b'),
        /player\.vimeo\.com\/video\/123456789\?h=0f1e2d3c4b"/,
    );
});

test('a video link that cannot be embedded is posted as a link, not dropped', () => {
    const html = replyVideoHtml('https://video.example.org/clip/42');
    assert.equal(replyEmbedCode('https://video.example.org/clip/42'), '');
    assert.match(html, /^<p><a href="https:\/\/video\.example\.org\/clip\/42"/);
    assert.doesNotMatch(html, /<video|<iframe/);
});

test('an address that is not a web link adds nothing to a reply', () => {
    assert.equal(replyVideoHtml('not a link'), '');
    assert.equal(replyVideoHtml(''), '');
});

test('an edit keeps a video link that cannot be embedded as a link, not as a video element', () => {
    const html = activityVideoHtml('https://video.example.org/clip/42');
    assert.match(html, /^<p><a href="https:\/\/video\.example\.org\/clip\/42"/);
    assert.doesNotMatch(html, /<video/);
});
