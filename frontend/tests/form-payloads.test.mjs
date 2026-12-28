import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    postActivityEdit,
    postActivityFromComposer,
    postActivityFromFeed,
    postActivityReply,
    postGroupTopic,
} from '../src/features/activity/utils/activityCreateRequest.ts';
import { opinionPollRequest } from '../src/features/polls/opinionPoll.ts';
import {
    postMessageEdit,
    postPrivateMessage,
    postThreadSubject,
} from '../src/api/messagingRequests.ts';
import { rosterContainerPayload } from '../src/features/groups/components/roster/containerSettingsPayload.ts';
import {
    buildContactCreate,
    buildContactPatch,
    emptyContactForm,
} from '../src/features/groups/contacts/contactPatch.ts';
import { buildQuickAddInput } from '../src/features/groups/contacts/quickAddInput.ts';
import { eventWritePayload } from '../src/features/groups/utils/eventWritePayload.ts';
import { personalMeetingPayload } from '../src/features/directory/components/member-tabs/personalMeetingPayload.ts';
import {
    emptyMeetingEditor,
    meetingDraftPayload,
} from '../src/features/groups/components/meetings/drafts/meetingDraftValues.ts';
import {
    changedSettingsPayload,
    forumThemesPayload,
    meetingFolderPayload,
    meetingsIntroPayload,
} from '../src/features/groups/components/groupSettingsPayload.ts';

// Each form's request is checked against the fixture the server test reads too
// (tests/fixtures/form-payloads). The recorder stands in for the HTTP client: it keeps the
// method, route and body that the real mapper sends, after a JSON round trip.
const loadFixture = (name) =>
    JSON.parse(
        readFileSync(
            new URL(`../../tests/fixtures/form-payloads/${name}.json`, import.meta.url),
            'utf8',
        ),
    );

function recordingClient() {
    const calls = [];
    return {
        calls,
        post(url, body, config) {
            const call = {
                method: 'POST',
                route: `/${url}`,
                body: JSON.parse(JSON.stringify(body)),
            };
            if (config?.headers) call.headers = { ...config.headers };
            calls.push(call);
            return Promise.resolve({ data: {} });
        },
    };
}

// The form state behind each activity post case, as the composer holds it.
const composerStates = {
    'post with everything filled in': {
        content: "<p>Zażółć gęślą jaźń: it's a \\ test &lt;b&gt; 😀</p>\n<p>Druga linia</p>",
        tags: ['Zażółć', 'governance'],
        title: "Zażółć gęślą jaźń: it's a \\ test 😀",
        theme: 'governance',
        notification_subject: "Nowy wpis: it's \\ 😀",
        notification_audience: { mode: 'only', user_ids: [3, 5] },
        attachments: [
            {
                attachment_id: 17,
                url: 'https://example.test/files/diagram.svg',
                name: 'diagram.svg',
            },
        ],
    },
    'post with only what the feed leaves: no theme, subject or audience': {
        content: '<p>Czy to działa?</p>',
        tags: [],
        title: '',
        theme: '',
    },
    'title typed with a less-than sign': {
        content: '<p>Stan grupy</p>',
        tags: [],
        title: 'Stan < 5 osób',
        theme: '',
    },
};

// The reply form's state: the root and the post it answers, and the optional fields.
const replyStates = {
    'reply in a group topic with an attachment and an audience': {
        content: "<p>Odpowiedź: it's \\ 😀 &lt;3</p>",
        rootId: 1201,
        targetId: 1204,
        rootComponent: 'groups',
        attachments: [
            { attachment_id: 18, url: 'https://example.test/files/notes.pdf', name: 'notatki.pdf' },
        ],
        notificationSubject: "Re: it's \\ 😀",
        notificationAudience: { mode: 'except', user_ids: [7] },
    },
    'reply to the post itself with the optional fields left empty': {
        content: '<p>Dziękuję!</p>',
        rootId: 1201,
        targetId: 1201,
        rootComponent: 'activity',
        attachments: [],
        notificationSubject: '',
        notificationAudience: null,
    },
};

// The edit form's values for the post being edited (id 1204), as the editor opens it.
const editOptions = {
    isAuthor: true,
    isComment: false,
    initialBody: { content: '<p>Stary wpis</p>', videoUrls: [] },
    includePoll: false,
    initialTopic: 'Stary temat',
};
const editStates = {
    'edit changes the text, the topic, the tags and the theme': {
        ...editOptions,
        data: {
            content: "<p>Poprawiony wpis: it's \\ 😀</p>",
            topic: "Nowy temat: Zażółć & it's \\ 😀",
            tags: 'Zażółć, governance',
            theme: 'governance',
        },
        editAttachments: [
            {
                attachment_id: 17,
                url: 'https://example.test/files/diagram.svg',
                name: 'diagram.svg',
            },
        ],
    },
    'edit empties the topic, the tags and the theme': {
        ...editOptions,
        data: { content: '<p>Bez tematu.</p>', topic: '', tags: [], theme: '' },
        editAttachments: [],
    },
};

