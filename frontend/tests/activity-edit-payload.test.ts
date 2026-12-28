import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildActivityEditPayload,
    pollEditStartValues,
} from '../src/features/activity/utils/activityEditPayload.ts';
import { storedTextForEditor } from '../src/features/activity/utils/storedTextForEditor.ts';
import { prepareOpinionPoll } from '../src/features/polls/opinionPoll.ts';

const attachment = {
    id: 17,
    attachment_id: 17,
    name: 'diagram.svg',
    type: 'image/svg+xml',
    url: 'https://example.test/diagram.svg',
};

test('reply edits omit inherited root metadata that would cause a 409 conflict', () => {
    const payload = buildActivityEditPayload({
        data: {
            content: '<p>Updated reply</p>',
            topic: 'Inherited topic',
            tags: 'inherited, tags',
            theme: 'governance',
            poll: {
                question: 'Hidden poll',
                options: ['One', 'Two'],
                is_anonymous: false,
                is_multiple: false,
            },
        },
        isAuthor: true,
        isComment: true,
        initialBody: { content: '<p>Original reply</p>', videoUrls: [] },
        editAttachments: [attachment],
        includePoll: true,
    });

    assert.deepEqual(payload, {
        content: '<p>Updated reply</p>',
        attachments: [attachment],
    });
    assert.equal('topic' in payload, false);
    assert.equal('tags' in payload, false);
    assert.equal('theme' in payload, false);
    assert.equal('poll' in payload, false);
});

test('root activity edits retain editable metadata and normalize tags', () => {
    const payload = buildActivityEditPayload({
        data: {
            content: '<p>Updated post</p>',
            topic: 'Current topic',
            tags: 'policy, governance ',
            theme: 'governance',
        },
        isAuthor: true,
        isComment: false,
        initialBody: { content: '<p>Original post</p>', videoUrls: [] },
        editAttachments: [],
        includePoll: false,
    });

    assert.deepEqual(payload, {
        content: '<p>Updated post</p>',
        attachments: [],
        topic: 'Current topic',
        tags: ['policy', 'governance'],
        theme: 'governance',
    });
});

test('poll edits send the choice limit and the vote-change setting the editor holds', () => {
    const payload = buildActivityEditPayload({
        data: {
            content: '<p>Which day?</p>',
            title: 'Budget review',
            tags: 'policy',
            theme: 'governance',
            poll: {
                question: 'Which day?',
                options: ['Monday', 'Tuesday'],
                is_anonymous: false,
                is_multiple: true,
                max_choices: 2,
                allow_vote_change: true,
            },
        },
        isAuthor: true,
        isComment: false,
        initialBody: { content: '<p>Which day?</p>', videoUrls: [] },
        editAttachments: [],
        includePoll: true,
    });

    assert.deepEqual(payload.poll, {
        question: 'Which day?',
        options: ['Monday', 'Tuesday'],
        is_anonymous: false,
        is_multiple: true,
        max_choices: 2,
        allow_vote_change: true,
    });
});

test('a poll setting the form does not carry is left out of the request', () => {
    const payload = buildActivityEditPayload({
        data: {
            content: '<p>Which day?</p>',
            poll: {
                question: 'Which day?',
                options: ['Monday', 'Tuesday'],
                is_anonymous: false,
                is_multiple: false,
            },
        },
        isAuthor: true,
        isComment: false,
        initialBody: { content: '<p>Which day?</p>', videoUrls: [] },
        editAttachments: [],
        includePoll: true,
    });

    assert.deepEqual(JSON.parse(JSON.stringify(payload.poll)), {
        question: 'Which day?',
        options: ['Monday', 'Tuesday'],
        is_anonymous: false,
        is_multiple: false,
    });
});

test('administrator metadata edits send no body and no author-owned attachments', () => {
    const payload = buildActivityEditPayload({
        data: {
            content: '<p>Untrusted replacement</p>',
            topic: 'Retitled topic',
            tags: [],
            theme: '',
        },
        isAuthor: false,
        isComment: false,
        initialBody: { content: '<p>Original author content</p>', videoUrls: [] },
        editAttachments: [attachment],
        includePoll: false,
    });

    assert.deepEqual(payload, {
        topic: 'Retitled topic',
        tags: [],
        theme: '',
    });
});

// An activity as the REST API returns it, with the poll the editor loads for it.
const pollActivity = {
    id: 5001,
    type: 'iarf_poll',
    user_id: 42,
    component: 'groups',
    content: { rendered: '<p>Which day suits the review?</p>' },
    iarf_poll_id: 9001,
    iarf_topic_title: 'Budget review',
    iarf_theme: 'governance',
    iarf_activity_tags: ['policy', 'budget'],
    iarf_attachments: [attachment],
    poll: {
        id: 9001,
        question: 'Which day suits the review?',
        is_anonymous: false,
        is_multiple: true,
        max_choices: 2,
        allow_vote_change: true,
        total_votes: 0,
        selection_count: 0,
        respondent_count: 0,
        has_voted: false,
        user_selection: [],
        options: [
            { id: 701, text: 'Monday', vote_count: 0, voters: [] },
            { id: 702, text: 'Tuesday', vote_count: 0, voters: [] },
            { id: 703, text: 'Friday', vote_count: 0, voters: [] },
        ],
    },
};

