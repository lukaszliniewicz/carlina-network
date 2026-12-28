import assert from 'node:assert/strict';
import { test } from 'node:test';
import { videoEmbedHtml } from '../src/shared/utils/activityVideo.ts';
import { replyEmbedCode } from '../src/shared/drafts/replyDraft.ts';

const YOUTUBE_LINK = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
const OWN_REFERRER_POLICY = /\sreferrerpolicy="strict-origin-when-cross-origin"/;

/** The opening tag of the frame an embed produced, so only that frame's attributes are read. */
function frameTag(html: string): string {
    const tag = html.match(/<iframe\b[^>]*>/);
    assert.ok(tag, 'the embed has no frame');
    return tag[0];
}

test('a video embedded in a post names its referrer policy on its own frame', () => {
    assert.match(frameTag(videoEmbedHtml(YOUTUBE_LINK)), OWN_REFERRER_POLICY);
});

test('a video embedded in a reply names its referrer policy on its own frame', () => {
    assert.match(frameTag(replyEmbedCode(YOUTUBE_LINK)), OWN_REFERRER_POLICY);
});

const NOCOOKIE_FRAME = /\ssrc="https:\/\/www\.youtube-nocookie\.com\/embed\/dQw4w9WgXcQ"/;

test('a video in a post is framed from the privacy-enhanced YouTube host', () => {
    assert.match(frameTag(videoEmbedHtml(YOUTUBE_LINK)), NOCOOKIE_FRAME);
});

test('a video in a reply is framed from the privacy-enhanced YouTube host', () => {
    assert.match(frameTag(replyEmbedCode(YOUTUBE_LINK)), NOCOOKIE_FRAME);
});
