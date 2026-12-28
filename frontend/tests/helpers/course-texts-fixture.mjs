import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { course as baseCourse, startCourseFixture } from './course-timezone-fixture.mjs';

/**
 * A course with texts (lessons plan P3), invented throughout, for the release build. Unit 10 has
 * one text (read in place) and its own recording; unit 20 has two texts, the first of them
 * fixture F (every construct of the vocabulary); unit 30 meets at two times and has one text;
 * unit 40 is still to come and has none; unit 50 is recorded, as is only one of its time slots.
 * The recording is a silent WAV long enough for every time in fixture F, served with byte ranges
 * so the player really seeks.
 */
export const fixtureF = await readFile(
    path.resolve(import.meta.dirname, '../../../tests/fixtures/lms-page/fixture.html'),
    'utf8',
);

const PAST = '2020-01-15T16:00:00Z';
const FUTURE = '2035-01-20T16:00:00Z';
export const AUDIO_SECONDS = 600;

/** 8-bit mono PCM at 8 kHz, all silence: playable everywhere Chromium plays audio. */
export function silentWav(seconds = AUDIO_SECONDS, rate = 8000) {
    const samples = seconds * rate;
    const wav = Buffer.alloc(44 + samples, 0x80);
    wav.write('RIFF', 0, 'ascii');
    wav.writeUInt32LE(36 + samples, 4);
    wav.write('WAVE', 8, 'ascii');
    wav.write('fmt ', 12, 'ascii');
    wav.writeUInt32LE(16, 16);
    wav.writeUInt16LE(1, 20);
    wav.writeUInt16LE(1, 22);
    wav.writeUInt32LE(rate, 24);
    wav.writeUInt32LE(rate, 28);
    wav.writeUInt16LE(1, 32);
    wav.writeUInt16LE(8, 34);
    wav.write('data', 36, 'ascii');
    wav.writeUInt32LE(samples, 40);
    return wav;
}

const outlineOf = (html) =>
    [...html.matchAll(/<h([234]) id="([^"]+)">([\s\S]*?)<\/h\1>/g)].map(([, level, id, text]) => ({
        id,
        level: Number(level),
        text: text
            .replace(/<[^>]+>/g, '')
            .replace(/&amp;/g, '&')
            .replace(/\s+/g, ' ')
            .trim(),
    }));

const paragraphs = (topic, count) =>
    Array.from(
        { length: count },
        (_, index) =>
            `<p>${topic}, part ${index + 1}. Invented reading for the test course: a teacher, a question and a long road between them. The words are here to fill the column at reading size and show how a paragraph breaks across lines of about seventy characters.</p>`,
    ).join('');

/** Text 501, read in place on unit 10. */
export const inPlaceBody =
    `<p>Before the meeting, read this through once. The opening question comes at <a class="iarf-lms-seek" data-iarf-seek="42" href="#recording">00:42</a> in the recording.</p>` +
    paragraphs('Opening', 3) +
    `<h2 id="h-a-first-encounter">A first encounter</h2>` +
    paragraphs('Encounter', 3) +
    `<p>The second chapter of <a class="iarf-lms-material" data-iarf-resource-id="137" data-iarf-page="16" href="https://example.org/library/137/">the reader, pages 16 to 20</a> takes this further, and the speaker returns to it at <a class="iarf-lms-seek" data-iarf-seek="300" href="#recording">05:00</a>.</p>` +
    `<h2 id="h-what-changed">What changed</h2>` +
    paragraphs('Change', 4) +
    `<p>A last point, made near the end at <a class="iarf-lms-seek" data-iarf-seek="540" href="#recording">09:00</a>.</p>`;

/** Text 503, the second of unit 20, with markup the page policy must remove. */
export const hostileBody =
    `<h2 id="h-practice">Practice</h2>` +
    paragraphs('Practice', 2) +
    `<p>Not allowed:<img src="x" onerror="window.__iarfPwned = 1"></p><script>window.__iarfPwned = 2</script>` +
    `<style>body { display: none }</style><svg><circle r="5"></circle></svg>` +
    `<p><a href="javascript:window.__iarfPwned = 3">a bad link</a> and <span class="mention" data-type="mention" data-id="7">@someone</span>.</p>` +
    `<iframe src="https://evil.example/embed"></iframe>`;

/** Text 504 on unit 30: a time in the recording of the first time slot. */
export const slotBody =
    `<p>The first group's discussion turns at <a class="iarf-lms-seek" data-iarf-seek="120" data-iarf-slot="31" href="#recording">02:00</a>.</p>` +
    paragraphs('Discussion', 2);

