import assert from 'node:assert/strict';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

// The helpers that rewrite a post's group and member links, and that route a click on a link to the
// Network. The module is the real activityUtils.ts, bundled against this site's address.

const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://iarf.test/network/' });
globalThis.window = dom.window;
globalThis.window.IARF_Settings = { app_root: '/network' };
globalThis.document = dom.window.document;

let directory;
let rewriteLinks;
let handleInternalNetworkLinkClick;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-activity-links-'));
    const { outputFiles } = await build({
        entryPoints: [path.join(frontend, 'src/features/activity/components/activityUtils.ts')],
        bundle: true,
        write: false,
        format: 'esm',
        platform: 'browser',
        external: ['react'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
    });
    const file = path.join(directory, 'activityUtils.mjs');
    await writeFile(file, outputFiles[0].text);
    ({ rewriteLinks, handleInternalNetworkLinkClick } = await import(pathToFileURL(file).href));
});

after(async () => {
    if (directory) await rm(directory, { recursive: true, force: true });
});

const anchorHtml = (href) => `<p><a href="${href}">link</a></p>`;

test('a group or member address on this site opens its Network page', () => {
    assert.equal(
        rewriteLinks(anchorHtml('https://iarf.test/groups/water-council/')),
        anchorHtml('/network/groups/water-council'),
    );
    assert.equal(rewriteLinks(anchorHtml('/members/ada/')), anchorHtml('/network/members/ada'));
});

test('a group link on another site keeps its own address', () => {
    for (const href of [
        'https://www.facebook.com/groups/water-council/',
        'https://www.linkedin.com/groups/12345/',
        'https://example.org/members/ada/',
    ]) {
        assert.equal(rewriteLinks(anchorHtml(href)), anchorHtml(href), href);
    }
});

test('a link into a group page beyond its name is left as written', () => {
    const html = anchorHtml('https://iarf.test/groups/water-council/forum/');
    assert.equal(rewriteLinks(html), html);
});

function clickEvent(anchor, options = {}) {
    return {
        target: anchor,
        button: 0,
        defaultPrevented: false,
        metaKey: false,
        ctrlKey: false,
        shiftKey: false,
        altKey: false,
        ...options,
        preventDefault() {
            this.defaultPrevented = true;
        },
        stopPropagation() {},
    };
}

function anchorElement(href) {
    const anchor = document.createElement('a');
    anchor.setAttribute('href', href);
    document.body.replaceChildren(anchor);
    return anchor;
}

test('a plain click on a Network link navigates once', () => {
    const visits = [];
    const event = clickEvent(anchorElement('/network/members/ada'));
    assert.equal(
        handleInternalNetworkLinkClick(event, (p) => visits.push(p)),
        true,
    );
    assert.deepEqual(visits, ['/network/members/ada']);
});

test('a click a router link has already handled is not routed a second time', () => {
    const visits = [];
    const event = clickEvent(anchorElement('/network/groups/water-council'));
    event.preventDefault();
    assert.equal(
        handleInternalNetworkLinkClick(event, (p) => visits.push(p)),
        false,
    );
    assert.deepEqual(visits, []);
});

test('modified and middle clicks keep the browser behaviour for a new tab or window', () => {
    for (const options of [
        { button: 1 },
        { ctrlKey: true },
        { metaKey: true },
        { shiftKey: true },
        { altKey: true },
    ]) {
        const visits = [];
        const event = clickEvent(anchorElement('/network/groups/water-council'), options);
        assert.equal(
            handleInternalNetworkLinkClick(event, (p) => visits.push(p)),
            false,
            JSON.stringify(options),
        );
        assert.deepEqual(visits, [], JSON.stringify(options));
        assert.equal(event.defaultPrevented, false, JSON.stringify(options));
    }
});
