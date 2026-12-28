import client from './client';
import type { Activity } from '../types';

export type { ActivityAttachment } from '../types';

export interface TopicGuest {
    user_id: number;
    display_name: string;
    /** The name a mention of this guest carries in a post. */
    mention_name: string;
    since: string;
}

export interface SharedGroupTopicThread {
    access_mode?: 'topic_guest';
    root_id?: number;
    /** Only group admins, moderators and site admins receive the list; other viewers get []. */
    guests?: TopicGuest[];
    /** True only for a manager in a group that is not public: the client asks about guest access before a mention. */
    can_manage_guests?: boolean;
    activity?: Activity;
}

export interface ActivityTopicSummary {
    id?: number | string;
    title: string;
    group_id?: number;
    group_name?: string;
    group_slug?: string;
    theme_slug?: string;
    post_count: number;
    author_id?: number;
    author_name?: string;
    author_avatar?: { thumb?: string };
    last_active_iso: string;
    time_since?: string;
    is_notify_all?: boolean;
    root_excerpt?: string;
    latest_content?: string;
    latest_user_name?: string;
    latest_avatar?: string;
    latest_date?: string;
    is_reply?: boolean;
    excerpt?: string;
}

export interface ActivityPollVoter {
    id: number;
    avatar: string;
    name: string;
}

export interface ActivityPollOption {
    id: number;
    text: string;
    vote_count: number;
    voters: ActivityPollVoter[];
}

export interface ActivityPoll {
    id: number;
    question: string;
    is_anonymous: boolean;
    is_multiple: boolean;
    max_choices: number;
    allow_vote_change: boolean;
    /** @deprecated Compatibility alias for selection_count. */
    total_votes: number;
    selection_count: number;
    respondent_count: number;
    has_voted: boolean;
    user_selection: number[];
    options: ActivityPollOption[];
}

export interface ActivityLikeUser {
    id: number;
    name: string;
    slug: string;
    avatar: string;
}

export const getPinnedActivity = (
    context: string,
    groupId?: number,
    translationLanguage?: string,
) =>
    client
        .get<Activity | null>('iarf/v1/activity/pinned', {
            params: { context, group_id: groupId, translation_language: translationLanguage },
        })
        .then((res) => res.data);

export const setPinnedActivity = (activityId: number, context: string, groupId?: number) =>
    client
        .post('iarf/v1/activity/pin', { activity_id: activityId, context, group_id: groupId })
        .then((res) => res.data);

export const toggleActivitySubscription = (
    id: number,
): Promise<{ success: boolean; is_subscribed: boolean }> =>
    client
        .post<{ success: boolean; is_subscribed: boolean }>('iarf/v1/activity/subscribe', { id })
        .then((res) => res.data);

export const getTags = () => client.get<string[]>('iarf/v1/tags').then((res) => res.data);

export const getActivityTopics = (
    themeSlug?: string,
    groupId: number | null = null,
    perPage = 50,
    page = 1,
): Promise<ActivityTopicSummary[]> => {
    const path = groupId ? `iarf/v1/groups/${groupId}/topics` : 'iarf/v1/activity/topics';
    return client
        .get<ActivityTopicSummary[]>(path, {
            params: {
                heading: themeSlug || 'general',
                page,
                per_page: perPage,
            },
        })
        .then((res) => res.data);
};

export const getThemeSubscriptions = () =>
    client.get<string[]>('iarf/v1/themes/subscriptions').then((res) => res.data);

export const toggleThemeSubscription = (slug: string, context: string) =>
    client
        .post<{ is_subscribed: boolean }>('iarf/v1/themes/subscribe', { slug, context })
        .then((res) => res.data);

export const deleteTopic = (
    title: string,
    groupId: number | null = null,
): Promise<{ deleted?: boolean }> =>
    client
        .delete<{ deleted?: boolean }>('iarf/v1/topics', {
            data: { title, group_id: groupId },
        })
        .then((res) => res.data);

export const toggleTopicNotifyAll = (
    groupId: number,
    title: string,
    enabled: boolean,
): Promise<{ success?: boolean }> =>
    client
        .post<{ success?: boolean }>(`iarf/v1/groups/${groupId}/topics/notify-all`, {
            title,
            enabled,
        })
        .then((res) => res.data);

export const moveTopicToTheme = (
    groupId: number,
    topic: string,
    theme: string,
): Promise<{ success?: boolean }> =>
    client
        .post<{ success?: boolean }>(`iarf/v1/groups/${groupId}/topics/move-theme`, {
            topic,
            theme,
        })
        .then((res) => res.data);

export const moveFlattenActivity = (
    activityId: number,
    topic: string,
    flatten: boolean,
): Promise<{ success?: boolean }> =>
    client
        .post<{ success?: boolean }>(`iarf/v1/activity/${activityId}/move`, { topic, flatten })
        .then((res) => res.data);

export const getActivityPoll = (id: number): Promise<ActivityPoll> =>
    client.get<ActivityPoll>(`iarf/v1/activity-polls/${id}`).then((res) => res.data);

export const voteActivityPoll = (pollId: number, optionIds: number[]): Promise<ActivityPoll> =>
    client
        .post<ActivityPoll>('iarf/v1/activity-polls/vote', {
            poll_id: pollId,
            option_ids: optionIds,
        })
        .then((res) => res.data);

export const getActivityLikes = (id: number): Promise<ActivityLikeUser[]> =>
    client.get<ActivityLikeUser[]>(`iarf/v1/activity/${id}/likes`).then((res) => res.data);

export const getActivityContext = (id: number) =>
    client.get(`iarf/v1/activity/${id}/context`).then((res) => res.data);

export const revokeTopicGuest = (
    groupId: number,
    topicTitle: string,
    userId: number,
): Promise<{ revoked: boolean }> =>
    client
        .post<{ revoked: boolean }>(`iarf/v1/groups/${groupId}/topics/revoke-guest`, {
            topic: topicTitle,
            user_id: userId,
        })
        .then((res) => res.data);

export const getSharedGroupTopicThread = (
    groupId: number,
    topicTitle: string,
    rootId?: number,
): Promise<SharedGroupTopicThread> =>
    client
        .get<SharedGroupTopicThread>(`iarf/v1/groups/${groupId}/topics/shared-thread`, {
            params: {
                topic: topicTitle,
                root_id: rootId || undefined,
            },
        })
        .then((res) => res.data);
