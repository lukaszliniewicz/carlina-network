import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, Player;
const originalAbortController = globalThis.AbortController;
before(async () => {
    dom = new JSDOM('<html lang="en"><body></body></html>', { url: 'https://library.invalid' });
    new Function('window', wpI18nStubScript)(dom.window);
    globalThis.window = dom.window;
    globalThis.AbortController = dom.window.AbortController;
    globalThis.document = dom.window.document;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    dom.window.HTMLMediaElement.prototype.pause = function () {};
    dom.window.HTMLMediaElement.prototype.load = function () {};
    // jsdom has no TextTrackList event surface; caption loading itself has a
    // separate browser fixture. These cases exercise rendered resource choice.
    const captionTracks = new WeakMap();
    Object.defineProperty(dom.window.HTMLTrackElement.prototype, 'track', {
        get() {
            if (!captionTracks.has(this)) captionTracks.set(this, { mode: 'disabled' });
            return captionTracks.get(this);
        },
    });
    const textTrackLists = new WeakMap();
    Object.defineProperty(dom.window.HTMLMediaElement.prototype, 'textTracks', {
        get() {
            if (!textTrackLists.has(this)) {
                const events = new dom.window.EventTarget();
                textTrackLists.set(
                    this,
                    Object.assign([], {
                        addEventListener: events.addEventListener.bind(events),
                        removeEventListener: events.removeEventListener.bind(events),
                    }),
                );
            }
            return textTrackLists.get(this);
        },
    });
    const compiled = await build({
        entryPoints: [path.join(frontend, 'src/features/lms/components/LocalizedMediaPlayer.tsx')],
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'passive-player-boundaries',
                setup(builder) {
                    if (process.env.IARF_CANONICAL_PLAYER_SOURCE)
                        builder.onLoad(
                            { filter: /LocalizedMediaPlayer\.tsx$/ },
                            async ({ path: filename }) => ({
                                contents: await readFile(
                                    process.env.IARF_CANONICAL_PLAYER_SOURCE,
                                    'utf8',
                                ),
                                loader: 'tsx',
                                resolveDir: path.dirname(filename),
                            }),
                        );
                    builder.onResolve(
                        { filter: /YouTubeReactPlayer|useLearningMediaTelemetry|shared\/i18n$/ },
                        ({ path: name }) => ({ path: name, namespace: 'passive' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'passive' }, ({ path: name }) => ({
                        loader: 'tsx',
                        contents: name.includes('YouTubeReactPlayer')
                            ? `import React from 'react'; export default function Player(props){globalThis.__youtubeProps=props;return <div data-youtube-src={props.src}/>}`
                            : name.includes('useLearningMediaTelemetry')
                              ? `const record=(name)=>(...args)=>{globalThis.__telemetry?.push([name,...args]);};export const useLearningMediaTelemetry=()=>({ready:record('ready'),play:record('play'),pause:record('pause'),progress:record('progress'),seek:record('seek'),ended:record('ended'),playbackRate:record('playbackRate'),bufferStart:record('bufferStart'),bufferEnd:record('bufferEnd')});`
                              : `export const interfaceLocale='en';`,
                    }));
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    Player = module.exports.default;
});
after(() => {
    globalThis.AbortController = originalAbortController;
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
});

const source = (source_url, extra = {}) => ({
    provider: 'library',
    library_version_id: 41,
    readiness_status: 'ready',
    is_default: true,
    source_url,
    ...extra,
});
const track = (role = 'main', sources = [source('/main.mp4')], extra = {}) => ({
    id: 7,
    role,
    readiness_status: 'ready',
    timeline_group: 'original',
    language_code: 'en',
    is_default: true,
    sources,
    ...extra,
});
const legacy = {
    youtube_id: 'LEGACYbad01',
    media_url: '/legacy.mp4',
    subtitle_url: '/legacy.vtt',
    subtitle_language: 'en',
};
async function render(entity, check) {
    const host = document.createElement('div');
    document.body.append(host);
    const root = createRoot(host);
    try {
        await act(async () =>
            root.render(
                React.createElement(Player, { entity: { id: 3, ...entity }, pageLanguage: 'en' }),
            ),
        );
        await check(host, async (next) => {
            await act(async () =>
                root.render(
                    React.createElement(Player, { entity: { id: 3, ...next }, pageLanguage: 'en' }),
                ),
            );
        });
    } finally {
        await act(async () => root.unmount());
        host.remove();
    }
}

test('flat-only media cannot create a player or caption resource', async () => {
    await render(legacy, (host) => assert.equal(host.innerHTML, ''));
});
test('canonical source and subtitle URLs win over conflicting flat fields', async () => {
    await render(
        {
            ...legacy,
            media_tracks: [track(), track('subtitle', [source('/canonical.vtt')], { id: 8 })],
        },
        (host) => {
            assert.equal(host.querySelector('video')?.getAttribute('src'), '/main.mp4');
            assert.equal(host.querySelector('track')?.getAttribute('src'), '/canonical.vtt');
            assert.equal(host.querySelector('[data-youtube-src]'), null);
            assert.doesNotMatch(host.innerHTML, /legacy\.mp4|legacy\.vtt|LEGACYbad01/);
        },
    );
});
test('missing canonical caption never resurrects a flat subtitle', async () => {
    await render({ ...legacy, media_tracks: [track()] }, (host) => {
        assert.equal(host.querySelector('video')?.getAttribute('src'), '/main.mp4');
        assert.equal(host.querySelector('track'), null);
    });
});
test('only exact ready tracks and sources may load', async () => {
    for (const media_tracks of [
        [track('main', undefined, { readiness_status: 'quarantine' })],
        [track('main', undefined, { readiness_status: 'published' })],
        [track('main', [source('/unready.mp4', { readiness_status: 'processing' })])],
        [{ role: 'main', status: 'ready', sources: [source('/alias.mp4')] }],
    ])
        await render({ ...legacy, media_tracks }, (host) => assert.equal(host.innerHTML, ''));
});
test('track URL and source aliases cannot bypass canonical source readiness', async () => {
    for (const candidate of [
        track('main', [], { url: '/flat-track.mp4' }),
        track('main', [
            { source_type: 'youtube', youtube_id: 'LEGACYbad01', readiness_status: 'ready' },
        ]),
        track('main', [
            source('', {
                url: '/flat-source.mp4',
                media_url: '/flat-media.mp4',
                source_value: '/flat-value.mp4',
            }),
        ]),
    ])
        await render({ media_tracks: [candidate] }, (host) => assert.equal(host.innerHTML, ''));
});
const youtubeEntity = {
    media_tracks: [
        track('main', [source('', { provider: 'youtube', provider_ref: 'CANONmain01' })]),
    ],
};

test('typed YouTube reference shows a play button and loads on the press, from the privacy host', async () => {
    await render(youtubeEntity, async (host) => {
        assert.equal(
            host.querySelector('[data-youtube-src]'),
            null,
            'nothing loads before the press',
        );
        await act(async () => host.querySelector('button[aria-label^="Play video"]')?.click());
        assert.match(
            host.querySelector('[data-youtube-src]')?.getAttribute('data-youtube-src') || '',
            /^https:\/\/www\.youtube-nocookie\.com\/watch\?v=CANONmain01$/,
        );
    });
});

test('a recording reports nothing before the press, and its play only from the player', async () => {
    globalThis.__telemetry = [];
    await render(youtubeEntity, async (host) => {
        assert.deepEqual(globalThis.__telemetry, [], 'nothing is reported before the press');
        await act(async () => host.querySelector('button[aria-label^="Play video"]')?.click());
        assert.deepEqual(
            globalThis.__telemetry.filter(([name]) => name === 'play'),
            [],
            'the press alone reports no play',
        );
        await act(async () => globalThis.__youtubeProps.onPlay());
        assert.equal(globalThis.__telemetry.filter(([name]) => name === 'play').length, 1);
    });
    globalThis.__telemetry = undefined;
});

async function renderWithControl(check) {
    const host = document.createElement('div');
    document.body.append(host);
    const root = createRoot(host);
    const control = React.createRef();
    try {
        await act(async () =>
            root.render(
                React.createElement(Player, {
                    entity: { id: 3, ...youtubeEntity },
                    pageLanguage: 'en',
                    controlRef: control,
                }),
            ),
        );
        await check(host, control);
    } finally {
        await act(async () => root.unmount());
        host.remove();
    }
}

test('a time from a link waits for the press, and the press starts the recording there', async () => {
    globalThis.__youtubeProps = null;
    await renderWithControl(async (host, control) => {
        let accepted = false;
        await act(async () => {
            accepted = control.current.seekTo(42);
        });
        assert.equal(accepted, true);
        assert.equal(
            host.querySelector('[data-youtube-src]'),
            null,
            'the time alone loads nothing',
        );
        await act(async () => host.querySelector('button[aria-label^="Play video"]')?.click());
        assert.equal(globalThis.__youtubeProps.config.youtube.start, 42);
    });
});

test('the resume button starts the recording at its time at once', async () => {
    globalThis.__youtubeProps = null;
    await renderWithControl(async (host, control) => {
        await act(async () => {
            control.current.play(30);
        });
        assert.ok(host.querySelector('[data-youtube-src]'), 'the player is there at once');
        assert.equal(globalThis.__youtubeProps.config.youtube.start, 30);
    });
});

test('typed YouTube reference fails closed when malformed', async () => {
    for (const url of ['', '/cannot-rescue-malformed-youtube.mp4']) {
        await render(
            {
                ...legacy,
                media_tracks: [
                    track('main', [
                        source(url, {
                            provider: 'youtube',
                            provider_ref: 'https://youtube.com/watch?v=CANONmain01',
                        }),
                    ]),
                ],
            },
            (host) => assert.equal(host.innerHTML, ''),
        );
    }
});
test('separate-video dub remains playable and switches without a flat fallback', async () => {
    await render(
        {
            ...legacy,
            media_tracks: [
                track(),
                track('dub', [source('/dub.mp4')], {
                    id: 9,
                    language_code: 'fr',
                    dub_mode: 'separate_video',
                    is_default: false,
                }),
            ],
        },
        async (host) => {
            const select = [...host.querySelectorAll('select')].find(
                (element) =>
                    host.querySelector(`label[for="${element.id}"]`)?.textContent.trim() ===
                    'Spoken language',
            );
            assert.ok(select);
            await act(async () => {
                select.value = '1';
                select.dispatchEvent(new window.Event('change', { bubbles: true }));
            });
            assert.equal(host.querySelector('video')?.getAttribute('src'), '/dub.mp4');
        },
    );
});
test('alternate audio metadata cannot stand alone as a recording', async () => {
    await render(
        { ...legacy, media_tracks: [track('dub', undefined, { dub_mode: 'alternate_audio' })] },
        (host) => assert.equal(host.innerHTML, ''),
    );
});

test('returning to a failed source after another resource mounts a fresh player', async () => {
    await render({ media_tracks: [track()] }, async (host, update) => {
        const previous = host.querySelector('video');
        assert.ok(previous);
        await act(async () => previous.dispatchEvent(new dom.window.Event('error')));
        await update({
            media_tracks: [track('main', [source('/unready.mp4')], { readiness_status: 'draft' })],
        });
        assert.equal(host.querySelector('video'), null);
        await update({ media_tracks: [track()] });
        const current = host.querySelector('video');
        assert.ok(current);
        assert.notEqual(current, previous);
        assert.equal(current.getAttribute('src'), '/main.mp4');
    });
});
