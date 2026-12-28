'use strict';

const { positiveInteger } = require('./security');

// The plugin sends the preview and the display name as plain text, so they are
// passed on as typed: "<anna@example.org>" and "Ann & <Bo>" stay whole. Only
// whitespace is folded and the ends trimmed.
function noticeText(value) {
    return String(value || '').replace(/\s+/g, ' ').trim();
}

// Rendered markup is only a fallback for a publisher that sends no preview.
function markupText(value) {
    return String(value || '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&quot;/gi, '"')
        .replace(/&#039;/gi, "'")
        .replace(/\s+/g, ' ')
        .trim();
}

function eventPreview(event) {
    const supplied = noticeText(event.preview);
    if (supplied) return supplied;
    const rendered = markupText(event.message?.message?.rendered);
    return rendered || 'You have a new message.';
}

// Sends a verified thread event to the rooms of the members who may see it.
// A member whose access to the thread was revoked receives nothing.
async function deliverThreadEvent(event, threadId, recipients, { io, revocationCache, emitMessageToJoinedRecipientSockets }) {
    switch (event.type) {
        case 'new_message': {
            const senderId = positiveInteger(event.sender_id || event.message?.sender_id);
            const preview = eventPreview(event);
            await emitMessageToJoinedRecipientSockets(recipients, threadId, event.message);
            recipients.forEach((recipientId) => {
                if (recipientId !== senderId && !revocationCache.has(recipientId, threadId)) {
                    io.to(`user_${recipientId}`).emit('thread_updated', {
                        thread_id: threadId,
                        message_id: positiveInteger(event.message?.id),
                        sender_id: senderId,
                        sender_name: noticeText(event.sender_name),
                        preview,
                    });
                }
            });
            break;
        }
        case 'message_read': {
            const readerId = positiveInteger(event.user_id);
            if (
                readerId
                && recipients.includes(readerId)
                && !revocationCache.has(readerId, threadId)
            ) {
                io.to(`user_${readerId}`).emit('thread_read_sync', { threadId });
            }
            break;
        }
        case 'message_deleted':
        case 'message_updated': {
            if (recipients.length === 0) break;
            const payload = {
                threadId,
                messageId: positiveInteger(event.message_id),
            };
            recipients.forEach((recipientId) => {
                if (!revocationCache.has(recipientId, threadId)) {
                    io.to(`user_${recipientId}`).emit(event.type, payload);
                }
            });
            break;
        }
        default:
            break;
    }
}

module.exports = { deliverThreadEvent };
