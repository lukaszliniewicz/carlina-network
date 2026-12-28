import { expect, test, type Page } from '@playwright/test';

const sources = [
    { entity_type: 'course', entity_id: 42, source_hash: 'a'.repeat(64) },
    { entity_type: 'syllabus', entity_id: 101, source_hash: 'b'.repeat(64) },
    { entity_type: 'syllabus', entity_id: 111, source_hash: 'c'.repeat(64) },
    { entity_type: 'syllabus', entity_id: 102, source_hash: 'd'.repeat(64) },
    { entity_type: 'attachment', entity_id: 501, source_hash: 'e'.repeat(64) },
];

async function mountWorkspace(
    page: Page,
    queryScopes = false,
    outlineStates = false,
    translator = false,
) {
    let revision = 7;
    let title = 'Wolność sumienia';
    let notes = '';
    let sourceTitle = 'Freedom of conscience';
    let sourceDescription = '';
    let sourceHash = sources[0].source_hash;
    let otherTitle = 'Course 43 translation';
    let description = '<p>Polski opis przygotowany dla uczestników.</p>';
    const writeRoutes: string[] = [];
    let releaseWrite: (() => void) | undefined;
    let pendingWrite: Promise<void> | undefined;
    let releaseSource: (() => void) | undefined;
    let pendingSource: Promise<void> | undefined;
    let status = 'draft';
    const writes: Record<string, unknown>[] = [];
    const sourceWrites: Record<string, unknown>[] = [];
    const publicationWrites: Record<string, unknown>[] = [];
    let pendingPublication: Promise<void> | undefined;
    let releasePublication: (() => void) | undefined;
    let publicationWriteStatus = 200;
    const transitions: Record<string, unknown>[] = [];
    const requests: string[] = [];
    let reads = 0;
    let writeStatus = 200;
    let transitionStatus = 200;
    let sourceWriteStatus = 200;
    const languageWrites: Record<string, unknown>[] = [];
    let languageReads = 0;
    let otherCourseLanguageReads = 0;
    let languageStatus = 200;
    let languages: Array<{
        language: string;
        delivery_level: string;
        translator_user_id?: number;
        reviewer_user_id?: number;
        completion_percent?: number;
    }> = [
        { language: 'pl', delivery_level: 'subtitled', completion_percent: 37 },
        { language: 'de', delivery_level: 'text' },
    ];
    // Course 43 has its own list, so a save of course 42 never shows in its answer.
    const otherLanguages = structuredClone(languages);
    let releaseLanguages: (() => void) | undefined;
    let pendingLanguages: Promise<void> | undefined;
    let releaseLanguageAcknowledgement: (() => void) | undefined;
    let pendingLanguageAcknowledgement: Promise<void> | undefined;
    let releaseTransition: (() => void) | undefined;
    let pendingTransition: Promise<void> | undefined;
    const localization = () => ({
        id: 701,
        entity_type: 'course',
        entity_id: 42,
        language: 'pl',
        title,
        description,
        status,
        source_hash: sources[0].source_hash,
        revision,
        review_notes: notes,
        is_stale: false,
    });
    const localizations = () => [
        localization(),
        ...(outlineStates
            ? [
                  {
                      ...localization(),
                      id: 702,
                      entity_type: 'syllabus',
                      entity_id: 101,
                      title: 'First session translation',
                      status: 'approved',
                      source_hash: sources[1].source_hash,
                  },
                  {
                      ...localization(),
                      id: 703,
                      entity_type: 'syllabus',
                      entity_id: 111,
                      title: 'Occurrence translation',
                      status: 'published',
                      is_stale: true,
                      source_hash: sources[2].source_hash,
                  },
                  {
                      ...localization(),
                      id: 704,
                      entity_type: 'attachment',
                      entity_id: 501,
                      title: 'Reading list translation',
                      status: 'in_review',
                      source_hash: sources[4].source_hash,
                  },
              ]
            : []),
    ];
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
        requests.push(`${request.method()} ${url.pathname}`);
        const base = '/wp-json/iarf-lms/v1/courses/42';
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/43/languages') {
            otherCourseLanguageReads++;
            return route.fulfill({ json: { content_revision: 3, languages: otherLanguages } });
        }
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/43/localizations')
            return route.fulfill({
                json: {
                    content_revision: 3,
                    localizations: [
                        {
                            ...localization(),
                            entity_id: 43,
                            title: otherTitle,
                            revision: 3,
                            source_hash: 'f'.repeat(64),
                        },
                    ],
                    source_entities: [
                        { entity_type: 'course', entity_id: 43, source_hash: 'f'.repeat(64) },
                    ],
                },
            });
        if (url.pathname === `${base}/languages`) {
            if (translator && request.method() === 'GET')
                return route.fulfill({
                    status: 404,
                    json: { code: 'rest_course_not_found', message: 'Not found.', status: 404 },
                });
            if (request.method() === 'PUT') {
                const body = request.postDataJSON();
                languageWrites.push(body);
                if (pendingLanguages) await pendingLanguages;
                if (languageStatus !== 200)
                    return route.fulfill({
                        status: languageStatus,
                        json: { message: 'Language save rejected' },
                    });
                languages = body.languages;
                revision++;
                const acknowledgement = { content_revision: revision, languages };
                if (pendingLanguageAcknowledgement) await pendingLanguageAcknowledgement;
                return route.fulfill({ json: acknowledgement });
            } else languageReads++;
            return route.fulfill({ json: { content_revision: revision, languages } });
        }
        if (
            /^\/wp-json\/iarf-lms\/v1\/courses\/(42|43)\/publication-requests$/.test(url.pathname)
        ) {
            const body = request.postDataJSON();
            const courseId = Number(url.pathname.split('/')[5]);
            publicationWrites.push({ course_id: courseId, ...body });
            if (pendingPublication) await pendingPublication;
            if (publicationWriteStatus !== 200)
                return route.fulfill({
                    status: publicationWriteStatus,
                    json: { message: 'Old publication rejected' },
                });
            return route.fulfill({
                json: {
                    id: 19,
                    revision_id: 19,
                    course_id: courseId,
                    content_revision: body.expected_revision,
                    revision_state: 'queued',
                    required_jobs: [],
                    current: false,
                    terminal: false,
                },
            });
        }
        if (
            /^\/wp-json\/iarf-lms\/v1\/courses\/(42|43)\/publication-requests\/19$/.test(
                url.pathname,
            )
        )
            return route.fulfill({
                json: {
                    id: 19,
                    revision_id: 19,
                    course_id: Number(url.pathname.split('/')[5]),
                    content_revision: revision,
                    revision_state: 'published',
                    required_jobs: [],
                    current: true,
                    terminal: true,
                },
            });
        if (
            url.pathname === `${base}/publication` ||
            url.pathname === '/wp-json/iarf-lms/v1/courses/43/publication'
        )
            return route.fulfill({
                json: {
                    id: 0,
                    revision_id: 0,
                    course_id: Number(url.pathname.split('/')[5]),
                    content_revision: url.pathname.includes('/43/') ? 3 : revision,
                    revision_state: 'not_requested',
                    published_revision: 3,
                    current: false,
                    terminal: true,
                    poll_after: null,
                    recommended_action: 'request_publication',
                    can_retry: false,
                    retryable: false,
                    can_retry_after_remediation: false,
                    required_jobs: [],
                },
            });
        if (url.pathname === `${base}/translation-source/course/42`) {
            const body = request.postDataJSON();
            sourceWrites.push(body);
            if (pendingSource) await pendingSource;
            if (sourceWriteStatus !== 200)
                return route.fulfill({
                    status: sourceWriteStatus,
                    json: { message: 'Source save rejected' },
                });
            sourceTitle = body.title;
            sourceDescription = body.description;
            sourceHash = '9'.repeat(64);
            revision++;
            return route.fulfill({
                json: {
                    title: sourceTitle,
                    description: sourceDescription,
                    source_hash: sourceHash,
                    content_revision: revision,
                },
            });
        }
        if (/\/courses\/(42|43)\/localizations\/course\/(42|43)\/pl$/.test(url.pathname)) {
            const body = request.postDataJSON();
            writes.push(body);
            writeRoutes.push(url.pathname);
            if (pendingWrite) await pendingWrite;
            if (writeStatus !== 200 && !url.pathname.includes('/courses/43/'))
                return route.fulfill({ status: writeStatus, json: { message: 'Save rejected' } });
            if (url.pathname.includes('/courses/43/')) otherTitle = body.title;
            else title = body.title;
            if (typeof body.review_notes === 'string') notes = body.review_notes;
            revision++;
            return route.fulfill({
                json: {
                    content_revision: url.pathname.includes('/courses/43/') ? 4 : revision,
                    localization: url.pathname.includes('/courses/43/')
                        ? { ...localization(), title: otherTitle, entity_id: 43 }
                        : localization(),
                },
            });
        }
        if (url.pathname === `${base}/localizations/course/42/pl/transition`) {
            const body = request.postDataJSON();
            transitions.push(body);
            if (pendingTransition) await pendingTransition;
            if (transitionStatus !== 200)
                return route.fulfill({
                    status: transitionStatus,
                    json: { message: 'Workflow rejected' },
                });
            notes = body.review_notes;
            status = body.status;
            revision++;
            return route.fulfill({
                json: { content_revision: revision, localization: localization() },
            });
        }
        if (url.pathname === `${base}/localizations`) {
            if (translator && request.method() === 'GET')
                return route.fulfill({
                    status: 404,
                    json: { code: 'rest_course_not_found', message: 'Not found.', status: 404 },
                });
            reads++;
            return route.fulfill({
                json: {
                    content_revision: revision,
                    localizations: url.searchParams.get('language') === 'pl' ? localizations() : [],
                    source_entities: [
                        { ...sources[0], source_hash: sourceHash },
                        ...sources.slice(1),
                    ],
                },
            });
        }
        if (translator && url.pathname === `${base}/media-tracks`)
            return route.fulfill({
                status: 404,
                json: { code: 'rest_course_not_found', message: 'Not found.', status: 404 },
            });
        // A save reads its item here first, whoever saves; a translator reads the whole course here.
        if (url.pathname === '/wp-json/iarf-lms/v1/courses/43/translation-workspace/pl')
            return route.fulfill({
                json: {
                    course_id: 43,
                    content_revision: 3,
                    units: [
                        {
                            entity_type: 'course',
                            entity_id: 43,
                            source: { language: 'en', title: 'Second course', description: '' },
                            source_hash: 'f'.repeat(64),
                            target: {
                                ...localization(),
                                exists: true,
                                title: otherTitle,
                                revision: 3,
                            },
                        },
                    ],
                },
            });
        const workspaceLanguage = url.pathname.startsWith(`${base}/translation-workspace/`)
            ? url.pathname.split('/').pop()
            : '';
        if (workspaceLanguage) {
            const sourceTitles: Record<string, string> = {
                'course:42': sourceTitle,
                'syllabus:101': '01 - First session',
                'syllabus:111': 'Live occurrence',
                'syllabus:102': '02 - Second session',
                'attachment:501': 'Reading list',
            };
            const entityType = url.searchParams.get('entity_type');
            const entityId = url.searchParams.get('entity_id');
            const units = sources
                .map((source) => {
                    const key = `${source.entity_type}:${source.entity_id}`;
                    const isCourse = source.entity_type === 'course';
                    return {
                        entity_type: source.entity_type,
                        entity_id: source.entity_id,
                        path: isCourse ? 'course' : `${source.entity_type}/${source.entity_id}`,
                        context: { parent_id: 0, sort_order: 0 },
                        source: {
                            language: 'en',
                            title: sourceTitles[key] ?? '',
                            description: isCourse ? sourceDescription : '',
                        },
                        source_hash: isCourse ? sourceHash : source.source_hash,
                        target:
                            isCourse && workspaceLanguage === 'pl'
                                ? {
                                      exists: true,
                                      language: 'pl',
                                      title,
                                      description,
                                      status,
                                      is_stale: false,
                                      revision,
                                      provenance: 'manual',
                                      translator_user_id: 7,
                                      reviewer_user_id: 0,
                                      translator_name: 'Translator One',
                                      reviewer_name: null,
                                      reviewed_via: null,
                                      updated_at: '2026-09-03T09:30:00Z',
                                      reviewed_at: null,
                                      published_at: null,
                                      review_notes: notes,
                                  }
                                : {
                                      exists: false,
                                      language: workspaceLanguage,
                                      title: '',
                                      description: '',
                                      status: 'missing',
                                      is_stale: false,
                                      revision: 0,
                                      provenance: null,
                                      translator_user_id: 0,
                                      reviewer_user_id: 0,
                                      translator_name: null,
                                      reviewer_name: null,
                                      reviewed_via: null,
                                      updated_at: null,
                                      reviewed_at: null,
                                      published_at: null,
                                      review_notes: '',
                                  },
                    };
                })
                .filter(
                    (unit) =>
                        (!entityType || unit.entity_type === entityType) &&
                        (!entityId || String(unit.entity_id) === entityId),
                );
            return route.fulfill({
                json: {
                    course_id: 42,
                    source_language: 'en',
                    target_language: workspaceLanguage,
                    content_revision: revision,
                    units,
                    status_counts: {},
                    total: units.length,
                    page: 1,
                    per_page: 100,
                    total_pages: 1,
                },
            });
        }
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.continue();
    });
    await page.goto(
        translator
            ? '/lms.html?role=translator'
            : queryScopes
              ? '/lms.html?queryScopes=1'
              : '/lms.html',
    );
    await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(title);
    if (outlineStates)
        await page.evaluate(
            (detail) =>
                window.dispatchEvent(new CustomEvent('iarf-test-localization-refresh', { detail })),
            {
                content_revision: revision,
                localizations: localizations(),
                source_entities: sources,
            },
        );
    return {
        writes,
        writeRoutes,
        /** Somebody else saved: what the server holds from now on. */
        storeElsewhere(held: { description?: string; sourceHash?: string; revision?: number }) {
            description = held.description ?? description;
            sourceHash = held.sourceHash ?? sourceHash;
            revision = held.revision ?? revision;
        },
        holdSource() {
            pendingSource = new Promise<void>((resolve) => {
                releaseSource = resolve;
            });
        },
        releaseSource() {
            releaseSource?.();
            pendingSource = undefined;
        },
        holdWrite() {
            pendingWrite = new Promise<void>((resolve) => {
                releaseWrite = resolve;
            });
        },
        releaseWrite() {
            releaseWrite?.();
            pendingWrite = undefined;
        },
        sourceWrites,
        publicationWrites,
        holdPublication() {
            pendingPublication = new Promise<void>((resolve) => {
                releasePublication = resolve;
            });
        },
        releasePublication() {
            releasePublication?.();
            pendingPublication = undefined;
        },
        rejectPublication(code: number) {
            publicationWriteStatus = code;
        },
        transitions,
        requests,
        languageWrites,
        get languageReads() {
            return languageReads;
        },
        get otherCourseLanguageReads() {
            return otherCourseLanguageReads;
        },
        rejectLanguages(code: number) {
            languageStatus = code;
        },
        holdLanguages() {
            pendingLanguages = new Promise<void>((resolve) => {
                releaseLanguages = resolve;
            });
        },
        releaseLanguages() {
            releaseLanguages?.();
            pendingLanguages = undefined;
        },
        holdLanguageAcknowledgement() {
            pendingLanguageAcknowledgement = new Promise<void>((resolve) => {
                releaseLanguageAcknowledgement = resolve;
            });
        },
        releaseLanguageAcknowledgement() {
            releaseLanguageAcknowledgement?.();
            pendingLanguageAcknowledgement = undefined;
        },
        async refreshLanguages(next: typeof languages, nextRevision: number) {
            languages = next;
            revision = nextRevision;
            await page.evaluate(
                (detail) =>
                    window.dispatchEvent(new CustomEvent('iarf-test-language-refresh', { detail })),
                {
                    content_revision: revision,
                    languages,
                },
            );
        },
        get reads() {
            return reads;
        },
        rejectWrites(code: number) {
            writeStatus = code;
        },
        rejectTransitions(code: number) {
            transitionStatus = code;
        },
        rejectSourceWrites(code: number) {
            sourceWriteStatus = code;
        },
        holdTransition() {
            pendingTransition = new Promise<void>((resolve) => {
                releaseTransition = resolve;
            });
        },
        releaseTransition() {
            releaseTransition?.();
            pendingTransition = undefined;
        },
        changeServerNotes(value: string) {
            notes = value;
        },
        refreshPayload() {
            return {
                content_revision: revision,
                localizations: localizations(),
                source_entities: [{ ...sources[0], source_hash: sourceHash }, ...sources.slice(1)],
            };
        },
    };
}

