import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import {
    answerReplyGuestQuestion,
    createAskGuestAccess,
    refreshTopicGuests,
    type GuestAccessDeps,
    type GuestAccessThread,
} from '../src/features/activity/utils/guestAccessQuestion.ts';

interface MemberRow {
    id: number;
    slug: string;
    mention_name: string;
    admin?: boolean;
}

const members: MemberRow[] = [
    { id: 1, slug: 'ana', mention_name: 'ana' },
    { id: 2, slug: 'boss', mention_name: 'boss', admin: true },
];

/** BuddyPress lists a group's members, leaving out its administrators unless the request asks for them. */
function buddyPressApi(
    rows: MemberRow[],
    calls: Array<{ url: string; params: Record<string, unknown> }>,
) {
    return {
        get: async (url: string, config: { params: Record<string, unknown> }) => {
            calls.push({ url, params: config.params });
            const perPage = Number(config.params.per_page);
            const page = Number(config.params.page);
            const listed = rows.filter(
                (row) => config.params.exclude_admins === false || !row.admin,
            );
            return { data: listed.slice((page - 1) * perPage, page * perPage) };
        },
    };
}

const translate: GuestAccessDeps['translate'] = {
    __: (text) => text,
    sprintf: (format, ...values) => format.replace('%s', values.join(', ')),
};

function recorder(answer: boolean) {
    const questions: string[] = [];
    return {
        questions,
        confirm: async (options: { message: string }) => {
            questions.push(options.message);
            return answer;
        },
    };
}

const thread = (value: GuestAccessThread) => async (): Promise<GuestAccessThread> => value;

const failing = async (): Promise<GuestAccessThread> => {
    throw new Error('offline');
};

const mention = (id: string, label: string) =>
    `<span class="mention" data-type="mention" data-id="${id}" data-label="${label}">@${label}</span>`;

test('the member lookup includes administrators, so a mentioned administrator causes no question', async () => {
    const calls: Array<{ url: string; params: Record<string, unknown> }> = [];
    const asked = recorder(true);
    const ask = createAskGuestAccess({
        api: buddyPressApi(members, calls),
        getSharedGroupTopicThread: thread({ can_manage_guests: true, guests: [] }),
        confirm: asked.confirm,
        translate,
    });

    const granted = await ask({
        groupId: 7,
        topic: 'Budget',
        html: `<p>${mention('boss', 'Boss')}</p>`,
    });

    assert.equal(granted, false);
    assert.deepEqual(asked.questions, []);
    assert.deepEqual(calls, [
        {
            url: 'buddypress/v1/groups/7/members',
            params: { per_page: 100, page: 1, exclude_admins: false },
        },
    ]);
});

test('a mentioned person who is neither a member nor a guest is asked, and only a yes grants', async () => {
    const html = `<p>${mention('dana', 'Dana')}</p>`;
    const yes = recorder(true);
    const askYes = createAskGuestAccess({
        api: buddyPressApi(members, []),
        getSharedGroupTopicThread: thread({ can_manage_guests: true, guests: [] }),
        confirm: yes.confirm,
        translate,
    });
    assert.equal(await askYes({ groupId: 7, topic: 'Budget', html }), true);
    assert.deepEqual(yes.questions, [
        '@Dana will be able to read this discussion, past and future posts included.',
    ]);

    const no = recorder(false);
    const askNo = createAskGuestAccess({
        api: buddyPressApi(members, []),
        getSharedGroupTopicThread: thread({ can_manage_guests: true, guests: [] }),
        confirm: no.confirm,
        translate,
    });
    assert.equal(await askNo({ groupId: 7, topic: 'Budget', html }), false);
    assert.equal(no.questions.length, 1);
});

test('current guests and members are not asked about again', async () => {
    const asked = recorder(true);
    const ask = createAskGuestAccess({
        api: buddyPressApi(members, []),
        getSharedGroupTopicThread: thread({
            can_manage_guests: true,
            guests: [{ user_id: 9, mention_name: 'dana' }],
        }),
        confirm: asked.confirm,
        translate,
    });
    const html = `<p>${mention('dana', 'Dana')} ${mention('ana', 'Ana')}</p>`;
    assert.equal(await ask({ groupId: 7, topic: 'Budget', html }), false);
    assert.deepEqual(asked.questions, []);
});