// A new topic in a group discussion, as the discussion page's composer holds it.
const groupTopicStates = {
    'new topic in a group with a title, a theme, tags and an audience': {
        content: "<p>Zażółć gęślą jaźń: it's a \\ test 😀</p>",
        tags: ['Zażółć', 'governance'],
        title: "Zażółć gęślą jaźń: it's a \\ test 😀",
        theme: 'governance',
        attachments: [],
        notification_subject: "Nowy temat: it's \\ 😀",
        notification_audience: { mode: 'only', user_ids: [3] },
    },
    'new topic in a group with only a title and text': {
        content: '<p>Pierwszy temat.</p>',
        tags: [],
        title: 'Pierwszy temat',
        theme: '',
    },
};

// A poll posted as an activity. The composer builds the poll object from the prepared
// question and options and the form's settings, and the question is the topic title when
// the form has no title of its own.
const pollStates = {
    'poll with several choices, a limit and votes that can change': {
        post: {
            content: '<p>Wybierz do dwóch opcji.</p>',
            tags: ['ankieta'],
            title: "Która opcja? it's \\ 😀",
            theme: '',
            attachments: [],
        },
        prepared: {
            question: "Która opcja? it's \\ 😀",
            options: ['Zażółcić', 'Tak & nie', 'Nie, nie wiem'],
        },
        settings: {
            is_anonymous: false,
            is_multiple: true,
            max_choices: '2',
            allow_vote_change: true,
        },
    },
    'anonymous single-choice poll, where the form leaves the limit at zero': {
        post: {
            content: '<p>Anonimowo.</p>',
            tags: [],
            title: 'Anonimowe pytanie',
            theme: '',
            attachments: [],
        },
        prepared: { question: 'Anonimowe pytanie', options: ['Tak', 'Nie'] },
        settings: {
            is_anonymous: true,
            is_multiple: false,
            max_choices: '',
            allow_vote_change: true,
        },
    },
    'poll option typed with words in angle brackets': {
        post: {
            content: '<p>Pytanie z opcją.</p>',
            tags: [],
            title: 'Pytanie z opcją',
            theme: '',
            attachments: [],
        },
        prepared: { question: 'Pytanie z opcją', options: ['Tak', 'Nie <wiem>'] },
        settings: {
            is_anonymous: false,
            is_multiple: false,
            max_choices: '',
            allow_vote_change: false,
        },
    },
};

const fixture = loadFixture('activity-post');
for (const fixtureCase of fixture.cases) {
    const state = composerStates[fixtureCase.name];
    const expected = [{ method: fixture.method, route: fixture.route, body: fixtureCase.body }];

    test(`activity post from the composer: ${fixtureCase.name}`, async () => {
        const client = recordingClient();
        await postActivityFromComposer(client, state);
        assert.deepEqual(client.calls, expected);
    });

    test(`activity post from the feed view: ${fixtureCase.name}`, async () => {
        const client = recordingClient();
        await postActivityFromFeed(client, state, { activeTopic: null, activeTheme: null });
        assert.deepEqual(client.calls, expected);
    });
}

const replyFixture = loadFixture('activity-reply');
for (const fixtureCase of replyFixture.cases) {
    test(`activity reply: ${fixtureCase.name}`, async () => {
        const client = recordingClient();
        await postActivityReply(client, replyStates[fixtureCase.name]);
        assert.deepEqual(client.calls, [
            { method: replyFixture.method, route: replyFixture.route, body: fixtureCase.body },
        ]);
    });
}

const editFixture = loadFixture('activity-post-edit');
for (const fixtureCase of editFixture.cases) {
    test(`activity edit: ${fixtureCase.name}`, async () => {
        const client = recordingClient();
        await postActivityEdit(client, 1204, editStates[fixtureCase.name]);
        assert.deepEqual(client.calls, [
            {
                method: editFixture.method,
                route: editFixture.route.replace('{id}', '1204'),
                body: fixtureCase.body,
            },
        ]);
    });
}

const groupFixture = loadFixture('discussion-topic');
for (const fixtureCase of groupFixture.cases) {
    test(`discussion topic in a group: ${fixtureCase.name}`, async () => {
        const client = recordingClient();
        await postGroupTopic(client, groupTopicStates[fixtureCase.name], {
            groupId: 12,
            activeTopic: null,
            activeTheme: null,
        });
        assert.deepEqual(client.calls, [
            { method: groupFixture.method, route: groupFixture.route, body: fixtureCase.body },
        ]);
    });
}