async function showNotes(page: Page) {
    const show = page.getByRole('button', { name: 'Show details panel', exact: true });
    if (await show.isVisible()) await show.click();
    const notes = page.getByRole('textbox', { name: 'Review notes', exact: true });
    await expect(notes).toBeVisible();
    return notes;
}

async function hideNotes(page: Page) {
    await page.getByRole('button', { name: 'Hide details panel', exact: true }).last().click();
}

async function dismissFeedback(page: Page) {
    const dismiss = page.getByRole('button', { name: /^Dismiss / });
    while (await dismiss.count()) await dismiss.last().click();
}

for (const mobile of [false, true]) {
    test(`pending media intent expires after leaving and returning to the course (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        let release: (() => void) | undefined;
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        await page.route('**/*TranslationMediaManager*.js', async (route) => {
            await held;
            await route.continue();
        });
        try {
            if (mobile)
                await page.getByRole('button', { name: 'Show details panel', exact: true }).click();
            await page.getByRole('button', { name: 'Media', exact: true }).click();
            await expect(page.getByRole('dialog')).toBeVisible();
            await page.evaluate(() =>
                window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
            );
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                'Course 43 translation',
            );
            await expect(page.getByRole('dialog')).toHaveCount(0);
            release?.();
            await page.evaluate(() =>
                window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 42 })),
            );
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                'Wolność sumienia',
            );
            await expect(page.getByRole('dialog')).toHaveCount(0);
        } finally {
            release?.();
        }
    });

    for (const responseStatus of [200, 500]) {
        test(`late publication ${responseStatus} cannot update or notify a different course (${mobile ? 'phone' : 'desktop'})`, async ({
            page,
        }) => {
            if (mobile) await page.setViewportSize({ width: 390, height: 844 });
            const server = await mountWorkspace(page);
            server.holdPublication();
            server.rejectPublication(responseStatus);
            await page.getByRole('button', { name: 'Publish revision', exact: true }).click();
            await expect.poll(() => server.publicationWrites.length).toBe(1);
            expect(server.publicationWrites[0]).toMatchObject({
                course_id: 42,
                expected_revision: 7,
            });
            await page.evaluate(() =>
                window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
            );
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                'Course 43 translation',
            );
            await expect(page.getByText('Working revision 3', { exact: true })).toBeVisible();
            server.releasePublication();
            await expect(
                page.getByRole('button', { name: 'Publish revision', exact: true }),
            ).toBeEnabled();
            await page.waitForTimeout(400);
            await expect(page.getByText('Working revision 3', { exact: true })).toBeVisible();
            await expect(page.getByText('Publication queued.', { exact: true })).toHaveCount(0);
            await expect(page.getByText('Old publication rejected', { exact: true })).toHaveCount(
                0,
            );
            expect(server.publicationWrites).toHaveLength(1);
        });
    }

    test(`publication uses the saved revision after preparing drafts (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdSource();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Source before publication');
        await page.getByRole('button', { name: 'Publish revision', exact: true }).click();
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        expect(server.publicationWrites).toHaveLength(0);
        server.releaseSource();
        await expect.poll(() => server.publicationWrites.length).toBe(1);
        expect(server.publicationWrites[0]).toMatchObject({ course_id: 42, expected_revision: 8 });
    });

    test(`publication clicks share one pending draft preparation (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdSource();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page
            .getByLabel('Source title', { exact: true })
            .fill('Source before duplicate publication');
        await page
            .getByRole('button', { name: 'Publish revision', exact: true })
            .evaluate((button) => {
                button.dispatchEvent(new MouseEvent('click', { bubbles: true }));
                button.dispatchEvent(new MouseEvent('click', { bubbles: true }));
            });
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        expect(server.publicationWrites).toHaveLength(0);
        server.releaseSource();
        await expect.poll(() => server.publicationWrites.length).toBe(1);
        await expect(
            page.getByRole('button', { name: 'Publish revision', exact: true }),
        ).toBeEnabled();
        expect(server.publicationWrites).toHaveLength(1);
    });

    for (const action of ['publication', 'subtitles'] as const) {
        test(`pending ${action} intent expires after leaving and returning to a course (${mobile ? 'phone' : 'desktop'})`, async ({
            page,
        }) => {
            if (mobile) await page.setViewportSize({ width: 390, height: 844 });
            const server = await mountWorkspace(page);
            server.holdSource();
            if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
            await page
                .getByLabel('Source title', { exact: true })
                .fill('Source before leaving and returning');
            await page
                .getByRole('button', {
                    name: action === 'publication' ? 'Publish revision' : 'Subtitles',
                    exact: true,
                })
                .click();
            await expect.poll(() => server.sourceWrites.length).toBe(1);
            await page.evaluate(() =>
                window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
            );
            if (mobile) await page.getByRole('button', { name: 'Target', exact: true }).click();
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                'Course 43 translation',
            );
            await page.evaluate(() =>
                window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 42 })),
            );
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                'Wolność sumienia',
            );
            server.releaseSource();
            await expect(
                page.getByRole('button', { name: 'Publish revision', exact: true }),
            ).toBeEnabled();
            await page.waitForTimeout(400);
            expect(server.publicationWrites).toHaveLength(0);
            await expect(page.getByRole('dialog')).toHaveCount(0);
        });
    }

    test(`failed draft preparation blocks publication and permits explicit retry (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.rejectSourceWrites(500);
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page
            .getByLabel('Source title', { exact: true })
            .fill('Retained source before publication');
        await page.getByRole('button', { name: 'Publish revision', exact: true }).click();
        await expect(page.getByText('Draft save failed', { exact: true })).toBeVisible();
        expect(server.publicationWrites).toHaveLength(0);
        await dismissFeedback(page);
        server.rejectSourceWrites(200);
        await page.getByRole('button', { name: 'Publish revision', exact: true }).click();
        await expect.poll(() => server.publicationWrites.length).toBe(1);
        expect(server.publicationWrites[0]).toMatchObject({ course_id: 42, expected_revision: 8 });
    });

    test(`outline preserves source order, stale work and filter lifetime (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page, false, true);
        const show = page.getByRole('button', { name: 'Show course outline', exact: true });
        if (await show.isVisible()) await show.click();
        const outline = page.locator('aside').filter({
            has: page.getByText('Course outline', { exact: true }),
        });
        const readsAtMount = server.reads;
        const entityNames = [
            'Freedom of conscience',
            'Reading list',
            '01 - First session',
            'Live occurrence',
            '02 - Second session',
        ];
        await expect(outline.getByText('1/5 approved', { exact: true })).toBeVisible();
        // The outline figure is the server's completion_percent for the
        // language, the same number the settings panel shows.
        await expect(outline.getByText('37%', { exact: true })).toBeVisible();
        expect(
            (
                await Promise.all(
                    (await outline.getByRole('button').all()).map((button) => button.innerText()),
                )
            )
                .map((value) => value.replace(/\s+/g, ' ').trim())
                .map((value) => entityNames.find((name) => value.startsWith(name)))
                .filter(Boolean),
        ).toEqual(entityNames);
        await expect(outline.getByText('1/5 approved', { exact: true })).toBeVisible();
        await expect(outline.getByText('1 in review', { exact: true })).toBeVisible();
        await expect(outline.getByText('1 stale', { exact: true })).toBeVisible();
        await outline.getByRole('button', { name: 'All items', exact: true }).click();
        await expect(outline.getByRole('button', { name: /01 - First session/ })).toHaveCount(0);
        await expect(outline.getByRole('button', { name: /Live occurrence/ })).toBeVisible();
        await outline.getByRole('button', { name: 'Hide course outline', exact: true }).click();
        await show.click();
        await expect(
            outline.getByRole('button', { name: 'Needs work', exact: true }),
        ).toBeVisible();
        await expect(outline.getByRole('button', { name: /01 - First session/ })).toHaveCount(0);
        await outline.getByRole('button', { name: 'Next item needing work', exact: true }).click();
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Reading list translation',
        );
        if (mobile) {
            await outline.getByRole('button', { name: 'Hide course outline', exact: true }).click();
            await page.getByRole('button', { name: 'Source', exact: true }).click();
        }
        const sourceMaterial = page.getByRole('link', {
            name: 'Open source material',
            exact: true,
        });
        await expect(sourceMaterial).toBeVisible();
        await expect(sourceMaterial).toHaveAttribute('href', '/fixtures/reading-list.pdf');
        expect(server.reads).toBe(readsAtMount);
        expect(server.writes).toHaveLength(0);
        expect(server.sourceWrites).toHaveLength(0);
    });

    test(`outline navigation waits for the retained draft and permits explicit retry (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        const readsAtMount = server.reads;
        server.holdWrite();
        server.rejectWrites(500);
        await page
            .getByLabel('Translated title', { exact: true })
            .fill('Retained before navigation');
        const show = page.getByRole('button', { name: 'Show course outline', exact: true });
        if (await show.isVisible()) await show.click();
        const firstSession = page.getByRole('button', { name: /01 - First session/ });
        await firstSession.click();
        await expect.poll(() => server.writes.length).toBe(1);
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Retained before navigation',
        );
        server.releaseWrite();
        await expect(page.getByText('Draft save failed', { exact: true }).first()).toBeVisible();
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Retained before navigation',
        );
        expect(server.reads).toBe(readsAtMount);
        server.rejectWrites(200);
        await firstSession.click();
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue('');
        await expect(page.getByLabel('Source title', { exact: true })).toHaveValue(
            '01 - First session',
        );
        expect(server.writes).toHaveLength(2);
        expect(server.writes[1]).toMatchObject({
            title: 'Retained before navigation',
            expected_revision: 7,
        });
        expect(server.writeRoutes).toEqual([
            '/wp-json/iarf-lms/v1/courses/42/localizations/course/42/pl',
            '/wp-json/iarf-lms/v1/courses/42/localizations/course/42/pl',
        ]);
        expect(server.transitions).toHaveLength(0);
    });

    test(`review submission uses the source acknowledgement after flushing (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdSource();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page
            .getByLabel('Source title', { exact: true })
            .fill('Source edited immediately before review');
        await page.getByRole('button', { name: 'Request review', exact: true }).click();
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        expect(server.transitions).toHaveLength(0);
        server.releaseSource();
        await expect.poll(() => server.transitions.length).toBe(1);
        expect(server.transitions[0]).toMatchObject({
            source_hash: '9'.repeat(64),
            expected_revision: 8,
        });
    });

    test(`review commands share one pending source flush (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdSource();
        server.holdTransition();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page
            .getByLabel('Source title', { exact: true })
            .fill('Source before two review clicks');
        await page
            .getByRole('button', { name: 'Request review', exact: true })
            .evaluate((button) => {
                button.dispatchEvent(new MouseEvent('click', { bubbles: true }));
                button.dispatchEvent(new MouseEvent('click', { bubbles: true }));
            });
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        expect(server.transitions).toHaveLength(0);
        server.releaseSource();
        await expect.poll(() => server.transitions.length).toBe(1);
        await expect(
            page.getByRole('button', { name: 'Request review', exact: true }),
        ).toBeDisabled();
        server.releaseTransition();
        await expect(page.getByRole('button', { name: 'Approve', exact: true })).toBeEnabled();
        expect(server.transitions).toHaveLength(1);
    });

    test(`leaving a course while review prepares cannot send its workflow command (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdSource();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Source before leaving');
        await page.getByRole('button', { name: 'Request review', exact: true }).click();
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        if (mobile) await page.getByRole('button', { name: 'Target', exact: true }).click();
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Course 43 translation',
        );
        server.releaseSource();
        await expect(
            page.getByRole('button', { name: 'Request review', exact: true }),
        ).toBeEnabled();
        expect(server.transitions).toHaveLength(0);
        // The old course query is inactive; invalidation does not fetch it.
        expect(server.reads).toBe(0);
    });

    test(`review notes are saved with the translated-text autosave (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await (await showNotes(page)).fill('Unsaved reviewer note');
        await hideNotes(page);
        await page.getByLabel('Translated title', { exact: true }).fill('Updated translated title');
        await expect.poll(() => server.writes.length).toBeGreaterThan(0);
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Updated translated title',
        );
        await expect(await showNotes(page)).toHaveValue('Unsaved reviewer note');
        // Every draft save carries the current note; the title change goes
        // out with it rather than leaving the note unsaved.
        for (const write of server.writes) expect(write.review_notes).toBe('Unsaved reviewer note');
        expect(server.writes.at(-1)).toMatchObject({
            title: 'Updated translated title',
            description: '<p>Polski opis przygotowany dla uczestników.</p>',
            source_hash: sources[0].source_hash,
            provenance: 'manual',
            review_notes: 'Unsaved reviewer note',
        });
        expect(server.transitions).toHaveLength(0);
    });

    test(`workflow acknowledgement preserves newer typing and clean notes accept refresh (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await (await showNotes(page)).fill('Submitted note');
        await hideNotes(page);
        server.holdTransition();
        await page.getByRole('button', { name: 'Request review', exact: true }).click();
        await expect.poll(() => server.transitions.length).toBe(1);
        await (await showNotes(page)).fill('New typing during save');
        server.releaseTransition();
        await expect.poll(() => server.transitions.length).toBe(1);
        await expect(await showNotes(page)).toHaveValue('New typing during save');
        await hideNotes(page);
        await page.getByRole('button', { name: 'Approve', exact: true }).click();
        await expect.poll(() => server.transitions.length).toBe(2);
        // Each workflow action first flushes the draft, note included, so the
        // transitions carry the next revision after their flush write.
        expect(server.writes).toHaveLength(2);
        expect(server.writes[0]).toMatchObject({
            review_notes: 'Submitted note',
            expected_revision: 7,
        });
        expect(server.writes[1]).toMatchObject({
            review_notes: 'New typing during save',
            expected_revision: 9,
        });
        expect(server.transitions).toEqual([
            {
                status: 'in_review',
                source_hash: sources[0].source_hash,
                review_notes: 'Submitted note',
                expected_revision: 8,
            },
            {
                status: 'approved',
                source_hash: sources[0].source_hash,
                review_notes: 'New typing during save',
                expected_revision: 10,
            },
        ]);
        // A remote note change reaches a clean notes field on refresh, and
        // then travels with the next draft save instead of being overwritten.
        server.changeServerNotes('Remote reviewer amendment');
        await page.evaluate(
            (detail) =>
                window.dispatchEvent(new CustomEvent('iarf-test-localization-refresh', { detail })),
            server.refreshPayload(),
        );
        await expect(await showNotes(page)).toHaveValue('Remote reviewer amendment');
        await hideNotes(page);
        await page.getByLabel('Translated title', { exact: true }).fill('Title after review');
        await expect.poll(() => server.writes.length).toBe(3);
        expect(server.writes[2]).toMatchObject({
            title: 'Title after review',
            review_notes: 'Remote reviewer amendment',
            expected_revision: 11,
        });
    });

    test(`send back asks for a note and returns the item to draft (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await page.getByRole('button', { name: 'Request review', exact: true }).click();
        await expect.poll(() => server.transitions.length).toBe(1);
        await expect(page.getByRole('button', { name: 'Approve', exact: true })).toBeVisible();
        const sendBack = page.getByRole('button', { name: 'Send back', exact: true });
        await expect(sendBack).toBeVisible();
        await sendBack.click();
        const dialog = page.getByRole('dialog', { name: 'Send this translation back?' });
        await expect(dialog).toBeVisible();
        const confirm = dialog.getByRole('button', { name: 'Send back', exact: true });
        // A note is required before the item can go back.
        await expect(confirm).toBeDisabled();
        await dialog.getByLabel('Note for the translator').fill('Please recheck the dates.');
        await expect(confirm).toBeEnabled();
        await confirm.click();
        await expect.poll(() => server.transitions.length).toBe(2);
        expect(server.transitions[1]).toMatchObject({
            status: 'draft',
            review_notes: 'Please recheck the dates.',
            expected_revision: 9,
        });
        expect(server.writes).toHaveLength(1);
        expect(server.writes[0]).toMatchObject({
            review_notes: 'Please recheck the dates.',
            expected_revision: 8,
        });
        await expect(await showNotes(page)).toHaveValue('Please recheck the dates.');
        await expect(
            page.getByRole('button', { name: 'Request review', exact: true }),
        ).toBeVisible();
    });

    test(`an unenrolled translator works from the workspace route alone (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page, false, false, true);
        // The editor opens from the workspace route: title and status come
        // from its units, not from the published reads (all answering 404).
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Wolność sumienia',
        );
        await page.getByLabel('Translated title', { exact: true }).fill('Translator edited title');
        await expect.poll(() => server.writes.length).toBe(1);
        expect(server.writes[0]).toMatchObject({ title: 'Translator edited title' });
        await (await showNotes(page)).fill('Please review this polish');
        await hideNotes(page);
        await expect
            .poll(() =>
                server.writes.some((write) => write.review_notes === 'Please review this polish'),
            )
            .toBe(true);
        await page.getByRole('button', { name: 'Request review', exact: true }).click();
        await expect.poll(() => server.transitions.length).toBe(1);
        expect(server.transitions[0]).toMatchObject({
            status: 'in_review',
            review_notes: 'Please review this polish',
        });
        // None of the closed reads, nor manager-only data, was requested.
        const forbidden = (path: string) =>
            server.requests.filter((entry) => entry === `GET ${path}`);
        expect(forbidden('/wp-json/iarf-lms/v1/courses/42/languages')).toHaveLength(0);
        expect(forbidden('/wp-json/iarf-lms/v1/courses/42/localizations')).toHaveLength(0);
        expect(forbidden('/wp-json/iarf-lms/v1/courses/42/media-tracks')).toHaveLength(0);
        expect(forbidden('/wp-json/iarf-lms/v1/courses/42/publication')).toHaveLength(0);
        expect(
            server.requests.some((entry) => entry.includes('/management/learning-profile')),
        ).toBe(false);
        expect(
            server.requests.some((entry) =>
                entry.startsWith('GET /wp-json/iarf-lms/v1/courses/42/translation-workspace/pl'),
            ),
        ).toBe(true);
    });

    test(`notes are scoped to entity and language and saved with each draft (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await (await showNotes(page)).fill('Course Polish only');
        await hideNotes(page);
        const outline = page.getByRole('button', { name: 'Show course outline', exact: true });
        if (await outline.isVisible()) await outline.click();
        await page.getByRole('button', { name: /01 - First session/ }).click();
        await page.getByRole('button', { name: 'Hide course outline', exact: true }).last().click();
        await expect(await showNotes(page)).toHaveValue('');
        await (await showNotes(page)).fill('Session Polish only');
        await hideNotes(page);
        await page
            .getByRole('combobox', { name: 'Target language', exact: true })
            .selectOption('de');
        await expect.poll(() => server.reads).toBeGreaterThan(0);
        await expect(await showNotes(page)).toHaveValue('');
        await (await showNotes(page)).fill('Session German only');
        await hideNotes(page);
        await page
            .getByRole('combobox', { name: 'Target language', exact: true })
            .selectOption('pl');
        await expect(await showNotes(page)).toHaveValue('Session Polish only');
        // Leaving the course entity flushed its note with the course draft.
        expect(server.writes).toHaveLength(1);
        expect(server.writes[0]).toMatchObject({ review_notes: 'Course Polish only' });
        expect(server.transitions).toHaveLength(0);
    });

    test(`a late workflow response cannot acknowledge another language's draft (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await (await showNotes(page)).fill('Polish workflow note');
        await hideNotes(page);
        server.holdTransition();
        await page.getByRole('button', { name: 'Request review', exact: true }).click();
        await expect.poll(() => server.transitions.length).toBe(1);
        await page
            .getByRole('combobox', { name: 'Target language', exact: true })
            .selectOption('de');
        await expect(await showNotes(page)).toHaveValue('');
        await (await showNotes(page)).fill('German draft');
        server.releaseTransition();
        await expect(
            page.getByText('Translation workflow updated.', { exact: true }),
        ).toBeVisible();
        await expect(await showNotes(page)).toHaveValue('German draft');
        await hideNotes(page);
        await page
            .getByRole('combobox', { name: 'Target language', exact: true })
            .selectOption('pl');
        await expect(await showNotes(page)).toHaveValue('Polish workflow note');
        // The Polish note went out with the flush write before the held
        // transition; the German draft was never acknowledged by it.
        expect(server.writes).toHaveLength(1);
        expect(server.writes[0]).toMatchObject({
            review_notes: 'Polish workflow note',
            expected_revision: 7,
        });
        expect(server.transitions).toHaveLength(1);
        expect(server.transitions[0]).toMatchObject({
            status: 'in_review',
            review_notes: 'Polish workflow note',
            expected_revision: 8,
        });
    });

    test(`rejected source autosave stays idle and retains both drafts (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        const code = mobile ? 500 : 409;
        server.rejectSourceWrites(code);
        await (await showNotes(page)).fill('Source recovery note');
        await hideNotes(page);
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Unsaved source title');
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        await expect(page.getByText('Draft save failed', { exact: true })).toBeVisible();
        await page.waitForTimeout(2200);
        expect(server.sourceWrites).toHaveLength(1);
        await expect(page.getByLabel('Source title', { exact: true })).toHaveValue(
            'Unsaved source title',
        );
        await expect(await showNotes(page)).toHaveValue('Source recovery note');
        // The note went out first with its own successful target save; only
        // the source save was rejected and retained for retry.
        expect(server.writes).toHaveLength(1);
        expect(server.writes[0]).toMatchObject({ review_notes: 'Source recovery note' });
        expect(server.transitions).toHaveLength(0);
        // A saved translation goes into the lists on the page: the course is not read again for it.
        expect(server.reads).toBe(0);
    });

    for (const code of [409, 500]) {
        test(`workflow rejection ${code} preserves the note for retry (${mobile ? 'phone' : 'desktop'})`, async ({
            page,
        }) => {
            if (mobile) await page.setViewportSize({ width: 390, height: 844 });
            const server = await mountWorkspace(page);
            server.rejectTransitions(code);
            await (await showNotes(page)).fill('Retry this reviewer note');
            await hideNotes(page);
            await page.getByRole('button', { name: 'Request review', exact: true }).click();
            await expect(page.getByText('Workflow rejected', { exact: true })).toBeVisible();
            await expect(await showNotes(page)).toHaveValue('Retry this reviewer note');
            // The note was already saved by the flush write that preceded the
            // rejected transition. Neither reads the course again.
            expect(server.writes).toHaveLength(1);
            expect(server.reads).toBe(0);
            server.rejectTransitions(200);
            await hideNotes(page);
            await page.getByRole('button', { name: 'Request review', exact: true }).click();
            await expect.poll(() => server.transitions.length).toBe(2);
            await expect.poll(() => server.reads).toBeGreaterThan(0);
            await expect(await showNotes(page)).toHaveValue('Retry this reviewer note');
            expect(server.transitions[1]).toEqual(server.transitions[0]);
            expect(server.writes).toHaveLength(1);
            expect(server.writes[0]).toMatchObject({ review_notes: 'Retry this reviewer note' });
        });

        test(`translated-text rejection ${code} preserves notes and blocks navigation (${mobile ? 'phone' : 'desktop'})`, async ({
            page,
        }) => {
            if (mobile) await page.setViewportSize({ width: 390, height: 844 });
            const server = await mountWorkspace(page);
            server.rejectWrites(code);
            await (await showNotes(page)).fill('Keep this during recovery');
            await hideNotes(page);
            await page.getByLabel('Translated title', { exact: true }).fill('Rejected title');
            // Observe autosave directly: a delayed manual click after its rejection
            // would be an intentional retry, not evidence of automatic retry.
            await expect.poll(() => server.writes.length).toBe(1);
            await expect(page.getByText('Draft save failed', { exact: true })).toBeVisible();
            await expect(await showNotes(page)).toHaveValue('Keep this during recovery');
            // A failed request used to restart the debounce indefinitely. Keep
            // the page open beyond two debounce windows and require no retry.
            await page.waitForTimeout(2200);
            expect(server.writes).toHaveLength(1);
            await dismissFeedback(page);
            await hideNotes(page);
            await page
                .getByRole('combobox', { name: 'Target language', exact: true })
                .selectOption('de');
            await expect.poll(() => server.writes.length).toBe(2);
            await expect(
                page.getByRole('combobox', { name: 'Target language', exact: true }),
            ).toHaveValue('pl');
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                'Rejected title',
            );
            await expect(await showNotes(page)).toHaveValue('Keep this during recovery');
            expect(server.reads).toBe(0);
            expect(server.transitions).toHaveLength(0);
        });
    }
}

