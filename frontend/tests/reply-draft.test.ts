import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildReplyRequest,
    readReplyDraft,
    replyIsWorthKeeping,
    replyPlace,
} from '../src/shared/drafts/replyDraft.ts';

const kept = {
    content: '<p>Kept text</p>',
    notificationSubject: 'Agenda',
    notificationAudience: { mode: 'only', user_ids: [4, 9] },
    attachments: [{ url: 'https://example.test/a.pdf', name: 'a.pdf', type: 'application/pdf' }],
    youtubeUrl: '',
    publishKey: { signature: '{"content":"x"}', key: 'publish-key-0001-aaaaaaaa' },
};

test('a kept reply reads back whole, and a shape that is not a reply draft reads as none', () => {
    assert.deepEqual(readReplyDraft(kept), kept);
    assert.equal(readReplyDraft(null), null);
    assert.equal(readReplyDraft('a text from another release'), null);
    assert.equal(readReplyDraft({ attachments: [] }), null, 'no text, no draft');

    const sloppy = readReplyDraft({
        content: '<p>Text</p>',
        attachments: [{ url: 'https://example.test/a.pdf' }, { name: 'no url' }, 7],
        notificationAudience: 'everyone',
        publishKey: { key: 'missing signature' },
    });
    assert.equal(sloppy?.attachments.length, 1, 'only files with an address are kept');
    assert.equal(sloppy?.notificationAudience, null);
    assert.equal(sloppy?.publishKey, null);
    assert.equal(sloppy?.notificationSubject, '');
});

test('a reply without text, files or a video link is nothing worth keeping', () => {
    const empty = { content: '<p>&nbsp; </p>', attachments: [], youtubeUrl: '' };
    assert.equal(replyIsWorthKeeping(empty), false);
    assert.equal(replyIsWorthKeeping({ ...empty, content: '<p>Text</p>' }), true);
    assert.equal(replyIsWorthKeeping({ ...empty, attachments: kept.attachments }), true);
    assert.equal(replyIsWorthKeeping({ ...empty, youtubeUrl: 'https://youtu.be/x' }), true);
});

test('the video embed follows the text, and a reply to the post or to a comment has its own place', () => {
    const request = buildReplyRequest(
        {
            content: '<p>Watch</p>',
            attachments: [],
            youtubeUrl: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            notificationSubject: '',
            notificationAudience: null,
        },
        { rootId: 5, targetId: 7, rootComponent: 'groups' },
    );
    assert.match(request.content, /^<p>Watch<\/p><br\/><div class="aspect-video/);
    assert.match(request.content, /youtube-nocookie\.com\/embed\/dQw4w9WgXcQ/);
    assert.equal(request.rootId, 5);
    assert.equal(request.targetId, 7);
    assert.equal(request.rootComponent, 'groups');

    const onlyVideo = buildReplyRequest(
        {
            content: '',
            attachments: [],
            youtubeUrl: 'https://vimeo.com/123',
            notificationSubject: '',
            notificationAudience: null,
        },
        { rootId: 5, targetId: 0 },
    );
    assert.match(onlyVideo.content, /^<div class="aspect-video/);

    assert.equal(replyPlace(5), '5:0');
    assert.equal(replyPlace(5, null), '5:0');
    assert.equal(replyPlace(5, 7), '5:7');
    // A reply to the post itself, from the form under it or from Focus view, is one place.
    assert.equal(replyPlace(5, 5), '5:0');
});