const pollFixture = loadFixture('discussion-poll');
for (const fixtureCase of pollFixture.cases) {
    test(`poll in a post: ${fixtureCase.name}`, async () => {
        const state = pollStates[fixtureCase.name];
        const client = recordingClient();
        await postActivityFromComposer(client, {
            ...state.post,
            type: 'poll',
            poll: opinionPollRequest(state.prepared, state.settings),
        });
        assert.deepEqual(client.calls, [
            { method: pollFixture.method, route: pollFixture.route, body: fixtureCase.body },
        ]);
    });
}

test('the feed view sends the theme from the URL when the form leaves its theme empty', async () => {
    const client = recordingClient();
    await postActivityFromFeed(
        client,
        { content: '<p>Czy to działa?</p>', tags: [], title: '', theme: '' },
        { activeTopic: null, activeTheme: 'governance' },
    );
    assert.equal(client.calls[0].body.theme, 'governance');
});

test('the feed view sends the theme the form chose over the one in the URL', async () => {
    const client = recordingClient();
    await postActivityFromFeed(
        client,
        { content: '<p>Czy to działa?</p>', tags: [], title: '', theme: 'health' },
        { activeTopic: null, activeTheme: 'governance' },
    );
    assert.equal(client.calls[0].body.theme, 'health');
});

// The message forms' states, as the composer, the thread and the conversation header hold them.
// Each case the app can send must produce the fixture's body exactly.
const messageKey = '2c1f0a9e-6b3d-4e7a-9f10-8d2c5b6a7e41';
const replyKey = '7d4e2b19-0a6c-4f35-8e21-b9c3d5f7a102';
const messageSendStates = {
    'new conversation with two recipients': {
        content: 'Dzień dobry, Anno.\nDo zobaczenia w czwartek.',
        idempotencyKey: messageKey,
        destination: { recipients: [3, 4] },
    },
    'reply to a conversation': {
        content: 'Zgoda, wrzucam plik.',
        idempotencyKey: replyKey,
        destination: { threadId: 57 },
    },
    'attachment-only reply': {
        content: '',
        idempotencyKey: replyKey,
        attachmentId: 9001,
        destination: { threadId: 57 },
    },
    'markup kept by the content filter': {
        content: '<p>Hi <strong>there</strong></p>',
        idempotencyKey: messageKey,
        destination: { recipients: [3] },
    },
};
// The form never sends a null or textual conversation id, so these cases are server-only.
const messageSendNotFromApp = new Set([
    'new conversation with id null',
    'conversation id sent as text',
]);
const messageEditStates = {
    'attachment cleared': { content: 'Bez załącznika', attachment: null },
    'attachment set': { content: 'Plik w załączniku', attachment: { attachmentId: 9001 } },
};
// The edit always sends attachment_id (null when there is none), so a body without it is server-only.
const messageEditNotFromApp = new Set(['text changed']);
const messageSubjectStates = { 'conversation renamed': 'Sprawy ogrodu', 'name cleared': '' };

async function checkMessageCases(name, states, notFromApp, send) {
    const fixture = loadFixture(name);
    let checked = 0;
    for (const c of fixture.cases) {
        if (c.expect.status !== 200) continue; // refusals are checked on the server only
        if (!(c.name in states)) {
            assert.ok(
                notFromApp.has(c.name),
                `${name} / ${c.name}: no form state, and not marked as never sent`,
            );
            continue;
        }
        const client = recordingClient();
        await send(client, states[c.name]);
        const id = c.url?.id ?? 57;
        const route = fixture.route.replace('{id}', id);
        const expected = { method: fixture.method, route, body: c.body };
        if (name === 'messages-send')
            expected.headers = { 'Idempotency-Key': c.body.idempotency_key };
        assert.deepEqual(client.calls, [expected], `${name} / ${c.name}`);
        checked += 1;
    }
    assert.ok(checked > 0, `${name}: no case was checked`);
}

test('private message sends match the messaging fixture', async () => {
    await checkMessageCases(
        'messages-send',
        messageSendStates,
        messageSendNotFromApp,
        (client, state) => postPrivateMessage(client, state),
    );
});

test('private message edits match the messaging fixture', async () => {
    await checkMessageCases(
        'messages-update',
        messageEditStates,
        messageEditNotFromApp,
        (client, state) => postMessageEdit(client, 57, state),
    );
});

test('conversation renames match the messaging fixture', async () => {
    await checkMessageCases(
        'messages-thread-subject',
        messageSubjectStates,
        new Set(),
        (client, subject) => postThreadSubject(client, 57, subject),
    );
});

// The group settings tabs. Each save posts the body built here to the settings route; the route
// itself is fixed in api/groups.ts, so this checks the bodies.
const groupSettingsStates = {
    'meeting intro saved': () => meetingsIntroPayload('Schůzky: pondělí v 18.00, na Zoomu.'),
    'meeting folder saved': () => meetingFolderPayload('f-1Ab', 'Spotkania'),
    'meeting folder cleared': () => meetingFolderPayload('', undefined),
    'forum themes saved': () =>
        forumThemesPayload([
            { slug: 'ogrod', label: 'Ogród', color: '#2f7d4f', description: 'Rośliny i ziemia' },
        ]),
    'general settings changed': () =>
        changedSettingsPayload(
            {
                name: 'Skupina Ogród',
                description: 'Opis skupiny',
                status: 'hidden',
                features: { forum: true, meetings: false },
                task_settings: { feed_widget_enabled: true, preview_count: 5 },
            },
            { name: true, description: false, status: true, features: true, task_settings: true },
        ),
};

