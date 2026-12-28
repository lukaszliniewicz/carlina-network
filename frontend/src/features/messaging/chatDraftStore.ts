import type { ChatAttachment } from './useChatAttachmentUpload';
import type { MessageSendRetryIdentity } from './messageSendReliability';
import { dropDraft, keepDraft, readDraft } from '@/shared/drafts/draftStore';

export interface ChatReplyContext {
    id?: number | string;
    name: string;
    content: string;
}
/** A send the server has not confirmed. It stays in its conversation until it is sent again, put
 * back into the box or discarded. The retry identity keeps a resend recognisable to the server.
 * `sending` is for this session only and is never kept on the device: 'row' while the send's own
 * row is shown in the conversation, 'busy' while it is on its way without one. */
export interface ChatUnsentMessage {
    id: string;
    message: string;
    attachment: ChatAttachment | null;
    replyingTo: ChatReplyContext | null;
    editingMessageId: number | string | null;
    retry: MessageSendRetryIdentity | null;
    sending?: 'row' | 'busy';
}
export interface ChatDraft {
    message: string;
    attachment: ChatAttachment | null;
    replyingTo: ChatReplyContext | null;
    editingMessageId: number | string | null;
    revision: number;
    focusVersion: number;
    retry: MessageSendRetryIdentity | null;
    unsent: ChatUnsentMessage[];
}
export interface ChatSubjectDraft {
    text: string;
    isEditing: boolean;
    revision: number;
}
const emptySubject: ChatSubjectDraft = { text: '', isEditing: false, revision: 0 };
const emptyDraft: ChatDraft = {
    message: '',
    attachment: null,
    replyingTo: null,
    editingMessageId: null,
    revision: 0,
    focusVersion: 0,
    retry: null,
    unsent: [],
};
export const chatDraftRecipients = (newToId?: string | null) =>
    [
        ...new Set(
            (newToId || '')
                .split(',')
                .map(Number)
                .filter((id) => Number.isInteger(id) && id > 0),
        ),
    ].sort((a, b) => a - b);
export const chatDraftScope = (threadId?: string | number | null, newToId?: string | null) =>
    threadId ? `thread:${threadId}` : `draft:${chatDraftRecipients(newToId).join(',')}`;

const CHAT_DRAFT_KIND = 'message';
const isRecord = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' && value !== null && !Array.isArray(value);

const isAttachment = (value: unknown): value is ChatAttachment =>
    isRecord(value) &&
    typeof value.url === 'string' &&
    typeof value.type === 'string' &&
    typeof value.name === 'string';
const isReplyContext = (value: unknown): value is ChatReplyContext =>
    isRecord(value) && typeof value.name === 'string' && typeof value.content === 'string';
const parseRetry = (value: unknown): MessageSendRetryIdentity | null =>
    isRecord(value) && typeof value.key === 'string' && typeof value.signature === 'string'
        ? { key: value.key, signature: value.signature }
        : null;
const parseUnsent = (value: unknown): ChatUnsentMessage | null => {
    if (!isRecord(value) || typeof value.id !== 'string' || typeof value.message !== 'string')
        return null;
    return {
        id: value.id,
        message: value.message,
        attachment: isAttachment(value.attachment) ? value.attachment : null,
        replyingTo: isReplyContext(value.replyingTo) ? value.replyingTo : null,
        editingMessageId: null,
        retry: parseRetry(value.retry),
    };
};

type StoredText = Pick<ChatDraft, 'message' | 'attachment' | 'replyingTo' | 'retry' | 'unsent'>;

/** What the device kept for a conversation, if it has the shape this release writes. */
const parseStoredText = (stored: unknown): StoredText | null => {
    if (!isRecord(stored) || typeof stored.message !== 'string') return null;
    return {
        message: stored.message,
        attachment: isAttachment(stored.attachment) ? stored.attachment : null,
        replyingTo: isReplyContext(stored.replyingTo) ? stored.replyingTo : null,
        retry: parseRetry(stored.retry),
        unsent: Array.isArray(stored.unsent)
            ? stored.unsent.flatMap((entry) => parseUnsent(entry) ?? [])
            : [],
    };
};

/** The device keeps the box's text and the sends not yet confirmed. An edit of a sent message is
 * not kept, and neither is an unsent edit. */
const keepText = (scope: string, draft: ChatDraft) => {
    const unsent = draft.unsent
        .filter((entry) => !entry.editingMessageId)
        .map(({ id, message, attachment, replyingTo, retry }) => ({
            id,
            message,
            attachment,
            replyingTo,
            retry,
        }));
    const hasBox =
        !draft.editingMessageId && Boolean(draft.message || draft.attachment || draft.replyingTo);
    if (!hasBox && unsent.length === 0) {
        dropDraft(CHAT_DRAFT_KIND, scope);
        return;
    }
    keepDraft(CHAT_DRAFT_KIND, scope, {
        message: hasBox ? draft.message : '',
        attachment: hasBox ? draft.attachment : null,
        replyingTo: hasBox ? draft.replyingTo : null,
        retry: hasBox ? draft.retry : null,
        unsent,
    });
};

