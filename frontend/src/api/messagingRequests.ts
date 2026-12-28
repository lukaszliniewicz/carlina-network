import type { AxiosInstance, AxiosResponse } from 'axios';
import type { Thread } from '@/types';

// The bodies the private message forms send. The composer, the thread and the conversation
// header call these. The shared fixtures in tests/fixtures/form-payloads hold the same shapes,
// and the messaging controller checks each one on the server.

export type MessageRequestClient = Pick<AxiosInstance, 'get' | 'post'>;

export interface SendMessageResponse {
    success: boolean;
    id: number;
    thread_id: number;
}

export interface MessageAttachment {
    attachmentId?: number | null;
    legacy?: boolean;
}

/** A new conversation names its members; a reply names the conversation it goes into. */
export type MessageDestination = { recipients: number[] } | { threadId: number };

export interface SendMessageRequest {
    content: string;
    idempotencyKey: string;
    attachmentId?: number | null;
    destination: MessageDestination;
}

export const postPrivateMessage = (
    client: MessageRequestClient,
    request: SendMessageRequest,
): Promise<AxiosResponse<SendMessageResponse>> => {
    const { content, idempotencyKey, attachmentId, destination } = request;
    return client.post<SendMessageResponse>(
        'iarf/v1/messages',
        {
            message: content,
            context: 'edit',
            idempotency_key: idempotencyKey,
            ...(attachmentId ? { attachment_id: attachmentId } : {}),
            ...('recipients' in destination
                ? { recipients: destination.recipients, subject: 'Private Message' }
                : { id: destination.threadId }),
        },
        { headers: { 'Idempotency-Key': idempotencyKey } },
    );
};

export interface MessageEdit {
    content: string;
    attachment?: MessageAttachment | null;
}

export interface UpdateMessageResponse {
    success: boolean;
    message: { rendered: string };
}

/** A legacy attachment is not sent at all, so the server leaves it as it is. */
export const postMessageEdit = (
    client: MessageRequestClient,
    id: number | string,
    edit: MessageEdit,
): Promise<AxiosResponse<UpdateMessageResponse>> =>
    client.post<UpdateMessageResponse>(`iarf/v1/messages/${id}`, {
        message: edit.content,
        ...(edit.attachment?.legacy
            ? {}
            : { attachment_id: edit.attachment?.attachmentId ?? null }),
    });

export interface ThreadSubjectResponse {
    success: boolean;
    subject: string;
}

export const postThreadSubject = (
    client: MessageRequestClient,
    threadId: number | string,
    subject: string | undefined,
): Promise<AxiosResponse<ThreadSubjectResponse>> =>
    client.post<ThreadSubjectResponse>(`iarf/v1/messages/thread/${threadId}/subject`, { subject });

/** The app reads a page without marking the conversation read; the read route marks it. */
export const getThreadPage = (
    client: MessageRequestClient,
    threadId: number | string,
    { beforeId, signal }: { beforeId: number; signal?: AbortSignal },
): Promise<AxiosResponse<Thread>> =>
    client.get<Thread>(`iarf/v1/messages/thread/${threadId}`, {
        params: { before_id: beforeId, mark_read: 0 },
        signal,
    });

export interface ThreadReadResponse {
    success: boolean;
    thread_id: number;
}

/** Sent only while the member has the conversation in view. */
export const postThreadRead = (
    client: MessageRequestClient,
    threadId: number | string,
    signal?: AbortSignal,
): Promise<AxiosResponse<ThreadReadResponse>> =>
    client.post<ThreadReadResponse>(`iarf/v1/messages/thread/${threadId}/read`, undefined, {
        signal,
    });
