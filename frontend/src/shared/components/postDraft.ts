import type { BookSearchResult, MediaLibraryItem, LinkPreview } from '@/api';
import type { ActivityAttachment } from '@/types';
import type { NotificationAudience } from '@/shared/components/RichTextEditor';
import type { PublishKey } from '@/shared/drafts/publishKey';
import type { LinkPreviewPicture } from './linkPreviewPicture';

export interface PostPollFormValues {
    question: string;
    options: Array<{ value: string }>;
    is_anonymous: boolean;
    is_multiple: boolean;
    max_choices: string | number;
    allow_vote_change: boolean;
}
export type MediaSelection = string | MediaLibraryItem;
export interface PostFormValues {
    content: string;
    image_url: MediaSelection | MediaSelection[];
    video_url: string;
    uploaded_video_url: MediaSelection;
    link_url: string;
    link_title: string;
    title: string;
    theme: string;
    tags: string;
    postTypeTag?: string;
    poll: PostPollFormValues;
}
export type RecommendationKind = 'book' | 'article' | 'video';
export interface PostDraftSnapshot {
    origin: string;
    type: string;
    values: PostFormValues;
    attachments: ActivityAttachment[];
    notificationSubject?: string;
    notificationAudience: NotificationAudience | null;
    isAnnouncement: boolean;
    selectedBook: BookSearchResult | null;
    recommendationKind: RecommendationKind;
    manualEntry: boolean;
    libraryDestination: 'group' | 'public';
    linkPreview: LinkPreview | null;
    /** The copy of the preview's picture, kept with the draft so a restored card can show it again. */
    linkPicture?: LinkPreviewPicture | null;
    showBulkAdd: boolean;
    bulkAddText: string;
    savedRecommendation?: { id: number; revision?: number };
}

export const postDraftOrigin = () => window.location.pathname + window.location.search;

/** What the composer keeps for an unsent post: the post as it was written, and the key it goes out under. */
export interface KeptPostDraft {
    snapshot: PostDraftSnapshot;
    publishKey: PublishKey | null;
}

const isRecord = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' && value !== null && !Array.isArray(value);

/** Reads a kept post. A stored shape that is not a complete post reads as none. */
export function readKeptPostDraft(stored: unknown): KeptPostDraft | null {
    if (!isRecord(stored) || !isRecord(stored.snapshot)) return null;
    const snapshot = stored.snapshot as unknown as PostDraftSnapshot;
    const { values } = snapshot;
    if (
        typeof snapshot.origin !== 'string' ||
        typeof snapshot.type !== 'string' ||
        !Array.isArray(snapshot.attachments) ||
        !values ||
        typeof values.content !== 'string' ||
        typeof values.title !== 'string' ||
        typeof values.tags !== 'string' ||
        typeof values.link_url !== 'string' ||
        !values.poll ||
        !Array.isArray(values.poll.options)
    )
        return null;
    const key = stored.publishKey;
    const publishKey =
        isRecord(key) && typeof key.key === 'string' && typeof key.signature === 'string'
            ? { key: key.key, signature: key.signature }
            : null;
    return { snapshot, publishKey };
}

const hasText = (value: unknown) =>
    typeof value === 'string' && value.replace(/<[^>]*>|&nbsp;|\s/gi, '') !== '';

/** A post is worth keeping once it has words, a link, a video, a poll, a file, a picture or a book. */
export function postIsWorthKeeping(draft: PostDraftSnapshot): boolean {
    const { values } = draft;
    const picture = Array.isArray(values.image_url)
        ? values.image_url.length > 0
        : Boolean(values.image_url);
    return (
        hasText(values.content) ||
        hasText(values.link_url) ||
        hasText(values.video_url) ||
        Boolean(values.uploaded_video_url) ||
        picture ||
        hasText(values.poll.question) ||
        values.poll.options.some((option) => hasText(option.value)) ||
        draft.attachments.length > 0 ||
        Boolean(draft.selectedBook?.title.trim()) ||
        Boolean(draft.savedRecommendation)
    );
}

/** The place a composer keeps its draft under: where it was opened, with the topic when there is one. */
export function postDraftPlace(place: string, topic = ''): string {
    if (!place) return '';
    const trimmed = topic.trim();
    return trimmed ? `${place}:topic:${encodeURIComponent(trimmed)}` : place;
}
