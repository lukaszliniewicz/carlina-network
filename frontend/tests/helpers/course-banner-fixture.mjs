import { course, startCourseFixture } from './course-timezone-fixture.mjs';

// The course banner (lessons plan 6.2, P1b) on the release build: an invented course with a
// session held last week (with a recording), a session held at two named times, a dated session
// and one with no date yet. Meeting links point at the fixture server.
export const PAST = '2035-01-13T16:00:00Z'; // Sat 13 Jan, 17:00 CET
export const MAIN = '2035-01-20T16:00:00Z'; // Sat 20 Jan, 17:00 CET
export const JAPAN = '2035-01-21T08:00:00Z'; // Sun 21 Jan, 09:00 CET
export const WEEK_TWO = '2035-01-27T16:00:00Z'; // Sat 27 Jan, 17:00 CET
export const at = (iso, minutes) => new Date(Date.parse(iso) + minutes * 60_000);

export const LONG_TITLE =
    'Listening across traditions: reading old hymns together, with notes on their music, their translators and the places where they were first sung aloud';

// Invented artwork: a light sky over dark hills, so the scrim is tested on both.
export const coverSvg = `<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900">
<defs><linearGradient id="sky" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f4e6c8"/><stop offset="0.55" stop-color="#e9b98a"/><stop offset="1" stop-color="#b8735a"/></linearGradient></defs>
<rect width="1600" height="900" fill="url(#sky)"/>
<circle cx="1220" cy="250" r="120" fill="#fff4d6"/>
<path d="M0 620 C 260 520 420 560 640 600 S 1100 520 1600 610 V 900 H 0 Z" fill="#5d4a5f"/>
<path d="M0 720 C 300 650 520 700 820 690 S 1300 640 1600 700 V 900 H 0 Z" fill="#2f2a3d"/>
<g fill="#ffffff" opacity="0.55"><circle cx="220" cy="140" r="3"/><circle cx="420" cy="90" r="2"/><circle cx="700" cy="160" r="2.5"/><circle cx="950" cy="80" r="2"/></g>
</svg>`;

const recordingTrack = (entityId) => ({
    id: 900 + entityId,
    entity_type: 'syllabus',
    entity_id: entityId,
    role: 'main',
    language_code: 'en',
    timeline_group: 'original',
    readiness_status: 'ready',
    is_default: true,
    sources: [
        {
            provider: 'library',
            library_version_id: 41,
            readiness_status: 'ready',
            is_default: true,
            source_url: '/fixture-recording.mp4',
        },
    ],
});

// Long enough that the banner scrolls away on every size.
const description = Array.from(
    { length: 8 },
    (_, index) =>
        `<p>Part ${index + 1} of an invented session description. We read a short passage together, ` +
        'talk about what it asks of us, and leave time for questions from everyone who joins.</p>',
).join('');

const unit = (id, slug, title, start, minutes, link = '', extra = {}) => ({
    id,
    slug,
    title,
    type: 'live',
    sort_order: id,
    start_date: start,
    duration_minutes: minutes,
    description,
    attachments: [],
    media_tracks: [],
    occurrences: [],
    zoom_join_url: link,
    ...extra,
});

/**
 * The course read: `layout` is the header layout, `image` whether the course has a cover,
 * `viewer` whether the reader may view the content. `kind` is `live` (every unit meets live),
 * `mixed` (a self-paced course: its undated unit is a lesson) or `lessons` (a self-paced course
 * with no dates or meetings). `single` is a one-session webinar whose session has the course's
 * title. `unitLanguage` is the language the read resolved for Week 1 and its time slots.
 */
export function bannerCourse({
    origin = '',
    viewer = true,
    layout = 'immersive',
    image = true,
    longTitle = false,
    courseTitle = '',
    kind = 'live',
    single = false,
    unitLanguage = '',
}) {
    const link = (name) => `${origin}/meeting-fixture/${name}`;
    const own = unitLanguage ? { resolved_language: unitLanguage } : {};
    const cover = image
        ? {
              image_url: '/fixture-cover.svg',
              image_original_url: '/fixture-cover.svg',
              image_width: 1600,
              image_height: 900,
          }
        : { image_url: '' };
    return {
        ...course,
        ...(courseTitle ? { title: courseTitle } : {}),
        ...cover,
        description,
        header_layout: layout,
        header_image_fit: 'cover',
        is_enrolled: viewer,
        capabilities: {
            ...course.capabilities,
            can_view_content: viewer,
            can_enroll: !viewer,
            can_leave: viewer,
        },
        ...(kind === 'live' ? {} : { type: 'self-paced', content_locking: false }),
        ...(single ? { type: 'webinar' } : {}),
        syllabus: single
            ? [unit(10, 'fixture-course-1', 'Fixture course 1', MAIN, 90, link('main'))]
            : kind === 'lessons'
              ? [
                    unit(5, 'opening-circle', 'Opening circle', null, 60),
                    unit(10, 'week-1-opening', 'Week 1: Opening', null, 90),
                    unit(20, 'week-2-practice', 'Week 2: Practice', null, 60),
                    unit(30, 'week-3-to-follow', 'Week 3: To follow', null, 60),
                ]
              : [
                    unit(5, 'opening-circle', 'Opening circle', PAST, 60, '', {
                        media_tracks: [recordingTrack(5)],
                    }),
                    unit(
                        10,
                        'week-1-opening',
                        longTitle ? LONG_TITLE : 'Week 1: Opening',
                        MAIN,
                        90,
                        '',
                        {
                            ...own,
                            occurrences: [
                                unit(
                                    11,
                                    'main-session',
                                    'Main session',
                                    MAIN,
                                    90,
                                    link('main'),
                                    own,
                                ),
                                unit(
                                    12,
                                    'japan-friendly',
                                    'Japan-friendly discussion',
                                    JAPAN,
                                    60,
                                    link('japan'),
                                    own,
                                ),
                            ],
                        },
                    ),
                    unit(20, 'week-2-practice', 'Week 2: Practice', WEEK_TWO, 60, link('week-two')),
                    unit(30, 'week-3-to-follow', 'Week 3: To follow', null, 60),
                ],
    };
}

/**
 * A fixture server for one variant of the course; `close()` when done. `recording` is a video's
 * bytes (WebM) for the session's player; without it the player reports that it cannot load.
 */
export async function startBannerFixture(dist, variant = {}, fixtureOptions = {}, recording) {
    const state = { origin: '' };
    const read = () => bannerCourse({ ...variant, origin: state.origin });
    const send = (response, type, body) => {
        response.setHeader('Content-Type', type);
        response.end(body);
        return true;
    };
    const fixture = await startCourseFixture(dist, read(), {
        ...fixtureOptions,
        handleRequest: (request, response, url) => {
            if (url.pathname === '/fixture-cover.svg')
                return send(response, 'image/svg+xml', coverSvg);
            if (url.pathname === '/fixture-recording.mp4') {
                if (recording) return send(response, 'video/webm', recording);
                response.writeHead(404).end();
                return true;
            }
            if (url.pathname.startsWith('/meeting-fixture/'))
                return send(response, 'text/html', '<!doctype html><title>Outside</title>');
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/1')
                return send(response, 'application/json', JSON.stringify(read()));
            return false;
        },
    });
    state.origin = fixture.origin;
    return fixture;
}
