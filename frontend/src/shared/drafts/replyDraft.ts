import type { ActivityAttachment } from '@/types';
import type { NotificationAudience } from '@/shared/components/RichTextEditor';
import type { PublishKey } from './publishKey';
import { activityVideoHtml, videoEmbedUrl } from '../utils/activityVideo.ts';

/**
 * A reply as the inline reply form and the Focus view hold it. Both views read and write the
 * same draft, so moving between them keeps the text, the files and the notification choices.
 */
export interface ReplyDraft {
    content: string;
    notificationSubject: string;
    notificationAudience: NotificationAudience | null;
    attachments: ActivityAttachment[];
    youtubeUrl: string;
    publishKey: PublishKey | null;
}

export interface ReplyRequest {
    content: string;
    rootId: number;
    targetId: number;
    rootComponent?: string;
    attachments: ActivityAttachment[];
    notificationSubject: string;
    notificationAudience: NotificationAudience | null;
    /** The author's yes to giving the people the reply mentions access to a private group discussion. */
    grant_guest_access?: boolean;
}

/**
 * The root post and the comment replied to; 0 for a reply to the post itself. A reply that targets
 * the post, from the form under it or from Focus view, is the same reply and shares one place.
 */
export const replyPlace = (rootId: number, replyToId?: number | null): string =>
    `${rootId}:${replyToId && replyToId !== rootId ? replyToId : 0}`;

export const hasReplyText = (html: string): boolean =>
    html
        .replace(/<[^>]*>/g, '')
        .replace(/&(?:nbsp|#160|#x0*a0);/gi, '')
        .replace(/[\s\u200b\ufeff]/g, '').length > 0;

/** The embed of a YouTube or Vimeo link, or an empty string when videoEmbedUrl() cannot embed it. */
export function replyEmbedCode(url: string): string {
    const src = videoEmbedUrl(url);
    if (!src) return '';
    return `<div class="aspect-video w-full my-3"><iframe src="${src.replace(/&/g, '&amp;')}" frameborder="0" referrerpolicy="strict-origin-when-cross-origin" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen class="w-full h-full rounded-lg"></iframe></div>`;
}

/** What a reply's video link adds: its embed, or the link itself when it cannot be embedded. */
export function replyVideoHtml(url: string): string {
    const trimmed = url.trim();
    return replyEmbedCode(trimmed) || activityVideoHtml(trimmed);
}

/** A reply is worth keeping when it has text, files or a video link; an empty reply is not. */
export const replyIsWorthKeeping = (
    draft: Pick<ReplyDraft, 'content' | 'attachments' | 'youtubeUrl'>,
): boolean =>
    hasReplyText(draft.content) || draft.attachments.length > 0 || draft.youtubeUrl.trim() !== '';

/** The request a reply sends: the video embed follows the text, as the reply form always placed it. */
export function buildReplyRequest(
    draft: Pick<
        ReplyDraft,
        'content' | 'attachments' | 'youtubeUrl' | 'notificationSubject' | 'notificationAudience'
    >,
    target: { rootId: number; targetId: number; rootComponent?: string },
): ReplyRequest {
    const embed = replyVideoHtml(draft.youtubeUrl);
    const content = embed
        ? draft.content
            ? `${draft.content}<br/>${embed}`
            : embed
        : draft.content;
    return {
        content,
        rootId: target.rootId,
        targetId: target.targetId,
        rootComponent: target.rootComponent,
        attachments: draft.attachments,
        notificationSubject: draft.notificationSubject,
        notificationAudience: draft.notificationAudience,
    };
}

const isRecord = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' && value !== null && !Array.isArray(value);

const isAudience = (value: unknown): value is NotificationAudience =>
    isRecord(value) && typeof value.mode === 'string' && Array.isArray(value.user_ids);

const isPublishKey = (value: unknown): value is PublishKey =>
    isRecord(value) && typeof value.signature === 'string' && typeof value.key === 'string';

/** What a draft kept on this device holds, or null when it is not a reply draft. */
export function readReplyDraft(stored: unknown): ReplyDraft | null {
    if (!isRecord(stored) || typeof stored.content !== 'string') return null;
    return {
        content: stored.content,
        notificationSubject:
            typeof stored.notificationSubject === 'string' ? stored.notificationSubject : '',
        notificationAudience: isAudience(stored.notificationAudience)
            ? stored.notificationAudience
            : null,
        attachments: Array.isArray(stored.attachments)
            ? stored.attachments.filter(
                  (item): item is ActivityAttachment =>
                      isRecord(item) && typeof item.url === 'string',
              )
            : [],
        youtubeUrl: typeof stored.youtubeUrl === 'string' ? stored.youtubeUrl : '',
        publishKey: isPublishKey(stored.publishKey) ? stored.publishKey : null,
    };
}