for (const mobile of [false, true]) {
    test(`language settings retain dirty fields and hydrate clean fields on refresh (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const polish = page
            .getByRole('article')
            .filter({ has: page.getByRole('button', { name: 'pl', exact: true }) });
        await polish
            .getByRole('combobox', { name: 'Delivery', exact: true })
            .selectOption('dubbed');
        await polish.getByRole('combobox', { name: 'Translator', exact: true }).selectOption('8');
        await page.evaluate(() =>
            window.dispatchEvent(
                new CustomEvent('iarf-test-language-refresh', {
                    detail: {
                        content_revision: 8,
                        languages: [
                            {
                                language: 'pl',
                                delivery_level: 'text',
                                translator_user_id: 0,
                                reviewer_user_id: 9,
                                translated_session_count: 1,
                                source_recording_count: 1,
                                translated_recording_count: 0,
                            },
                            { language: 'de', delivery_level: 'subtitled', translator_user_id: 9 },
                        ],
                    },
                }),
            ),
        );
        await expect(polish.getByRole('combobox', { name: 'Delivery', exact: true })).toHaveValue(
            'dubbed',
        );
        await expect(polish.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '8',
        );
        await expect(polish.getByRole('combobox', { name: 'Reviewer', exact: true })).toHaveValue(
            '9',
        );
        await expect(
            polish.getByText('Needs subtitles or dubbed audio', { exact: true }),
        ).toBeVisible();
        const german = page
            .getByRole('article')
            .filter({ has: page.getByRole('button', { name: 'de', exact: true }) });
        await expect(german.getByRole('combobox', { name: 'Delivery', exact: true })).toHaveValue(
            'subtitled',
        );
        await expect(german.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '9',
        );
    });
}

function languageCard(page: Page, language: string) {
    return page
        .getByRole('article')
        .filter({ has: page.getByRole('button', { name: language, exact: true }) });
}

for (const mobile of [false, true]) {
    test(`language preparation cannot overwrite refreshed assignments (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdSource();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page
            .getByLabel('Source title', { exact: true })
            .fill('Source before assignment refresh');
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const polish = languageCard(page, 'pl');
        await polish
            .getByRole('combobox', { name: 'Delivery', exact: true })
            .selectOption('dubbed');
        await polish.getByRole('button', { name: 'Save settings', exact: true }).click();
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        await server.refreshLanguages(
            [
                {
                    language: 'pl',
                    delivery_level: 'subtitled',
                    translator_user_id: 9,
                    reviewer_user_id: 9,
                },
                { language: 'de', delivery_level: 'text' },
            ],
            9,
        );
        await expect(polish.getByRole('combobox', { name: 'Reviewer', exact: true })).toHaveValue(
            '9',
        );
        server.releaseSource();
        await expect(
            polish.getByRole('button', { name: 'Save settings', exact: true }),
        ).toBeEnabled();
        // The released source save refreshes the languages once.
        await expect.poll(() => server.languageReads).toBe(1);
        expect(server.languageWrites).toHaveLength(0);
        await expect(
            page.getByText('Language settings changed. Review them and save again.', {
                exact: true,
            }),
        ).toBeVisible();
        await expect(polish.getByRole('combobox', { name: 'Delivery', exact: true })).toHaveValue(
            'dubbed',
        );
        await dismissFeedback(page);
        await polish.getByRole('button', { name: 'Save settings', exact: true }).click();
        // The save refreshes them again. Waiting for 1 here passed only while
        // that second read was still in flight.
        await expect.poll(() => server.languageReads).toBe(2);
        expect(server.languageWrites).toHaveLength(1);
        expect(server.languageWrites[0]).toMatchObject({
            languages: [
                {
                    language: 'pl',
                    delivery_level: 'dubbed',
                    translator_user_id: 9,
                    reviewer_user_id: 9,
                },
                {
                    language: 'de',
                    delivery_level: 'text',
                    translator_user_id: 0,
                    reviewer_user_id: 0,
                },
            ],
        });
    });

    test(`late language acknowledgement preserves a newer assignment revision (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const polish = languageCard(page, 'pl');
        await polish
            .getByRole('combobox', { name: 'Delivery', exact: true })
            .selectOption('dubbed');
        server.holdLanguageAcknowledgement();
        await polish.getByRole('button', { name: 'Save settings', exact: true }).click();
        await expect.poll(() => server.languageWrites.length).toBe(1);
        await server.refreshLanguages(
            [
                {
                    language: 'pl',
                    delivery_level: 'dubbed',
                    translator_user_id: 9,
                    reviewer_user_id: 9,
                },
                { language: 'de', delivery_level: 'text' },
            ],
            9,
        );
        await expect(polish.getByRole('combobox', { name: 'Reviewer', exact: true })).toHaveValue(
            '9',
        );
        server.releaseLanguageAcknowledgement();
        await expect.poll(() => server.languageReads).toBe(1);
        await expect(polish.getByRole('combobox', { name: 'Reviewer', exact: true })).toHaveValue(
            '9',
        );
        await expect(polish.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '9',
        );
        await expect(page.getByText('Working revision 9', { exact: true })).toBeVisible();
        expect(server.languageWrites).toHaveLength(1);
    });

    test(`language disable cancels cleanly and removes only the confirmed target (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const polish = languageCard(page, 'pl');
        await polish.getByRole('button', { name: 'Disable', exact: true }).click();
        const dialog = page.getByRole('alertdialog', { name: 'Disable PL?' });
        await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(
            polish.getByRole('button', { name: 'Save settings', exact: true }),
        ).toBeEnabled();
        expect(server.languageWrites).toHaveLength(0);
        await polish.getByRole('button', { name: 'Disable', exact: true }).click();
        await dialog.getByRole('button', { name: 'Disable language', exact: true }).click();
        await expect.poll(() => server.languageReads).toBe(1);
        expect(server.languageWrites).toEqual([
            {
                expected_revision: 7,
                languages: [
                    {
                        language: 'de',
                        delivery_level: 'text',
                        translator_user_id: 0,
                        reviewer_user_id: 0,
                    },
                ],
            },
        ]);
        await expect(
            page.getByRole('combobox', { name: 'Target language', exact: true }),
        ).toHaveValue('de');
        await expect(page.getByText('Working revision 8', { exact: true })).toBeVisible();
    });

    test(`language confirmation expires after leaving and returning to the course (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        await languageCard(page, 'pl')
            .getByRole('button', { name: 'Disable', exact: true })
            .click();
        const dialog = page.getByRole('alertdialog', { name: 'Disable PL?' });
        await expect(dialog).toBeVisible();
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(page.getByText('Working revision 3', { exact: true })).toBeVisible();
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 42 })),
        );
        await expect(page.getByText('Working revision 7', { exact: true })).toBeVisible();
        await dialog.getByRole('button', { name: 'Disable language', exact: true }).click();
        await expect(
            languageCard(page, 'pl').getByRole('button', { name: 'Save settings', exact: true }),
        ).toBeEnabled();
        expect(server.languageWrites).toHaveLength(0);
    });

    test(`language commands share pending text preparation (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdSource();
        server.holdLanguages();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page
            .getByLabel('Source title', { exact: true })
            .fill('Source before language settings');
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const polish = languageCard(page, 'pl');
        await polish
            .getByRole('combobox', { name: 'Delivery', exact: true })
            .selectOption('dubbed');
        await polish
            .getByRole('button', { name: 'Save settings', exact: true })
            .evaluate((button) => {
                button.dispatchEvent(new MouseEvent('click', { bubbles: true }));
                button.dispatchEvent(new MouseEvent('click', { bubbles: true }));
            });
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        expect(server.languageWrites).toHaveLength(0);
        server.releaseSource();
        await expect.poll(() => server.languageWrites.length).toBe(1);
        expect(server.languageWrites[0]).toMatchObject({ expected_revision: 8 });
        await expect(
            polish.getByRole('button', { name: 'Save settings', exact: true }),
        ).toBeDisabled();
        server.releaseLanguages();
        await expect(
            polish.getByRole('button', { name: 'Save settings', exact: true }),
        ).toBeEnabled();
        expect(server.languageWrites).toHaveLength(1);
    });

    test(`old language acknowledgement cannot clear a new course lifetime (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const form = page.getByText('Add a target language', { exact: true }).locator('..');
        await form.getByRole('combobox', { name: 'Language', exact: true }).selectOption('fr');
        server.holdLanguages();
        await form.getByRole('button', { name: 'Add language', exact: true }).click();
        await expect.poll(() => server.languageWrites.length).toBe(1);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(form.getByRole('combobox', { name: 'Language', exact: true })).toHaveValue('');
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 42 })),
        );
        await form.getByRole('combobox', { name: 'Language', exact: true }).selectOption('fr');
        server.releaseLanguages();
        await expect.poll(() => server.languageReads).toBe(1);
        await expect(form.getByRole('combobox', { name: 'Language', exact: true })).toHaveValue(
            'fr',
        );
        await expect(
            page.getByRole('combobox', { name: 'Target language', exact: true }),
        ).toHaveValue('pl');
        expect(server.languageWrites).toHaveLength(1);
    });
}

for (const mobile of [false, true]) {
    test(`language save acknowledges its captured draft and preserves later typing (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const loaded: string[] = [];
        page.on('request', (request) => loaded.push(new URL(request.url()).pathname));
        const server = await mountWorkspace(page);
        expect(loaded.filter((url) => url.includes('/TranslationTargetSettings-'))).toHaveLength(0);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const polish = languageCard(page, 'pl');
        await polish
            .getByRole('combobox', { name: 'Delivery', exact: true })
            .selectOption('dubbed');
        expect(loaded.filter((url) => url.includes('/TranslationTargetSettings-'))).toHaveLength(1);
        server.holdLanguages();
        await polish.getByRole('button', { name: 'Save settings', exact: true }).click();
        await expect.poll(() => server.languageWrites.length).toBe(1);
        expect(server.languageWrites[0]).toEqual({
            expected_revision: 7,
            languages: [
                {
                    language: 'pl',
                    delivery_level: 'dubbed',
                    translator_user_id: 0,
                    reviewer_user_id: 0,
                },
                {
                    language: 'de',
                    delivery_level: 'text',
                    translator_user_id: 0,
                    reviewer_user_id: 0,
                },
            ],
        });
        await polish.getByRole('combobox', { name: 'Translator', exact: true }).selectOption('8');
        server.releaseLanguages();
        await expect.poll(() => server.languageReads).toBe(1);
        await expect(polish.getByRole('combobox', { name: 'Delivery', exact: true })).toHaveValue(
            'dubbed',
        );
        await expect(polish.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '8',
        );
        await dismissFeedback(page);
        await polish.getByRole('button', { name: 'Save settings', exact: true }).click();
        await expect.poll(() => server.languageReads).toBe(2);
        expect(server.languageWrites[1]).toMatchObject({
            expected_revision: 8,
            languages: [
                {
                    language: 'pl',
                    delivery_level: 'dubbed',
                    translator_user_id: 8,
                    reviewer_user_id: 0,
                },
                {
                    language: 'de',
                    delivery_level: 'text',
                    translator_user_id: 0,
                    reviewer_user_id: 0,
                },
            ],
        });
        await page.evaluate(() =>
            window.dispatchEvent(
                new CustomEvent('iarf-test-language-refresh', {
                    detail: {
                        content_revision: 10,
                        languages: [
                            {
                                language: 'pl',
                                delivery_level: 'text',
                                translator_user_id: 9,
                                reviewer_user_id: 9,
                            },
                            { language: 'de', delivery_level: 'text' },
                        ],
                    },
                }),
            ),
        );
        await expect(polish.getByRole('combobox', { name: 'Delivery', exact: true })).toHaveValue(
            'text',
        );
        await expect(polish.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '9',
        );
    });

    for (const code of [409, 500]) {
        test(`language save rejection ${code} retains the draft for explicit retry (${mobile ? 'phone' : 'desktop'})`, async ({
            page,
        }) => {
            if (mobile) await page.setViewportSize({ width: 390, height: 844 });
            const server = await mountWorkspace(page);
            await page.getByRole('button', { name: 'Languages', exact: true }).click();
            const polish = languageCard(page, 'pl');
            await polish
                .getByRole('combobox', { name: 'Delivery', exact: true })
                .selectOption('dubbed');
            server.rejectLanguages(code);
            await polish.getByRole('button', { name: 'Save settings', exact: true }).click();
            await expect(page.getByText('Language save rejected', { exact: true })).toBeVisible();
            await expect(
                polish.getByRole('combobox', { name: 'Delivery', exact: true }),
            ).toHaveValue('dubbed');
            expect(server.languageReads).toBe(0);
            expect(server.languageWrites).toHaveLength(1);
            server.rejectLanguages(200);
            await dismissFeedback(page);
            await polish.getByRole('button', { name: 'Save settings', exact: true }).click();
            await expect.poll(() => server.languageReads).toBe(1);
            expect(server.languageWrites).toHaveLength(2);
            expect(server.languageWrites[1]).toEqual(server.languageWrites[0]);
        });
    }

    test(`late language save cannot change a different course (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const german = languageCard(page, 'de');
        await german
            .getByRole('combobox', { name: 'Delivery', exact: true })
            .selectOption('dubbed');
        server.holdLanguages();
        await german.getByRole('button', { name: 'Save settings', exact: true }).click();
        await expect.poll(() => server.languageWrites.length).toBe(1);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(german.getByRole('combobox', { name: 'Delivery', exact: true })).toHaveValue(
            'text',
        );
        const otherReads = server.otherCourseLanguageReads;
        server.releaseLanguages();
        await expect(
            german.getByRole('button', { name: 'Save settings', exact: true }),
        ).toBeEnabled();
        await expect(page.getByText('DE language settings saved.', { exact: true })).toHaveCount(0);
        await expect(
            page.getByRole('combobox', { name: 'Target language', exact: true }),
        ).toHaveValue('pl');
        await expect(german.getByRole('combobox', { name: 'Delivery', exact: true })).toHaveValue(
            'text',
        );
        await expect(page.getByText('Working revision 3', { exact: true })).toBeVisible();
        // The course that was left reads its languages once more; the late answer reads nothing of this one.
        await page.waitForTimeout(300);
        expect(server.languageReads).toBe(1);
        expect(server.otherCourseLanguageReads).toBe(otherReads);
    });
}

for (const mobile of [false, true]) {
    test(`new language draft survives rejection and a successful retry clears only its captured values (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        const form = page.getByText('Add a target language', { exact: true }).locator('..');
        await form.getByRole('combobox', { name: 'Language', exact: true }).selectOption('fr');
        await form
            .getByRole('combobox', { name: 'Learner delivery', exact: true })
            .selectOption('dubbed');
        await form.getByRole('combobox', { name: 'Translator', exact: true }).selectOption('8');
        server.rejectLanguages(mobile ? 409 : 500);
        await form.getByRole('button', { name: 'Add language', exact: true }).click();
        await expect(page.getByText('Language save rejected', { exact: true })).toBeVisible();
        await expect(form.getByRole('combobox', { name: 'Language', exact: true })).toHaveValue(
            'fr',
        );
        await expect(form.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '8',
        );
        await dismissFeedback(page);
        server.rejectLanguages(200);
        server.holdLanguages();
        await form.getByRole('button', { name: 'Add language', exact: true }).click();
        await expect.poll(() => server.languageWrites.length).toBe(2);
        expect(server.languageWrites[1]).toEqual(server.languageWrites[0]);
        await form.getByRole('combobox', { name: 'Translator', exact: true }).selectOption('9');
        server.releaseLanguages();
        await expect.poll(() => server.languageReads).toBe(1);
        await expect(form.getByRole('combobox', { name: 'Language', exact: true })).toHaveValue(
            'fr',
        );
        await expect(form.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '9',
        );
        const french = languageCard(page, 'fr');
        await expect(french.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '8',
        );
        await dismissFeedback(page);
        await form.getByRole('button', { name: 'Add language', exact: true }).click();
        await expect.poll(() => server.languageReads).toBe(2);
        await expect(form.getByRole('combobox', { name: 'Language', exact: true })).toHaveValue('');
        await expect(form.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '0',
        );
        await expect(french.getByRole('combobox', { name: 'Translator', exact: true })).toHaveValue(
            '9',
        );
    });
}

