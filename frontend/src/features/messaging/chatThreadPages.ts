import type { InfiniteData } from '@tanstack/react-query';
import type { Message, Thread } from '@/types';

export type ThreadPages = InfiniteData<Thread>;

export const THREAD_PAGE_SIZE = 20;

const idOf = (message: Message) => Number(message.id);
/** Optimistic messages of sends in flight carry a `temp-` id and are always the newest. */
const isSaved = (message: Message) => Number.isFinite(idOf(message));

/** The cursor for the next older page. Pages are newest first and each holds its messages oldest
 * first, so the oldest message of the last page is the cursor. A newest page that took in new
 * messages can hold more than one page's worth, hence at least a full page. */
export const nextThreadPageParam = (lastPage: Thread): number | undefined =>
    (lastPage.messages?.length ?? 0) >= THREAD_PAGE_SIZE
        ? Number(lastPage.messages[0].id)
        : undefined;

/** Put a freshly fetched newest page in front of the history already loaded. Messages that sit
 * between the fresh page and the old newest page are kept, and so are messages sent after the
 * fetch began. Older pages stay as they are while they lie wholly below the fresh page. A page the
 * fresh page reaches into is dropped with the pages beyond it, and its history is fetched again
 * when it is scrolled to. When the fresh page starts above everything cached, the cache cannot be
 * joined without a gap, so only the fresh page is kept. */
export const mergeNewestThreadPage = (
    old: ThreadPages | undefined,
    newest: Thread,
): ThreadPages => {
    const fresh = newest.messages ?? [];
    const cachedNewest = old?.pages[0]?.messages ?? [];
    const pending = cachedNewest.filter((message) => !isSaved(message));
    if (!old || fresh.length === 0 || cachedNewest.filter(isSaved).length === 0) {
        return {
            pages: [{ ...newest, messages: [...fresh, ...pending] }],
            pageParams: [0],
        };
    }
    const oldest = Math.min(...fresh.map(idOf));
    const newestFresh = Math.max(...fresh.map(idOf));
    if (oldest > Math.max(...cachedNewest.filter(isSaved).map(idOf))) {
        return {
            pages: [{ ...newest, messages: [...fresh, ...pending] }],
            pageParams: [0],
        };
    }
    const leftovers = cachedNewest.filter((message) => isSaved(message) && idOf(message) < oldest);
    const later = cachedNewest.filter(
        (message) => !isSaved(message) || idOf(message) > newestFresh,
    );
    // A page the fresh page reaches into is dropped rather than trimmed. A trimmed page can fall
    // below a full page, and then the next page would never be requested.
    const olderPages: Thread[] = [];
    const olderParams: unknown[] = [];
    for (const [index, page] of old.pages.slice(1).entries()) {
        if ((page.messages ?? []).some((message) => idOf(message) >= oldest)) break;
        olderPages.push(page);
        olderParams.push(old.pageParams[index + 1]);
    }
    return {
        pages: [{ ...newest, messages: [...leftovers, ...fresh, ...later] }, ...olderPages],
        pageParams: [0, ...olderParams],
    };
};
