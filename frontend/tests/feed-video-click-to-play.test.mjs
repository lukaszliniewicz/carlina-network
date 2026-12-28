import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A video in the feed, and a recommended video, is a dark field with a play button. Nothing is
// requested from YouTube until the button is pressed; the player then starts at once on the
// privacy-enhanced host, in the same box. The components are the real modules; the player and the
// library read are stand-ins.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom,
    root,
    createRoot,
    container,
    YouTubePlayer,
    RecommendationCard,
    QueryClient,
    QueryClientProvider,
    activityVideo,
    processContent;
const clients = [];

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as YouTubePlayer } from './src/features/activity/components/YouTubePlayer.tsx';
export { default as RecommendationCard } from './src/shared/components/RecommendationCard.tsx';
export * as activityVideo from './src/shared/utils/activityVideo.ts';
export { processContent } from './src/features/activity/components/activityUtils.ts';
export { QueryClient, QueryClientProvider } from '@tanstack/react-query';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/shared\/i18n\/wordpress$/ }, () => ({
                        path: 'wordpress',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^\.\/Icon$/ }, () => ({
                        path: 'icon',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve(
                        { filter: /^@\/shared\/components\/YouTubeReactPlayer$/ },
                        () => ({ path: 'react-player', namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%s/g, () => values.shift());`,
                            icon: `import { createElement as h } from 'react';
                                export default function Icon({ name, className }) {
                                    return h('span', { 'data-icon': name, className, 'aria-hidden': 'true' });
                                }`,
                            api: `export const getLibraryItem = (id) => globalThis.__libraryItemFor(id);`,
                            // The shared player as it stood: its frame is created with the address at mount.
                            'react-player': `import { createElement as h } from 'react';
                                export default function ReactPlayer({ src }) {
                                    return h('iframe', { src: src.replace('/watch?v=', '/embed/') });
                                }`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        DOMParser: dom.window.DOMParser,
        Element: dom.window.Element,
        Node: dom.window.Node,
        IS_REACT_ACT_ENVIRONMENT: true,
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({
        YouTubePlayer,
        RecommendationCard,
        QueryClient,
        QueryClientProvider,
        activityVideo,
        processContent,
    } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    container = dom.window.document.getElementById('root');
    root = createRoot(container);
});

after(() => {
    // A query client keeps its collection timers alive, which would hold the process open after a failure.
    for (const client of clients) client.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const playButton = () =>
    [...container.querySelectorAll('button')].find((button) =>
        /^Play /.test(button.getAttribute('aria-label') || ''),
    ) ?? null;

const pictures = () => container.querySelectorAll('img, iframe');

const settle = () =>
    act(async () => {
        await new Promise((resolve) => setTimeout(resolve, 0));
    });

test('a feed video loads nothing before the press: no frame, no picture, a play button', async () => {
    await act(() => root.render(React.createElement(YouTubePlayer, { videoId: 'abcdefghijk' })));
    assert.equal(pictures().length, 0, 'no frame or picture is requested before the press');
    const button = playButton();
    assert.ok(button, 'the field has a play button');
    assert.equal(button.getAttribute('aria-label'), 'Play YouTube video');
    assert.equal(button.getAttribute('type'), 'button');
});

test('the play button is a real button, so the keyboard reaches it', async () => {
    await act(() => root.render(React.createElement(YouTubePlayer, { videoId: 'abcdefghijk' })));
    const button = playButton();
    assert.equal(button.tagName, 'BUTTON');
    button.focus();
    assert.equal(dom.window.document.activeElement, button);
});

test('pressing play starts the player on the privacy host at once, in the same box', async () => {
    await act(() => root.render(React.createElement(YouTubePlayer, { videoId: 'abcdefghijk' })));
    const box = container.firstElementChild;
    assert.match(box.className, /aspect-video/, 'the field keeps the video shape');
    await act(() => playButton().click());
    const frame = container.querySelector('iframe');
    assert.ok(frame, 'the player takes the place of the field');
    assert.equal(container.firstElementChild, box, 'the box stays, so the height does not change');
    const address = new URL(frame.getAttribute('src'));
    assert.equal(address.hostname, 'www.youtube-nocookie.com');
    assert.equal(address.pathname, '/embed/abcdefghijk');
    assert.equal(address.searchParams.get('autoplay'), '1');
    assert.match(frame.getAttribute('allow'), /autoplay/);
    assert.equal(frame.getAttribute('title'), 'YouTube video');
});

test('a recommended video waits for the press too, and its button names the video', async () => {
    globalThis.__libraryItemFor = async () => ({
        id: 7,
        title: 'Climate and Lungs',
        source_url: 'https://www.youtube.com/watch?v=abcdefghijk',
        media_type: 'video',
        thumbnail_url: '',
        permalink: 'https://members.invalid/library/7',
        item_author: '',
        terms: { type: [{ slug: 'video', name: 'Video' }] },
    });
    const client = new QueryClient();
    clients.push(client);
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(RecommendationCard, { libraryItemId: 7 }),
            ),
        ),
    );
    await settle();
    assert.equal(pictures().length, 0, 'the card requests no frame before the press');
    const button = playButton();
    assert.equal(button.getAttribute('aria-label'), 'Play video Climate and Lungs');
    await act(() => button.click());
    const frame = container.querySelector('iframe');
    assert.equal(new URL(frame.getAttribute('src')).hostname, 'www.youtube-nocookie.com');
    assert.equal(frame.getAttribute('title'), 'Climate and Lungs');
});

test('playableVideoSrc moves YouTube to the privacy host and only adds autoplay to other hosts', () => {
    const youtube = new URL(
        activityVideo.playableVideoSrc('https://www.youtube.com/embed/abcdefghijk'),
    );
    assert.equal(youtube.hostname, 'www.youtube-nocookie.com');
    assert.equal(youtube.pathname, '/embed/abcdefghijk');
    assert.equal(youtube.searchParams.get('autoplay'), '1');
    assert.equal(youtube.searchParams.get('playsinline'), '1');
    assert.equal(youtube.searchParams.get('rel'), '0');
    const vimeo = new URL(
        activityVideo.playableVideoSrc('https://player.vimeo.com/video/123?h=abc'),
    );
    assert.equal(vimeo.hostname, 'player.vimeo.com');
    assert.equal(vimeo.searchParams.get('h'), 'abc');
    assert.equal(vimeo.searchParams.get('autoplay'), '1');
    assert.equal(activityVideo.playableVideoSrc('not an address'), '');
});

test('a frame in a post becomes a play button, whichever address YouTube gave it', () => {
    const videos = (html) =>
        processContent(html)
            .filter((block) => block.type === 'youtube')
            .map((block) => block.videoId);
    for (const address of [
        'https://www.youtube.com/embed/abcdefghijk',
        'https://www.youtube-nocookie.com/embed/abcdefghijk',
        'https://www.youtube-nocookie.com/embed/abcdefghijk?start=30',
        'https://www.youtube.com/v/abcdefghijk',
        'https://www.youtube.com/watch?feature=share&v=abcdefghijk',
        'https://youtu.be/abcdefghijk',
    ]) {
        assert.deepEqual(
            videos(`<p>Text</p><div class="aspect-video"><iframe src="${address}"></iframe></div>`),
            ['abcdefghijk'],
            address,
        );
    }
    // What the composer writes for a video is recognised when the post is shown.
    assert.deepEqual(videos(activityVideo.videoEmbedHtml('https://youtu.be/abcdefghijk')), [
        'abcdefghijk',
    ]);
    assert.deepEqual(videos('<iframe src="https://player.vimeo.com/video/123"></iframe>'), []);
});

test('a frame already on the privacy host starts with the same settings', () => {
    const source = new URL(
        activityVideo.playableVideoSrc('https://www.youtube-nocookie.com/embed/abcdefghijk'),
    );
    assert.equal(source.searchParams.get('rel'), '0');
    assert.equal(source.searchParams.get('playsinline'), '1');
});
