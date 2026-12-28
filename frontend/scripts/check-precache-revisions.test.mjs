import assert from 'node:assert/strict';
import { test } from 'node:test';
import { precacheRevisionReport } from './check-precache-revisions.mjs';

const DIST = '/wp-content/plugins/iarf-network/frontend/dist/';

// Shaped like the generated worker: the records spread into the list, then the offline suffix.
const worker = (records) =>
    `const Q="${DIST}offline.html";precacheAndRoute([...[${records.join(',')}],{url:Q,revision:\`iarf-neutral-offline-v1\`}]);`;

test('a hashed app file precached with a revision is reported', () => {
    const report = precacheRevisionReport(
        worker([
            `{"revision":"0123456789abcdef0123456789abcdef","url":"${DIST}assets/app-AbC12.js"}`,
            `{"revision":null,"url":"${DIST}assets/lib-XyZ98.js"}`,
        ]),
    );
    assert.equal(report.entries, 3);
    assert.equal(report.assets, 2);
    assert.deepEqual(report.revisioned, [`${DIST}assets/app-AbC12.js`]);
});

test('hashed app files without a revision, and other files with one, pass', () => {
    const report = precacheRevisionReport(
        worker([
            `{"revision":null,"url":"${DIST}assets/app-AbC12.js"}`,
            `{"revision":"0123456789abcdef0123456789abcdef","url":"${DIST}pwa-192.png"}`,
            `{"revision":"fedcba9876543210fedcba9876543210","url":"manifest.webmanifest"}`,
        ]),
    );
    assert.equal(report.assets, 1);
    assert.deepEqual(report.revisioned, []);
});
