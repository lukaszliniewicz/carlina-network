import type { Activity } from '@/types';
import { __ } from '../i18n/wordpress.ts';
import { htmlToPlainText } from './plainText.ts';

export interface ReplyContext {
    name: string;
    slug: string | number;
    id: number;
    snippet?: string;
}

export interface FlattenedActivity extends Activity {
    reply_context: ReplyContext | null;
}

export const countNestedActivityReplies = (comments: Activity[] | undefined | null): number => {
    if (!comments?.length) return 0;

    let count = 0;
    const pending = [...comments];
    while (pending.length > 0) {
        const comment = pending.pop();
        if (!comment) continue;

        count += 1;
        if (comment.comments?.length) {
            pending.push(...comment.comments);
        }
    }

    return count;
};

export const getActivityReplyCount = (
    activity: Pick<Activity, 'comments' | 'comment_count'>,
): number => {
    const nestedCount = countNestedActivityReplies(activity.comments);
    const reportedCount = Math.max(0, Number(activity.comment_count || 0));
    return Math.max(nestedCount, reportedCount);
};

/**
 * Flattens a nested comment tree into a single chronological array.
 * Adds 'reply_context' metadata to help UI display "Replying to..."
 */
export const flattenActivityComments = (
    comments: Activity[] | undefined | null,
    parentContext: ReplyContext | null = null,
): FlattenedActivity[] => {
    if (!comments || comments.length === 0) return [];

    let flatList: FlattenedActivity[] = [];

    comments.forEach((comment) => {
        // Prepare content snippet for the context. The text is read from an inert
        // document: a live element would run the image handlers in the comment's HTML.
        const contentHtml =
            typeof comment.content === 'object' && comment.content !== null
                ? comment.content.rendered
                : String(comment.content || '');
        const cleanText = htmlToPlainText(contentHtml);
        const snippet = cleanText.substring(0, 60) + (cleanText.length > 60 ? '...' : '');

        // ROBUST NAME/SLUG EXTRACTION
        const currentContext: ReplyContext = {
            name: comment.user_name || comment.name || __('Member', 'iarf-network'),
            slug: comment.user_nicename || comment.user_id,
            id: comment.id,
            snippet: snippet, // Add snippet to context
        };

        // 1. Prepare the flattened version of this comment
        const flatItem: FlattenedActivity = {
            ...comment,
            // If parentContext exists, use it. Otherwise, this is a top-level comment (replying to root post)
            reply_context: parentContext ? parentContext : null,
        };

        // 2. Add current item
        flatList.push(flatItem);

        // 3. Recursively flatten children
        if (comment.comments && comment.comments.length > 0) {
            // Pass THIS comment's context as the parent for its children
            const children = flattenActivityComments(comment.comments, currentContext);
            flatList = [...flatList, ...children];
        }
    });

    // 4. Sort strictly by Date (Oldest to Newest = Chronological)
    return flatList.sort((a, b) => new Date(a.date).getTime() - new Date(b.date).getTime());
};
