import type { QueryClient } from '@tanstack/react-query';
import api from '@/api';
import { getThreadPage } from '@/api/messagingRequests';
import { mergeNewestThreadPage, type ThreadPages } from './chatThreadPages';
import { isChatThreadReadBlocked } from './useChatConversationCommands';

/** The newest-page request in flight for each conversation, so hiding it can cancel it. */
const inFlight = new WeakMap<
    QueryClient,
    Map<string, { promise: Promise<void>; controller: AbortController }>
>();

async function loadNewestPage(
    queryClient: QueryClient,
    threadId: number | string,
    signal: AbortSignal,
): Promise<void> {
    if (isChatThreadReadBlocked(queryClient, threadId)) return;
    const { data } = await getThreadPage(api, threadId, { beforeId: 0, signal });
    if (isChatThreadReadBlocked(queryClient, threadId)) return;
    queryClient.setQueryData<ThreadPages>(['messages', threadId], (old) =>
        old ? mergeNewestThreadPage(old, data) : old,
    );
}

/** Fetch only the newest page of a conversation and merge it into what is cached. The history
 * already loaded stays, and the conversation is not marked read. The newest request wins: an
 * older one still running would miss what has been sent since, so it is aborted. */
export function refreshNewestThreadPage(
    queryClient: QueryClient,
    threadId: number | string,
): Promise<void> {
    const requests = inFlight.get(queryClient) ?? new Map();
    inFlight.set(queryClient, requests);
    const key = String(threadId);
    requests.get(key)?.controller.abort();
    const controller = new AbortController();
    const promise = loadNewestPage(queryClient, threadId, controller.signal).finally(() => {
        if (requests.get(key)?.controller === controller) requests.delete(key);
    });
    requests.set(key, { promise, controller });
    return promise;
}

/** Cancels the newest-page request of a conversation that is being hidden. */
export function cancelNewestThreadRefresh(queryClient: QueryClient, threadId: number | string) {
    const requests = inFlight.get(queryClient);
    const key = String(threadId);
    const pending = requests?.get(key);
    if (!requests || !pending) return;
    requests.delete(key);
    pending.controller.abort();
}