for (const mobile of [false, true]) {
    test(`a rejected translation cannot be retried by source autosave (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.rejectWrites(500);
        await page.getByLabel('Translated title', { exact: true }).fill('Keep target draft');
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Keep source draft');
        await expect.poll(() => server.writes.length).toBeGreaterThan(0);
        await page.waitForTimeout(2300);
        expect(server.writes).toHaveLength(1);
        expect(server.sourceWrites).toHaveLength(0);
        await expect(page.getByLabel('Source title', { exact: true })).toHaveValue(
            'Keep source draft',
        );
        if (mobile) await page.getByRole('button', { name: 'Target', exact: true }).click();
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Keep target draft',
        );
    });

    test(`a running save never writes a new course through its old course closure (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdWrite();
        await page.getByLabel('Translated title', { exact: true }).fill('Course 42 held draft');
        await expect.poll(() => server.writes.length).toBe(1);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Course 43 translation',
        );
        await page.getByLabel('Translated title', { exact: true }).fill('Course 43 newer draft');
        server.releaseWrite();
        await expect.poll(() => server.writes.length).toBe(2);
        expect(server.writeRoutes).toEqual([
            '/wp-json/iarf-lms/v1/courses/42/localizations/course/42/pl',
            '/wp-json/iarf-lms/v1/courses/43/localizations/course/43/pl',
        ]);
        expect(server.writes[1]).toMatchObject({
            title: 'Course 43 newer draft',
            expected_revision: 3,
            source_hash: 'f'.repeat(64),
        });
    });
}

