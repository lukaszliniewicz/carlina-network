import test from 'node:test';
import assert from 'node:assert/strict';
import {
    postDraftPlace,
    postIsWorthKeeping,
    readKeptPostDraft,
    type PostDraftSnapshot,
} from '../src/shared/components/postDraft.ts';

const values = {
    content: '',
    image_url: '',
    video_url: '',
    uploaded_video_url: '',
    link_url: '',
    link_title: '',
    title: '',
    theme: '',
    tags: '',
    poll: {
        question: '',
        options: [{ value: '' }, { value: '' }],
        is_anonymous: false,
        is_multiple: false,
        max_choices: 0,
        allow_vote_change: false,
    },
};

const snapshot = (overrides: Partial<PostDraftSnapshot> & { values?: object } = {}) =>
    ({
        origin: '/feed?tag=x',
        type: 'text',
        attachments: [],
        notificationAudience: null,
        isAnnouncement: false,
        selectedBook: null,
        recommendationKind: 'book',
        manualEntry: false,
        libraryDestination: 'public',
        linkPreview: null,
        showBulkAdd: false,
        bulkAddText: '',
        ...overrides,
        values: { ...values, ...(overrides.values ?? {}) },
    }) as PostDraftSnapshot;

test('a kept post reads back whole, and a stored shape that is not a post reads as none', () => {
    const key = { key: 'publish-key-0001-aaaaaaaa', signature: '{"content":"x"}' };
    const kept = readKeptPostDraft({
        snapshot: snapshot({ values: { content: '<p>Hi</p>' } }),
        publishKey: key,
    });
    assert.equal(kept?.snapshot.values.content, '<p>Hi</p>');
    assert.deepEqual(kept?.publishKey, key);

    assert.equal(readKeptPostDraft(null), null);
    assert.equal(readKeptPostDraft({ snapshot: { origin: '/' } }), null);
    const withoutPoll = snapshot();
    delete (withoutPoll.values as { poll?: unknown }).poll;
    assert.equal(readKeptPostDraft({ snapshot: withoutPoll }), null);

    const badKey = readKeptPostDraft({ snapshot: snapshot(), publishKey: { key: 7 } });
    assert.ok(badKey);
    assert.equal(badKey.publishKey, null, 'a damaged key is dropped, the text is kept');
});

test('a post is worth keeping once it has words, a link, a file, a poll or a book', () => {
    assert.equal(postIsWorthKeeping(snapshot()), false);
    assert.equal(
        postIsWorthKeeping(snapshot({ values: { content: '<p>&nbsp; </p>', title: 'Topic' } })),
        false,
    );
    assert.equal(postIsWorthKeeping(snapshot({ values: { content: '<p>Text</p>' } })), true);
    assert.equal(
        postIsWorthKeeping(snapshot({ values: { link_url: 'https://example.test' } })),
        true,
    );
    assert.equal(
        postIsWorthKeeping(snapshot({ attachments: [{ attachment_id: 1 }] as never })),
        true,
    );
    assert.equal(
        postIsWorthKeeping(
            snapshot({
                values: { poll: { ...values.poll, options: [{ value: 'Yes' }, { value: '' }] } },
            }),
        ),
        true,
    );
    assert.equal(
        postIsWorthKeeping(snapshot({ selectedBook: { title: '  ' } as never })),
        false,
        'a blank book is nothing',
    );
    assert.equal(
        postIsWorthKeeping(snapshot({ selectedBook: { title: 'A book' } as never })),
        true,
    );
});

test('a composer keeps its draft under where it was opened, with the topic when there is one', () => {
    assert.equal(postDraftPlace('feed'), 'feed');
    assert.equal(postDraftPlace('tag:news', ''), 'tag:news');
    assert.equal(postDraftPlace('tag:news', ' Climate  talk '), 'tag:news:topic:Climate%20%20talk');
    assert.equal(postDraftPlace('', 'Topic'), '', 'no place, no draft');
});
