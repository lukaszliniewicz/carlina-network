import path from 'node:path';
import { course as baseCourse, startCourseFixture } from './course-timezone-fixture.mjs';
import { fixtureF } from './course-texts-fixture.mjs';

/**
 * The text editor (lessons plan P4) in the release build, over the course fixture's shell.
 *
 * Course 1 has two sessions; text 1 belongs to session 1 (unit 10), which meets in two time
 * slots and has material 137 beside the course's material 138. The manager may edit the
 * structure (`feature_flags.course_structure`, `capabilities.can_manage_course`).
 *
 * The texts API is scripted per test:
 * - every PUT body is recorded in `puts`, in order;
 * - `queuePut({ status, body })` answers the next PUT with that answer, in order;
 * - with no scripted answer the write is accepted: the revision moves on, the text takes the
 *   new body and a fresh `body_hash`, and the answer carries `checks` and no removals;
 * - `refuseWrites: true` answers every PUT with 503 and leaves the text as it was, which is a
 *   server that could not take the save (the situation the device copy is offered for);
 * - `setDraft({ title, body, body_hash, revision })` replaces what the next read of the
 *   working draft returns, which is how a save from another author is staged.
 *
 * The translations of that text (lessons plan P5) are scripted the same way, one row per
 * language, over the page as the source:
 * - `translation: { title, body, status, sourceHash, language }` seeds one row; without it the
 *   language answers 404 `page_translation_not_found` with the source beside the error, which is
 *   what the editor receives for a translation nobody has started;
 * - every PUT body is recorded in `translationPuts` (with the language it was addressed to),
 *   every status POST in `translationStatusCalls`, and every read of a row in `translationReads`;
 * - `queueTranslationPut` / `queueTranslationStatus` answer the next write with `{ status, body }`;
 * - accepted writes move the course revision on and give a changed body a fresh hash; the row's
 *   `stale` is always "the source hash this body was made from is not the source's now";
 * - `refuseTranslationWrites: true` answers every translation PUT with 503 and leaves the row
 *   as it was;
 * - `translationRights: { can_submit, can_approve }` is what the reader may do (TR-66b), carried
 *   on every row: by default an approver. As the server does, `ready` needs approve rights
 *   (403 `page_translation_approval_required`), `in_review` submit rights, a submitter may take
 *   a text back to draft only from review, and a submitter's save to a ready text moves it to
 *   `in_review` with a `translation_sent_for_review` check.
 *
 * The sections' heading translations (P7) are scripted per language:
 * - `sections: [{ id, title, description, translations: { de: { title, description, status } } }]`
 *   seeds them; without it the read answers an empty list, which hides the outline's row;
 * - every PUT body is recorded in `headingPuts` (with its language); `queueHeadingPut` answers
 *   the next one with `{ status, body }`; an accepted write applies its entries (`title: null`
 *   removes a translation) and moves the course revision on.
 *
 * The translation workspace (P5 review) also asks for the course's languages, its
 * localization projection, its assignees, its publication state and the language registry;
 * `shellAnswer` gives each the smallest shape the workspace can read, and `capabilities`
 * switches between an editor and a translator.
 */
/**
 * A time early in the current day, in UTC (the tests' zone). The editor shows a time of the same
 * day as a bare clock time and an earlier day's with its date, so a fixed date here broke every
 * run after the midnight that followed it (10 December 2026).
 */
export const earlyToday = (minutes = 1) => {
    const now = new Date();
    return new Date(
        Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate(), 0, minutes),
    ).toISOString();
};