for (const mobile of [false, true]) {
    test(`text and source writes serialize revisions and preserve typing during acknowledgements (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdWrite();
        server.holdSource();
        await page.getByLabel('Translated title', { exact: true }).fill('Target before source');
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Source first save');
        await expect.poll(() => server.writes.length).toBe(1);
        expect(server.sourceWrites).toHaveLength(0);
        server.releaseWrite();
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        expect(server.writes[0].expected_revision).toBe(7);
        expect(server.sourceWrites[0].expected_revision).toBe(8);
        await page.getByLabel('Source title', { exact: true }).fill('Source newer typing');
        server.releaseSource();
        await expect.poll(() => server.sourceWrites.length).toBe(2);
        expect(server.sourceWrites[1]).toMatchObject({
            title: 'Source newer typing',
            expected_revision: 9,
        });
        await expect(page.getByLabel('Source title', { exact: true })).toHaveValue(
            'Source newer typing',
        );
        if (mobile) await page.getByRole('button', { name: 'Target', exact: true }).click();
        await page.getByLabel('Translated title', { exact: true }).fill('Target after source');
        await expect.poll(() => server.writes.length).toBe(2);
        expect(server.writes[1]).toMatchObject({
            source_hash: '9'.repeat(64),
            expected_revision: 10,
        });
    });

    test(`dirty text refresh rebases clean fields and a later canonical hash replaces a source ACK (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdWrite();
        const storedTitle = await page.getByLabel('Translated title', { exact: true }).inputValue();
        await page.getByLabel('Translated title', { exact: true }).fill('Target local typing');
        server.storeElsewhere({ description: '<p>Remote clean description</p>' });
        await page.evaluate(
            (title) =>
                window.dispatchEvent(
                    new CustomEvent('iarf-test-localization-refresh', {
                        detail: {
                            content_revision: 7,
                            localizations: [
                                {
                                    id: 701,
                                    entity_type: 'course',
                                    entity_id: 42,
                                    language: 'pl',
                                    title,
                                    description: '<p>Remote clean description</p>',
                                    source_hash: 'a'.repeat(64),
                                    status: 'draft',
                                    revision: 2,
                                },
                            ],
                            source_entities: [
                                {
                                    entity_type: 'course',
                                    entity_id: 42,
                                    source_hash: 'a'.repeat(64),
                                },
                            ],
                        },
                    }),
                ),
            storedTitle,
        );
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Target local typing',
        );
        await expect.poll(() => server.writes.length).toBe(1);
        expect(server.writes[0].description).toBe('<p>Remote clean description</p>');
        server.releaseWrite();
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Saved source');
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        // Only the saved source reads the course's texts again.
        await expect.poll(() => server.reads).toBe(1);
        server.storeElsewhere({ sourceHash: '8'.repeat(64), revision: 11 });
        await page.evaluate(() =>
            window.dispatchEvent(
                new CustomEvent('iarf-test-localization-refresh', {
                    detail: {
                        content_revision: 11,
                        localizations: [
                            {
                                id: 701,
                                entity_type: 'course',
                                entity_id: 42,
                                language: 'pl',
                                title: 'Target local typing',
                                description: '<p>Remote clean description</p>',
                                source_hash: 'a'.repeat(64),
                                status: 'draft',
                                revision: 2,
                            },
                        ],
                        source_entities: [
                            { entity_type: 'course', entity_id: 42, source_hash: '8'.repeat(64) },
                        ],
                    },
                }),
            ),
        );
        if (mobile) await page.getByRole('button', { name: 'Target', exact: true }).click();
        await page
            .getByLabel('Translated title', { exact: true })
            .fill('Target with refreshed source');
        await expect.poll(() => server.writes.length).toBe(2);
        expect(server.writes[1]).toMatchObject({
            source_hash: '8'.repeat(64),
            expected_revision: 11,
        });
    });
}