test('group settings tab bodies match the settings fixture', () => {
    const fixture = loadFixture('groups-settings');
    let checked = 0;
    for (const c of fixture.cases) {
        if (c.expect.status !== 200) continue; // refusals are checked on the server only
        assert.ok(c.name in groupSettingsStates, `groups-settings / ${c.name}: no tab state`);
        assert.deepEqual(JSON.parse(JSON.stringify(groupSettingsStates[c.name]())), c.body, c.name);
        checked += 1;
    }
    assert.ok(checked > 0, 'no group settings case was checked');
});

// The personal meeting form, as its request is built from the form's fields.
const personalKey = '5e8d2f10-7c3a-4b9e-8f61-2a7d9c4e0b13';
const personalFirstKey = 'b41c7e90-2d5f-4a86-9e13-6f0a8c2d7b55';
const personalStates = {
    'zoom generated, with agenda and participants': () =>
        personalMeetingPayload(
            {
                title: 'Przegląd planu na kwartał',
                description: 'Krótki przegląd',
                agenda: '1. Cele',
                timezone: 'Europe/Warsaw',
                duration: 60,
                joinUrl: '',
                generateZoom: true,
            },
            '2027-01-14T17:00:00Z',
            [{ id: '3' }, { id: 5 }, { id: 9 }],
            9,
            personalKey,
        ),
    'join link instead of Zoom': () =>
        personalMeetingPayload(
            {
                title: 'Szybka rozmowa',
                description: '',
                agenda: '',
                timezone: 'Europe/Warsaw',
                duration: 30,
                joinUrl: 'https://zoom.example.test/j/123',
                generateZoom: false,
            },
            '2027-01-15T09:30:00Z',
            [],
            9,
            personalFirstKey,
        ),
    'title only': () =>
        personalMeetingPayload(
            {
                title: 'Krótkie spotkanie',
                description: '',
                agenda: '',
                timezone: 'Europe/Warsaw',
                duration: 60,
                joinUrl: '',
                generateZoom: false,
            },
            '2027-01-16T12:00:00Z',
            [],
            9,
            personalFirstKey,
        ),
};

// The group meeting draft: the editor's defaults, with the values each case changes.
const draftKey = '5e8d2f10-7c3a-4b9e-8f61-2a7d9c4e0b13';
const draftValues = (changes) => ({
    // A group with a connected Drive folder, as the fixture records it.
    ...emptyMeetingEditor(undefined, 'gdrive'),
    timezone: 'Europe/Warsaw',
    ...changes,
});
const draftStates = {
    'draft with the form defaults': () => ({
        ...meetingDraftPayload(draftValues({})),
        idempotency_key: draftKey,
    }),
    'draft scheduled for a date': () => ({
        ...meetingDraftPayload(
            draftValues({
                title: 'Plan kwartału',
                description: 'Krótki przegląd',
                start_at: '2027-01-14T17:00:00.000Z',
                schedule_mode: 'date',
                storage_provider: 'local',
                calendar_audience: 'public',
                notification_audience: 'selected',
                notification_subject: 'Spotkanie: plan kwartału',
            }),
        ),
        idempotency_key: draftKey,
    }),
    'draft for a poll': () => ({
        ...meetingDraftPayload(
            draftValues({
                title: 'Termin spotkania',
                schedule_mode: 'poll',
                poll: {
                    poll_options: ['Wtorek', 'Środa'],
                    settings: { require_login: false, allow_vote_editing: true },
                },
            }),
        ),
        idempotency_key: draftKey,
    }),
};

// Each form state must produce the body the meetings fixture holds; refusals are checked on the server only.
test('personal meeting bodies match the meetings fixture', () => {
    const fixture = loadFixture('meetings-personal');
    let checked = 0;
    for (const c of fixture.cases) {
        if (c.expect.status !== 200) continue;
        assert.ok(c.name in personalStates, `meetings-personal / ${c.name}: no form state`);
        assert.deepEqual(JSON.parse(JSON.stringify(personalStates[c.name]())), c.body, c.name);
        checked += 1;
    }
    assert.ok(checked > 0, 'no personal meeting case was checked');
});

test('group meeting draft bodies match the meetings fixture', () => {
    const fixture = loadFixture('meetings-draft');
    let checked = 0;
    for (const c of fixture.cases) {
        if (c.expect.status !== 200) continue;
        assert.ok(c.name in draftStates, `meetings-draft / ${c.name}: no form state`);
        assert.deepEqual(JSON.parse(JSON.stringify(draftStates[c.name]())), c.body, c.name);
        checked += 1;
    }
    assert.ok(checked > 0, 'no draft case was checked');
});

