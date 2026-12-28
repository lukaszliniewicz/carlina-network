import { course as baseCourse } from './course-timezone-fixture.mjs';
import { startBannerFixture } from './course-banner-fixture.mjs';

// The Plan & sessions outline (lessons plan P8b) on the release build: the banner fixture's
// server and settings, with the REST API answered by `page.route` (see installPlanRoutes).
// The fixture course is live, in Europe/London: Opening (501, dated, one text), Practice
// (502, repeated at two times), Poetry (503, no date) and Today (504, no date), under
// Module 1 / Module 2 with Module 3 empty. content_revision 40.
export const PLAN_PATH = '/network/courses/1/manage/plan';
const COURSE = '/wp-json/iarf-lms/v1/courses/1';
const SYLLABUS_REVISION = 'a'.repeat(64);

const occurrence = (id, slug, title, start) => ({
    id,
    slug,
    title,
    type: 'live',
    sort_order: id,
    start_date: start,
    duration_minutes: 60,
    description: '<p>Synthetic session description.</p>',
    attachments: [],
    contributors: [],
    occurrences: [],
    media_tracks: [],
    zoom_join_url: '',
});

const unit = (id, slug, title, start, extra = {}) => ({
    id,
    slug,
    title,
    type: 'live',
    sort_order: id,
    start_date: start,
    duration_minutes: 60,
    description: '<p>Synthetic session description.</p>',
    attachments: [],
    contributors: [],
    occurrences: [],
    media_tracks: [],
    zoom_join_url: '',
    ...extra,
});

/**
 * The fixture course read. With `withSections` false the structure has no `sections` key
 * (a course without sections: the outline is flat and offers no section commands).
 */
const READ_TOKEN = 'b'.repeat(64);
const THEIRS_TOKEN = 'c'.repeat(64);

export function planCourse({ withSections = true } = {}) {
    return {
        ...structuredClone(baseCourse),
        id: 1,
        slug: '1',
        title: 'Fixture course 1',
        status: 'draft',
        type: 'live',
        timezone: 'Europe/London',
        source_language: 'en',
        content_revision: 40,
        published_revision: 40,
        capabilities: {
            ...baseCourse.capabilities,
            can_manage_course: true,
            can_view_content: true,
            can_publish: false,
            can_translate: false,
        },
        feature_flags: {},
        syllabus: [
            unit(501, 'opening', 'Opening', '2026-11-21T17:00:00Z'),
            unit(502, 'practice', 'Practice', null, {
                occurrences: [
                    occurrence(
                        601,
                        'practice-first',
                        'Practice, first time',
                        '2026-11-28T17:00:00Z',
                    ),
                    occurrence(
                        602,
                        'practice-second',
                        'Practice, second time',
                        '2026-12-05T17:00:00Z',
                    ),
                ],
            }),
            unit(503, 'poetry', 'Poetry', null),
            unit(504, 'today', 'Today', null),
        ],
        course_materials: [],
        media_tracks: [],
        structure: {
            pages: [
                {
                    id: 901,
                    syllabus_id: 501,
                    title: 'Opening text',
                    sort_order: 0,
                    reading_minutes: 5,
                    word_count: 900,
                },
            ],
            ...(withSections
                ? {
                      sections: [
                          {
                              id: 11,
                              title: 'Module 1',
                              description: 'Foundations',
                              unit_ids: [501, 502],
                              split: false,
                          },
                          {
                              id: 12,
                              title: 'Module 2',
                              description: '',
                              unit_ids: [503, 504],
                              split: false,
                          },
                      ],
                      empty_sections: [{ id: 13, title: 'Module 3', description: 'Going deeper' }],
                      no_meeting: [],
                  }
                : { no_meeting: [] }),
        },
    };
}

/** The banner fixture's server (dist assets and settings) for the plan outline tests. */
export function startPlanFixture(dist) {
    return startBannerFixture(dist, { layout: 'immersive' });
}

