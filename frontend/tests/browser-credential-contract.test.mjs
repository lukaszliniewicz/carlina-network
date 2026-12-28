import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');

test('REST nonces are sent in headers and never embedded in frontend URLs', () => {
    const analytics = read('src/shared/hooks/useAnalytics.ts');
    const sources = [
        analytics,
        read('src/features/groups/pages/GroupMeetings.tsx'),
        read('src/shared/components/ActivityCardFactory.tsx'),
    ].join('\n');

    assert.doesNotMatch(sources, /[?&]_wpnonce=/);
    assert.match(analytics, /'X-WP-Nonce': settings\.nonce/);
    assert.match(analytics, /credentials: 'same-origin'/);
    assert.match(analytics, /keepalive: true/);
});

test('anonymous public routes do not impersonate an expired authenticated session', () => {
    const analytics = read('src/shared/hooks/useAnalytics.ts');
    const client = read('src/api/client.ts');

    assert.match(analytics, /Number\(settings\.user_id\) <= 0/);
    assert.doesNotMatch(analytics, /if \(!settings\.user_id\) return/);
    assert.match(client, /Number\(settings\.user_id\) > 0 &&\s*\(status === 401/);
});

test('iCalendar downloads use the authenticated API client and a blob URL', () => {
    const meetings = read('src/api/meetings.ts');
    assert.match(meetings, /responseType: 'blob'/);
    assert.match(meetings, /URL\.createObjectURL\(blob\)/);
    assert.match(meetings, /URL\.revokeObjectURL\(objectUrl\)/);
});

test('all notification surfaces use the shared protocol allowlist', () => {
    for (const path of [
        'src/shared/components/sidebar/NotificationsPanel.tsx',
        'src/features/directory/components/member-tabs/MemberNotifications.tsx',
        'src/shared/realtime/RealtimeBridge.tsx',
    ]) {
        const source = read(path);
        assert.match(source, /safeNavigation/);
        assert.doesNotMatch(source, /location\.(?:href|assign)\s*=\s*link/);
    }
});
