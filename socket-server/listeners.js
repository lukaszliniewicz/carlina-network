'use strict';

const { positiveInteger } = require('./security');

// Node ends the process on an unhandled promise rejection, and nothing awaits a
// socket listener's promise. Every listener goes through this guard so that one
// malformed event is logged instead of stopping live messages for everyone.
function guardListener(name, listener) {
    const report = (error) => {
        console.error(`Socket listener ${name} failed:`, error?.message ?? error);
    };
    return (...args) => {
        try {
            const result = listener(...args);
            return typeof result?.catch === 'function' ? result.catch(report) : result;
        } catch (error) {
            report(error);
            return undefined;
        }
    };
}

// Asks what others may see of a member who has just connected, then tells them. A browser that has gone again
// while WordPress was answering is not announced: its disconnect has already been handled, so nothing would take
// the member off the list again. A status the browser sent in the meantime was not shown to anybody yet, so an
// answer that lists the member is applied as a change.
async function announceConnection(socket, { presence, fetchListing, applyListing, updateStatus }) {
    const userId = socket.data.userId;
    const listing = await fetchListing(userId);
    if (!socket.connected) return false;
    if (presence.status(userId) === undefined) presence.setListing(userId, listing);
    else await applyListing(userId, listing);
    await updateStatus(userId);
    socket.emit('online_users_list', presence.listedSnapshot());
    return true;
}

// Payloads come from the client unchecked, so they are read as values, never
// destructured: null has no properties to destructure.
function registerThreadListeners(socket, { authorizeThreadForSocket, revokeThreadAccess, canShareReadReceipt = () => false }) {
    const userId = socket.data.userId;

    socket.on('join_thread', guardListener('join_thread', async (rawThreadId, acknowledge) => {
        const threadId = positiveInteger(rawThreadId);
        const ack = typeof acknowledge === 'function' ? acknowledge : () => {};
        if (!threadId) {
            ack({ ok: false });
            return;
        }

        try {
            const lease = await authorizeThreadForSocket(socket, threadId);
            if (!lease) {
                ack({ ok: false });
                socket.emit('thread_authorization_error', { threadId, reason: 'authorization_denied' });
                return;
            }
            await socket.join(`thread_${threadId}`);
            ack({ ok: true, expiresAt: lease.expiresAt });
        } catch (error) {
            console.error(`Unable to authorize thread ${threadId} for user ${userId}:`, error.message);
            ack({ ok: false });
        }
    }));

    socket.on('leave_thread', guardListener('leave_thread', async (rawThreadId) => {
        const threadId = positiveInteger(rawThreadId);
        if (!threadId) return;
        socket.data.authorizedThreads.delete(threadId);
        await socket.leave(`thread_${threadId}`);
    }));

    socket.on('mark_read', guardListener('mark_read', async (payload, acknowledge) => {
        const threadId = positiveInteger(payload?.threadId);
        const ack = typeof acknowledge === 'function' ? acknowledge : () => {};
        if (!threadId) {
            ack({ ok: false });
            return;
        }
        try {
            if (!await authorizeThreadForSocket(socket, threadId)) {
                await revokeThreadAccess(socket, threadId, 'authorization_denied');
                ack({ ok: false });
                return;
            }
        } catch {
            await revokeThreadAccess(socket, threadId);
            ack({ ok: false });
            return;
        }
        // The others in the thread learn of the read only when the reader and they both send read receipts.
        // The reader's own other devices keep their read state in step either way.
        const receipt = { threadId, userId, time: new Date().toISOString() };
        try {
            const inThread = await socket.nsp.in(`thread_${threadId}`).fetchSockets();
            for (const other of inThread) {
                if (other.id === socket.id) continue;
                const otherUserId = other.data?.userId;
                if (otherUserId === userId || canShareReadReceipt(userId, otherUserId)) {
                    other.emit('message_read', receipt);
                }
            }
        } catch (error) {
            console.error(`Unable to tell thread ${threadId} of a read:`, error.message);
        }
        ack({ ok: true });
    }));
}

module.exports = { announceConnection,
    guardListener,
    registerThreadListeners,
};
