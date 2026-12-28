import assert from 'node:assert/strict';
import test from 'node:test';

// This policy is intentionally bound to the WordPress settings at module load.
Object.defineProperty(globalThis, 'window', {
    configurable: true,
    value: {
        IARF_Settings: { app_root: '/network' },
        location: { origin: 'https://network.example.test', pathname: '/network/activity' },
        IARF_NETWORK_SHELL_MODE: false,
    },
});
const { shouldUseDocumentNavigation, isPandataskOwnedRoute, toHref, toDocumentHref, isActiveHref } =
    await import('../src/shared/navigation/networkNavPolicy.ts');

test('Network keeps ordinary in-app links client-side and crosses document owners', () => {
    assert.equal(
        shouldUseDocumentNavigation('/network/groups/trustees', '/network/activity', false),
        false,
    );
    for (const target of ['/library/', '/wp-admin/', '/networkish/groups/1']) {
        assert.equal(shouldUseDocumentNavigation(target, '/network/activity', false), true);
    }
    assert.equal(shouldUseDocumentNavigation('/network/activity', '/library/', false), true);
    assert.equal(shouldUseDocumentNavigation('/network/activity', '/network/groups/a', true), true);
});

test('Pandatask member and group routes always cross their document boundary', () => {
    for (const owner of ['members', 'groups']) {
        for (const tab of ['tasks', 'bug-tracker', 'work-logs']) {
            const target = `/network/${owner}/a/${tab}/item?mode=open#top`;
            assert.equal(isPandataskOwnedRoute(target), true);
            assert.equal(shouldUseDocumentNavigation(target, '/network/activity', false), true);
        }
    }
    for (const target of [
        '/network/groups/a/tasksmith',
        '/network/members/a/activity',
        '/network/groups/a/docs',
    ]) {
        assert.equal(isPandataskOwnedRoute(target), false);
    }
});

test('route objects preserve query/hash and active matching observes path segments', () => {
    assert.equal(
        toHref({ pathname: '/network/groups/a', search: '?tab=docs', hash: '#top' }),
        '/network/groups/a?tab=docs#top',
    );
    assert.equal(isActiveHref('/network/groups/a/', '/network/groups/a/docs', false), true);
    assert.equal(isActiveHref('/network/groups/a', '/network/groups/another', false), false);
    assert.equal(isActiveHref('/network/groups/a', '/network/groups/a/docs', true), false);
});

test('task document URLs avoid the WordPress canonical redirect and preserve state', () => {
    for (const owner of ['members', 'groups']) {
        assert.equal(
            toDocumentHref(`/network/${owner}/a/tasks?status=open#item-2`),
            `/network/${owner}/a/tasks/?status=open#item-2`,
        );
        assert.equal(
            toDocumentHref(`/network/${owner}/a/bug-tracker/`),
            `/network/${owner}/a/bug-tracker/`,
        );
    }
    assert.equal(
        toDocumentHref({
            pathname: '/network/groups/a/tasks',
            search: '?project=2',
            hash: '#item-3',
        }),
        '/network/groups/a/tasks/?project=2#item-3',
    );
    assert.equal(
        toDocumentHref('https://network.example.test/network/members/a/tasks?q=a%20b#top'),
        'https://network.example.test/network/members/a/tasks/?q=a%20b#top',
    );
    for (const target of [
        'https://external.test/network/groups/a/tasks?q=1#x',
        '/network/activity?scope=all#top',
        '/library/',
        'mailto:member@example.test',
    ])
        assert.equal(toDocumentHref(target), target);
});
