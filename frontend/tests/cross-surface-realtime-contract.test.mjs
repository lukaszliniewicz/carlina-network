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

test('the ordinary-page shell owns one shared query cache and realtime provider', () => {
    const shell = readFrontend('src/network-shell.tsx');
    const widgetHost = readFrontend(
        'src/features/messaging/components/QuickMessagesWidgetShellHost.tsx',
    );

    assert.match(shell, /<QueryClientProvider client=\{queryClient\}>/);
    assert.match(shell, /<SocketProvider>/);
    assert.match(shell, /<RealtimeBridge surface="shell" \/>/);
    // The app and the shell count in one place, with the keys the bridge refreshes.
    const counts = readFrontend('src/shared/components/sidebar/useSidebarCounts.ts');
    assert.match(shell, /useSidebarCounts\(/);
    assert.match(readFrontend('src/shared/components/Sidebar.tsx'), /useSidebarCounts\(/);
    assert.match(counts, /queryKey:\s*\['inbox-info'\]/);
    assert.match(counts, /queryKey:\s*\['notifications-count'\]/);
    assert.doesNotMatch(widgetHost, /QueryClientProvider|new QueryClient/);
});

test('socket transport is router-independent and presentation lives in the bridge', () => {
    const context = readFrontend('src/shared/context/SocketContext.tsx');
    const bridge = readFrontend('src/shared/realtime/RealtimeBridge.tsx');
    const chatArea = readFrontend('src/features/messaging/components/ChatArea.tsx');

    assert.doesNotMatch(context, /useNavigate|useLocation|thread_updated/);
    assert.doesNotMatch(chatArea, /from 'react-router'|useNavigate|<Link/);
    assert.match(bridge, /socket\.on\('thread_updated'/);
    assert.match(bridge, /socket\.on\('message_updated', handleThreadEvent\)/);
    assert.doesNotMatch(bridge, /socket\.on\('message_updated', handleThreadUpdated\)/);
    assert.match(
        bridge,
        /const handleThreadEvent = \(data: ThreadEventPayload = \{\}\) => \{\s*invalidateMessages\(/,
    );
    assert.match(bridge, /socket\.on\('notification_changed'/);
    assert.match(bridge, /invalidateQueries\(\{ queryKey: \['inbox-info'\] \}\)/);
    assert.match(bridge, /invalidateQueries\(\{ queryKey: \['notifications-count'\] \}\)/);
    assert.match(bridge, /getQuickMessageState\(\)/);
});

test('notification changes originate from BuddyPress lifecycle hooks and remain authoritative via REST', () => {
    const loader = readRepository('wp-content/plugins/iarf-network/inc/notifications.php');
    const lifecycle = readRepository(
        'wp-content/plugins/iarf-network/inc/notifications/realtime.php',
    );
    const bridge = readFrontend('src/shared/realtime/RealtimeBridge.tsx');

    assert.match(loader, /notifications\/realtime\.php/);
    assert.match(lifecycle, /bp_notification_before_save/);
    assert.match(lifecycle, /bp_notification_after_save/);
    assert.match(lifecycle, /bp_notification_before_update/);
    assert.match(lifecycle, /bp_notification_before_delete/);
    assert.match(
        lifecycle,
        /register_shutdown_function\(\s*'iarf_notifications_realtime_flush'\s*\)/,
    );
    assert.match(bridge, /'buddypress\/v1\/notifications'/);
    assert.match(bridge, /Number\(item\.id \|\| 0\) === notificationId/);
    assert.doesNotMatch(bridge, /setQueryData\(\['notifications', 'flyout'\]/);
});

test('thread rows use native keyboard-operable controls', () => {
    const threadItem = readFrontend('src/features/messaging/components/ThreadItem.tsx');

    assert.match(threadItem, /<button/);
    assert.match(threadItem, /type="button"/);
    assert.match(threadItem, /aria-current=/);
    assert.doesNotMatch(threadItem, /<div\s+onClick=/);
    assert.doesNotMatch(threadItem, /dangerouslySetInnerHTML/);
});