test('a reply asks only when the discussion says the viewer may give access, and a failed lookup asks nobody', async () => {
    const html = `<p>${mention('dana', 'Dana')}</p>`;
    const notManaging = recorder(true);
    const askNotManaging = createAskGuestAccess({
        api: buddyPressApi(members, []),
        getSharedGroupTopicThread: thread({ can_manage_guests: false, guests: [] }),
        confirm: notManaging.confirm,
        translate,
    });
    assert.equal(await askNotManaging({ groupId: 7, topic: 'Budget', html }), false);

    const lookupFailed = recorder(true);
    const askLookupFailed = createAskGuestAccess({
        api: buddyPressApi(members, []),
        getSharedGroupTopicThread: failing,
        confirm: lookupFailed.confirm,
        translate,
    });
    assert.equal(await askLookupFailed({ groupId: 7, topic: 'Budget', html }), false);
    assert.deepEqual([...notManaging.questions, ...lookupFailed.questions], []);
});

test('a new discussion asks when the page says the viewer may give access, before it has a thread', async () => {
    const html = `<p>${mention('dana', 'Dana')}</p>`;
    const asked = recorder(true);
    const ask = createAskGuestAccess({
        api: buddyPressApi(members, []),
        getSharedGroupTopicThread: failing,
        confirm: asked.confirm,
        translate,
    });
    assert.equal(await ask({ groupId: 7, topic: 'New', html, canGrant: true }), true);
    assert.equal(asked.questions.length, 1);

    const withheld = recorder(true);
    const askWithheld = createAskGuestAccess({
        api: buddyPressApi(members, []),
        getSharedGroupTopicThread: failing,
        confirm: withheld.confirm,
        translate,
    });
    assert.equal(await askWithheld({ groupId: 7, topic: 'New', html, canGrant: false }), false);
    assert.deepEqual(withheld.questions, []);
});

test('a retry of the same reply keeps the answer its publish key was made with', async () => {
    const request = { content: '<p>Hi</p>', rootId: 12, targetId: 12 };
    const html = `<p>${mention('dana', 'Dana')}</p>`;
    const root = { component: 'groups', item_id: 7, iarf_topic_title: 'Budget' };
    let asks = 0;
    const ask = async () => {
        asks += 1;
        return true;
    };

    assert.equal(
        await answerReplyGuestQuestion({ root, html, request, retained: null, ask }),
        true,
    );
    assert.equal(asks, 1);

    const sentWithAnswer = JSON.stringify({ ...request, grant_guest_access: true });
    assert.equal(
        await answerReplyGuestQuestion({
            root,
            html,
            request,
            retained: { signature: sentWithAnswer },
            ask,
        }),
        true,
    );
    const sentWithout = JSON.stringify(request);
    assert.equal(
        await answerReplyGuestQuestion({
            root,
            html,
            request,
            retained: { signature: sentWithout },
            ask,
        }),
        false,
    );
    assert.equal(asks, 1, 'a retry asked again');

    const edited = { ...request, content: '<p>Hi again</p>' };
    await answerReplyGuestQuestion({
        root,
        html,
        request: edited,
        retained: { signature: sentWithAnswer },
        ask,
    });
    assert.equal(asks, 2, 'a changed reply was not asked about');
});

test('a reply outside a group discussion with a title never asks', async () => {
    const request = { content: '<p>Hi</p>', rootId: 12, targetId: 12 };
    const html = `<p>${mention('dana', 'Dana')}</p>`;
    let asks = 0;
    const ask = async () => {
        asks += 1;
        return true;
    };
    assert.equal(
        await answerReplyGuestQuestion({
            root: { component: 'activity' },
            html,
            request,
            retained: null,
            ask,
        }),
        false,
    );
    assert.equal(
        await answerReplyGuestQuestion({
            root: { component: 'groups', item_id: 7, iarf_topic_title: '' },
            html,
            request,
            retained: null,
            ask,
        }),
        false,
    );
    assert.equal(asks, 0);
});

test('the guest list is read again at once and once more after a short delay', () => {
    mock.timers.enable({ apis: ['setTimeout'] });
    try {
        const keys: unknown[] = [];
        const queryClient = {
            invalidateQueries: async ({ queryKey }: { queryKey: unknown }) => {
                keys.push(queryKey);
            },
        };
        refreshTopicGuests(queryClient as never, 7, 'Budget');
        assert.deepEqual(keys, [['topic-guests', 7, 'Budget']]);
        mock.timers.tick(3000);
        assert.equal(keys.length, 2);
    } finally {
        mock.timers.reset();
    }
});
