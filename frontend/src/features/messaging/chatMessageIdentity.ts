/** Temporary optimistic keys never identify a persisted server message. */
export const isPersistedChatMessageId = (id: number | string) =>
    (typeof id === 'number' || /^\d+$/.test(id)) &&
    Number.isSafeInteger(Number(id)) &&
    Number(id) > 0;