const defaultTexts = {
    501: { syllabus_id: 10, title: 'Before we meet', body: inPlaceBody, minutes: 3 },
    502: { syllabus_id: 20, title: 'Reading the sources', body: fixtureF, minutes: 2 },
    503: { syllabus_id: 20, title: 'Practice notes', body: hostileBody, minutes: 1 },
    504: { syllabus_id: 30, title: 'For both groups', body: slotBody, minutes: 1 },
};

const recording = (id) => ({
    id,
    entity_type: 'syllabus',
    entity_id: id,
    role: 'main',
    language_code: 'en',
    timeline_group: 'original',
    readiness_status: 'ready',
    is_default: true,
    sources: [
        {
            provider: 'library',
            library_version_id: 900 + id,
            readiness_status: 'ready',
            is_default: true,
            source_url: '/fixture-audio.wav',
        },
    ],
});

const unit = (id, title, extra = {}) => ({
    id,
    slug: `unit-${id}`,
    title,
    type: 'live',
    sort_order: id,
    start_date: PAST,
    duration_minutes: 90,
    description: '<p>Synthetic session description.</p>',
    attachments: [],
    media_tracks: [],
    occurrences: [],
    ...extra,
});

/**
 * @param {object} options
 * @param {boolean} [options.viewer] may view the content (else a teaser; "Enroll now" makes them one)
 * @param {boolean} [options.signedIn]
 * @param {boolean} [options.withTexts] false: the same course with no texts at all
 * @param {string} [options.language] the course's language choice ('de' shows the fallback)
 * @param {string} [options.sourceLanguage] the course's source language
 * @param {boolean} [options.fallback] the read's `fallback` as given (else computed as P2 does)
 * @param {number} [options.pageDelayMs] hold each text's read this long (the loading state)
 * @param {object} [options.texts] the course's texts by id, in place of the invented ones
 * @param {object[]} [options.extraOutline] outline entries added to every text's own
 * @param {string} [options.joinUrl] the meeting link of unit 40, the next live session
 * @param {boolean} [options.liveNow] unit 40 started five minutes ago (live)
 * @param {string[]} [options.prefixedLanguages] languages the course is also served under, as
 *     `/{language}/network/...` with that equivalent
 * @param {object} [options.serverOptions] passed to startCourseFixture
 */