// The calendar event form, with the modal's defaults and the values each state changes.
const eventBase = {
    title: 'Spotkanie wspólnoty',
    image_id: 0,
    image_url: '',
    description: 'Krótki opis',
    start_date: '2027-01-14T17:00',
    end_date: '2027-01-14T18:00',
    event_timezone: 'Europe/Warsaw',
    has_sessions: false,
    sessions: [],
    location_type: 'online',
    location_detail: '',
    online_link: 'https://meet.example.test/room',
    online_link_pending: false,
    country: '',
    requires_registration: false,
    registration_link: '',
    registration_deadline: '',
    ask_attendance: false,
    is_recurring: false,
    recurrence_type: 'weekly',
    recurrence_end_type: 'on_date',
    recurrence_end_date: '',
    recurrence_occurrences: 1,
    organiser_type: 'member_group',
    organiser_detail: '',
    category_id: 3,
    group_reminder_choice: '',
    content_language: 'pl',
};
const eventLanguages = {
    default: 'pl',
    languages: [
        { code: 'pl', name: 'Polski' },
        { code: 'en', name: 'English' },
    ],
};
const eventValues = (changes) => ({ ...eventBase, ...changes });
// What the browser's own controls hold: a select's value is text.
const eventByHand = { organiser_detail: 'Grupa', category_id: '3' };
// Bodies the calendar's own scripts, wp-admin, courses and meetings send: the server test checks them.
const sentElsewhere =
    /^(calendar form|admin list|course publication|meeting calendar|null |local text with seconds|worship series publication|restore one cancelled)/;
const eventCreateStates = {
    'online event with the form defaults': () =>
        eventWritePayload(eventValues({}), 7, eventLanguages, false, false),
    'online event that asks who is coming': () =>
        eventWritePayload(eventValues({ ask_attendance: true }), 7, eventLanguages, false, false),
    'physical event with registration': () =>
        eventWritePayload(
            eventValues({
                title: 'Warsztaty',
                location_type: 'physical',
                location_detail: 'Sala parafialna',
                online_link: '',
                requires_registration: true,
                registration_link: 'https://forms.example.test/zapis',
                registration_deadline: '2027-01-10T12:00',
            }),
            7,
            eventLanguages,
            false,
            false,
        ),
    'recurring event ending after a number of occurrences': () =>
        eventWritePayload(
            eventValues({
                is_recurring: true,
                recurrence_type: 'weekly',
                recurrence_end_type: 'after_occurrences',
                recurrence_occurrences: 6,
            }),
            7,
            eventLanguages,
            false,
            false,
        ),
    'recurring event ending on a date': () =>
        eventWritePayload(
            eventValues({
                is_recurring: true,
                recurrence_type: 'monthly',
                recurrence_end_type: 'on_date',
                recurrence_end_date: '2027-06-30',
            }),
            7,
            eventLanguages,
            false,
            false,
        ),
    'event with sessions': () =>
        eventWritePayload(
            eventValues({
                has_sessions: true,
                sessions: [
                    {
                        title: 'Sesja 1',
                        start_date: '2027-02-01T10:00',
                        end_date: '2027-02-01T11:00',
                    },
                ],
            }),
            7,
            null,
            false,
            false,
        ),
    'React form, online event with every optional value empty': () =>
        eventWritePayload(
            eventValues({ ...eventByHand, end_date: '', content_language: '' }),
            7,
            eventLanguages,
            false,
            false,
        ),
    'React form, multi-session event without a start date and a session without an end': () =>
        eventWritePayload(
            eventValues({
                ...eventByHand,
                start_date: '',
                end_date: '',
                has_sessions: true,
                sessions: [
                    {
                        title: 'Sesja 1',
                        start_date: '2027-02-01T10:00',
                        end_date: '2027-02-01T11:00',
                    },
                    { title: 'Sesja 2', start_date: '2027-02-08T10:00', end_date: '' },
                ],
            }),
            7,
            eventLanguages,
            false,
            false,
        ),
    'React form, biweekly series with the count sent as text': () =>
        eventWritePayload(
            eventValues({
                ...eventByHand,
                is_recurring: true,
                recurrence_type: 'biweekly',
                recurrence_end_type: 'after_occurrences',
                recurrence_occurrences: '8',
            }),
            7,
            eventLanguages,
            false,
            false,
        ),
    'React form, triweekly series ending on a date': () =>
        eventWritePayload(
            eventValues({
                ...eventByHand,
                is_recurring: true,
                recurrence_type: 'triweekly',
                recurrence_end_type: 'on_date',
                recurrence_end_date: '2027-06-30',
            }),
            7,
            eventLanguages,
            false,
            false,
        ),
};
const eventUpdateStates = {
    'React form, edit of a multi-session event keeping the session ids': () =>
        eventWritePayload(
            eventValues({
                ...eventByHand,
                title: 'Cykl warsztatów (zmiana)',
                start_date: '',
                end_date: '',
                has_sessions: true,
                sessions: [
                    {
                        id: 41,
                        title: 'Sesja 1',
                        start_date: '2027-02-01T10:00',
                        end_date: '2027-02-01T11:00',
                    },
                    { title: 'Sesja 2', start_date: '2027-02-08T10:00', end_date: '' },
                ],
                content_language: '',
            }),
            7,
            eventLanguages,
            true,
            true,
        ),
    'edit the title and place': () =>
        eventWritePayload(
            eventValues({
                title: 'Spotkanie wspólnoty (zmiana)',
                location_type: 'physical',
                location_detail: 'Sala 2',
                online_link: '',
            }),
            7,
            eventLanguages,
            true,
            false,
        ),
    'edit with a content language change': () =>
        eventWritePayload(eventValues({ content_language: 'en' }), 7, eventLanguages, true, true),
};