export async function startTextEditorFixture({
    dist = path.resolve(import.meta.dirname, '../../dist'),
    revision = 7,
    title: pageTitle = 'The reader: Muhammad, Ali and Hajji Bektash Veli',
    body: pageBody = fixtureF,
    bodyHash = 'a'.repeat(64),
    checks = [],
    putResponses = [],
    refuseWrites = false,
    settings = {},
    courseOverrides = {},
    capabilities = {},
    courseLanguages = ['de'],
    translation = null,
    translationPutResponses = [],
    translationStatusResponses = [],
    refuseTranslationWrites = false,
    translationRights = { can_submit: true, can_approve: true },
    sections = [],
    serverOptions = {},
    figureCompleteResponses = [],
} = {}) {
    const state = {
        revision,
        title: pageTitle,
        body: pageBody,
        bodyHash,
        hashCount: 0,
    };
    const puts = [];
    const pageReads = [];
    const queue = [...putResponses];
    const translationPuts = [];
    const translationStatusCalls = [];
    const translationDeletes = [];
    const translationReads = [];
    const translationQueue = [...translationPutResponses];
    const statusQueue = [...translationStatusResponses];
    /** One translation row per language: the editor's unit, and the workspace's list. */
    const translations = new Map();
    const headingPuts = [];
    const headingQueue = [];
    /** Figure uploads (P6): every start, PUT and completion, in order. */
    const figureUploads = { starts: [], bytes: [], completes: [] };
    const figureCompleteQueue = [...figureCompleteResponses];
    const headingSections = sections.map((section) => ({
        ...section,
        description: section.description ?? '',
        translations: { ...(section.translations ?? {}) },
    }));
    const headingsRead = (language) => ({
        course_id: 1,
        content_revision: state.revision,
        language,
        sections: headingSections.map((section) => {
            const row = section.translations[language];
            return {
                id: section.id,
                source: { title: section.title, description: section.description },
                title: row?.title ?? null,
                description: row ? (row.description ?? '') : null,
                status: row?.status ?? null,
                updated_at: row ? '2026-12-09T22:00:00Z' : null,
            };
        }),
    });

    // Ids as the course read sends them (dev, 9 December): strings, where a text's
    // syllabus_id is a number. The editor must match them by value.
    const unit = (id, unitTitle, extra = {}) => ({
        id: String(id),
        title: unitTitle,
        slug: `unit-${id}`,
        type: 'live',
        sort_order: id,
        start_date: '2025-01-15T12:00:00Z',
        duration_minutes: 90,
        description: '<p>Synthetic lesson.</p>',
        attachments: [],
        media_tracks: [],
        occurrences: [],
        ...extra,
    });
    const course = () => ({
        ...baseCourse,
        title: 'Paths of encounter',
        content_revision: state.revision,
        available_languages: courseLanguages.map((language) => ({
            language,
            delivery_level: 'text',
        })),
        capabilities: {
            ...baseCourse.capabilities,
            can_manage_course: true,
            can_view_content: true,
            ...capabilities,
        },
        feature_flags: { course_structure: true },
        course_materials: [
            {
                id: '138',
                title: 'Handout',
                context: 'link',
                url: 'https://example.org/handout',
            },
        ],
        syllabus: [
            unit(10, 'Encounters', {
                attachments: [
                    {
                        id: '137',
                        title: 'The reader (PDF)',
                        context: 'reading',
                        url: 'https://example.org/reader',
                    },
                ],
                occurrences: [unit(11, 'Morning group'), unit(12, 'Evening group')],
            }),
            unit(20, 'Practices'),
        ],
        structure: {
            pages: [
                {
                    id: 1,
                    syllabus_id: 10,
                    title: state.title,
                    sort_order: 0,
                    reading_minutes: 6,
                    word_count: 1300,
                },
            ],
        },
        ...courseOverrides,
    });
    const draft = () => ({
        id: 1,
        syllabus_id: 10,
        title: state.title,
        language: 'en',
        source_language: 'en',
        fallback: false,
        body: state.body,
        body_hash: state.bodyHash,
        word_count: 1300,
        reading_minutes: 6,
        outline: [],
        state: 'draft',
        differs_from_published: false,
        updated_at: earlyToday(4),
    });
    const nextHash = () => {
        state.hashCount += 1;
        return `b${'0'.repeat(55)}${String(state.hashCount).padStart(8, '0')}`;
    };

    // The translations of text 1, over the text itself as the source.
    const translationHash = (count) => `c${'0'.repeat(55)}${String(count).padStart(8, '0')}`;
    let translationHashCount = 0;
    const wordsIn = (html) => {
        const text = String(html || '')
            .replace(/<[^>]+>/g, ' ')
            .replace(/&[a-z]+;/gi, ' ')
            .trim();
        return text ? text.split(/\s+/u).filter(Boolean).length : 0;
    };
    const readingMinutes = (words) => (words === 0 ? 0 : Math.max(1, Math.ceil(words / 220)));
    const source = () => ({ title: state.title, body: state.body, body_hash: state.bodyHash });
    const translationRow = (row) => {
        const words = wordsIn(row.body);
        return {
            language: row.language,
            title: row.title,
            status: row.status,
            word_count: words,
            reading_minutes: readingMinutes(words),
            stale: row.sourceBodyHash !== state.bodyHash,
            source_body_hash: row.sourceBodyHash,
            updated_at: row.updatedAt,
            updated_by: 7,
            body: row.body,
            body_hash: row.bodyHash,
            outline: [],
            source: source(),
            can_submit: Boolean(translationRights.can_submit),
            can_approve: Boolean(translationRights.can_approve),
        };
    };
    const translationSummary = (row) => {
        const full = translationRow(row);
        const { body, body_hash, outline, source: ignoredSource, ...summary } = full;
        return summary;
    };
    const translationWriteAnswer = (row, checks = []) => ({
        ...translationRow(row),
        content_revision: state.revision,
        removed: [],
        checks,
        dry_run: false,
    });
    const statusRefusal = (row, next) => {
        if (translationRights.can_approve) return null;
        if (next === 'ready' || row.status === 'ready') return 'page_translation_approval_required';
        if (!translationRights.can_submit) return 'translation_access_denied';
        if (next === 'draft' && row.status !== 'in_review' && row.status !== 'draft')
            return 'page_translation_approval_required';
        return null;
    };
    if (translation) {
        const body = typeof translation.body === 'string' ? translation.body : '';
        translations.set(translation.language || 'de', {
            language: translation.language || 'de',
            title: typeof translation.title === 'string' ? translation.title : state.title,
            body,
            bodyHash:
                typeof translation.bodyHash === 'string'
                    ? translation.bodyHash
                    : body
                      ? 'd'.repeat(64)
                      : null,
            status: ['ready', 'in_review'].includes(translation.status)
                ? translation.status
                : 'draft',
            sourceBodyHash:
                typeof translation.sourceHash === 'string'
                    ? translation.sourceHash
                    : state.bodyHash,
            updatedAt: '2026-12-09T15:04:00Z',
        });
    }

    const send = (response, status, data) => {
        response.writeHead(status, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify(data));
        return true;
    };
    const readJson = async (request) => {
        let raw = '';
        for await (const chunk of request) raw += chunk;
        try {
            return JSON.parse(raw);
        } catch {
            return {};
        }
    };
    /** Everything else the shell asks for: the shapes its panels expect, and nothing more. */
    const shellAnswer = (url) => {
        if (url.pathname === '/wp-json/iarf-lms/v1/languages')
            return [
                { language_code: 'en', english_name: 'English', native_name: 'English' },
                { language_code: 'de', english_name: 'German', native_name: 'Deutsch' },
                { language_code: 'fr', english_name: 'French', native_name: 'Français' },
            ];
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/languages')
            return {
                content_revision: state.revision,
                languages: courseLanguages.map((language) => ({
                    language,
                    delivery_level: 'text',
                })),
            };
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/localizations')
            return {
                content_revision: state.revision,
                source_entities: [
                    { entity_type: 'course', entity_id: 1, source_hash: state.bodyHash },
                ],
                localizations: [],
            };
        // Read for its revision before a text is marked ready.
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/translation-workspace/de')
            return { content_revision: state.revision, units: [], total_pages: 0 };
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/translation-assignees')
            return { users: [] };
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/translation-invitations')
            return { invitations: [] };
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/media-tracks')
            return {
                media_tracks: [],
                content_revision: state.revision,
                source_subtitle_revisions: [],
            };
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/publication')
            return {
                id: 0,
                revision_id: 0,
                course_id: 1,
                content_revision: state.revision,
                revision_state: 'not_requested',
                published_revision: 0,
                current: false,
                terminal: true,
                poll_after: null,
                recommended_action: 'request_publication',
                can_retry: false,
                retryable: false,
                required_jobs: [],
            };
        if (url.pathname.endsWith('/settings'))
            return {
                localization_editor_enabled: false,
                async_publication_enabled: false,
                partner_learning_enabled: false,
            };
        if (
            url.pathname.endsWith('/content-languages') ||
            url.pathname.endsWith('/languages') ||
            url.pathname.endsWith('/sidebar/groups')
        )
            return [];
        if (url.pathname.endsWith('/partner-learning')) return { status: 'disabled', items: [] };
        if (url.pathname.endsWith('/unread-count')) return { count: 0 };
        if (url.pathname.endsWith('/work') || url.pathname.endsWith('/learning-record'))
            return { items: [] };
        if (url.pathname.endsWith('/capabilities')) return { actions: {} };
        return [];
    };

    const fixture = await startCourseFixture(dist, course(), {
        settings: { is_lms_instructor: true, ...settings },
        ...serverOptions,
        handleRequest: async (request, response, url) => {
            const coursePath = '/wp-json/iarf-lms/v1/courses/1';
            const pagePath = `${coursePath}/pages/1`;
            const translationsPath = `${pagePath}/translations`;
            if (url.pathname === coursePath)
                return send(response, 200, { ...course(), content_revision: state.revision });
            if (url.pathname === `${coursePath}/structure/translations` && request.method === 'GET')
                return send(response, 200, headingsRead(url.searchParams.get('language') || ''));
            const headingsMatch = new RegExp(`^${coursePath}/structure/translations/([^/]+)$`).exec(
                url.pathname,
            );
            if (headingsMatch && request.method === 'PUT') {
                const language = decodeURIComponent(headingsMatch[1]);
                const input = await readJson(request);
                headingPuts.push({ language, ...input });
                const scripted = headingQueue.shift();
                if (scripted) return send(response, scripted.status, scripted.body);
                for (const entry of input.sections ?? []) {
                    const section = headingSections.find((candidate) => candidate.id === entry.id);
                    if (!section) continue;
                    if (entry.title === null) delete section.translations[language];
                    else
                        section.translations[language] = {
                            title: entry.title,
                            description: entry.description ?? '',
                            status:
                                entry.status ?? section.translations[language]?.status ?? 'draft',
                        };
                }
                state.revision = Math.max(state.revision, Number(input.expected_revision) || 0) + 1;
                return send(response, 200, { ...headingsRead(language), dry_run: false });
            }
            if (url.pathname === translationsPath && request.method === 'GET')
                return send(response, 200, {
                    page_id: 1,
                    source: { title: state.title, body_hash: state.bodyHash },
                    translations: [...translations.values()].map(translationSummary),
                });
            const translationMatch = new RegExp(`^${translationsPath}/([^/]+)(/status)?$`).exec(
                url.pathname,
            );
            if (translationMatch) {
                const language = decodeURIComponent(translationMatch[1]);
                const statusPath = translationMatch[2] === '/status';
                const row = translations.get(language);
                if (statusPath && request.method === 'POST') {
                    const input = await readJson(request);
                    translationStatusCalls.push({ language, ...input });
                    const scripted = statusQueue.shift();
                    if (scripted) return send(response, scripted.status, scripted.body);
                    if (!row)
                        return send(response, 404, {
                            code: 'page_translation_not_found',
                            message: 'This translation does not exist.',
                            data: { status: 404, source: source() },
                        });
                    const next = ['ready', 'in_review'].includes(input.status)
                        ? input.status
                        : 'draft';
                    const refusal = statusRefusal(row, next);
                    if (refusal)
                        return send(response, 403, {
                            code: refusal,
                            message:
                                'Only an approver for this language can mark a translation ready.',
                            data: { status: 403 },
                        });
                    row.status = next;
                    state.revision =
                        Math.max(state.revision, Number(input.expected_revision) || 0) + 1;
                    return send(response, 200, translationWriteAnswer(row));
                }
                if (request.method === 'GET') {
                    translationReads.push(language);
                    if (!row)
                        return send(response, 404, {
                            code: 'page_translation_not_found',
                            message: 'This translation has not been started.',
                            data: { status: 404, source: source() },
                        });
                    return send(response, 200, translationRow(row));
                }
                if (request.method === 'DELETE') {
                    const input = await readJson(request);
                    translationDeletes.push({ language, ...input });
                    if (Number(input.expected_revision) !== state.revision)
                        return send(response, 409, {
                            code: 'course_revision_conflict',
                            message: 'The course changed after it was read.',
                            data: { status: 409, content_revision: state.revision },
                        });
                    translations.delete(language);
                    state.revision += 1;
                    return send(response, 200, {
                        deleted: true,
                        page_id: 1,
                        language,
                        content_revision: state.revision,
                    });
                }
                if (request.method === 'PUT') {
                    const input = await readJson(request);
                    translationPuts.push({ language, ...input });
                    const scripted = translationQueue.shift();
                    if (scripted) return send(response, scripted.status, scripted.body);
                    if (refuseTranslationWrites)
                        return send(response, 503, {
                            code: 'save_unavailable',
                            message: 'The translation could not be saved.',
                            data: { status: 503 },
                        });
                    const created = row ?? {
                        language,
                        title: state.title,
                        body: '',
                        bodyHash: null,
                        status: 'draft',
                        sourceBodyHash: state.bodyHash,
                        updatedAt: '2026-12-09T15:04:00Z',
                    };
                    if (typeof input.title === 'string') created.title = input.title;
                    if (typeof input.body === 'string') {
                        translationHashCount += 1;
                        created.body = input.body;
                        created.bodyHash = translationHash(translationHashCount);
                    }
                    if (typeof input.source_body_hash === 'string')
                        created.sourceBodyHash = input.source_body_hash;
                    const sentForReview =
                        created.status === 'ready' &&
                        !translationRights.can_approve &&
                        (typeof input.title === 'string' || typeof input.body === 'string');
                    if (sentForReview) created.status = 'in_review';
                    translations.set(language, created);
                    state.revision =
                        Math.max(state.revision, Number(input.expected_revision) || 0) + 1;
                    return send(
                        response,
                        200,
                        translationWriteAnswer(
                            created,
                            sentForReview
                                ? [
                                      {
                                          code: 'translation_sent_for_review',
                                          message:
                                              'Saving a ready translation without approval rights sent it for review.',
                                          anchor: '',
                                      },
                                  ]
                                : [],
                        ),
                    );
                }
            }
            if (url.pathname === `${pagePath}/figures/uploads` && request.method === 'POST') {
                const input = await readJson(request);
                figureUploads.starts.push(input);
                const id = String(figureUploads.starts.length).padStart(64, '0');
                return send(response, 201, {
                    upload_id: id,
                    upload_url: `/fixture-figure-bytes/${id}`,
                    method: 'PUT',
                    headers: {
                        'X-IARF-Upload-Token': 't'.repeat(64),
                        'Content-Type': input.file_type,
                    },
                    expires_at: '2035-01-01T00:00:00Z',
                });
            }
            if (url.pathname.startsWith('/fixture-figure-bytes/') && request.method === 'PUT') {
                const chunks = [];
                for await (const chunk of request) chunks.push(chunk);
                figureUploads.bytes.push({
                    size: Buffer.concat(chunks).length,
                    token: request.headers['x-iarf-upload-token'],
                    type: request.headers['content-type'],
                });
                return send(response, 200, { received: true });
            }
            if (
                url.pathname === `${pagePath}/figures/uploads/complete` &&
                request.method === 'POST'
            ) {
                const input = await readJson(request);
                figureUploads.completes.push(input);
                const scripted = figureCompleteQueue.shift();
                if (scripted) return send(response, scripted.status, scripted.body);
                return send(response, 200, {
                    attachment_id: 900 + figureUploads.completes.length,
                    media_kind: 'image',
                    width: 640,
                    height: 400,
                    preview: {
                        src: '/fixture-figure.svg?v=large',
                        full_src: '/fixture-figure.svg?v=original',
                    },
                    placed: null,
                });
            }
            if (url.pathname === '/fixture-figure.svg') {
                response.writeHead(200, { 'Content-Type': 'image/svg+xml' });
                response.end(
                    '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="400"><rect width="640" height="400" fill="#2f6f4e"/></svg>',
                );
                return true;
            }
            if (url.pathname === pagePath && request.method === 'PUT') {
                const input = await readJson(request);
                puts.push(input);
                const scripted = queue.shift();
                if (scripted) return send(response, scripted.status, scripted.body);
                if (refuseWrites)
                    return send(response, 503, {
                        code: 'save_unavailable',
                        message: 'The text could not be saved.',
                        data: { status: 503 },
                    });
                if (typeof input.title === 'string') state.title = input.title;
                if (typeof input.body === 'string') {
                    state.body = input.body;
                    state.bodyHash = nextHash();
                }
                state.revision = Math.max(state.revision, Number(input.expected_revision) || 0) + 1;
                return send(response, 200, {
                    ...draft(),
                    content_revision: state.revision,
                    removed: [],
                    checks: checks.map((check) => ({ ...check })),
                    dry_run: false,
                    differs_from_published: true,
                });
            }
            if (url.pathname === pagePath && request.method === 'GET') {
                const page = draft();
                pageReads.push({ search: url.search, body_hash: page.body_hash });
                return send(response, 200, page);
            }
            if (url.pathname.startsWith('/wp-json/') && request.method === 'GET')
                return send(response, 200, shellAnswer(url));
            return false;
        },
    });
    return {
        ...fixture,
        /** Every PUT body received, in order. */
        puts,
        /** Figure uploads: starts, byte PUTs and completions, in order. */
        figureUploads,
        /** Every read of the working draft: its query and the `body_hash` it answered with. */
        pageReads,
        /** Answer the next PUT with `{ status, body }`; accepted writes need no queue. */
        queuePut: (answer) => queue.push(answer),
        /** What the next working-draft read returns; stage another author's save here. */
        setDraft: (next) => {
            if (typeof next.title === 'string') state.title = next.title;
            if (typeof next.body === 'string') state.body = next.body;
            if (typeof next.body_hash === 'string') state.bodyHash = next.body_hash;
            if (typeof next.revision === 'number') state.revision = next.revision;
        },
        readDraft: () => draft(),
        readCourse: () => course(),
        /** Every translation PUT body received, in order. */
        translationPuts,
        /** Every translation status POST body received, in order. */
        translationStatusCalls,
        translationDeletes,
        translationReads,
        /** Every heading-translation PUT body received, with its language, in order. */
        headingPuts,
        /** Answer the next heading-translation PUT with `{ status, body }`. */
        queueHeadingPut: (answer) => headingQueue.push(answer),
        /** Change a heading's translation as another translator left it. */
        setHeading: (sectionId, language, row) => {
            const section = headingSections.find((candidate) => candidate.id === sectionId);
            if (section) section.translations[language] = row;
        },
        /** Answer the next translation PUT with `{ status, body }`. */
        queueTranslationPut: (answer) => translationQueue.push(answer),
        /** Answer the next translation status POST with `{ status, body }`. */
        queueTranslationStatus: (answer) => statusQueue.push(answer),
        /** What the next read of one translation returns, or null when there is no row. */
        readTranslation: (language = 'de') => {
            const row = translations.get(language);
            return row ? translationRow(row) : null;
        },
        /** What the next translation list returns for text 1. */
        readTranslations: () => [...translations.values()].map(translationSummary),
        /** The source text as the translation routes report it. */
        readSource: () => source(),
        /** Stage a translation as another author left it. */
        setTranslation: (language, next) => {
            const existing = translations.get(language) ?? {
                language,
                title: state.title,
                body: '',
                bodyHash: null,
                status: 'draft',
                sourceBodyHash: state.bodyHash,
                updatedAt: '2026-12-09T15:04:00Z',
            };
            if (typeof next.title === 'string') existing.title = next.title;
            if (typeof next.body === 'string') existing.body = next.body;
            if (typeof next.body_hash === 'string') existing.bodyHash = next.body_hash;
            if (next.status === 'ready' || next.status === 'draft') existing.status = next.status;
            if (typeof next.source_body_hash === 'string')
                existing.sourceBodyHash = next.source_body_hash;
            translations.set(language, existing);
        },
    };
}
