import assert from 'node:assert/strict';
import test from 'node:test';

import { parseGeneratedPrecache } from './precache-report.mjs';

test('reads a minified generated precache list and its declared offline URL', () => {
    const source =
        'var Q=`/frontend/dist/offline.html`;A([...[{"revision":"r1","url":"assets/app.js"},{"revision":null,"url":"manifest.webmanifest"}],{url:Q,revision:`offline-v1`}]),O();';

    assert.deepEqual(parseGeneratedPrecache(source), [
        { url: 'assets/app.js', revision: 'r1' },
        { url: 'manifest.webmanifest', revision: null },
        { url: '/frontend/dist/offline.html', revision: 'offline-v1' },
    ]);
});

test('ignores marker-like text in comments, strings, and regular expressions', () => {
    const source = String.raw`
        // A([...[{"url":"comment","revision":"r"}]])
        const text = "A([...[{url: 'string', revision: 'r'}]])";
        const pattern = /A\(\[\.\.\.\[/;
        A([...[{"url":"real.js","revision":"real"}]])
    `;

    assert.deepEqual(parseGeneratedPrecache(source), [{ url: 'real.js', revision: 'real' }]);
});

test('rejects missing, malformed, and ambiguous precache lists', () => {
    assert.throws(
        () => parseGeneratedPrecache('const marker="([... [";'),
        /expected one generated precache list/,
    );
    assert.throws(
        () => parseGeneratedPrecache('A([...[{"url":"only-url"}]])'),
        /expected one generated precache list/,
    );
    assert.throws(
        () =>
            parseGeneratedPrecache(
                'A([...[{"url":"one.js","revision":"r"}] ]);B([...[{"url":"two.js","revision":"r"}] ])',
            ),
        /found 2/,
    );
});

test('rejects unsupported literal values and suffix forms', () => {
    assert.throws(
        () => parseGeneratedPrecache('A([...[{"url":getUrl(),"revision":"r"}]])'),
        /url must be a string, no-substitution template, or null literal/,
    );
    assert.throws(
        () => parseGeneratedPrecache('A([...[{"url":"one.js","revision":version}]])'),
        /revision must be a string, no-substitution template, or null literal/,
    );
    assert.throws(
        () =>
            parseGeneratedPrecache(
                'A([...[{"url":"one.js","revision":"r"}],{url:getUrl(),revision:"r"}])',
            ),
        /suffix URL must reference a declared identifier/,
    );
});

test('rejects missing or ambiguous offline URL declarations', () => {
    const suffix = 'A([...[{"url":"one.js","revision":"r"}],{url:OFFLINE,revision:"r"}])';
    assert.throws(
        () => parseGeneratedPrecache(suffix),
        /variable is missing or ambiguous: OFFLINE/,
    );
    assert.throws(
        () => parseGeneratedPrecache(`var OFFLINE="one";let OFFLINE="two";${suffix}`),
        /variable is missing or ambiguous: OFFLINE/,
    );
});

test('rejects unsupported or interpolated offline URL initializers', () => {
    const suffix = 'A([...[{"url":"one.js","revision":"r"}],{url:OFFLINE,revision:"r"}])';
    assert.throws(
        () => parseGeneratedPrecache(`var OFFLINE=getUrl();${suffix}`),
        /string literal initializer/,
    );
    assert.throws(
        () => parseGeneratedPrecache('var OFFLINE=`/offline/${name}`;' + suffix),
        /string literal initializer/,
    );
});

test('reads an offline URL that starts with the base the server names', () => {
    const list = 'A([...[{"url":"one.js","revision":"r"}],{url:OFFLINE,revision:"offline-v1"}])';
    const offline = 'OFFLINE=`${Z}offline.html`;';
    assert.deepEqual(
        parseGeneratedPrecache(`var{siteBase:X,distBase:Z}=paths(self.CONFIG),${offline}${list}`),
        [
            { url: 'one.js', revision: 'r' },
            {
                url: '/wp-content/plugins/iarf-network/frontend/dist/offline.html',
                revision: 'offline-v1',
            },
        ],
    );
    assert.throws(
        () => parseGeneratedPrecache(`var{siteBase:Z}=paths(self.CONFIG),${offline}${list}`),
        /string literal initializer/,
    );
    assert.throws(
        () => parseGeneratedPrecache(`var Z=getBase(),${offline}${list}`),
        /string literal initializer/,
    );
});
