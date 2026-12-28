import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repositoryRoot = path.resolve(frontendRoot, '..');

function sourceFiles(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const resolved = path.join(directory, entry.name);
        return entry.isDirectory() ? sourceFiles(resolved) : [resolved];
    });
}

test('application source does not call native browser dialogs', () => {
    const nativeDialog = /(^|[^\w.])(?:window\.)?(alert|confirm|prompt)\s*\(/m;
    const offenders = sourceFiles(path.join(frontendRoot, 'src'))
        .filter((file) => /\.tsx?$/.test(file))
        .filter((file) => nativeDialog.test(fs.readFileSync(file, 'utf8')))
        .map((file) => path.relative(frontendRoot, file));

    assert.deepEqual(offenders, []);
});

test('shared feedback host owns queued, accessible toasts and app dialogs', () => {
    const host = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/feedback/FeedbackHost.tsx'),
        'utf8',
    );
    const mount = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/feedback/mountFeedbackSystem.ts'),
        'utf8',
    );
    const toast = fs.readFileSync(path.join(frontendRoot, 'src/shared/feedback/toast.ts'), 'utf8');
    const dialog = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/feedback/dialog.ts'),
        'utf8',
    );
    const main = fs.readFileSync(path.join(frontendRoot, 'src/main.tsx'), 'utf8');
    const shell = fs.readFileSync(path.join(frontendRoot, 'src/network-shell.tsx'), 'utf8');

    assert.match(host, /MAX_VISIBLE_TOASTS/);
    assert.match(host, /aria-live=/);
    assert.match(host, /tone === 'danger' \? 'alertdialog' : 'dialog'/);
    assert.match(host, /useModalDialog\(/);
    assert.match(mount, /id = 'iarf-feedback-root'/);
    assert.match(mount, /AppearanceProvider/, 'feedback root mounts inside the owned v1 boundary');
    assert.match(mount, /data-iarf-appearance.*v1/, 'feedback root declares the v1 boundary');
    assert.match(mount, /createElement\(FeedbackHost\)/, 'feedback host still renders the queue');
    assert.match(toast, /TOAST_SHOW_EVENT/);
    assert.match(toast, /pendingToasts/);
    assert.match(toast, /window\.IARF_TOAST\s*=\s*toast/);
    assert.match(dialog, /Promise<boolean>/);
    assert.match(dialog, /Promise<string \| null>/);
    assert.match(dialog, /pendingRequests/);
    assert.match(main, /mountFeedbackSystem\(\)/);
    assert.match(shell, /mountFeedbackSystem\(\)/);
});

test('toast viewports follow the launcher reserve below and the header offset above', () => {
    const host = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/feedback/FeedbackHost.tsx'),
        'utf8',
    );
    const toast = fs.readFileSync(path.join(frontendRoot, 'src/shared/feedback/toast.ts'), 'utf8');
    const chrome = fs.readFileSync(
        path.join(frontendRoot, 'src/styles/network-shell-chrome.css'),
        'utf8',
    );

    assert.match(toast, /placement\?:\s*'top'\s*\|\s*'bottom'/);
    assert.match(host, /iarf-toast-viewport--top/);
    assert.match(host, /item\.placement === 'top'/);
    // The bottom stack reads the published reserve; no hard-coded launcher size remains.
    assert.match(host, /var\(--iarf-launcher-reserve-block-end, 0px\)/);
    assert.doesNotMatch(host, /4\.25rem/);
    // The top stack sits below the site header tokens (chrome sheet wins, Tailwind fallback matches).
    assert.match(
        chrome,
        /\.iarf-toast-viewport--top\s*{[\s\S]*?var\(--header-height-mobile, 72px\)/,
    );
    assert.match(
        chrome,
        /@media \(min-width: 640px\) \{[\s\S]*?\.iarf-toast-viewport--top\s*{[\s\S]*?var\(--header-height-desktop, 92px\)/,
    );
});

test('message notifications preserve sender and preview through authenticated user rooms', () => {
    const realtimeBridge = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/realtime/RealtimeBridge.tsx'),
        'utf8',
    );
    const chatArea = fs.readFileSync(
        path.join(frontendRoot, 'src/features/messaging/components/ChatArea.tsx'),
        'utf8',
    );
    const relay = fs.readFileSync(path.join(repositoryRoot, 'socket-server/server.js'), 'utf8');
    const messagingService = fs.readFileSync(
        path.join(
            repositoryRoot,
            'wp-content/plugins/iarf-network/inc/services/class-messaging-service.php',
        ),
        'utf8',
    );

    assert.match(realtimeBridge, /socket\.on\('thread_updated'/);
    assert.match(realtimeBridge, /new URLSearchParams\(window\.location\.search\)/);
    assert.match(realtimeBridge, /toast\.message\(/);
    assert.match(realtimeBridge, /data\.sender_name/);
    assert.match(realtimeBridge, /data\.preview/);
    assert.match(chatArea, /Number\(msg\.thread_id\) !== Number\(threadId\)/);
    assert.match(relay, /io\.in\(`user_\$\{recipientId\}`\)\.fetchSockets\(\)/);
    assert.match(relay, /socket\.rooms\.has\(threadRoom\)/);
    assert.match(relay, /io\.to\(socket\.id\)\.emit\('new_message'/);
    assert.doesNotMatch(relay, /io\.to\(`thread_\$\{event\.thread_id\}`\)\.emit\('new_message'/);
    assert.match(relay, /socket\.data\.userId/);
    assert.match(messagingService, /'sender_name'\s*=>\s*bp_core_get_user_displayname/);
    assert.match(messagingService, /'preview'\s*=>/);
});
