import type { Activity } from '@/types';

/** Whether a post, or a reply at any depth under a post, is in the list. */
export function listHoldsActivity(list: readonly Activity[], id: number): boolean {
    return list.some((item) => item.id === id || listHoldsActivity(item.comments ?? [], id));
}

/**
 * The pages of a feed as one list with each post once. A reply posted between two "Load more" presses
 * moves a post across the page edge, so the same post can arrive on two pages.
 */
export function uniqueActivities(pages: readonly (readonly Activity[])[]): Activity[] {
    const seen = new Set<number>();
    const list: Activity[] = [];
    for (const page of pages) {
        for (const item of page) {
            if (seen.has(item.id)) continue;
            seen.add(item.id);
            list.push(item);
        }
    }
    return list;
}

/** The list with a post fetched by its own address added at the top, unless the list already holds it. */
export function withPostFirst(list: Activity[], post: Activity | null | undefined): Activity[] {
    if (!post || listHoldsActivity(list, post.id)) return list;
    return [post, ...list];
}
