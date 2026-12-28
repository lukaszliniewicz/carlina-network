import assert from 'node:assert/strict';
import test from 'node:test';
import {
    getInternalNetworkPath,
    getSafeNavigationHref,
    resolveSafeNavigationUrl,
} from '../src/shared/navigation/safeNavigation.ts';

const base = 'https://network.example.test/network/activity/';
const fallback = '/network/members/me/notifications';

test('safe navigation rejects executable and malformed protocols', () => {
    assert.equal(resolveSafeNavigationUrl('javascript:alert(1)', base), null);
    assert.equal(resolveSafeNavigationUrl('data:text/html,<script>alert(1)</script>', base), null);
    assert.equal(resolveSafeNavigationUrl('http://[invalid', base), null);
});

test('safe navigation resolves relative and HTTPS links', () => {
    assert.equal(
        resolveSafeNavigationUrl('/network/groups/trustees', base)?.href,
        'https://network.example.test/network/groups/trustees',
    );
    assert.equal(
        resolveSafeNavigationUrl('https://www.example.org/resource', base)?.href,
        'https://www.example.org/resource',
    );
});

test('unsafe links resolve to a known-safe fallback', () => {
    assert.equal(
        getSafeNavigationHref('javascript:alert(1)', fallback, base),
        'https://network.example.test/network/members/me/notifications',
    );
});

test('only same-origin paths below the app root are classified as internal', () => {
    const internal = new URL('https://network.example.test/network/groups/1?tab=docs#top');
    assert.equal(
        getInternalNetworkPath(internal, '/network', 'https://network.example.test'),
        '/network/groups/1?tab=docs#top',
    );
    assert.equal(
        getInternalNetworkPath(
            new URL('https://outside.example.test/network/groups/1'),
            '/network',
            'https://network.example.test',
        ),
        null,
    );
    assert.equal(
        getInternalNetworkPath(
            new URL('https://network.example.test/wp-admin/'),
            '/network',
            'https://network.example.test',
        ),
        null,
    );
});
