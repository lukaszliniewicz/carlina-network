import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { normalizeLinkUrlForPreview } from '../src/shared/components/linkPreviewUrl.ts';

const here = path.dirname(fileURLToPath(import.meta.url));
const modalSource = readFileSync(
    path.join(here, '../src/shared/components/PostUpdateModal.tsx'),
    'utf8',
);

test('link preview URL normalization accepts scheme-less input and rejects non-http(s)', () => {
    assert.equal(normalizeLinkUrlForPreview('https://example.com/a'), 'https://example.com/a');
    assert.equal(normalizeLinkUrlForPreview('example.com/a'), 'https://example.com/a');
    assert.equal(normalizeLinkUrlForPreview('  iarf.org  '), 'https://iarf.org/');
    assert.equal(normalizeLinkUrlForPreview(''), null);
    assert.equal(normalizeLinkUrlForPreview('   '), null);
    assert.equal(normalizeLinkUrlForPreview('ftp://example.com/x'), null);
    assert.equal(normalizeLinkUrlForPreview('javascript:alert(1)'), null);
    assert.equal(normalizeLinkUrlForPreview('not a url'), null);
    assert.equal(normalizeLinkUrlForPreview(undefined), null);
});

test('failed previews surface a visible error instead of console-only logging', () => {
    assert.match(modalSource, /previewError/);
    assert.match(modalSource, /role="alert"/);
    assert.ok(
        !modalSource.includes('console.error("Failed to fetch preview"'),
        'preview failures must not be console-only',
    );
});

test('stale previews are invalidated when the URL changes', () => {
    assert.match(modalSource, /linkPreviewUrl/);
    assert.match(
        modalSource,
        /normalizeLinkUrlForPreview\(\s*getValues\('link_url'\),?\s*\) === linkPreviewUrl/,
    );
    assert.match(
        modalSource,
        /normalizeLinkUrlForPreview\(url\) === linkPreviewUrl|previewMatches/,
    );
});

test('preview invalidation lives in the URL change handler, not a setState effect', () => {
    assert.match(modalSource, /handleLinkUrlChange/);
    assert.match(modalSource, /clearStalePreviewForUrlChange/);
    // Exactly one suppression may exist: the pre-existing Undo-restore effect.
    // Preview invalidation must not add setState-in-effect suppressions.
    const suppressions =
        modalSource.match(/eslint-disable-next-line react-hooks\/set-state-in-effect/g) || [];
    assert.equal(suppressions.length, 1);
});

test('concurrent and lifecycle races are fenced by request id', () => {
    assert.match(modalSource, /previewRequestRef/);
    assert.match(modalSource, /request !== previewRequestRef\.current/);
    assert.match(modalSource, /413/);
});

test('post payload only reuses a preview fetched for the current URL', () => {
    assert.match(modalSource, /previewMatches/);
    // A manual link_title edit must never be overwritten by a fetched title.
    assert.match(modalSource, /autoLinkTitleRef/);
    assert.match(modalSource, /currentLinkTitle === autoLinkTitleRef\.current/);
});

test('same-URL retry stays available via explicit Preview action', () => {
    assert.match(modalSource, /onClick=\{fetchPreview\}/);
    assert.match(modalSource, /press Preview to retry|Preview to retry/);
});

test('changing URL while a preview loads still issues a new request', () => {
    assert.match(modalSource, /if \(normalized !== linkPreviewUrl\)\s+void fetchPreview/);
    assert.ok(
        !modalSource.includes('if (!linkUrl || previewLoading) return'),
        'blur must not skip a changed URL while loading',
    );
});

test('undo snapshots only a preview fetched for the submitted URL', () => {
    assert.match(modalSource, /submittedPreviewMatches/);
    assert.match(modalSource, /restoredMatches/);
});

test('auto-suggested titles clear on URL change but manual edits survive', () => {
    assert.match(modalSource, /autoTopicTitleRef/);
    assert.match(modalSource, /getValues\('link_title'\) === autoLinkTitleRef\.current/);
});

test('hidden link fields never block non-link post types', () => {
    assert.match(modalSource, /register\('link_url', \{ required: type === 'link' \}\)/);
    assert.doesNotMatch(modalSource, /register\('link_url', \{ required: true \}\)/);
});

test('invalid URLs are blocked at submit and do not claim the link can still post', () => {
    assert.match(modalSource, /previewErrorCanPost/);
    assert.match(modalSource, /if \(rawUrl && !normalizedSubmitUrl\)/);
    assert.match(modalSource, /type="text"/);
});
