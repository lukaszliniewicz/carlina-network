import type { QueryClient } from '@tanstack/react-query';
import { mentionedPeople, newGuestMentions, personKeys, type PersonRef } from './guestMentions.ts';

const MEMBER_PAGE_SIZE = 100;
/** The server scans a new post's mentions a moment after it is published, so the guest list is read again then. */
const GUEST_LIST_RECHECK_MS = 3000;

export interface GuestAccessThread {
    guests?: Array<{ user_id: number; mention_name?: string }>;
    can_manage_guests?: boolean;
}

/** The browser services the question needs. The wiring passes the real ones; a test passes stubs. */
export interface GuestAccessDeps {
    api: {
        get: (
            url: string,
            config: { params: Record<string, unknown> },
        ) => Promise<{ data: unknown }>;
    };
    getSharedGroupTopicThread: (groupId: number, topic: string) => Promise<GuestAccessThread>;
    confirm: (options: {
        message: string;
        confirmLabel: string;
        cancelLabel: string;
    }) => Promise<boolean>;
    translate: {
        __: (text: string, domain: string) => string;
        sprintf: (format: string, ...values: string[]) => string;
    };
}

export interface GuestAccessQuestion {
    groupId: number;
    topic: string;
    html: string;
    /**
     * A composer starting a new discussion passes what the page knows, because the discussion has no thread
     * yet. A reply leaves it out: the discussion's thread says whether the viewer may give access.
     */
    canGrant?: boolean;
}

export type AskGuestAccess = (question: GuestAccessQuestion) => Promise<boolean>;

/** Every member of the group as the keys a mention may carry. Administrators are included: BuddyPress leaves them out by default. */
async function memberKeys(api: GuestAccessDeps['api'], groupId: number): Promise<Set<string>> {
    const people: PersonRef[] = [];
    for (let page = 1; ; page += 1) {
        const { data } = await api.get(`buddypress/v1/groups/${groupId}/members`, {
            params: { per_page: MEMBER_PAGE_SIZE, page, exclude_admins: false },
        });
        const batch = Array.isArray(data) ? (data as PersonRef[]) : [];
        people.push(...batch);
        if (batch.length < MEMBER_PAGE_SIZE) return personKeys(people);
    }
}

/**
 * Asks the author whether the people a post mentions, who are neither members nor guests yet, get access to
 * the discussion. Resolves true only on yes. A failed lookup asks nobody and grants nothing.
 */
export function createAskGuestAccess(deps: GuestAccessDeps): AskGuestAccess {
    return async (question) => {
        if (question.topic === '' || question.canGrant === false) return false;
        const mentioned = mentionedPeople(question.html);
        if (mentioned.length === 0) return false;

        const [thread, members] = await Promise.all([
            deps.getSharedGroupTopicThread(question.groupId, question.topic).catch(() => null),
            memberKeys(deps.api, question.groupId).catch(() => null),
        ]);
        const canGrant = question.canGrant ?? thread?.can_manage_guests === true;
        if (!canGrant || members === null) return false;

        const guests = personKeys(
            (thread?.guests ?? []).map((guest) => ({
                id: guest.user_id,
                mention_name: guest.mention_name,
            })),
        );
        const newPeople = newGuestMentions(mentioned, members, guests);
        if (newPeople.length === 0) return false;

        const names = newPeople.map((person) => `@${person.label}`).join(', ');
        // Named __ so that the translation catalogue finds these texts.
        const { __, sprintf } = deps.translate;
        return deps.confirm({
            message: sprintf(
                __(
                    '%s will be able to read this discussion, past and future posts included.',
                    'iarf-network',
                ),
                names,
            ),
            confirmLabel: __('Give access', 'iarf-network'),
            cancelLabel: __('Post without access', 'iarf-network'),
        });
    };
}

export interface ReplyGuestRoot {
    component?: string;
    item_id?: number;
    iarf_topic_title?: string;
}

/**
 * The answer about guest access for one reply. The reply's publish key carries it: the signature of the
 * request as sent, with or without the answer. A retry of the same reply therefore sends the answer it was
 * made with and asks nobody again. A changed reply is asked afresh.
 */
export async function answerReplyGuestQuestion(input: {
    root: ReplyGuestRoot;
    html: string;
    request: object;
    retained: { signature: string } | null;
    ask: AskGuestAccess;
}): Promise<boolean> {
    const answered = JSON.stringify({ ...input.request, grant_guest_access: true });
    if (input.retained?.signature === answered) return true;
    if (input.retained?.signature === JSON.stringify(input.request)) return false;

    const { component, item_id: groupId, iarf_topic_title: topic } = input.root;
    if (component !== 'groups' || !groupId || !topic) return false;
    return input.ask({ groupId, topic, html: input.html });
}

export const topicGuestsQueryKey = (groupId: number, topic: string) =>
    ['topic-guests', groupId, topic] as const;

/** Reads the guest list again now and once more after a short delay, when the server has scanned the mentions. */
export function refreshTopicGuests(queryClient: QueryClient, groupId: number, topic: string): void {
    const refresh = () => {
        void queryClient.invalidateQueries({ queryKey: topicGuestsQueryKey(groupId, topic) });
    };
    refresh();
    setTimeout(refresh, GUEST_LIST_RECHECK_MS);
}
