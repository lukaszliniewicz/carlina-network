import type { AxiosInstance } from 'axios';
import type { QueryClient } from '@tanstack/react-query';
import type { Activity } from '@/types';
import { findActivity, holdsActivity, patchActivities, walkActivities } from './activityCache';

/** What a like or a reply needs from the page: the client that sends it and the cache it changes. */
export interface ActivityUpdateDeps {
    client: Pick<AxiosInstance, 'get' | 'post'>;
    queryClient: QueryClient;
    /** Tells the person that a like was not saved. */
    onFailure: (error: unknown) => void;
}

export interface LikeTarget {
    /** The post or reply that was liked. */
    activityId: number;
    /** The post whose thread is read again afterwards: the activity itself, or the root of a reply. */
    rootId: number;
    translationLanguage?: string;
    /** What the screen showed, for a post that no cached list holds. */
    current: { favorited?: boolean; favorite_count?: number };
}

interface LikeRun {
    pending: number;
    tail: Promise<void>;
}

// BuddyPress flips a like on every request. The requests for one post therefore go one at a time, in the
// order they were made, and the pending count tells the thread read when the last of them has been answered.
const likeRuns = new Map<number, LikeRun>();

/** How many likes of one post still wait for their answer. */
export function pendingLikeCount(activityId: number): number {
    return likeRuns.get(activityId)?.pending ?? 0;
}

/**
 * Reads one thread again from its root and puts it into every cached copy. A post whose like is still
 * being sent keeps the like the person sees, because this read can be older than that press. When the
 * thread cannot be read, the lists that hold it are read again, with the retries of the query client:
 * a reply that is saved must not stay off the screen, or it is written twice. Never rejects.
 */
export async function refreshActivityThread(
    client: Pick<AxiosInstance, 'get'>,
    queryClient: QueryClient,
    rootId: number,
    translationLanguage?: string,
): Promise<void> {
    const fresh = new Map<number, Activity>();
    try {
        const response = await client.get<Activity[]>('buddypress/v1/activity', {
            params: {
                include: rootId,
                display_comments: 'threaded',
                translation_language: translationLanguage,
            },
        });
        walkActivities(response.data, (activity) => {
            fresh.set(activity.id, activity);
        });
    } catch {
        // Handled below, as for an answer without the thread.
    }
    if (fresh.size === 0) {
        await queryClient.invalidateQueries({
            predicate: (query) => holdsActivity(query.state.data, rootId),
        });
        return;
    }
    patchActivities(queryClient, (cached) => {
        const copy = fresh.get(cached.id);
        if (!copy) return cached;
        if (pendingLikeCount(cached.id) === 0) return copy;
        return {
            ...copy,
            favorited: cached.favorited,
            favorite_count: cached.favorite_count,
        };
    });
}

/**
 * Shows a like or an unlike at once and sends it. When the last request for the post is answered, the thread
 * is read again, so the screen ends in the state the server holds. A refused request is reported, and the read
 * then puts back what the server holds.
 */
export function pressLike(deps: ActivityUpdateDeps, target: LikeTarget): void {
    const { activityId, rootId, translationLanguage } = target;
    const shown = findActivity(deps.queryClient, activityId) ?? target.current;
    const favorited = !shown.favorited;
    const favoriteCount = Math.max(0, (shown.favorite_count ?? 0) + (favorited ? 1 : -1));
    patchActivities(deps.queryClient, (activity) =>
        activity.id === activityId
            ? { ...activity, favorited, favorite_count: favoriteCount }
            : activity,
    );

    const run = likeRuns.get(activityId) ?? { pending: 0, tail: Promise.resolve() };
    likeRuns.set(activityId, run);
    run.pending += 1;
    run.tail = run.tail
        .then(() => deps.client.post(`buddypress/v1/activity/${activityId}/favorite`))
        .then(
            () => undefined,
            (error: unknown) => {
                deps.onFailure(error);
            },
        )
        .catch(() => undefined)
        .then(async () => {
            run.pending -= 1;
            if (run.pending > 0) return;
            likeRuns.delete(activityId);
            await refreshActivityThread(deps.client, deps.queryClient, rootId, translationLanguage);
        });
}