const boxOf = (draft: ChatDraft) => ({
    message: draft.message,
    attachment: draft.attachment,
    replyingTo: draft.replyingTo,
    editingMessageId: draft.editingMessageId,
    retry: draft.retry,
});
const hasBoxContent = (draft: ChatDraft) =>
    Boolean(draft.message || draft.attachment || draft.replyingTo || draft.editingMessageId);

/** One member's drafts, by conversation. Composer and header subscribe only to their own
 * immutable snapshots; history does not subscribe to keystrokes. The text is written to the
 * device as it changes, and read back the first time its conversation is used. */
export function createChatDraftStore() {
    const drafts = new Map<string, ChatDraft>();
    const loaded = new Set<string>();
    const subjects = new Map<string, ChatSubjectDraft>();
    const listeners = new Set<() => void>();
    let active: { scope: string; token: symbol; unsentId: string | null } | null = null;
    const notify = () => listeners.forEach((listener) => listener());
    const load = (scope: string) => {
        if (loaded.has(scope)) return;
        loaded.add(scope);
        const kept = readDraft(CHAT_DRAFT_KIND, scope, parseStoredText);
        if (kept) drafts.set(scope, { ...emptyDraft, ...kept.value });
    };
    const get = (scope: string) => {
        load(scope);
        return drafts.get(scope) || emptyDraft;
    };
    const patch = (scope: string, update: Partial<ChatDraft>, focus = false) => {
        const old = get(scope);
        const next = {
            ...old,
            ...update,
            revision: old.revision + 1,
            focusVersion: old.focusVersion + (focus ? 1 : 0),
        };
        drafts.set(scope, next);
        keepText(scope, next);
        notify();
        return next;
    };
    const getSubject = (scope: string) => subjects.get(scope) || emptySubject;
    return {
        getSubject,
        patchSubject: (scope: string, update: Partial<ChatSubjectDraft>) => {
            const old = getSubject(scope);
            subjects.set(scope, { ...old, ...update, revision: old.revision + 1 });
            notify();
        },
        get,
        patch,
        subscribe: (listener: () => void) => {
            listeners.add(listener);
            return () => {
                listeners.delete(listener);
            };
        },
        getBusyScope: () => active?.scope || null,
        acquire: (scope: string, unsentId: string | null = null) => {
            if (active) return null;
            const token = Symbol('chat command');
            active = { scope, token, unsentId };
            notify();
            return token;
        },
        release: (token: symbol) => {
            if (active?.token === token) {
                active = null;
                notify();
            }
        },
        restore: (scope: string, revision: number, draft: Partial<ChatDraft>) => {
            if (get(scope).revision !== revision) return false;
            patch(scope, draft);
            return true;
        },
        addUnsent: (scope: string, entry: ChatUnsentMessage) => {
            const others = get(scope).unsent.filter((item) => item.id !== entry.id);
            patch(scope, { unsent: [...others, entry] });
        },
        removeUnsent: (scope: string, id: string) => {
            const unsent = get(scope).unsent;
            if (unsent.some((item) => item.id === id))
                patch(scope, { unsent: unsent.filter((item) => item.id !== id) });
        },
        /** Marks a send on its way, or clears the mark. The mark is not a change to the text, so the
         * draft keeps its revision and is not written to the device again. */
        setSending: (scope: string, id: string, sending: ChatUnsentMessage['sending']) => {
            const draft = get(scope);
            if (!draft.unsent.some((item) => item.id === id)) return;
            drafts.set(scope, {
                ...draft,
                unsent: draft.unsent.map((item) => (item.id === id ? { ...item, sending } : item)),
            });
            notify();
        },
        /** A send can go back into the box when that loses nothing: an unsent edit needs an empty
         * box, and a new message needs no second attachment or reply in the box. */
        canPutBack: (scope: string, id: string) => {
            const draft = get(scope);
            const entry = draft.unsent.find((item) => item.id === id);
            if (!entry || entry.sending || active?.unsentId === id || draft.editingMessageId)
                return false;
            if (entry.editingMessageId) return !hasBoxContent(draft);
            return (
                !(draft.attachment && entry.attachment) && !(draft.replyingTo && entry.replyingTo)
            );
        },
        adoptThread: (scope: string, threadScope: string) => {
            const source = get(scope);
            if (source.unsent.length) {
                patch(scope, { unsent: [] });
                patch(threadScope, { unsent: [...get(threadScope).unsent, ...source.unsent] });
            }
            if (hasBoxContent(source) && hasBoxContent(get(threadScope))) return false;
            if (hasBoxContent(source)) patch(threadScope, boxOf(source));
            patch(scope, emptyDraft);
            return true;
        },
    };
}
export type ChatDraftStore = ReturnType<typeof createChatDraftStore>;

let memberStore: { member: number; store: ChatDraftStore } | null = null;

/** The signed-in member's store. The quick window and the Messages page both use it, so a draft
 * written in one is in the other, and it is still there after either is closed. */
export function chatDraftStoreForMember(): ChatDraftStore {
    const member = Number(window.IARF_Settings?.user_id || 0);
    if (memberStore?.member !== member) memberStore = { member, store: createChatDraftStore() };
    return memberStore.store;
}