test('a poll editor starts from the topic, theme and tags the activity carries', () => {
    const start = pollEditStartValues(pollActivity);

    assert.equal(start.title, 'Budget review');
    assert.equal(start.theme, 'governance');
    assert.equal(start.tags, 'policy, budget');
    assert.deepEqual(start.poll, {
        question: 'Which day suits the review?',
        options: [{ value: 'Monday' }, { value: 'Tuesday' }, { value: 'Friday' }],
        is_anonymous: false,
        is_multiple: true,
        max_choices: 2,
        allow_vote_change: true,
    });
});

test('a poll without a topic, theme or tags starts those fields empty', () => {
    const start = pollEditStartValues({
        ...pollActivity,
        iarf_topic_title: undefined,
        iarf_theme: undefined,
        iarf_activity_tags: undefined,
    });

    assert.equal(start.title, '');
    assert.equal(start.theme, '');
    assert.equal(start.tags, '');
});

test('an anonymous poll starts with vote changes off', () => {
    const start = pollEditStartValues({
        ...pollActivity,
        poll: { ...pollActivity.poll, is_anonymous: true },
    });

    assert.equal(start.poll.allow_vote_change, false);
});

test('a cleared topic is sent as an empty string, so the server removes it', () => {
    const payload = buildActivityEditPayload({
        data: { content: '<p>Same post</p>', topic: '', tags: '' },
        isAuthor: true,
        isComment: false,
        initialBody: { content: '<p>Same post</p>', videoUrls: [] },
        editAttachments: [],
        includePoll: false,
        initialTopic: 'Budget review',
    });

    assert.equal(payload.topic, '');
});

test('a topic the editor left as it was is not sent, so a save cannot clear it', () => {
    const payload = buildActivityEditPayload({
        data: { content: '<p>Edited body</p>', topic: 'Budget review', tags: '' },
        isAuthor: true,
        isComment: false,
        initialBody: { content: '<p>Original body</p>', videoUrls: [] },
        editAttachments: [],
        includePoll: false,
        initialTopic: 'Budget review',
    });

    assert.equal('topic' in payload, false);
    assert.equal(payload.content, '<p>Edited body</p>');
});

test('a changed topic is sent, and a post that never had one sends none', () => {
    const renamed = buildActivityEditPayload({
        data: { content: '<p>Post</p>', topic: 'New title', tags: '' },
        isAuthor: true,
        isComment: false,
        initialBody: { content: '<p>Post</p>', videoUrls: [] },
        editAttachments: [],
        includePoll: false,
        initialTopic: 'Budget review',
    });
    assert.equal(renamed.topic, 'New title');

    const untitled = buildActivityEditPayload({
        data: { content: '<p>Post</p>', topic: '', tags: '' },
        isAuthor: true,
        isComment: false,
        initialBody: { content: '<p>Post</p>', videoUrls: [] },
        editAttachments: [],
        includePoll: false,
        initialTopic: '',
    });
    assert.equal('topic' in untitled, false);
});

test('saving a poll nobody changed sends back what the editor was given', () => {
    const start = pollEditStartValues(pollActivity);
    // The modal's submit trims the question and options and sends the settings it holds.
    const prepared = prepareOpinionPoll(
        start.poll.question,
        start.poll.options.map((option) => option.value),
    );
    const payload = buildActivityEditPayload({
        data: {
            content: pollActivity.content.rendered,
            title: start.title,
            tags: start.tags,
            theme: start.theme,
            poll: {
                question: prepared.question,
                options: prepared.options,
                is_anonymous: start.poll.is_anonymous,
                is_multiple: start.poll.is_multiple,
                max_choices: start.poll.is_multiple ? start.poll.max_choices : 0,
                allow_vote_change: start.poll.allow_vote_change,
            },
        },
        isAuthor: true,
        isComment: false,
        initialBody: { content: pollActivity.content.rendered, videoUrls: [] },
        editAttachments: pollActivity.iarf_attachments,
        includePoll: true,
    });

    assert.deepEqual(payload, {
        attachments: [attachment],
        topic: 'Budget review',
        tags: ['policy', 'budget'],
        theme: 'governance',
        poll: {
            question: 'Which day suits the review?',
            options: ['Monday', 'Tuesday', 'Friday'],
            is_anonymous: false,
            is_multiple: true,
            max_choices: 2,
            allow_vote_change: true,
        },
    });
});

test('a poll edit sends no body, although its form carries the text rendered as HTML', () => {
    const payload = buildActivityEditPayload({
        data: {
            content: '<p>Which day suits the review?</p>\n',
            topic: 'Budget review',
            tags: 'policy, budget',
            theme: 'governance',
            poll: {
                question: 'Which day suits the review?',
                options: ['Monday', 'Tuesday', 'Friday'],
                is_anonymous: false,
                is_multiple: false,
            },
        },
        isAuthor: true,
        isComment: false,
        initialBody: { content: 'Which day suits the review?', videoUrls: [] },
        editAttachments: [],
        includePoll: true,
    });

    assert.equal('content' in payload, false);
    assert.equal(payload.poll?.question, 'Which day suits the review?');
});

