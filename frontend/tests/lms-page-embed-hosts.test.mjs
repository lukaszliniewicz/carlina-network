/**
 * Course texts may embed a site's own hosts. The browser allows the hosts the server sends with the app settings
 * (`page_embed_hosts`), and no others. tests/lms_page_embed_hosts_test.php applies the same cases to the server
 * (tests/fixtures/lms-page/site-embed-cases.json).
 *
 *   npm run test:lms-page-embed-hosts
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { loadPageSchema, repoRoot, vocabularyPath } from './helpers/lms-page-schema.mjs';

const vocabulary = JSON.parse(fs.readFileSync(vocabularyPath, 'utf8'));
const shared = JSON.parse(
    fs.readFileSync(path.join(repoRoot, 'tests/fixtures/lms-page/site-embed-cases.json'), 'utf8'),
);
// What the server sends: the vocabulary file's hosts, then the site's.
const serverHosts = [...vocabulary.embed_hosts, ...shared.site_hosts];

let withSite;
let withoutSite;

before(async () => {
    withSite = await loadPageSchema({ serverSettings: { page_embed_hosts: serverHosts } });
    withoutSite = await loadPageSchema();
});

after(() => {
    withSite?.close();
    withoutSite?.close();
});

test('the browser allows the site hosts the server sends, and refuses the rest, as the server does', () => {
    for (const item of shared.cases) {
        assert.equal(withSite.isPageEmbedUrl(item.src), item.accepted, `${item.note}: ${item.src}`);
    }
});

test("without the server list, only the vocabulary file's hosts are allowed", () => {
    assert.equal(withoutSite.isPageEmbedUrl('https://www.youtube.com/embed/abc'), true);
    assert.equal(withoutSite.isPageEmbedUrl('https://video.example.org/embed/abc'), false);
    assert.equal(withoutSite.isPageEmbedUrl('https://Video.Example.ORG/embed/abc'), false);
});

test('a reader sees an embed from a site host, and an embed from another host is removed', () => {
    const frame = (src) => `<p>Watch.</p><iframe src="${src}" title="A talk"></iframe>`;
    assert.match(
        withSite.sanitizePageHtml(frame('https://video.example.org/embed/abc')),
        /<iframe[^>]*video\.example\.org/,
    );
    assert.doesNotMatch(
        withSite.sanitizePageHtml(frame('https://evil.example/embed/abc')),
        /<iframe/,
    );
    assert.doesNotMatch(
        withoutSite.sanitizePageHtml(frame('https://video.example.org/embed/abc')),
        /<iframe/,
    );
});
