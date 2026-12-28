import type { AxiosInstance } from 'axios';
import type { ActivityAttachment } from '@/types';
import { activityVideoHtml } from '../../../shared/utils/activityVideo.ts';

export interface ActivityEditFormValues {
    content: string;
    videoUrls?: string[];
    topic?: string;
    title?: string;
    tags?: string | string[];
    theme?: string;
    poll?: {
        question: string;
        options: string[];
        is_anonymous: boolean;
        is_multiple: boolean;
        max_choices?: number;
        allow_vote_change?: boolean;
    };
}

/** A body as the editor opens it: the stored text with its embedded videos taken out. */
export interface ActivityEditBody {
    content: string;
    videoUrls: string[];
}

export interface ActivityEditPayload {
    content?: string;
    topic?: string;
    tags?: string[];
    theme?: string;
    attachments?: ActivityAttachment[];
    poll?: ActivityEditFormValues['poll'];
}

interface BuildActivityEditPayloadOptions {
    data: ActivityEditFormValues;
    isAuthor: boolean;
    isComment: boolean;
    editAttachments: ActivityAttachment[];
    includePoll: boolean;
    /** The body the editor opened with. Absent when no body is offered: a card, or someone who is not the author. */
    initialBody?: ActivityEditBody;
    /** The topic the editor opened with. A topic left as it was is not sent. */
    initialTopic?: string;
}

const sameVideoUrls = (a: string[], b: string[]) =>
    a.length === b.length && a.every((url, index) => url === b[index]);

const normalizeTags = (tags: ActivityEditFormValues['tags']): string[] => {
    if (Array.isArray(tags)) return tags;
    if (!tags) return [];

    return tags
        .split(',')
        .map((tag) => tag.trim())
        .filter(Boolean);
};

export function buildActivityEditPayload({
    data,
    isAuthor,
    isComment,
    editAttachments,
    includePoll,
    initialBody,
    initialTopic,
}: BuildActivityEditPayloadOptions): ActivityEditPayload {
    const payload: ActivityEditPayload = {};
    const videoUrls = (data.videoUrls || []).filter(Boolean);

    // A poll form has no body field: the text it carries is the composer's copy, rendered as HTML, so it is never
    // sent. A reply has a body field, poll or not.
    const pollForm = includePoll && !isComment;
    // The body goes only when the author changed the text or a video. Otherwise the stored text stays as it was.
    if (
        isAuthor &&
        !pollForm &&
        initialBody &&
        (data.content !== initialBody.content ||
            !sameVideoUrls(videoUrls, initialBody.videoUrls.filter(Boolean)))
    ) {
        payload.content = data.content + videoUrls.map(activityVideoHtml).join('');
    }

    if (isAuthor) {
        payload.attachments = editAttachments;
    }

    // Replies inherit their root topic, tags, and theme. Sending those hidden
    // form values makes the API correctly reject the edit as a 409 conflict.
    if (isComment) {
        return payload;
    }

    // An emptied topic is sent so the server removes it. A topic the editor left as it was is not sent, so a save
    // never clears a topic it did not change.
    const topic = data.topic ?? data.title;
    if (topic !== undefined && topic !== initialTopic) payload.topic = topic;
    payload.tags = normalizeTags(data.tags);
    payload.theme = data.theme;

    if (includePoll && data.poll) {
        // A setting the form does not carry is left out of the request, so the server keeps the stored value.
        payload.poll = {
            question: data.poll.question,
            options: [...data.poll.options],
            is_anonymous: data.poll.is_anonymous,
            is_multiple: data.poll.is_multiple,
            max_choices: data.poll.max_choices,
            allow_vote_change: data.poll.allow_vote_change,
        };
    }

    return payload;
}

/** An activity as the REST API returns it, with the poll the editor loads for it. */
export interface PollEditSource {
    iarf_topic_title?: string;
    iarf_theme?: string;
    iarf_activity_tags?: string[];
    poll: {
        question: string;
        options: Array<{ text: string }>;
        is_anonymous: boolean;
        is_multiple: boolean;
        max_choices?: number;
        allow_vote_change?: boolean;
    };
}

/** The values a poll editor opens with. The REST item names the topic, theme and tags differently from the form. */
export function pollEditStartValues(source: PollEditSource) {
    const { poll } = source;
    return {
        title: source.iarf_topic_title || '',
        theme: source.iarf_theme || '',
        tags: (source.iarf_activity_tags || []).join(', '),
        poll: {
            question: poll.question,
            options: poll.options.map((option) => ({ value: option.text })),
            is_anonymous: poll.is_anonymous,
            is_multiple: poll.is_multiple,
            max_choices: poll.max_choices ?? 0,
            allow_vote_change: poll.is_anonymous ? false : (poll.allow_vote_change ?? false),
        },
    };
}

/**
 * The stored text of an activity. The REST view leaves it out, so only the author's editor asks for the
 * edit context. A reply that does not answer with it is refused, never edited from its rendered HTML.
 */
export async function fetchStoredActivityText(
    client: Pick<AxiosInstance, 'get'>,
    activityId: number,
): Promise<string> {
    type StoredActivity = { content?: { raw?: unknown } };
    const response = await client.get<StoredActivity | StoredActivity[]>(
        `buddypress/v1/activity/${activityId}`,
        { params: { context: 'edit' } },
    );
    // BuddyPress answers the read of one activity with a list of one.
    const stored = Array.isArray(response.data) ? response.data[0] : response.data;
    const raw = stored?.content?.raw;
    if (typeof raw !== 'string') throw new Error('The stored text was not returned.');
    return raw;
}