// The stored text of each kind of post, as the writers keep it: an ordinary post, an older post saved as
// rendered HTML, a reply, a poll question and a shared post. An edit that changes none of it sends no body.
const storedBodies = {
    ordinaryPost:
        '<p>Budget <strong>notes</strong> for <a href="https://example.org/plan">the plan</a></p>',
    renderedHtmlPost: '<p>First line<br />\nSecond line</p>\n<ul>\n<li>One</li>\n</ul>',
    reply: '<p>I agree with this.</p>',
    poll: '<p>Which day suits the review?</p>',
    sharedCourse: '<p>Please read chapter two before Friday.</p>',
};

test('the stored text of each kind of post is not sent back when nothing changed', () => {
    for (const [kind, stored] of Object.entries(storedBodies)) {
        const payload = buildActivityEditPayload({
            data: { content: stored, videoUrls: [] },
            isAuthor: true,
            isComment: kind === 'reply',
            editAttachments: [],
            includePoll: false,
            initialBody: { content: stored, videoUrls: [] },
        });

        assert.equal('content' in payload, false, kind);
    }
});

test('an edit to the stored text sends the body the editor holds', () => {
    const payload = buildActivityEditPayload({
        data: { content: '<p>Budget notes, revised</p>', videoUrls: [] },
        isAuthor: true,
        isComment: false,
        editAttachments: [],
        includePoll: false,
        initialBody: { content: storedBodies.ordinaryPost, videoUrls: [] },
    });

    assert.equal(payload.content, '<p>Budget notes, revised</p>');
});

test('a reply whose text is unchanged still sends its attachments but no body', () => {
    const payload = buildActivityEditPayload({
        data: { content: storedBodies.reply, videoUrls: [] },
        isAuthor: true,
        isComment: true,
        editAttachments: [attachment],
        includePoll: false,
        initialBody: { content: storedBodies.reply, videoUrls: [] },
    });

    assert.deepEqual(payload, { attachments: [attachment] });
});

test('a post whose body the editor does not offer sends no body, even when its topic changes', () => {
    // A Library or calendar card keeps its shortcode, so only its title, topic and theme are offered.
    for (const stored of [
        '[free-library-activity-card item_id="42"]',
        '[iarf-cal-activity-card event_id="5"]',
    ]) {
        const payload = buildActivityEditPayload({
            data: { content: stored, videoUrls: [], topic: 'Retitled' },
            isAuthor: true,
            isComment: false,
            editAttachments: [],
            includePoll: false,
            initialTopic: 'Budget review',
        });

        assert.equal('content' in payload, false, stored);
        assert.equal(payload.topic, 'Retitled');
    }
});

test('a video left as it was does not move or rewrite the text around it', () => {
    const video = 'https://youtu.be/dQw4w9WgXcQ';
    const unchanged = buildActivityEditPayload({
        data: { content: '<p>Watch this</p>', videoUrls: [video] },
        isAuthor: true,
        isComment: false,
        editAttachments: [],
        includePoll: false,
        initialBody: { content: '<p>Watch this</p>', videoUrls: [video] },
    });
    assert.equal('content' in unchanged, false);

    const removed = buildActivityEditPayload({
        data: { content: '<p>Watch this</p>', videoUrls: [] },
        isAuthor: true,
        isComment: false,
        editAttachments: [],
        includePoll: false,
        initialBody: { content: '<p>Watch this</p>', videoUrls: [video] },
    });
    assert.equal(removed.content, '<p>Watch this</p>');
});

test('plain line breaks in a stored post become the paragraphs the page shows', () => {
    assert.equal(
        storedTextForEditor('First line\r\nsecond line\r\n\r\nA <b>new</b> paragraph\n'),
        '<p>First line<br>second line</p><p>A <b>new</b> paragraph</p>',
    );
    assert.equal(storedTextForEditor('One<br />\nTwo'), '<p>One<br />Two</p>');
});

test('line breaks between blocks are kept as they are, and breaks between words are written out', () => {
    const blocks = '<p>One</p>\n\n<ul>\n<li>Two</li>\n</ul>\n<p>\nThree</p>';
    assert.equal(storedTextForEditor(blocks), blocks);
    assert.equal(
        storedTextForEditor(
            '<p>One\ntwo <a href="https://example.test">three</a>\nfour</p>\n<p>Five</p>',
        ),
        '<p>One<br>two <a href="https://example.test">three</a><br>four</p>\n<p>Five</p>',
    );
    assert.equal(
        storedTextForEditor('<h2>Title</h2>\nOne\n\nTwo'),
        '<h2>Title</h2>\nOne<br><br>Two',
    );
});

test('a post without line breaks, or with preformatted text, opens as it is stored', () => {
    for (const stored of ['', 'One line', '<p>One</p><p>Two</p>', '<pre>a\n  b</pre>\ntext'])
        assert.equal(storedTextForEditor(stored), stored);
});