// Each successful fixture case must be a form state; refusals are server-only checks (the app never sends them).
function checkBodyCases(name, fixture, states) {
    let checked = 0;
    for (const c of fixture.cases) {
        if (!(c.name in states)) {
            assert.ok(
                c.expect.status !== 200 || sentElsewhere.test(c.name),
                `${name} / ${c.name}: a successful case has no form state`,
            );
            continue;
        }
        assert.deepEqual(
            JSON.parse(JSON.stringify(states[c.name]())),
            c.body,
            `${name} / ${c.name}`,
        );
        checked += 1;
    }
    return checked;
}

test('calendar event create bodies match the create fixture', () => {
    assert.ok(
        checkBodyCases(
            'calendar-events-create',
            loadFixture('calendar-events-create'),
            eventCreateStates,
        ) > 0,
    );
});

test('an event picture is sent by its library ID when uploaded, and by its URL when chosen from the library', () => {
    const uploaded = eventWritePayload(
        eventValues({ image_id: 701, image_url: '' }),
        7,
        eventLanguages,
        false,
        false,
    );
    assert.equal(uploaded.image_id, 701);
    assert.equal(uploaded.image_url, '');

    const chosen = eventWritePayload(
        eventValues({ image_id: 0, image_url: 'https://example.test/uploads/retreat.jpg' }),
        7,
        eventLanguages,
        true,
        false,
    );
    assert.equal(chosen.image_id, 0);
    assert.equal(chosen.image_url, 'https://example.test/uploads/retreat.jpg');
});

test('calendar event update bodies match the update fixture', () => {
    assert.ok(
        checkBodyCases(
            'calendar-events-update',
            loadFixture('calendar-events-update'),
            eventUpdateStates,
        ) > 0,
    );
});

// The group contact forms: the create builders and the edit builder, with the values each state changes.
const contactPerson = (changes = {}) => ({ ...emptyContactForm('person'), ...changes });
const contactCreateStates = {
    'person from the form with details': () =>
        buildContactCreate(
            contactPerson({
                display_name: 'Anna Kowalska',
                stage: 'contacted',
                location: 'Kraków',
                country: 'Polska',
                emails: [{ email: 'anna@example.test', label: 'praca', is_primary: true }],
                phones: [{ number: '+48 600 100 200', label: 'komórka' }],
                labels: [3],
                level: 5,
                languages: ['pl', 'en'],
                next_step: 'Zadzwonić po Wielkanocy',
                next_step_due: '2027-04-01',
            }),
            1,
        ),
    'organisation under a parent': () =>
        buildContactCreate(
            {
                ...emptyContactForm('organisation'),
                display_name: 'Fundacja Przykład',
                stage: 'identified',
                parent: { id: 4, display_name: 'Sieć' },
            },
            null,
        ),
    'quick add with a new organisation and a first entry': () =>
        buildQuickAddInput(
            {
                name: 'Piotr Nowak',
                organisation: { create: 'Parafia św. Anny' },
                where: 'Konferencja',
                date: '2027-01-12',
                note: 'Umówić się na lunch',
                level: null,
            },
            null,
        ),
    'quick add for an existing organisation at a level': () =>
        buildQuickAddInput(
            {
                name: 'Ewa Zając',
                organisation: { existing: { id: 9, display_name: 'Stowarzyszenie' } },
                where: '',
                date: '2027-01-13',
                note: '',
                level: 5,
            },
            1,
        ),
};
const contactOriginal = contactPerson({
    display_name: 'Anna Kowalska',
    stage: 'contacted',
    location: '',
});
const contactPatchStates = {
    'change the location only': () =>
        buildContactPatch(contactOriginal, { ...contactOriginal, location: 'Kraków' }),
    'clear the next step due date': () =>
        buildContactPatch(
            { ...contactOriginal, next_step_due: '2027-04-01' },
            { ...contactOriginal, next_step_due: '' },
        ),
};

