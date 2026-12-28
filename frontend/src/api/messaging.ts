import client from './client';

export interface MessageLikeResponse {
    success: boolean;
    likes: number[];
}

export interface DeleteMessageResponse {
    success: boolean;
    id: number;
}

export interface DeleteThreadResponse {
    success: boolean;
}

export const toggleMessageLike = (id: number | string): Promise<MessageLikeResponse> =>
    client.post<MessageLikeResponse>(`iarf/v1/messages/${id}/like`).then((res) => res.data);

export const deleteMessage = (id: number | string): Promise<DeleteMessageResponse> =>
    client.delete<DeleteMessageResponse>(`iarf/v1/messages/${id}`).then((res) => res.data);

export const deleteThread = (id: number | string): Promise<DeleteThreadResponse> =>
    client.delete<DeleteThreadResponse>(`iarf/v1/messages/thread/${id}`).then((res) => res.data);
