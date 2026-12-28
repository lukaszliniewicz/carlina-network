export interface MessageSendAttachmentSnapshot {
    attachmentId?: number;
    url: string;
    type: string;
    name: string;
}

export interface MessageSendReplySnapshot {
    id?: number | string;
    name: string;
    content: string;
}

export interface MessageSendLogicalPayload {
    renderedMessage: string;
    attachmentData: MessageSendAttachmentSnapshot | null;
    replyToData: MessageSendReplySnapshot | null;
    recipients: Array<number | string>;
    threadId: number | string | null;
    isNewConversation: boolean;
}

export interface MessageSendRetryIdentity {
    signature: string;
    key: string;
}

export interface MessageSendCrypto {
    randomUUID?: () => string;
    getRandomValues?: (array: Uint8Array) => Uint8Array;
}

const MESSAGE_IDEMPOTENCY_KEY_PATTERN = /^[A-Za-z0-9_.:-]{16,128}$/;

/**
 * Build an explicit, order-preserving signature for the complete send input.
 * The signature is kept with the draft on this device, so an unsent message keeps its key.
 * It is never sent.
 */
export const createMessageSendSignature = (payload: MessageSendLogicalPayload): string =>
    JSON.stringify({
        renderedMessage: payload.renderedMessage,
        attachmentData: payload.attachmentData
            ? payload.attachmentData.attachmentId
                ? { attachmentId: payload.attachmentData.attachmentId }
                : {
                      attachmentId: null,
                      url: payload.attachmentData.url,
                      type: payload.attachmentData.type,
                      name: payload.attachmentData.name,
                  }
            : null,
        replyToData: payload.replyToData
            ? {
                  id: payload.replyToData.id ?? null,
                  name: payload.replyToData.name,
                  content: payload.replyToData.content,
              }
            : null,
        recipients: payload.recipients,
        threadId: payload.threadId,
        isNewConversation: payload.isNewConversation,
    });

const randomFallbackKey = (): string => {
    const entropy = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
    const key = `msg-${entropy}`.replace(/[^A-Za-z0-9_.:-]/g, '');
    return key.length >= 16 ? key.slice(0, 128) : key.padEnd(16, '0');
};

/**
 * Generate a caller key accepted by the backend idempotency contract.
 * randomUUID is preferred; getRandomValues covers browsers without UUID support.
 * The final fallback keeps the request valid in older/non-browser test hosts.
 */
export const createMessageSendIdempotencyKey = (
    cryptoApi: MessageSendCrypto | undefined = typeof globalThis !== 'undefined'
        ? (globalThis.crypto as MessageSendCrypto | undefined)
        : undefined,
): string => {
    if (typeof cryptoApi?.randomUUID === 'function') {
        try {
            const uuid = cryptoApi.randomUUID();
            if (MESSAGE_IDEMPOTENCY_KEY_PATTERN.test(uuid)) return uuid;
        } catch {
            // Fall through to the available entropy source.
        }
    }

    if (typeof cryptoApi?.getRandomValues === 'function') {
        try {
            const bytes = cryptoApi.getRandomValues(new Uint8Array(24));
            const key = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
            if (MESSAGE_IDEMPOTENCY_KEY_PATTERN.test(key)) return key;
        } catch {
            // Fall through to the compatibility fallback.
        }
    }

    return randomFallbackKey();
};

export const getMessageSendRetryIdentity = (
    payload: MessageSendLogicalPayload,
    retainedIdentity: MessageSendRetryIdentity | null,
    createKey: () => string = createMessageSendIdempotencyKey,
): MessageSendRetryIdentity => {
    const signature = createMessageSendSignature(payload);
    if (retainedIdentity?.signature === signature) return retainedIdentity;
    return { signature, key: createKey() };
};