test('group contact create bodies match the create fixture', () => {
    assert.ok(
        checkBodyCases('contacts-create', loadFixture('contacts-create'), contactCreateStates) > 0,
    );
});

test('group contact edit bodies match the update fixture', () => {
    assert.ok(
        checkBodyCases('contacts-update', loadFixture('contacts-update'), contactPatchStates) > 0,
    );
});

// The member profile and notification writes. These states copy the call shapes of updateMemberProfile
// (api/members.ts) and updateNotificationPrefs (api/common.ts) and their callers; the app builds them inline.
const profileStates = {
    'profile fields with visibility and tokens': () => ({
        fields: { bio: 'Krótko o mnie', city: 'Kraków' },
        visibility: { bio: 'members' },
        catalogue_revision: 'af26fc9f0d9e65175b51dcf1f6129678d3bf451bdce229287bb65dec207a6be1',
        native_signature: 'ef89fa862b6f793c1a4915c4616d87c50086d46ba4791cc978412fb184c91c5f',
    }),
    'profile fields without tokens': () => ({ fields: { bio: 'Krótko o mnie' } }),
};
const notificationStates = {
    'network digest set to weekly': () => ({ network_digest_frequency: 'weekly' }),
    'comment view set to threaded': () => ({ comment_view_mode: 'threaded' }),
    'course notification set': () => ({ courses: { 12: 'immediate' } }),
    'group email set to inherit': () => ({ groups: { 7: { email_frequency: 'inherit' } } }),
    'group push set to inherit': () => ({ groups: { 7: { push_enabled: null } } }),
};

test('member profile bodies match the profile fixture', () => {
    assert.ok(checkBodyCases('member-profile', loadFixture('member-profile'), profileStates) > 0);
});

test('notification preference bodies match the notifications fixture', () => {
    assert.ok(
        checkBodyCases('notifications', loadFixture('notifications'), notificationStates) > 0,
    );
});

// The roster container form: the payload the modal builds from its values and roles.
const containerBase = {
    name: 'Dyżury',
    container_type: 'schedule',
    period_type: 'weekly',
    item_name_singular: 'Item',
    item_name_plural: 'Items',
    name_field_label: 'Title',
    role_fields: ['Host'],
    guest_role_map: '',
    guest_start_date: '',
    guest_end_date: '',
    one_per_weekend: false,
    enable_courses: false,
    notify_on_submission: false,
    enable_sharing: false,
    regenerate_token: false,
    contact_email: '',
    reminder_hours_before: 24,
};
const containerRoles = [{ value: 'Host' }];
const containerValues = (changes = {}) => ({ ...containerBase, ...changes });
const rosterStates = {
    'schedule without a contact e-mail': () =>
        rosterContainerPayload(containerValues({ period_type: 'weekly' }), containerRoles),
    'schedule with a contact e-mail and guest window': () =>
        rosterContainerPayload(
            containerValues({
                contact_email: 'duty@example.test',
                guest_start_date: '2027-03-01',
                guest_end_date: '2027-03-31',
            }),
            containerRoles,
        ),
    'duty roster on a weekly cadence': () =>
        rosterContainerPayload(
            containerValues({
                container_type: 'duty_roster',
                period_type: 'weekly',
                contact_email: 'duty@example.test',
            }),
            containerRoles,
        ),
    'duty roster on a monthly cadence': () =>
        rosterContainerPayload(
            containerValues({ container_type: 'roster', period_type: 'monthly' }),
            containerRoles,
        ),
};

test('roster container create bodies match the create fixture', () => {
    assert.ok(
        checkBodyCases(
            'roster-containers-create',
            loadFixture('roster-containers-create'),
            rosterStates,
        ) > 0,
    );
});

test('roster container save bodies match the update fixture', () => {
    assert.ok(
        checkBodyCases(
            'roster-containers-update',
            loadFixture('roster-containers-update'),
            rosterStates,
        ) > 0,
    );
});

// The scheduling poll create, as PollCreateModal builds its body: groupId is 0 for a poll outside any group.
const schedulerPollOptions = () => [
    {
        value: '2027-01-12T18:00:00+01:00',
        label: 'wtorek 18:00',
        start_at: '2027-01-12T18:00:00+01:00',
    },
];
const schedulerPollSettings = {
    require_login: false,
    allow_vote_editing: true,
    timezone: 'Europe/Warsaw',
};
const schedulerPollStates = {
    'poll in a group': () => ({
        title: 'Termin spotkania',
        description: '',
        poll_options: schedulerPollOptions(),
        bp_group_id: 7,
        settings: schedulerPollSettings,
    }),
    'poll outside any group': () => ({
        title: 'Termin spotkania',
        description: '',
        poll_options: schedulerPollOptions(),
        bp_group_id: 0,
        settings: schedulerPollSettings,
    }),
};

