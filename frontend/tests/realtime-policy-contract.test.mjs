import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repositoryRoot = path.resolve(frontendRoot, '..');
const readFrontend = (relativePath) =>
    fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');
const readRepository = (relativePath) =>
    fs.readFileSync(path.join(repositoryRoot, relativePath), 'utf8');

test('the browser reconciles user and global realtime policy changes', () => {
    const context = readFrontend('src/shared/context/SocketContext.tsx');

    assert.match(context, /newSocket\.on\('realtime_access_revoked'/);
    assert.match(context, /newSocket\.on\('realtime_policy_reset'/);
    assert.match(context, /window\.dispatchEvent\(new Event\('refresh-messages'\)\)/);
    assert.match(context, /window\.location\.reload\(\)/);
});

test('conversation UI handles a revoked or expired thread authorization lease', () => {
    const chatArea = readFrontend('src/features/messaging/components/ChatArea.tsx');

    assert.match(chatArea, /socket\.on\('thread_authorization_error'/);
    assert.match(chatArea, /socket\.off\('thread_authorization_error'/);
    assert.match(
        chatArea,
        /queryClient\.invalidateQueries\(\{ queryKey: \['messages', threadId\] \}\)/,
    );
    assert.match(chatArea, /Realtime updates are unavailable for this conversation/);
});

test('the relay verifies signed events and invalidates complete authorization keys', () => {
    const relay = readRepository('socket-server/server.js');
    const protocol = readRepository('socket-server/security.js');

    assert.match(relay, /verifySocketEventEnvelope\(message, socketEventSecrets\)/);
    assert.match(relay, /eventReplays\.claim\(event\.event_id\)/);
    assert.match(
        relay,
        /authorizationCache\.invalidateThreadUser\(event\.user_id, event\.thread_id\)/,
    );
    assert.match(relay, /authorizationCache\.invalidateUser\(event\.user_id\)/);
    assert.match(relay, /authorizationCache\.clear\(\)/);
    assert.match(relay, /revocationCache\.revoke\(event\.user_id, event\.thread_id\)/);
    assert.match(relay, /!revocationCache\.has\(recipientId, threadId\)/);
    assert.match(relay, /redisSubscriptionReady/);
    assert.doesNotMatch(relay, /JSON\.parse\(message\)/);
    assert.match(protocol, /`\$\{user\}:\$\{thread\}:\$\{version\}`/);
});

test('Redis publication and subscription use separate authenticated boundaries', () => {
    const relay = readRepository('socket-server/server.js');
    const publisher = readRepository('wp-content/plugins/iarf-network/inc/chat-core.php');

    assert.match(relay, /!url\.username/);
    assert.match(relay, /!url\.password/);
    assert.doesNotMatch(relay, /redis:\/\/127\.0\.0\.1:6379/);
    assert.match(publisher, /IARF_SOCKET_REDIS_PUBLISH_USERNAME/);
    assert.match(publisher, /IARF_SOCKET_REDIS_PUBLISH_PASSWORD/);
    assert.match(publisher, /iarf_build_socket_event_envelope/);
});
