import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repositoryRoot = path.resolve(frontendRoot, '..');
const readFrontend = (relativePath) =>
    fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

test('pending and suspended accounts render one explicit containment state', () => {
    const app = readFrontend('src/App.tsx');

    assert.match(
        app,
        /const approvalStatus = String\(settings\.approval_status \|\| 'approved'\)\.toLowerCase\(\)/,
    );
    assert.match(app, /if \(approvalStatus !== 'approved'\) return <AccountAccessNotice \/>/);
    assert.match(app, /Account Pending Approval/);
    assert.match(app, /Account Access Restricted/);
    assert.match(
        app,
        /path=\{ROOT\}[\s\S]{0,180}element=\{\s*<ProtectedRoute>\s*<Navigate to=\{`\$\{ROOT\}\/activity`\}/,
    );
    assert.match(
        app,
        /path=\{`\$\{ROOT\}\/members\/:slug`\}\s+element=\{\s*<ProtectedRoute>\s*<MemberView \/>\s*<\/ProtectedRoute>\s*\}/,
    );
    // Nested admin pages (admin/contacts/groups/:groupId) count too.
    const adminRoutes = (
        app.match(/path=\{`\$\{ROOT\}\/admin\/[a-z-]+(?:\/(?:[a-z-]+|:[A-Za-z]+))*`\}/g) || []
    ).length;
    assert.ok(adminRoutes >= 11, 'the admin SPA routes are found');
    assert.equal(
        (
            app.match(
                /element=\{\s*<ProtectedRoute>\s*<Admin[A-Za-z]+ \/>\s*<\/ProtectedRoute>\s*\}/g,
            ) || []
        ).length,
        adminRoutes,
        'every admin SPA route, including profile management, inherits the approval guard',
    );
    assert.doesNotMatch(
        app,
        /approval_status === 'pending'[\s\S]{0,100}<Navigate to=\{`\$\{ROOT\}\/members/,
    );
});

test('unapproved shells do not start member-only background clients', () => {
    const layout = readFrontend('src/shared/components/Layout.tsx');
    const socket = readFrontend('src/shared/context/SocketContext.tsx');
    const shell = readFrontend('src/network-shell.tsx');
    const sidebar = readFrontend('src/shared/components/Sidebar.tsx');
    const analytics = readFrontend('src/shared/hooks/useAnalytics.ts');

    assert.match(
        layout,
        /isLoggedIn && isApproved && !isMessagesPage && \(\s*<SilentErrorBoundary>\s*<QuickMessagesShellLauncher \/>\s*<\/SilentErrorBoundary>\s*\)/,
    );
    assert.match(
        analytics,
        /if \(String\(settings\.approval_status \|\| 'approved'\) !== 'approved'\) return;[\s\S]*?analytics\/visit/,
        'member analytics must not run for unapproved accounts',
    );
    assert.match(
        socket,
        /const realtimeConfigured = approvalStatus === 'approved' && Boolean\(userId && socketUrl\)/,
    );
    assert.match(socket, /if \(!realtimeConfigured \|\| !socketUrl\) return null/);
    assert.match(
        shell,
        /messages: isLoggedIn && isApproved,\s+notifications: isLoggedIn && isApproved,/,
    );
    assert.match(
        shell,
        /isApproved && \(\s*<SilentErrorBoundary>\s*<QuickMessagesShellLauncherLite/,
    );
    // What someone waiting for approval sees and what is not asked for: sidebar-browser.test.mjs.
    assert.match(sidebar, /isApproved && \(startupReady \|\| location\.pathname\.includes/);
});

test('registration messaging agrees with the server-side approval boundary', () => {
    const registration = readFrontend(
        'src/features/directory/registration/RegistrationAvailability.tsx',
    );
    const email = fs.readFileSync(
        path.join(repositoryRoot, 'wp-content/plugins/iarf-network/inc/notifications/emails.php'),
        'utf8',
    );

    assert.doesNotMatch(registration, /You may log in, view and edit your profile/);
    assert.match(registration, /sign in to check its status/);
    assert.match(email, /log in to check your registration status/);
    assert.match(email, /'button_text' => __\( 'Check Registration Status'/);
});

test('host-managed Zoom secrets are write-only and actionable', () => {
    const zoom = readFrontend('src/features/directory/pages/AdminZoom.tsx');
    const plugin = fs.readFileSync(
        path.join(repositoryRoot, 'wp-content/plugins/iarf-network/iarf-network.php'),
        'utf8',
    );

    assert.doesNotMatch(zoom, /register\(['"](?:client_secret|webhook_secret)['"]\)/);
    assert.match(zoom, /settings\?\.client_secret_configured/);
    assert.match(zoom, /settings\?\.webhook_secret_configured/);
    assert.match(zoom, /register\('host_user'\)/);
    assert.match(zoom, /special value <me\/> is not accepted/);
    assert.match(
        zoom,
        /Managed in protected host configuration; it is never accepted or\s+returned by this application/,
    );
    assert.doesNotMatch(zoom, /reset\(\{[\s\S]*client_secret:\s*settings\?\.client_secret/);
    assert.match(
        plugin,
        /VAPID credentials are managed only in protected host configuration and cannot be read or changed through WordPress/,
    );
    assert.match(plugin, /'Public key'[\s\S]{0,260}'Configured'[\s\S]{0,100}'Not configured'/);
    assert.match(plugin, /'Private key'[\s\S]{0,260}'Configured'[\s\S]{0,100}'Not configured'/);
    assert.doesNotMatch(plugin, /<input[^>]+(?:vapid|private[_-]?key|public[_-]?key)/i);
});