const structureFromPut = (sections) => ({
    sections: (sections ?? [])
        .filter((section) => section.unit_ids.length > 0)
        .map((section) => ({
            id: section.id ?? 14,
            title: section.title,
            description: section.description,
            unit_ids: section.unit_ids,
            split: false,
        })),
    no_meeting: [],
    empty_sections: (sections ?? [])
        .filter((section) => section.unit_ids.length === 0)
        .map((section) => ({
            id: section.id ?? 15,
            title: section.title,
            description: section.description,
        })),
});

/**
 * Answer every `/wp-json/` request the plan page makes, and record what arrived.
 * Course reads, the syllabus preview and save, and the structure save are stateful:
 * a syllabus save is read back (revision 41, a new unit taking id 505), and a
 * successful structure save is read back at revision 42. With `failFirstStructurePut`
 * the first structure save answers 409 `course_revision_conflict`, as the PHP does.
 * The shell's own reads (settings, languages, sidebar groups, unread counts and
 * the analytics visit) mirror course-timezone-fixture.mjs; anything else is
 * recorded in `unanswered` and answered 404 so the test fails on it rather
 * than hanging.
 */
export async function installPlanRoutes(
    page,
    { withSections = true, failFirstStructurePut = false, staleSyllabus = false } = {},
) {
    const initial = planCourse({ withSections });
    let savedCourse = null;
    let savedStructure = null;
    let structurePuts = 0;
    const requests = [];
    const unanswered = [];

    // `staleSyllabus`: the form's read carries READ_TOKEN; someone else then saves, so the
    // first plan save is refused, and the next read is theirs (a renamed first unit).
    let theirsSaved = false;
    const currentCourse = () => {
        if (staleSyllabus) {
            const course = structuredClone(savedCourse ?? initial);
            if (theirsSaved && !savedCourse) {
                course.syllabus[0].title = 'Opening (theirs)';
                course.content_revision = 45;
            }
            course.syllabus_revision = theirsSaved ? THEIRS_TOKEN : READ_TOKEN;
            return course;
        }
        if (savedStructure)
            return {
                ...structuredClone(savedCourse ?? initial),
                content_revision: 42,
                structure: structuredClone(savedStructure),
            };
        if (savedCourse) return structuredClone(savedCourse);
        return structuredClone(initial);
    };

    const savedFromPayload = (payload) => {
        let nextId = 505;
        const syllabus = (payload.items ?? []).map((item, index) => {
            const id = item.id ? Number(item.id) : nextId++;
            const original = initial.syllabus.find((session) => session.id === id);
            return {
                ...structuredClone(original ?? {}),
                id,
                slug: original?.slug ?? `session-${id}`,
                title: item.title,
                description: item.description,
                start_date: item.start_time ?? null,
                start_time: item.start_time ?? null,
                duration_minutes: item.duration,
                sort_order: index,
                attachments: item.attachments ?? [],
                contributors: item.contributors ?? [],
                recording_plan: item.recording_plan ?? original?.recording_plan ?? 'inherit',
                occurrences: (item.occurrences ?? []).map((slot, slotIndex) => {
                    const slotId = slot.id
                        ? Number(slot.id)
                        : (original?.occurrences?.[slotIndex]?.id ?? 0);
                    const slotOriginal =
                        original?.occurrences?.find((candidate) => candidate.id === slotId) ??
                        original?.occurrences?.[slotIndex] ??
                        {};
                    return {
                        ...structuredClone(slotOriginal),
                        id: slotId,
                        slug: slotOriginal.slug ?? `slot-${slotId || slotIndex}`,
                        title: slot.title,
                        description: slot.description,
                        start_date: slot.start_time ?? null,
                        start_time: slot.start_time ?? null,
                        duration_minutes: slot.duration,
                        sort_order: slotIndex,
                        attachments: slot.attachments ?? [],
                        contributors: slot.contributors ?? [],
                        occurrences: [],
                    };
                }),
            };
        });
        return {
            ...structuredClone(initial),
            syllabus,
            content_revision: 41,
            structure: structuredClone(initial.structure),
        };
    };

    const summaryFor = (payload) => ({
        create: (payload.items ?? []).filter((item) => !item.id).length,
        update: (payload.items ?? []).filter((item) => item.id).length,
        delete: 0,
        course_materials_from: (payload.course_materials ?? []).length,
        course_materials_to: (payload.course_materials ?? []).length,
    });

    const fulfill = (route, status, body) =>
        route.fulfill({
            status,
            contentType: 'application/json',
            body: JSON.stringify(body),
        });

    await page.route(
        (url) => url.pathname.startsWith('/wp-json/'),
        async (route) => {
            const request = route.request();
            const url = new URL(request.url());
            const method = request.method();
            const { pathname } = url;
            const text = request.postData();
            let body = null;
            try {
                body = text ? JSON.parse(text) : null;
            } catch {
                body = text;
            }
            const record = { method, pathname, body, kind: null };
            requests.push(record);

            if (
                method === 'GET' &&
                (pathname === COURSE || pathname === '/wp-json/iarf-lms/v1/courses/by-slug/1')
            ) {
                record.kind = 'course-read';
                return fulfill(route, 200, currentCourse());
            }
            if (method === 'POST' && pathname === `${COURSE}/syllabus/preview`) {
                record.kind = 'syllabus-preview';
                return fulfill(route, 200, {
                    summary: summaryFor(body ?? {}),
                    content_revision: 40,
                    current_revision: SYLLABUS_REVISION,
                    syllabus_revision: SYLLABUS_REVISION,
                    changes: { create: [], update: [], delete: [] },
                });
            }
            if (method === 'POST' && pathname === `${COURSE}/syllabus`) {
                record.kind = 'syllabus-save';
                if (staleSyllabus && !theirsSaved) {
                    theirsSaved = true;
                    return fulfill(route, 409, {
                        code: 'syllabus_revision_conflict',
                        message: 'The syllabus changed after it was read.',
                        data: { status: 409 },
                    });
                }
                savedCourse = savedFromPayload(body ?? {});
                return fulfill(route, 200, {
                    success: true,
                    mode: 'replace',
                    applied_revision: SYLLABUS_REVISION,
                    summary: summaryFor(body ?? {}),
                    content_revision: 41,
                    save_state: 'saved',
                    queued_work: [],
                    warnings: [],
                });
            }
            if (method === 'PUT' && pathname === `${COURSE}/structure`) {
                record.kind = 'structure-put';
                structurePuts += 1;
                if (failFirstStructurePut && structurePuts === 1) {
                    return fulfill(route, 409, {
                        code: 'course_revision_conflict',
                        message: 'The course changed after it was read.',
                        data: {
                            status: 409,
                            expected_revision: body?.expected_revision ?? null,
                            content_revision: 41,
                        },
                    });
                }
                const structure = structureFromPut(body?.sections);
                savedStructure = { pages: structuredClone(initial.structure.pages), ...structure };
                return fulfill(route, 200, {
                    structure,
                    content_revision: 42,
                    checks: [],
                    dry_run: false,
                });
            }
            if (method === 'GET' && pathname.endsWith('/iarf-lms/v1/settings'))
                return fulfill(route, 200, {
                    localization_editor_enabled: false,
                    async_publication_enabled: false,
                    partner_learning_enabled: false,
                    recording_plan_default: 'unspecified',
                });
            if (method === 'GET' && pathname.endsWith('/iarf-lms/v1/languages'))
                return fulfill(route, 200, []);
            if (method === 'GET' && pathname.endsWith('/sidebar/groups'))
                return fulfill(route, 200, []);
            if (method === 'GET' && pathname.endsWith('/unread-count'))
                return fulfill(route, 200, { count: 0 });
            if (method === 'POST' && pathname === '/wp-json/iarf/v1/analytics/visit')
                return fulfill(route, 200, { success: true });

            unanswered.push(`${method} ${pathname}`);
            return fulfill(route, 404, {
                code: 'fixture_unanswered',
                message: `Unanswered fixture request ${method} ${pathname}`,
                data: { status: 404 },
            });
        },
    );

    return {
        requests,
        unanswered,
        /** The course's own requests (preview, saves, reads, structure), in arrival order. */
        relevant: () => requests.filter((request) => request.kind).map((request) => request.kind),
        relevantFrom: (index) =>
            requests
                .slice(index)
                .filter((request) => request.kind)
                .map((request) => request.kind),
    };
}
