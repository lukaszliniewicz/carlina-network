import { useCallback, useRef, useState } from 'react';
import type { ActivityPostPayload } from '@/types';
import type { UndoContextValue } from '@/shared/context/undoContextState';
import type { PostDraftSnapshot } from './postDraft';

type PostExecutor = (payload: ActivityPostPayload) => unknown | Promise<unknown>;

interface PostPublicationOptions {
    onPost: PostExecutor;
    isEditing: boolean;
    publishWithUndo: UndoContextValue['publishWithUndo'];
    onPublished: () => void;
    onFailed: (error: unknown, snapshot: PostDraftSnapshot) => void;
}

interface PostReview {
    payload: ActivityPostPayload;
    publish: () => Promise<void>;
}

// The prepared command captures its executor and draft snapshot. One lock spans
// both ordinary posts and recommendation creation followed by a Network write.
export function usePostPublication({
    onPost,
    isEditing,
    publishWithUndo,
    onPublished,
    onFailed,
}: PostPublicationOptions) {
    const [review, setReview] = useState<PostReview | null>(null);
    const publishingRef = useRef(false);
    const [isPublishing, setIsPublishing] = useState(false);
    const clearReview = useCallback(() => setReview(null), []);

    const reviewPost = async (
        payload: ActivityPostPayload,
        snapshot: PostDraftSnapshot,
        previewOnly: boolean,
        execute = onPost,
    ) => {
        const publish = async () => {
            if (publishingRef.current) return;
            publishingRef.current = true;
            setIsPublishing(true);
            try {
                if (isEditing) await execute(payload);
                else await publishWithUndo(payload, execute, snapshot);
                setReview(null);
                onPublished();
            } catch (error) {
                setReview(null);
                onFailed(error, snapshot);
            } finally {
                publishingRef.current = false;
                setIsPublishing(false);
            }
        };
        if (previewOnly) setReview({ payload, publish });
        else await publish();
    };

    return { review, isPublishing, reviewPost, clearReview };
}
