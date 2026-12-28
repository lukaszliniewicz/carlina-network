import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

// A frame of another site in a text is a button until it is pressed. The module is the real one, with the
// real policy in front of it.

const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, holdEmbeds, releaseEmbeds, sanitizeHtml;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { holdEmbeds, releaseEmbeds } from './src/shared/security/heldEmbeds.ts';
export { sanitizeHtml } from './src/shared/security/sanitizeHtml.ts';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'browser',
        format: 'iife',
        globalName: 'held',
        tsconfig: path.join(frontend, 'tsconfig.json'),
        logLevel: 'silent',
        plugins: [
            {
                name: 'words',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/shared\/i18n\/wordpress$/ }, () => ({
                        path: 'words',
                        namespace: 'words',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'words' }, () => ({
                        contents:
                            'export const __ = (text) => text; export const sprintf = (text, ...v) => { let i = 0; return text.replace(/%s/g, () => v[i++]); };',
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html><body><main></main></body></html>', {
        url: 'https://members.example.test/network/',
        runScripts: 'outside-only',
    });
    dom.window.eval(`${compiled.outputFiles[0].text}; window.held = held;`);
    ({ holdEmbeds, releaseEmbeds, sanitizeHtml } = dom.window.held);
});

after(() => dom.window.close());

const show = (html) => {
    const main = dom.window.document.querySelector('main');
    main.innerHTML = holdEmbeds(sanitizeHtml(html));
    return main;
};
const press = (element) =>
    element.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true, cancelable: true }));

test('a video of another site is asked for only after a press, in the same place', () => {
    const main = show(
        '<p>Before</p><div class="aspect-video"><iframe src="https://www.youtube.com/embed/abcdefghijk" title="A talk"></iframe></div><p>After</p>',
    );
    assert.equal(main.querySelector('iframe'), null);
    const button = main.querySelector('.aspect-video > button');
    assert.match(button.textContent, /Play video.*A talk.*Loads from YouTube when you press/s);

    press(button.querySelector('.iarf-held-embed-action'));
    const frame = main.querySelector('.aspect-video > iframe');
    const source = new URL(frame.src);
    assert.equal(source.hostname, 'www.youtube-nocookie.com');
    assert.equal(source.searchParams.get('autoplay'), '1');
    assert.match(frame.allow, /autoplay/);
    assert.equal(frame.title, 'A talk');
    assert.ok(frame.getAttribute('sandbox'), 'the policy’s sandbox stays on the frame');
    assert.equal(dom.window.document.activeElement, frame);
    assert.equal(main.querySelector('button'), null);
});

test('a document of another site says where it comes from, and opens at its own address', () => {
    const main = show(
        '<iframe src="https://docs.google.com/document/d/x/preview" height="600"></iframe>',
    );
    const button = main.querySelector('button');
    assert.match(button.textContent, /Show content.*Loads from Google when you press/s);
    press(button);
    const frame = main.querySelector('iframe');
    assert.equal(frame.src, 'https://docs.google.com/document/d/x/preview');
    assert.equal(frame.getAttribute('height'), '600');
});

test('frames of the site itself, and texts without a frame, stay as they are', () => {
    const own = sanitizeHtml('<iframe src="/network/events/"></iframe>');
    assert.equal(holdEmbeds(own), own);
    assert.equal(holdEmbeds('<p>Only words</p>'), '<p>Only words</p>');
});

test('a passage that is quoted or copied has its video again, and none of the button’s words', () => {
    const text = sanitizeHtml(
        '<p>Before</p><iframe src="https://www.youtube.com/embed/abcdefghijk" title="A talk" width="560"></iframe><p>After</p>',
    );
    const quoted = sanitizeHtml(releaseEmbeds(holdEmbeds(text)));
    assert.doesNotMatch(quoted, /button|Play video|Loads from/);
    const main = dom.window.document.querySelector('main');
    main.innerHTML = quoted;
    const frame = main.querySelector('iframe');
    assert.equal(frame.getAttribute('src'), 'https://www.youtube.com/embed/abcdefghijk');
    assert.equal(frame.title, 'A talk');
    assert.equal(frame.getAttribute('width'), '560');
    main.innerHTML = '';
    assert.equal(releaseEmbeds('<p>Only words</p>'), '<p>Only words</p>');
});

test('a button written into a text is not taken for a held frame', () => {
    const main = show(
        '<button data-iarf-held-embed="https://evil.example/">Press</button><p>Text</p>',
    );
    assert.equal(main.querySelector('button'), null);
    assert.equal(main.querySelector('iframe'), null);
});