for (const mobile of [false, true]) {
    test(`a saved translation reads nothing again and a saved source refreshes its own course only (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page, true);
        const counts = () =>
            page.evaluate(() =>
                JSON.parse(
                    document.documentElement.getAttribute('data-test-query-refetches') || '{}',
                ),
            );
        await page.getByLabel('Translated title', { exact: true }).fill('Scoped translation');
        await expect.poll(() => server.writes.length).toBe(1);
        // Long enough for a read that the save would have started.
        await page.waitForTimeout(500);
        expect(server.reads).toBe(0);
        expect(await counts()).toEqual({
            'own-detail': 0,
            'own-fallback': 0,
            'own-preview': 0,
            'other-detail': 0,
            'own-german': 0,
            'other-german': 0,
        });
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Scoped source');
        await expect.poll(() => server.reads).toBe(1);
        expect(await counts()).toEqual({
            'own-detail': 1,
            'own-fallback': 1,
            'own-preview': 1,
            'other-detail': 0,
            'own-german': 1,
            'other-german': 0,
        });
    });
}

for (const mobile of [false, true]) {
    test(`a late rejected save cannot taint another course's draft (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.holdWrite();
        await page.getByLabel('Translated title', { exact: true }).fill('Rejected course 42');
        await expect.poll(() => server.writes.length).toBe(1);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Course 43 translation',
        );
        server.rejectWrites(500);
        server.releaseWrite();
        await page.waitForTimeout(100);
        await expect(page.getByText('Save rejected', { exact: true })).toHaveCount(0);
        await expect(page.getByText('Draft save failed', { exact: true })).toHaveCount(0);
        await page.getByLabel('Translated title', { exact: true }).fill('Course 43 retry succeeds');
        await expect.poll(() => server.writes.length).toBe(2);
        expect(server.writeRoutes[1]).toBe(
            '/wp-json/iarf-lms/v1/courses/43/localizations/course/43/pl',
        );
        expect(server.writes[1].expected_revision).toBe(3);
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Course 43 retry succeeds',
        );
    });

    test(`a forced course change retains the old source draft without blocking the new save (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const server = await mountWorkspace(page);
        server.rejectSourceWrites(409);
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await page.getByLabel('Source title', { exact: true }).fill('Retain source for course 42');
        await expect.poll(() => server.sourceWrites.length).toBe(1);
        await expect(page.getByText('Draft save failed', { exact: true })).toBeVisible();
        await dismissFeedback(page);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(page.getByLabel('Source title', { exact: true })).not.toHaveValue(
            'Retain source for course 42',
        );
        if (mobile) await page.getByRole('button', { name: 'Target', exact: true }).click();
        await page.getByLabel('Translated title', { exact: true }).fill('New course target');
        await page.getByRole('button', { name: 'Save draft', exact: true }).click();
        await expect.poll(() => server.writes.length).toBe(1);
        expect(server.writeRoutes[0]).toBe(
            '/wp-json/iarf-lms/v1/courses/43/localizations/course/43/pl',
        );
        await expect(
            page.getByRole('combobox', { name: 'Target language', exact: true }),
        ).toBeEnabled();
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 42 })),
        );
        if (mobile) await page.getByRole('button', { name: 'Source', exact: true }).click();
        await expect(page.getByLabel('Source title', { exact: true })).toHaveValue(
            'Retain source for course 42',
        );
        await page.waitForTimeout(1200);
        expect(server.sourceWrites).toHaveLength(1);
    });
}

for (const mobile of [false, true]) {
    test(`pending invitation bearer cannot move to another course (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        let release!: () => void;
        const pending = new Promise<void>((resolve) => {
            release = resolve;
        });
        const writes: string[] = [];
        await page.route(
            (url) => url.pathname.endsWith('/translation-invitations'),
            async (route) => {
                if (route.request().method() !== 'POST')
                    return route.fulfill({ json: { invitations: [] } });
                writes.push(new URL(route.request().url()).pathname);
                await pending;
                return route.fulfill({
                    json: {
                        token: 'inert-course-42-token',
                        invite: {
                            id: 91,
                            course_id: 42,
                            language: 'pl',
                            status: 'pending',
                            capabilities: ['target_translation'],
                            expires_at: '2099-01-01',
                            created_at: '2026-10-02',
                            created_by_user_id: 1,
                        },
                    },
                });
            },
        );
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        await page.getByLabel('Invitation target language').selectOption('pl');
        await page.getByRole('combobox', { name: 'Invited person', exact: true }).selectOption('8');
        await page.getByRole('button', { name: 'Create invitation', exact: true }).click();
        await expect.poll(() => writes.length).toBe(1);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Course 43 translation',
        );
        release();
        await expect(
            page.getByRole('button', { name: 'Create invitation', exact: true }),
        ).toBeEnabled();
        await expect(
            page.getByRole('button', { name: 'Copy invitation link', exact: true }),
        ).toHaveCount(0);
        expect(writes).toEqual(['/wp-json/iarf-lms/v1/courses/42/translation-invitations']);
    });
}

