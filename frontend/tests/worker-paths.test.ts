import assert from 'node:assert/strict';
import test from 'node:test';
import { BUILD_DIST_PREFIX, rebaseDistUrl, workerPaths } from '../src/worker/workerPaths.ts';

const movedDist = '/blog/content/plugins/iarf-network/frontend/dist/';
const appDir = '/wp-content/mu-plugins/iarf-network-site/';

test('a worker without server configuration keeps the places the build wrote', () => {
    assert.deepEqual(workerPaths(undefined), {
        siteBase: '/',
        distBase: BUILD_DIST_PREFIX,
        appIcon: `${BUILD_DIST_PREFIX}pwa-192.png`,
        appBadge: `${BUILD_DIST_PREFIX}badge.png`,
    });
});

test('the site root and the plugin folder the server names are used', () => {
    assert.deepEqual(workerPaths({ siteBase: '/blog/', distBase: movedDist }), {
        siteBase: '/blog/',
        distBase: movedDist,
        appIcon: `${movedDist}pwa-192.png`,
        appBadge: `${movedDist}badge.png`,
    });
});

test('a value that is not a path with slashes at both ends is not used', () => {
    assert.deepEqual(workerPaths({ siteBase: 'blog/', distBase: 42 }), {
        siteBase: '/',
        distBase: BUILD_DIST_PREFIX,
        appIcon: `${BUILD_DIST_PREFIX}pwa-192.png`,
        appBadge: `${BUILD_DIST_PREFIX}badge.png`,
    });
    assert.equal(workerPaths({ siteBase: '/blog' }).siteBase, '/');
});

test('the app icon and badge the server names are used, as a path or an https address', () => {
    const named = workerPaths({
        distBase: movedDist,
        appIcon: `${appDir}pwa-192.png`,
        appBadge: 'https://cdn.example.test/badge.png',
    });
    assert.equal(named.appIcon, `${appDir}pwa-192.png`);
    assert.equal(named.appBadge, 'https://cdn.example.test/badge.png');
});

test('an app icon or badge that is not a path or an https address is not used', () => {
    const refused = workerPaths({
        distBase: movedDist,
        appIcon: '//elsewhere.example/icon.png',
        appBadge: 42,
    });
    assert.equal(refused.appIcon, `${movedDist}pwa-192.png`);
    assert.equal(refused.appBadge, `${movedDist}badge.png`);
    assert.equal(
        workerPaths({ appIcon: 'javascript:alert(1)' }).appIcon,
        `${BUILD_DIST_PREFIX}pwa-192.png`,
    );
});

test('a built file keeps its address where the plugin is in the default place', () => {
    const url = `${BUILD_DIST_PREFIX}assets/index-abc.js`;
    assert.equal(rebaseDistUrl(url, BUILD_DIST_PREFIX), url);
});

test('a built file moves to the plugin folder the server names', () => {
    assert.equal(
        rebaseDistUrl(`${BUILD_DIST_PREFIX}assets/index-abc.js`, movedDist),
        `${movedDist}assets/index-abc.js`,
    );
});

test('an address that is not a built file is left as it is', () => {
    assert.equal(rebaseDistUrl('/network/', movedDist), '/network/');
});