test('scheduling poll create bodies match the polls fixture', () => {
    assert.ok(checkBodyCases('polls-create', loadFixture('polls-create'), schedulerPollStates) > 0);
});

// The group page form, as createGroupPage and updateGroupPage send it (the slug is left out when blank).
const groupPageRevision = 'b9c84442e8659310c4e83f79990f72f18dd29f36aa4ac8aa2a127dde03c5232c';
const groupPage = {
    title: 'Zasady współpracy',
    content: '<p>Krótki tekst.</p>',
    code_mode: false,
    parent_id: 0,
    page_type: 'standard',
    custom_link: '',
    status: 'publish',
};
const groupPageStates = {
    'standard page as a draft': () => ({ ...groupPage, status: 'draft' }),
    'standard page with a navigation slug': () => ({ ...groupPage, navigation_slug: 'zasady' }),
    'link page': () => ({
        ...groupPage,
        page_type: 'link',
        custom_link: 'https://example.test/strona',
        content: '',
    }),
};
const groupPageSaveStates = {
    'page saved with a new title': () => ({
        ...groupPage,
        title: 'Zasady współpracy (2027)',
        expected_revision: groupPageRevision,
    }),
    'page saved with a navigation slug': () => ({
        ...groupPage,
        navigation_slug: 'zasady',
        expected_revision: groupPageRevision,
    }),
};

test('group page create bodies match the create fixture', () => {
    assert.ok(
        checkBodyCases('group-pages-create', loadFixture('group-pages-create'), groupPageStates) >
            0,
    );
});

test('group page save bodies match the update fixture', () => {
    assert.ok(
        checkBodyCases(
            'group-pages-update',
            loadFixture('group-pages-update'),
            groupPageSaveStates,
        ) > 0,
    );
});

// The course wizard: the defaults its form starts from (courseBasic defaults in CourseWizard/index.tsx),
// as prepareDraftCoursePayload passes them on. The states copy those shapes; the wizard builds them inline.
const courseDefaults = {
    title: '',
    description: '',
    type: 'live',
    status: 'draft',
    image_url: '',
    cover_mode: 'fixed',
    header_layout: 'immersive',
    header_image_fit: 'contain',
    image_attachment_id: 0,
    image_thumbnail_path: '',
    image_position: { x: 50, y: 50 },
    catalogue_image_url: '',
    catalogue_image_attachment_id: 0,
    catalogue_image_thumbnail_path: '',
    catalogue_image_position: { x: 50, y: 50 },
    access_mode: 'members',
    show_in_library: false,
    public_preview: false,
    units_open: 'all',
    hour_before_reminder: false,
    is_completed: false,
    max_enrollment: 0,
    notify_participants: true,
    recording_plan: 'unspecified',
    timezone: 'Europe/Warsaw',
    source_language: 'en',
    manager_user_id: 5,
    contributors: [],
    organisers: [
        {
            library_author_id: 61,
            role: 'organiser',
            name: 'Free Religion Institute',
            display_name: '',
            sort_order: 0,
            grant_access: false,
            receive_notifications: false,
        },
    ],
};
const courseCreateStates = {
    'new course with the wizard defaults': () => ({ ...courseDefaults, title: 'Kurs próbny' }),
    'series in members access': () => ({
        ...courseDefaults,
        title: 'Seria o kwestiach wiary',
        type: 'series',
        access_mode: 'members',
    }),
    'capped course listed in the library': () => ({
        ...courseDefaults,
        title: 'Warsztat z ograniczonym miejscem',
        max_enrollment: 20,
        show_in_library: true,
    }),
};
const courseUpdateStates = {
    'draft course saved with the defaults': () => ({
        ...courseDefaults,
        title: 'Kurs próbny',
        expected_revision: 3,
    }),
};

// The lesson text save, as the page saver sends it: the hash is null while the text has no body yet.
const lessonBase = {
    title: 'Wprowadzenie',
    body: '<p>Witamy w kursie.</p>',
    syllabus_id: 4,
    expected_body_hash: 'a'.repeat(64),
    expected_revision: 2,
};
const lessonStates = {
    'text saved with its body hash': () => ({ ...lessonBase }),
    'text with no body yet': () => ({ ...lessonBase, body: '', expected_body_hash: null }),
};

test('course create bodies match the course create fixture', () => {
    assert.ok(
        checkBodyCases('courses-create', loadFixture('courses-create'), courseCreateStates) > 0,
    );
});

test('course save bodies match the course update fixture', () => {
    assert.ok(
        checkBodyCases('courses-update', loadFixture('courses-update'), courseUpdateStates) > 0,
    );
});

test('lesson text save bodies match the lesson fixture', () => {
    assert.ok(
        checkBodyCases('lesson-page-update', loadFixture('lesson-page-update'), lessonStates) > 0,
    );
});