for (const mobile of [false, true]) {
    const width = mobile ? 'phone' : 'desktop';
    test(`ready invitation is discarded across course navigation and return (${width})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        await page.route(
            (url) => url.pathname.endsWith('/translation-invitations'),
            (route) =>
                route.fulfill({
                    json:
                        route.request().method() === 'POST'
                            ? {
                                  token: 'inert-course-42-token',
                                  invite: { id: 91, course_id: 42, language: 'pl' },
                              }
                            : { invitations: [] },
                }),
        );
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        await page.getByLabel('Invitation target language').selectOption('pl');
        await page.getByRole('combobox', { name: 'Invited person', exact: true }).selectOption('8');
        await page.getByRole('button', { name: 'Create invitation', exact: true }).click();
        await expect(
            page.getByRole('button', { name: 'Copy invitation link', exact: true }),
        ).toBeVisible();
        for (const id of [43, 42]) {
            await page.evaluate(
                (detail) =>
                    window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail })),
                id,
            );
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                id === 43 ? 'Course 43 translation' : 'Wolność sumienia',
            );
            await expect(
                page.getByRole('button', { name: 'Copy invitation link', exact: true }),
            ).toHaveCount(0);
        }
    });

    test(`failed invitation retries keep one identity and a new course gets a new key (${width})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        const writes: { path: string; key: string; body: unknown }[] = [];
        await page.route(
            (url) => url.pathname.endsWith('/translation-invitations'),
            async (route) => {
                if (route.request().method() !== 'POST')
                    return route.fulfill({ json: { invitations: [] } });
                writes.push({
                    path: new URL(route.request().url()).pathname,
                    key: (await route.request().allHeaders())['idempotency-key'],
                    body: route.request().postDataJSON(),
                });
                return route.fulfill({
                    status: 500,
                    json: { message: 'Invitation response lost' },
                });
            },
        );
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        await page.getByLabel('Invitation target language').selectOption('pl');
        await page.getByRole('combobox', { name: 'Invited person', exact: true }).selectOption('8');
        const create = page.getByRole('button', { name: 'Create invitation', exact: true });
        for (let attempt = 1; attempt <= 2; attempt++) {
            await create.click();
            await expect.poll(() => writes.length).toBe(attempt);
            await expect(create).toBeEnabled();
            await dismissFeedback(page);
        }
        expect(writes[0]).toEqual(writes[1]);
        expect(writes[0].key).toMatch(/^[A-Za-z0-9_-]{43}$/);
        await page.evaluate(() =>
            window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail: 43 })),
        );
        await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
            'Course 43 translation',
        );
        await create.click();
        await expect.poll(() => writes.length).toBe(3);
        expect(writes[2].path).toBe('/wp-json/iarf-lms/v1/courses/43/translation-invitations');
        expect(writes[2].key).not.toBe(writes[0].key);
        expect(writes[2].body).toEqual(writes[0].body);
    });

    test(`old clipboard acknowledgement preserves a newer invitation (${width})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        let count = 0;
        await page.route(
            (url) => url.pathname.endsWith('/translation-invitations'),
            (route) =>
                route.fulfill({
                    json:
                        route.request().method() === 'POST'
                            ? {
                                  token: `inert-token-${++count}`,
                                  invite: { id: 90 + count, course_id: 42, language: 'pl' },
                              }
                            : { invitations: [] },
                }),
        );
        await page.evaluate(() => {
            const state = window as unknown as {
                invitationCopy?: { writes: string[]; release: () => void };
            };
            let release!: () => void;
            const pending = new Promise<void>((resolve) => {
                release = resolve;
            });
            const writes: string[] = [];
            state.invitationCopy = { writes, release };
            Object.defineProperty(navigator, 'clipboard', {
                configurable: true,
                value: {
                    writeText: async (value: string) => {
                        writes.push(value);
                        await pending;
                    },
                },
            });
        });
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        await page.getByLabel('Invitation target language').selectOption('pl');
        await page.getByRole('combobox', { name: 'Invited person', exact: true }).selectOption('8');
        await page.getByRole('button', { name: 'Create invitation', exact: true }).click();
        const copy = page.getByRole('button', { name: 'Copy invitation link', exact: true });
        await expect(copy).toBeVisible();
        await copy.click();
        await expect
            .poll(() =>
                page.evaluate(
                    () =>
                        (window as unknown as { invitationCopy: { writes: string[] } })
                            .invitationCopy.writes.length,
                ),
            )
            .toBe(1);
        await page.getByRole('button', { name: 'Create invitation', exact: true }).click();
        await expect.poll(() => count).toBe(2);
        await expect(
            page.getByRole('button', { name: 'Create invitation', exact: true }),
        ).toBeEnabled();
        await page.evaluate(() =>
            (
                window as unknown as { invitationCopy: { release: () => void } }
            ).invitationCopy.release(),
        );
        await expect(
            page.getByText('Translator invitation link copied.', { exact: true }),
        ).toBeVisible();
        await expect(copy).toBeVisible();
        await dismissFeedback(page);
        await page.evaluate(() =>
            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined }),
        );
        await copy.click();
        await expect(page.getByLabel('Invitation link for manual copying')).toHaveValue(
            /#translator-invite=inert-token-2$/,
        );
        const links = await page.evaluate(
            () =>
                (window as unknown as { invitationCopy: { writes: string[] } }).invitationCopy
                    .writes,
        );
        expect(links[0]).toMatch(/#translator-invite=inert-token-1$/);
        await dismissFeedback(page);
        await page.getByRole('button', { name: 'Discard', exact: true }).click();
        await expect(copy).toHaveCount(0);
        expect(await page.evaluate(() => [localStorage.length, sessionStorage.length])).toEqual([
            0, 0,
        ]);
    });
}

for (const mobile of [false, true]) {
    test(`pending invitation is fenced after leaving and returning to its course (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        let release!: () => void;
        const pending = new Promise<void>((resolve) => {
            release = resolve;
        });
        let writes = 0;
        await page.route(
            (url) => url.pathname.endsWith('/translation-invitations'),
            async (route) => {
                if (route.request().method() !== 'POST')
                    return route.fulfill({ json: { invitations: [] } });
                writes++;
                await pending;
                return route.fulfill({
                    json: {
                        token: 'inert-old-session-token',
                        invite: { id: 91, course_id: 42, language: 'pl' },
                    },
                });
            },
        );
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        await page.getByLabel('Invitation target language').selectOption('pl');
        await page.getByRole('combobox', { name: 'Invited person', exact: true }).selectOption('8');
        await page.getByRole('button', { name: 'Create invitation', exact: true }).click();
        await expect.poll(() => writes).toBe(1);
        for (const id of [43, 42]) {
            await page.evaluate(
                (detail) =>
                    window.dispatchEvent(new CustomEvent('iarf-test-course-change', { detail })),
                id,
            );
            await expect(page.getByLabel('Translated title', { exact: true })).toHaveValue(
                id === 43 ? 'Course 43 translation' : 'Wolność sumienia',
            );
        }
        release();
        await expect(
            page.getByRole('button', { name: 'Create invitation', exact: true }),
        ).toBeEnabled();
        await expect(
            page.getByRole('button', { name: 'Copy invitation link', exact: true }),
        ).toHaveCount(0);
        expect(writes).toBe(1);
    });

    test(`revocation keeps its captured course and clears the matching bearer (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        await mountWorkspace(page);
        const invite = {
            id: 91,
            course_id: 42,
            language: 'pl',
            status: 'pending',
            capabilities: ['target_translation'],
            expires_at: '2099-01-01T00:00:00Z',
            created_at: '2026-10-02T00:00:00Z',
            created_by_user_id: 1,
        };
        let exists = false;
        const deleted: string[] = [];
        await page.route(
            (url) => url.pathname.endsWith('/translation-invitations'),
            (route) => {
                if (route.request().method() === 'POST') {
                    exists = true;
                    return route.fulfill({ json: { token: 'inert-revoked-token', invite } });
                }
                return route.fulfill({ json: { invitations: exists ? [invite] : [] } });
            },
        );
        await page.route(
            (url) => url.pathname.endsWith('/translation-invitations/91'),
            (route) => {
                deleted.push(new URL(route.request().url()).pathname);
                exists = false;
                return route.fulfill({ json: { success: true } });
            },
        );
        await page.getByRole('button', { name: 'Languages', exact: true }).click();
        await page.getByLabel('Invitation target language').selectOption('pl');
        await page.getByRole('combobox', { name: 'Invited person', exact: true }).selectOption('8');
        await page.getByRole('button', { name: 'Create invitation', exact: true }).click();
        await expect(
            page.getByRole('button', { name: 'Copy invitation link', exact: true }),
        ).toBeVisible();
        await dismissFeedback(page);
        await page.getByRole('button', { name: 'Revoke', exact: true }).click();
        await expect.poll(() => deleted.length).toBe(1);
        await expect(
            page.getByRole('button', { name: 'Copy invitation link', exact: true }),
        ).toHaveCount(0);
        expect(deleted).toEqual(['/wp-json/iarf-lms/v1/courses/42/translation-invitations/91']);
    });
}

test('empty source projection retains the workspace recovery screen', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const server = await mountWorkspace(page);
    await page.goto('/lms.html?emptyCourse=1');
    await expect(
        page.getByRole('heading', {
            name: 'Translation workspace could not be opened',
            exact: true,
        }),
    ).toBeVisible();
    await expect(
        page.getByRole('alert').filter({ hasText: 'Translation workspace could not be opened' }),
    ).toBeVisible();
    expect(errors).toEqual([]);
    expect(server.writes).toHaveLength(0);
    expect(server.sourceWrites).toHaveLength(0);
    expect(server.transitions).toHaveLength(0);
    expect(server.languageWrites).toHaveLength(0);
});