export async function startTextsFixture({
    viewer = true,
    signedIn = true,
    withTexts = true,
    language = 'en',
    sourceLanguage = 'en',
    fallback,
    pageDelayMs = 0,
    texts = defaultTexts,
    extraOutline = [],
    prefixedLanguages = [],
    joinUrl = '',
    liveNow = false,
    serverOptions = {},
    /** More routes, tried after the fixture's own: `(request, response, url) => handled`. */
    handleExtra = null,
} = {}) {
    const state = { origin: '', viewer };
    const pageRequests = [];
    const audio = silentWav();
    const read = () => {
        const reader = {
            id: 137,
            title: 'The reader',
            context: 'reading',
            library_item_id: 41,
            reader_url: `${state.origin}/library/reader/41`,
            reader_format: 'pdf',
            download_url: `${state.origin}/wp-json/iarf-lms/v1/courses/1/attachments/137/download`,
        };
        const translated = language !== 'en';
        return {
            ...baseCourse,
            title: 'Paths of encounter',
            source_language: sourceLanguage,
            is_enrolled: state.viewer,
            capabilities: {
                ...baseCourse.capabilities,
                can_view_content: state.viewer,
                can_enroll: signedIn && !state.viewer,
            },
            feature_flags: translated ? { localized_public_reads: true } : {},
            available_languages: translated
                ? [
                      { language: 'en', source: true, translated_session_count: 4 },
                      {
                          language,
                          has_translated_session: true,
                          available_delivery_level: 'text',
                          learner_ready_session_count: 4,
                      },
                  ]
                : [],
            requested_language: language,
            ...(prefixedLanguages.length
                ? {
                      equivalents: Object.fromEntries(
                          ['en', ...prefixedLanguages].map((code) => [
                              code,
                              `${state.origin}${code === 'en' ? '' : `/${code}`}/network/courses/1/`,
                          ]),
                      ),
                  }
                : {}),
            resolved_language: language,
            course_materials: [
                {
                    id: 138,
                    title: 'Handout',
                    context: 'link',
                    url: 'https://example.org/handout',
                },
            ],
            syllabus: [
                unit(10, 'Encounters', {
                    media_tracks: [recording(10)],
                    attachments: state.viewer ? [reader] : [],
                }),
                unit(20, 'Practices', {
                    media_tracks: [recording(20)],
                    attachments: state.viewer ? [reader] : [],
                }),
                unit(30, 'Two groups', {
                    occurrences: [
                        unit(31, 'First group', { media_tracks: [recording(31)] }),
                        unit(32, 'Second group'),
                    ],
                }),
                unit(40, 'Still to come', {
                    start_date: liveNow ? new Date(Date.now() - 5 * 60_000).toISOString() : FUTURE,
                    ...(joinUrl ? { zoom_join_url: joinUrl } : {}),
                }),
                // A recorded session whose first time slot has no video of its own.
                unit(50, 'Recorded in two groups', {
                    media_tracks: [recording(50)],
                    occurrences: [
                        unit(51, 'Main group'),
                        unit(52, 'Evening group', { media_tracks: [recording(52)] }),
                    ],
                }),
            ],
            structure: {
                pages: withTexts
                    ? Object.entries(texts).map(([id, text], index) => ({
                          id: Number(id),
                          syllabus_id: text.syllabus_id,
                          title: text.title,
                          sort_order: index,
                          reading_minutes: text.minutes,
                          word_count: text.minutes * 200,
                      }))
                    : [],
            },
        };
    };
    const page = (id, requested) => {
        const entry = texts[id];
        if (!withTexts || !entry) return null;
        // A body may be a function, asked on every read (signed addresses change between reads).
        const text = typeof entry.body === 'function' ? { ...entry, body: entry.body() } : entry;
        return {
            id: Number(id),
            syllabus_id: text.syllabus_id,
            title: text.title,
            language: 'en',
            source_language: sourceLanguage,
            // P2 compares primary subtags of the request and the source; empty gives false.
            fallback:
                fallback ??
                (Boolean(requested) &&
                    requested.toLowerCase().split(/[-_]/)[0] !==
                        sourceLanguage.toLowerCase().split(/[-_]/)[0]),
            body: state.viewer ? text.body : null,
            body_hash: state.viewer ? 'f'.repeat(64) : null,
            word_count: text.minutes * 200,
            reading_minutes: text.minutes,
            outline: state.viewer ? [...outlineOf(text.body), ...extraOutline] : [],
            state: 'published',
            differs_from_published: false,
            updated_at: '2026-12-07T12:00:00Z',
        };
    };
    const send = (response, status, type, body) => {
        response.writeHead(status, { 'Content-Type': type });
        response.end(body);
        return true;
    };
    const fixture = await startCourseFixture(
        path.resolve(import.meta.dirname, '../../dist'),
        read(),
        {
            settings: signedIn ? {} : { user_id: 0, user_slug: '', user_name: '' },
            ...serverOptions,
            prefixedLanguages,
            handleRequest: async (request, response, url) => {
                if (
                    request.method === 'POST' &&
                    url.pathname === '/wp-json/iarf-lms/v1/courses/1/enroll' &&
                    signedIn
                ) {
                    state.viewer = true;
                    return send(
                        response,
                        200,
                        'application/json',
                        JSON.stringify({ success: true, status: 'active' }),
                    );
                }
                if (url.pathname === '/wp-json/iarf-lms/v1/courses/1')
                    return send(response, 200, 'application/json', JSON.stringify(read()));
                const pageMatch = /^\/wp-json\/iarf-lms\/v1\/courses\/1\/pages\/(\d+)$/.exec(
                    url.pathname,
                );
                if (pageMatch) {
                    pageRequests.push(url.search);
                    if (pageDelayMs)
                        await new Promise((resolve) => setTimeout(resolve, pageDelayMs));
                    const requested =
                        url.searchParams.get('lang') ?? url.searchParams.get('language') ?? '';
                    const body = page(pageMatch[1], requested);
                    return body
                        ? send(response, 200, 'application/json', JSON.stringify(body))
                        : send(
                              response,
                              404,
                              'application/json',
                              JSON.stringify({ code: 'page_not_found', data: { status: 404 } }),
                          );
                }
                if (url.pathname === '/fixture-audio.wav') {
                    const range = /^bytes=(\d+)-(\d*)$/.exec(request.headers.range || '');
                    const start = range ? Number(range[1]) : 0;
                    const end = range && range[2] ? Number(range[2]) : audio.length - 1;
                    response.writeHead(range ? 206 : 200, {
                        'Content-Type': 'audio/wav',
                        'Accept-Ranges': 'bytes',
                        'Content-Length': end - start + 1,
                        ...(range
                            ? { 'Content-Range': `bytes ${start}-${end}/${audio.length}` }
                            : {}),
                    });
                    response.end(audio.subarray(start, end + 1));
                    return true;
                }
                if (url.pathname.startsWith('/library/reader/'))
                    return send(response, 200, 'text/html', '<!doctype html><title>Reader</title>');
                return handleExtra ? handleExtra(request, response, url) : false;
            },
        },
    );
    state.origin = fixture.origin;
    return { ...fixture, pageRequests, read };
}
