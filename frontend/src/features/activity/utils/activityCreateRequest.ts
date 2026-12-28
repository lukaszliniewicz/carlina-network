import type { AxiosInstance } from 'axios';
import type { NotificationAudience } from '@/shared/components/RichTextEditor';
import type { Activity, ActivityAttachment, ActivityPostPayload } from '@/types';
import { buildActivityEditPayload } from './activityEditPayload.ts';

/** The header that lets the server recognise a repeated send of the same post or reply. */
export const idempotencyHeaders = (idempotencyKey?: string) =>
    idempotencyKey ? { headers: { 'Idempotency-Key': idempotencyKey } } : undefined;

/** What the feed's own post form hands to its mutation. */
export interface FeedPostInput {
    content: string;
    title?: string;
    type?: string;
    tags?: string[];
    theme?: string;
    poll?: unknown;
    attachments?: ActivityAttachment[];
    notification_subject?: string;
    notification_audience?: Pick<NotificationAudience, 'mode' | 'user_ids'>;
    idempotencyKey?: string;
}

/** The URL state the feed view posts into: the tag page, a topic, and a theme. */
export interface FeedPostContext {
    tag?: string;
    activeTopic: string | null;
    activeTheme: string | null;
}

/** Posts a root activity from the feed view, the tag pages and the theme pages. */
export function postActivityFromFeed(
    client: Pick<AxiosInstance, 'post'>,
    data: FeedPostInput,
    context: FeedPostContext,
) {
    const tags = data.tags ? [...data.tags] : [];
    if (context.tag && !tags.includes(context.tag)) {
        tags.push(context.tag);
    }

    const topicTitle = context.activeTopic || data.title;

    return client.post(
        'iarf/v1/activity',
        {
            content: data.content,
            component: 'activity',
            type: data.type || 'activity_update',
            tags: tags,
            iarf_topic_title: topicTitle,
            theme: data.theme || context.activeTheme || undefined,
            poll: data.poll,
            attachments: data.attachments,
            notification_subject: data.notification_subject,
            notification_audience: data.notification_audience,
        },
        idempotencyHeaders(data.idempotencyKey),
    );
}

/** Posts a root activity from the composer on the activity page. */
export function postActivityFromComposer(
    client: Pick<AxiosInstance, 'post'>,
    data: ActivityPostPayload,
) {
    return client.post<Activity>(
        'iarf/v1/activity',
        {
            content: data.content,
            component: 'activity',
            type: data.type || 'activity_update',
            tags: data.tags,
            iarf_topic_title: data.title,
            theme: data.theme || undefined,
            poll: data.poll,
            attachments: data.attachments,
            notification_subject: data.notification_subject,
            notification_audience: data.notification_audience,
        },
        idempotencyHeaders(data.idempotencyKey),
    );
}

/** The form values of a reply, as the reply form holds them once any embed is added to the text. */
export interface ActivityReplyRequest {
    content: string;
    rootId: number;
    targetId: number;
    rootComponent?: string;
    attachments: ActivityAttachment[];
    notificationSubject: string;
    notificationAudience: NotificationAudience | null;
    grant_guest_access?: boolean;
    idempotencyKey?: string;
}

/** Posts a reply under a root activity, which is a type=activity_comment create. */
export function postActivityReply(
    client: Pick<AxiosInstance, 'post'>,
    reply: ActivityReplyRequest,
) {
    return client.post<{ success: boolean; id: number }>(
        'iarf/v1/activity',
        {
            content: reply.content,
            type: 'activity_comment',
            primary_item_id: reply.rootId,
            secondary_item_id: reply.targetId,
            component: reply.rootComponent || 'activity',
            attachments: reply.attachments,
            notification_subject: reply.notificationSubject.trim() || undefined,
            notification_audience: reply.notificationAudience
                ? {
                      mode: reply.notificationAudience.mode,
                      user_ids: reply.notificationAudience.user_ids,
                  }
                : undefined,
            grant_guest_access: reply.grant_guest_access ? true : undefined,
        },
        idempotencyHeaders(reply.idempotencyKey),
    );
}

/** Saves an edit of an existing activity: the body is what the edit builder decides to send. */
export function postActivityEdit(
    client: Pick<AxiosInstance, 'post'>,
    activityId: number,
    options: Parameters<typeof buildActivityEditPayload>[0],
) {
    return client.post(`iarf/v1/activity/${activityId}`, buildActivityEditPayload(options));
}

/** What a group discussion's composer hands to its mutation. */
export interface GroupPostInput {
    content: string;
    type?: string;
    title?: string;
    theme?: string;
    tags?: string | string[];
    poll?: unknown;
    attachments?: ActivityAttachment[];
    notification_subject?: string;
    notification_audience?: Pick<NotificationAudience, 'mode' | 'user_ids'>;
    /** The author's yes to giving each mentioned non-member access to the discussion. */
    grant_guest_access?: boolean;
    idempotencyKey?: string;
}

/** The group and the topic the discussion page is showing. */
export interface GroupPostContext {
    groupId: number;
    activeTopic: string | null;
    activeTheme: string | null;
}

/** Posts a new topic in a group discussion: the group is the destination, and the title names the topic. */
export function postGroupTopic(
    client: Pick<AxiosInstance, 'post'>,
    data: GroupPostInput,
    context: GroupPostContext,
) {
    return client.post(
        'iarf/v1/activity',
        {
            content: data.content,
            component: 'groups',
            item_id: context.groupId,
            type: data.type || 'activity_update',
            iarf_topic_title: data.title || context.activeTopic || '',
            theme: data.theme || context.activeTheme || undefined,
            tags: data.tags,
            poll: data.poll,
            attachments: data.attachments,
            notification_subject: data.notification_subject,
            notification_audience: data.notification_audience,
            grant_guest_access: data.grant_guest_access ? true : undefined,
        },
        idempotencyHeaders(data.idempotencyKey),
    );
}
