import { connectedServices } from './helpers/connected-services.mjs';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { readFile, writeFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import path from 'node:path';
import { chromium } from 'playwright';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';

// Real release entry, routing, query providers, composer and Undo provider.
// All API responses are inert fixture data; no external requests are permitted.
const root = path.resolve(import.meta.dirname, '..');
const dist = process.env.IARF_BUILD_DIR || path.join(root, 'dist');
const prefix = '/wp-content/plugins/iarf-network/frontend/dist/';
const deferred = process.env.IARF_EXPECT_DEFERRED !== '0';
const courseKey = 'src/features/lms/pages/CourseView/index.tsx';
const groupKey = 'src/features/groups/pages/GroupDiscussion.tsx';
const tabKeys = {
    home: groupKey,
    members: 'src/features/groups/pages/GroupMembers.tsx',
    email: 'src/features/groups/pages/GroupEmailSettings.tsx',
    library: 'src/features/groups/pages/GroupLibrary.tsx',
};
let browser, server, origin, manifest, styles, editorFile, manifestHash, state;
const traces = [];
const baseCourse = {
    id: 1,
    slug: '1',
    title: 'Fixture course',
    description: '<p>Published description</p>',
    type: 'recorded',
    status: 'published',
    access_mode: 'public',
    source_language: 'en',
    content_revision: 12,
    published_revision: 7,
    available_languages: [],
    syllabus: [],
    organisers: [],
    contributors: [],
    course_materials: [],
    feature_flags: {},
};
const playbackTracks = ['en', 'de'].flatMap((language, index) => [
    {
        id: index + 1,
        role: index === 0 ? 'main' : 'dub',
        dub_mode: index === 0 ? undefined : 'separate_video',
        language_code: language,
        timeline_group: 'same',
        readiness_status: 'ready',
        is_default: index === 0,
        sources: [
            {
                id: index + 10,
                provider: 'local',
                source_url: `/fixtures/audio-${language}.webm`,
                readiness_status: 'ready',
            },
        ],
    },
    {
        id: index + 20,
        role: 'subtitle',
        language_code: language,
        timeline_group: 'same',
        readiness_status: 'ready',
        sources: [
            {
                id: index + 30,
                provider: 'library',
                source_url: `/fixtures/${language}.vtt`,
                readiness_status: 'ready',
            },
        ],
    },
]);
const group = {
    id: 2,
    slug: 'fixture-group',
    name: 'Fixture group',
    status: 'public',
    description: { rendered: '<p>Fixture group description</p>' },
    user_status: { is_member: true, is_admin: false, is_mod: false },
    creator_id: 10,
    is_subgroup: true,
    nav_items: ['home', 'members', 'email', 'library'].map((slug, index) => ({
        id: index + 1,
        slug,
        is_native: true,
        label: ['Discussion', 'Members', 'Notifications', 'Library'][index],
        name: ['Discussion', 'Members', 'Notifications', 'Library'][index],
    })),
    iarf_settings: { forum_themes: [] },
};
function reset() {
    state = {
        calls: [],
        unexpected: [],
        assets: [],
        documents: [],
        role: 'member',
        failSave: false,
        failPublish: false,
        publicationEnabled: false,
        revision: 12,
        recordingFixture: false,
        translationFixture: false,
        preferences: {
            email_frequency: 'daily',
            push_enabled: true,
            in_app_enabled: true,
            groups: {},
        },
    };
}
function fixtureGroup() {
    return { ...group, user_status: { ...group.user_status, is_admin: state.role === 'editor' } };
}
const json = (res, value, status = 200) =>
    res.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(value));
function course(url) {
    const editing = url.searchParams.get('lang') === 'en';
    return {
        ...baseCourse,
        content_revision: state.revision,
        feature_flags: { async_publication: state.publicationEnabled },
        ...(state.translationFixture
            ? { available_languages: [{ language: 'pl', delivery_level: 'subtitled' }] }
            : {}),
        ...(state.recordingFixture
            ? {
                  syllabus: [
                      {
                          id: 1,
                          slug: '1',
                          title: 'Fixture lesson',
                          description: '<p>Lesson description</p>',
                          type: 'recorded',
                          sort_order: 1,
                          attachments: [],
                          occurrences: [],
                          media_tracks: state.recordingFixture === 'playback' ? playbackTracks : [],
                      },
                  ],
              }
            : {}),
        ...(editing
            ? {
                  title: 'Source draft title',
                  description: '<p>Source <strong>description</strong></p>',
              }
            : {}),
        resolved_language: 'en',
        is_enrolled: state.role !== 'anonymous',
        capabilities: {
            can_manage_course: state.role === 'editor',
            can_publish: state.role === 'editor',
            can_view_content: true,
            can_join_discussion: state.role !== 'anonymous',
            can_enroll: false,
            can_view_participants: false,
            can_manage_notifications: false,
        },
    };
}
before(async () => {
    reset();
    const bytes = await readFile(path.join(dist, '.vite/manifest.json'));
    manifestHash = createHash('sha256').update(bytes).digest('hex');
    manifest = JSON.parse(bytes);
    styles = collectStaticAssets(manifest, 'index.html').css;
    const editorKeys = Object.keys(manifest).filter(
        (key) => /^_RichTextEditor-.*\.js$/.test(key) || key.endsWith('/RichTextEditor.tsx'),
    );
    assert.equal(editorKeys.length, 1);
    editorFile = manifest[editorKeys[0]].file;
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (state.recordingFixture === 'playback' && url.pathname.startsWith('/fixtures/')) {
                res.setHeader('Cache-Control', 'no-store');
                if (['/fixtures/en.vtt', '/fixtures/de.vtt'].includes(url.pathname)) {
                    res.setHeader('Content-Type', 'text/vtt');
                    return res.end(
                        `WEBVTT\n\n00:00.000 --> 00:15.500\n${url.pathname.includes('/de.') ? 'German' : 'English'} fixture caption\n`,
                    );
                }
                if (['/fixtures/audio-en.webm', '/fixtures/audio-de.webm'].includes(url.pathname)) {
                    const bytes = await readFile(path.join(root, 'e2e/fixtures/recording.webm'));
                    const range = req.headers.range?.match(/^bytes=(\d+)-(\d*)$/);
                    const start = range ? Number(range[1]) : 0;
                    const end = range?.[2]
                        ? Math.min(Number(range[2]), bytes.length - 1)
                        : bytes.length - 1;
                    res.setHeader('Content-Type', 'video/webm');
                    res.setHeader('Accept-Ranges', 'bytes');
                    if (range)
                        res.writeHead(206, {
                            'Content-Range': `bytes ${start}-${end}/${bytes.length}`,
                        });
                    return res.end(bytes.subarray(start, end + 1));
                }
            }
            if (url.pathname.startsWith(prefix + 'assets/')) {
                const name = path.basename(url.pathname);
                const file = 'assets/' + name;
                state.assets.push(file);
                res.setHeader(
                    'Content-Type',
                    name.endsWith('.css')
                        ? 'text/css'
                        : name.endsWith('.js')
                          ? 'text/javascript'
                          : 'application/octet-stream',
                );
                return res.end(await readFile(path.join(dist, file)));
            }
            if (url.pathname.startsWith(prefix)) {
                const name = path.basename(url.pathname);
                if (name === 'sw.js') res.setHeader('Service-Worker-Allowed', '/');
                res.setHeader(
                    'Content-Type',
                    name.endsWith('.js') ? 'text/javascript' : 'application/octet-stream',
                );
                return res.end(await readFile(path.join(dist, name)));
            }
            if (url.pathname.startsWith('/wp-json/')) {
                let raw = '';
                for await (const chunk of req) raw += chunk;
                const body = raw ? JSON.parse(raw) : undefined;
                const method = req.method;
                state.calls.push({ path: url.pathname, search: url.search, method, body });
                if (state.translationFixture && method === 'GET') {
                    if (url.pathname === '/wp-json/iarf-lms/v1/languages')
                        return json(res, [
                            { language_code: 'en', english_name: 'English' },
                            { language_code: 'pl', english_name: 'Polish', native_name: 'Polski' },
                        ]);
                    const base = '/wp-json/iarf-lms/v1/courses/1';
                    if (url.pathname === `${base}/languages`)
                        return json(res, {
                            content_revision: 12,
                            languages: course(url).available_languages,
                        });
                    // The workspace reads the stored item before it saves over it.
                    if (url.pathname === `${base}/translation-workspace/pl`)
                        return json(res, {
                            content_revision: state.revision,
                            units: [
                                {
                                    entity_type: 'course',
                                    entity_id: 1,
                                    source_hash: 'a'.repeat(64),
                                    source: {
                                        title: course(url).title,
                                        description: course(url).description ?? '',
                                    },
                                    target: {
                                        title: 'Fixture translation',
                                        description: '<p>Translated description</p>',
                                        status: 'draft',
                                        review_notes: '',
                                    },
                                },
                            ],
                        });
                    if (url.pathname === `${base}/translation-assignees`)
                        return json(res, {
                            users: [{ id: 8, display_name: 'Fixture translator' }],
                        });
                    if (url.pathname === `${base}/translation-invitations`)
                        return json(res, { invitations: [] });
                    if (url.pathname === `${base}/localizations`)
                        return json(res, {
                            content_revision: 12,
                            source_entities: [
                                {
                                    entity_type: 'course',
                                    entity_id: 1,
                                    source_hash: 'a'.repeat(64),
                                },
                            ],
                            localizations: [
                                {
                                    id: 71,
                                    entity_type: 'course',
                                    entity_id: 1,
                                    language: 'pl',
                                    title: 'Fixture translation',
                                    description: '<p>Translated description</p>',
                                    status: 'draft',
                                    source_hash: 'a'.repeat(64),
                                    revision: 12,
                                },
                            ],
                        });
                    if (url.pathname.includes(`${base}/subtitle-workspace/`))
                        return json(res, {
                            source_language: 'en',
                            source_hash: 'a'.repeat(64),
                            source_cues: [{ start: 0, end: 3, text: 'Source cue' }],
                            target_cues: null,
                            target_binding: 'none',
                            target_hash: '',
                            target_timing_hash: '',
                            timing_hash: 'b'.repeat(64),
                            timing_mode: 'same',
                            draft_cues: [{ start: 0, end: 3, text: 'Retained subtitle fixture' }],
                            draft_revision: 1,
                            draft_target_hash: '',
                            can_save: true,
                            can_apply: false,
                            is_stale: false,
                        });
                    if (url.pathname === `${base}/publication`)
                        return json(res, {
                            id: 0,
                            revision_id: 0,
                            course_id: 1,
                            content_revision: 12,
                            revision_state: 'not_requested',
                            published_revision: 7,
                            current: false,
                            terminal: true,
                            poll_after: null,
                            recommended_action: 'request_publication',
                            can_retry: false,
                            retryable: false,
                            required_jobs: [],
                        });
                }
                if (
                    state.translationFixture &&
                    (method === 'PUT' || method === 'PATCH') &&
                    url.pathname === '/wp-json/iarf-lms/v1/courses/1/localizations/course/1/pl'
                ) {
                    state.revision++;
                    return json(res, {
                        content_revision: state.revision,
                        localization: {
                            id: 71,
                            entity_type: 'course',
                            entity_id: 1,
                            language: 'pl',
                            title: body?.title ?? 'Fixture translation',
                            description: body?.description ?? '<p>Translated description</p>',
                            status: 'draft',
                            source_hash: 'a'.repeat(64),
                            revision: state.revision,
                            review_notes: body?.review_notes ?? '',
                        },
                    });
                }
                if (method === 'POST' && url.pathname.endsWith('/analytics/visit'))
                    return json(res, { success: true });
                if (url.pathname === '/wp-json/iarf-lms/v1/courses/1') {
                    if (method === 'GET') return json(res, course(url));
                    if (method === 'PUT') {
                        if (!state.failSave) state.revision++;
                        return json(
                            res,
                            state.failSave
                                ? { message: 'Fixture save rejected.' }
                                : { success: true, content_revision: state.revision },
                            state.failSave ? 409 : 200,
                        );
                    }
                }
                if (
                    method === 'POST' &&
                    url.pathname === '/wp-json/iarf-lms/v1/courses/1/publication-requests'
                )
                    return json(
                        res,
                        state.failPublish
                            ? { message: 'Fixture publication rejected.' }
                            : {
                                  revision_id: 99,
                                  course_id: 1,
                                  content_revision: state.revision,
                                  revision_state: 'candidate',
                              },
                        state.failPublish ? 503 : 202,
                    );
                if (method === 'POST' && url.pathname === '/wp-json/iarf/v1/activity')
                    return json(res, { id: 99 });
                if (method === 'DELETE' && url.pathname === '/wp-json/buddypress/v1/activity/99')
                    return json(res, { deleted: true });
                if (url.pathname === '/wp-json/iarf/v1/members/me/notifications') {
                    if (method === 'POST') {
                        state.preferences = {
                            ...state.preferences,
                            groups: {
                                ...state.preferences.groups,
                                [group.id]: {
                                    ...state.preferences.groups[group.id],
                                    ...body.groups[group.id],
                                },
                            },
                        };
                    }
                    return json(res, state.preferences);
                }
                if (method === 'GET') {
                    if (url.pathname === '/wp-json/buddypress/v1/groups/2/members')
                        return json(res, [
                            { id: 7, name: 'Own fixture member', slug: 'own' },
                            { id: 8, name: 'Direct fixture member', slug: 'direct' },
                            {
                                id: 9,
                                name: 'Inherited fixture member',
                                slug: 'inherited',
                                membership_source: {
                                    inherited_only: true,
                                    inherited_from: [{ id: 3, name: 'Parent fixture' }],
                                },
                            },
                            { id: 10, name: 'Creator fixture member', slug: 'creator' },
                        ]);
                    if (url.pathname === '/wp-json/free-library/v1/collections')
                        return json(res, [
                            {
                                id: 501,
                                title: 'Fixture private collection',
                                sharing_token: 'fixture-private-token',
                            },
                        ]);
                    if (url.pathname === '/wp-json/free-library/v1/items') {
                        res.setHeader('x-wp-totalpages', '1');
                        return json(
                            res,
                            url.searchParams.get('search')
                                ? []
                                : [
                                      {
                                          id: 601,
                                          title: 'Fixture resource',
                                          permalink: '/library/item/601',
                                          visibility: 'private',
                                          assets: [],
                                      },
                                  ],
                        );
                    }

                    if (url.pathname === '/wp-json/iarf-lms/v1/courses/1/media-tracks')
                        return json(res, {
                            media_tracks: [],
                            content_revision: 12,
                            source_subtitle_revisions: [],
                        });
                    if (url.pathname === '/wp-json/iarf-lms/v1/courses')
                        return json(res, [course(url)]);
                    if (url.pathname === '/wp-json/iarf/v1/themes/subscriptions')
                        return json(res, []);
                    if (url.pathname === '/wp-json/iarf/v1/groups/2/settings')
                        return json(res, group.iarf_settings);
                    if (url.pathname === '/wp-json/buddypress/v1/groups')
                        return json(res, [fixtureGroup()]);
                    if (url.pathname.endsWith('/activity/pinned')) return json(res, null);
                    if (
                        url.pathname === '/wp-json/buddypress/v1/activity' ||
                        url.pathname.endsWith('/courses/1/activity') ||
                        url.pathname.endsWith('/tags')
                    )
                        return json(res, []);
                    if (url.pathname === '/wp-json/iarf-lms/v1/settings')
                        return json(res, {
                            localization_editor_enabled: false,
                            async_publication_enabled: false,
                            partner_learning_enabled: false,
                            ...connectedServices,
                        });
                    if (
                        url.pathname.endsWith('/content-languages') ||
                        url.pathname.endsWith('/languages') ||
                        url.pathname.endsWith('/sidebar/groups')
                    )
                        return json(res, []);
                    if (url.pathname.endsWith('/partner-learning'))
                        return json(res, { status: 'disabled', items: [] });
                    if (url.pathname.endsWith('/unread-count')) return json(res, { count: 0 });
                    if (url.pathname.endsWith('/work') || url.pathname.endsWith('/learning-record'))
                        return json(res, { items: [] });
                    if (url.pathname.endsWith('/capabilities')) return json(res, { actions: {} });
                }
                state.unexpected.push(`${method} ${url.pathname}`);
                return json(res, { message: 'Unspecified fixture request' }, 501);
            }
            if (req.headers['sec-fetch-dest'] === 'document') state.documents.push(url.href);
            state.role = url.searchParams.get('fixture_role') || 'member';
            const settings = {
                root: '/wp-json/',
                rest_url: '/wp-json/',
                base_path: '/',
                app_root: '/network',
                user_id: state.role === 'anonymous' ? 0 : 7,
                user_slug: 'fixture',
                user_name: 'Fixture member',
                approval_status: 'approved',
                is_site_admin: false,
                is_lms_instructor: state.role === 'editor',
                locale: 'en',
                initial_groups: [],
                capabilities: { actions: {} },
            };
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="${prefix}${file}">`).join('')}</head><body class="iarf-app-page ${state.role === 'anonymous' ? '' : 'has-app-sidebar'}"><main class="content-area"><div id="iarf-network-app-root"></div></main><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};</script><script type="module" src="${prefix}${manifest['index.html'].file}"></script></body></html>`,
            );
        } catch (error) {
            state.unexpected.push(String(error));
            res.writeHead(500).end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (process.env.IARF_LOADING_TRACE_JSON)
        await writeFile(
            process.env.IARF_LOADING_TRACE_JSON,
            JSON.stringify({ manifestHash, dist, deferred, traces }, null, 2) + '\n',
        );
});
async function open(
    surface,
    width,
    role = 'member',
    serviceWorkers = 'block',
    recordingFixture = false,
    groupTab = 'home',
    publicationFixture = false,
) {
    reset();
    state.publicationEnabled = publicationFixture;
    state.recordingFixture = recordingFixture;
    state.translationFixture = surface === 'translation';
    const context = await browser.newContext({
        viewport: { width, height: width === 390 ? 844 : 1000 },
        serviceWorkers,
    });
    await context.route('**/*', (route) =>
        route
            .request()
            .url()
            .startsWith(origin + '/')
            ? route.continue()
            : route.abort(),
    );
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const route =
        surface === 'group'
            ? `/network/groups/fixture-group/${groupTab}`
            : surface === 'translation'
              ? '/network/courses/1/manage/translations'
              : '/network/courses/1';
    await page.goto(`${origin}${route}?fixture_role=${role}`);
    if (surface === 'translation')
        await page.getByRole('textbox', { name: 'Translated title', exact: true }).waitFor();
    else
        await page
            .getByRole('heading', {
                name: surface === 'group' ? 'Fixture group' : 'Fixture course',
                exact: true,
            })
            .waitFor({ state: surface === 'group' ? 'attached' : 'visible' });
    if (surface === 'group') {
        if (groupTab === 'home')
            await page.getByText('Post an update...', { exact: true }).waitFor();
        if (groupTab === 'members')
            await page
                .getByRole('heading', { name: 'Direct fixture member', exact: true })
                .waitFor();
        if (groupTab === 'email')
            await page
                .getByRole('heading', { name: 'Notification Preferences', exact: true })
                .waitFor();
        if (groupTab === 'library')
            await page.getByRole('heading', { name: 'Group Library', exact: true }).waitFor();
    }
    await page.mouse.move(width - 10, 10);
    if (surface === 'course' && role === 'editor')
        await page.getByRole('button', { name: 'Item actions', exact: true }).click();
    return { page, context, errors };
}
function mutations() {
    return state.calls.filter(
        (call) => call.method !== 'GET' && !call.path.endsWith('/analytics/visit'),
    );
}
function clean(errors) {
    assert.deepEqual(errors, []);
    assert.deepEqual(state.unexpected, []);
}
for (const width of [1440, 390]) {
    test(`release course media ${width}: captions and audio preserve paused position`, async () => {
        const { page, context, errors } = await open(
            'course',
            width,
            'member',
            'block',
            'playback',
        );
        try {
            await page.evaluate(() => {
                history.pushState(null, '', '/network/courses/1/content/1');
                dispatchEvent(new PopStateEvent('popstate'));
            });
            await page.getByRole('heading', { name: 'Fixture lesson', exact: true }).waitFor();
            await page.waitForFunction(() => document.querySelector('video')?.readyState > 0);
            await page.locator('video').evaluate((video) => {
                video.pause();
                video.currentTime = 6;
                video.dataset.instance = 'keep';
            });
            for (const language of ['de', 'off', 'en']) {
                await page.getByLabel('Subtitles', { exact: true }).selectOption(language);
                await page.waitForFunction((lang) => {
                    const video = document.querySelector('video');
                    const tracks = Array.from(video.textTracks).filter(
                        (track) => track.mode === 'showing',
                    );
                    return (
                        video.dataset.instance === 'keep' &&
                        video.paused &&
                        Math.abs(video.currentTime - 6) < 0.2 &&
                        (lang === 'off'
                            ? tracks.length === 0
                            : tracks.length === 1 &&
                              tracks[0].language === lang &&
                              tracks[0].cues?.length === 1)
                    );
                }, language);
            }
            await page.getByLabel('Spoken language', { exact: true }).selectOption('1');
            await page.waitForFunction(() => {
                const video = document.querySelector('video');
                return (
                    video?.getAttribute('src') === '/fixtures/audio-de.webm' &&
                    video.readyState > 0 &&
                    video.paused &&
                    Math.abs(video.currentTime - 6) < 0.2
                );
            });
            assert.equal(await page.getByLabel('Subtitles', { exact: true }).inputValue(), 'en');
            assert.deepEqual(mutations(), []);
            assert.equal(state.assets.includes(editorFile), false);
            clean(errors);
        } finally {
            await context.close();
        }
    });
}
for (const surface of ['course', 'group']) {
    for (const width of [1440, 390]) {
        test(`viewer ${surface} ${width}: records route resources and editor boundary`, async () => {
            const { page, context, errors } = await open(surface, width);
            try {
                await page.waitForLoadState('networkidle');
                const key = surface === 'course' ? courseKey : groupKey;
                const staticEditor = collectStaticAssets(manifest, key).javascript.includes(
                    editorFile,
                );
                assert.equal(staticEditor, !deferred);
                assert.equal(state.assets.includes(editorFile), !deferred);
                if (surface === 'group') {
                    for (const [tab, key] of Object.entries(tabKeys)) {
                        if (tab !== 'home')
                            assert.equal(
                                state.assets.includes(manifest[key].file),
                                false,
                                `${tab} owner remains deferred`,
                            );
                    }
                }
                assert.deepEqual(mutations(), []);
                clean(errors);
                traces.push({
                    surface,
                    width,
                    role: 'member',
                    staticEditor,
                    requests: [...new Set(state.assets)],
                    resources: await page.evaluate(() =>
                        performance.getEntriesByType('resource').map((item) => ({
                            name: new URL(item.name).pathname,
                            duration: item.duration,
                            transferSize: item.transferSize,
                        })),
                    ),
                    calls: [...state.calls],
                });
            } finally {
                await context.close();
            }
        });
    }
}
for (const width of [1440, 390]) {
    test(`course ${width}: recording editor loads only after intent and retains its draft boundary`, async () => {
        const { page, context, errors } = await open('course', width, 'editor', 'block', true);
        try {
            const file = manifest['src/features/lms/components/CourseRecordingDialog.tsx'].file;
            assert.equal(state.assets.includes(file), false);
            await page.evaluate(() => {
                history.pushState(null, '', '/network/courses/1/content/1');
                dispatchEvent(new PopStateEvent('popstate'));
            });
            const tracksRead = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname ===
                    '/wp-json/iarf-lms/v1/courses/1/media-tracks',
            );
            await page.getByRole('button', { name: 'Manage recording', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Session recording', exact: true });
            await dialog
                .getByRole('button', { name: 'Add recording, subtitles or material', exact: true })
                .waitFor();
            await tracksRead;
            assert.equal(state.assets.includes(file), true);
            assert.equal(
                state.calls.some((call) => call.path.endsWith('/media-tracks')),
                true,
            );
            assert.equal(await dialog.getByText('Fixture lesson', { exact: true }).count(), 1);
            assert.deepEqual(mutations(), []);
            await dialog.press('Escape');
            await dialog.waitFor({ state: 'hidden' });
            await page.getByRole('button', { name: 'Manage recording', exact: true }).click();
            await dialog.getByRole('button', { name: 'Done', exact: true }).click();
            await dialog.waitFor({ state: 'hidden' });
            assert.deepEqual(mutations(), []);
            clean(errors);
        } finally {
            await context.close();
        }
    });
    test(`group ${width}: deferred composer restores Undo on a fresh group route`, async () => {
        const { page, context, errors } = await open('group', width);
        try {
            assert.equal(state.assets.includes(editorFile), false);
            await page.getByRole('button', { name: 'Post an update...', exact: true }).click();
            const editor = page.locator('.iarf-modal-scope [contenteditable="true"]');
            await editor.waitFor();
            await editor.fill('A recoverable group draft');
            await page
                .locator('.iarf-modal-scope')
                .getByLabel(/^Topic Title/)
                .fill('Group discussion');
            await page
                .locator('.iarf-modal-scope')
                .getByRole('button', { name: 'Post', exact: true })
                .click();
            const undo = page.getByRole('button', { name: 'Undo', exact: true });
            await undo.waitFor();
            const postOrigin = new URL(page.url()).pathname + new URL(page.url()).search;
            await page.evaluate(() => {
                history.pushState(null, '', '/network/courses?fixture_role=member');
                dispatchEvent(new PopStateEvent('popstate'));
            });
            await page.getByRole('heading', { name: 'E-Learning Platform', exact: true }).waitFor();
            await undo.click();
            await editor.waitFor();
            assert.equal(await editor.innerText(), 'A recoverable group draft');
            assert.equal(
                await page
                    .locator('.iarf-modal-scope')
                    .getByLabel(/^Topic Title/)
                    .inputValue(),
                'Group discussion',
            );
            assert.equal(new URL(page.url()).pathname + new URL(page.url()).search, postOrigin);
            assert.deepEqual(
                mutations().map((call) => `${call.method} ${call.path}`),
                ['POST /wp-json/iarf/v1/activity', 'DELETE /wp-json/buddypress/v1/activity/99'],
            );
            await page.getByRole('button', { name: 'Close post dialog', exact: true }).click();
            await editor.waitFor({ state: 'hidden' });
            clean(errors);
        } finally {
            await context.close();
        }
    });
    test(`course ${width}: lazy quick edit retains source fencing and failed draft`, async () => {
        const { page, context, errors } = await open('course', width, 'editor');
        try {
            assert.equal(state.assets.includes(editorFile), false);
            await page.getByRole('button', { name: 'Edit title', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Edit title', exact: true });
            const input = dialog.getByLabel('Title', { exact: true });
            await input.waitFor();
            assert.equal(await input.inputValue(), 'Source draft title');
            assert.equal(
                await dialog.getByRole('button', { name: 'Publish', exact: true }).isDisabled(),
                true,
            );
            await input.fill('My working correction');
            state.failSave = true;
            await dialog.getByRole('button', { name: 'Save Draft', exact: true }).click();
            await dialog.getByRole('alert').waitFor();
            assert.equal(await input.inputValue(), 'My working correction');
            assert.deepEqual(
                mutations().map((call) => call.body),
                [{ title: 'My working correction', expected_revision: 12 }],
            );
            state.failSave = false;
            await dialog.getByRole('button', { name: 'Save Draft', exact: true }).click();
            await dialog.waitFor({ state: 'hidden' });
            assert.equal(mutations().length, 2);
            assert.equal(
                await page
                    .getByRole('button', { name: 'Edit title', exact: true })
                    .evaluate((el) => el === document.activeElement),
                true,
            );
            await page.getByRole('button', { name: 'Edit description', exact: true }).click();
            const description = page.getByRole('dialog', { name: 'Edit description', exact: true });
            await description.locator('[contenteditable="true"]').waitFor();
            assert.match(
                await description.locator('[contenteditable="true"]').innerHTML(),
                /<strong>description<\/strong>/,
            );
            await description.press('Escape');
            await description.waitFor({ state: 'hidden' });
            assert.equal(mutations().length, 2);
            clean(errors);
        } finally {
            await context.close();
        }
    });
    test(`course ${width}: lazy composer preserves Undo after close and a route remount`, async () => {
        const { page, context, errors } = await open('course', width);
        try {
            const discussion = page.getByRole('link', { name: 'News & Discussion', exact: true });
            if (!(await discussion.isVisible()))
                await page.getByRole('button', { name: /^More sections/ }).click();
            await discussion.click();
            await page.evaluate(() => {
                history.replaceState(history.state, '', location.pathname + '?lang=pl');
                dispatchEvent(new PopStateEvent('popstate'));
            });
            await page.getByRole('button', { name: 'New Post', exact: true }).click();
            const editor = page.locator('.iarf-modal-scope [contenteditable="true"]');
            await editor.waitFor();
            await page
                .locator('.iarf-modal-scope')
                .getByLabel(/^Topic Title/)
                .fill('Recoverable discussion');
            await editor.fill('A recoverable discussion draft');
            await page
                .locator('.iarf-modal-scope')
                .getByRole('button', { name: 'Post', exact: true })
                .click();
            const undo = page.getByRole('button', { name: 'Undo', exact: true });
            await undo.waitFor();
            const postOrigin = new URL(page.url()).pathname + new URL(page.url()).search;
            // Exercise the application's History listener, without reloading its
            // global Undo provider. Return restoration must mount a fresh route.
            await page.evaluate(() => {
                history.pushState(null, '', '/network/courses?fixture_role=member');
                dispatchEvent(new PopStateEvent('popstate'));
            });
            await page.getByRole('heading', { name: 'E-Learning Platform', exact: true }).waitFor();
            await undo.click();
            await editor.waitFor();
            assert.equal(await editor.innerText(), 'A recoverable discussion draft');
            assert.equal(new URL(page.url()).pathname + new URL(page.url()).search, postOrigin);
            assert.deepEqual(
                mutations().map((call) => `${call.method} ${call.path}`),
                ['POST /wp-json/iarf/v1/activity', 'DELETE /wp-json/buddypress/v1/activity/99'],
            );
            // The loaded composer stays alive while closed and can restore again.
            await page
                .locator('.iarf-modal-scope')
                .getByRole('button', { name: 'Post', exact: true })
                .click();
            await undo.waitFor();
            await undo.click();
            await editor.waitFor();
            assert.equal(await editor.innerText(), 'A recoverable discussion draft');
            clean(errors);
        } finally {
            await context.close();
        }
    });
}
test('first quick-edit chunk failure recovers before any draft controls appear', async () => {
    const { page, context, errors } = await open('course', 390, 'editor');
    try {
        const file = manifest['src/features/lms/components/CourseTextQuickEditDialog.tsx'].file;
        let releaseFailure,
            reportRequested,
            blocked = false;
        const requested = new Promise((resolve) => {
            reportRequested = resolve;
        });
        await page.route(`**/${file}`, async (route) => {
            if (!blocked) {
                blocked = true;
                await new Promise((resolve) => {
                    releaseFailure = resolve;
                    reportRequested();
                });
                return route.abort('failed');
            }
            return route.continue();
        });
        await page.getByRole('button', { name: 'Edit title', exact: true }).click();
        await requested;
        const pending = page.getByRole('dialog', { name: 'Edit title', exact: true });
        await pending.getByRole('status').waitFor();
        assert.equal(await pending.getByLabel('Title', { exact: true }).count(), 0);
        assert.equal(
            await pending.getByRole('button', { name: 'Save Draft', exact: true }).count(),
            0,
        );
        releaseFailure();
        await page.waitForURL((url) => url.searchParams.has('_iarf_chunk_recovery'));
        await page.getByRole('button', { name: 'Item actions', exact: true }).click();
        await page.getByRole('button', { name: 'Edit title', exact: true }).waitFor();
        assert.equal(state.documents.length, 2);
        assert.deepEqual(mutations(), []);
        await page.getByRole('button', { name: 'Edit title', exact: true }).click();
        await page
            .getByRole('dialog', { name: 'Edit title', exact: true })
            .getByLabel('Title', { exact: true })
            .waitFor();
        clean(errors);
    } finally {
        await context.close();
    }
});
test('cancelling a pending quick-edit load returns focus and does not fetch a draft', async () => {
    const { page, context, errors } = await open('course', 390, 'editor');
    try {
        await page.waitForLoadState('networkidle');
        const courseReads = () =>
            state.calls.filter((call) => call.method === 'GET' && call.path.endsWith('/courses/1'));
        // The course's ordinary language reconciliation may already have made
        // an en read. Only a new read caused by the cancelled editor is a defect.
        const readsBeforeIntent = courseReads().length;
        const file = manifest['src/features/lms/components/CourseTextQuickEditDialog.tsx'].file;
        let release, reportRequested;
        const requested = new Promise((resolve) => {
            reportRequested = resolve;
        });
        await page.route(`**/${file}`, async (route) => {
            await new Promise((resolve) => {
                release = resolve;
                reportRequested();
            });
            await route.continue();
        });
        const trigger = page.getByRole('button', { name: 'Edit title', exact: true });
        await trigger.click();
        await requested;
        const pending = page.getByRole('dialog', { name: 'Edit title', exact: true });
        await pending.getByRole('status').waitFor();
        assert.equal(
            await pending
                .getByRole('button', { name: 'Cancel', exact: true })
                .evaluate((el) => el === document.activeElement),
            true,
        );
        await pending.press('Escape');
        await pending.waitFor({ state: 'hidden' });
        assert.equal(await trigger.evaluate((el) => el === document.activeElement), true);
        release();
        await page.waitForLoadState('networkidle');
        assert.equal(courseReads().length, readsBeforeIntent);
        assert.equal(await page.getByRole('dialog').count(), 0);
        assert.equal(await page.evaluate(() => document.documentElement.style.overflow), '');
        assert.deepEqual(mutations(), []);
        clean(errors);
    } finally {
        await context.close();
    }
});
for (const width of [1440, 390]) {
    test(`quick publication ${width}: retry keeps the saved revision and unchanged text avoids a draft write`, async () => {
        const { page, context, errors } = await open(
            'course',
            width,
            'editor',
            'block',
            false,
            'home',
            true,
        );
        try {
            await page.getByRole('button', { name: 'Edit title', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Edit title', exact: true });
            const input = dialog.getByLabel('Title', { exact: true });
            await input.waitFor();
            await dialog
                .getByRole('link', { name: 'Review in the full editor', exact: true })
                .waitFor();
            await input.fill('Saved before publication');
            state.failPublish = true;
            await dialog.getByRole('button', { name: 'Publish', exact: true }).click();
            await dialog.getByRole('alert').waitFor();
            assert.match(await dialog.getByRole('alert').innerText(), /saved to draft/);
            assert.equal(await input.inputValue(), 'Saved before publication');
            state.failPublish = false;
            await dialog.getByRole('button', { name: 'Publish', exact: true }).click();
            await dialog.waitFor({ state: 'hidden' });
            assert.deepEqual(
                mutations().map(({ method, path, body }) => ({ method, path, body })),
                [
                    {
                        method: 'PUT',
                        path: '/wp-json/iarf-lms/v1/courses/1',
                        body: { title: 'Saved before publication', expected_revision: 12 },
                    },
                    {
                        method: 'POST',
                        path: '/wp-json/iarf-lms/v1/courses/1/publication-requests',
                        body: { expected_revision: 13 },
                    },
                    {
                        method: 'POST',
                        path: '/wp-json/iarf-lms/v1/courses/1/publication-requests',
                        body: { expected_revision: 13 },
                    },
                ],
            );
            await page.getByRole('button', { name: 'Edit title', exact: true }).click();
            await input.waitFor();
            await dialog.getByRole('button', { name: 'Publish', exact: true }).click();
            await dialog.waitFor({ state: 'hidden' });
            assert.equal(mutations().length, 4);
            assert.deepEqual(mutations()[3].body, { expected_revision: 13 });
            assert.equal(mutations()[3].method, 'POST');
            clean(errors);
        } finally {
            await context.close();
        }
    });
}

test('worker-controlled phone course defers the editor and opens the working draft', async () => {
    const { page, context, errors } = await open('course', 390, 'editor', 'allow');
    try {
        await page.evaluate(async (prefix) => {
            await navigator.serviceWorker.register(`${prefix}sw.js`, { scope: '/' });
            await navigator.serviceWorker.ready;
        }, prefix);
        await page.waitForFunction(() => Boolean(navigator.serviceWorker.controller));
        await page.reload();
        await page.getByRole('button', { name: 'Item actions', exact: true }).click();
        await page.getByRole('button', { name: 'Edit description', exact: true }).waitFor();
        const cached = await page.evaluate(async () =>
            (
                await Promise.all(
                    (await caches.keys()).map(async (name) =>
                        (await (await caches.open(name)).keys()).map((req) => req.url),
                    ),
                )
            ).flat(),
        );
        assert.equal(
            cached.some((url) => url.endsWith(editorFile)),
            false,
        );
        assert.equal(state.assets.includes(editorFile), false);
        await page.getByRole('button', { name: 'Edit description', exact: true }).click();
        await page
            .getByRole('dialog', { name: 'Edit description', exact: true })
            .locator('[contenteditable="true"]')
            .waitFor();
        assert.equal(state.assets.includes(editorFile), true);
        assert.deepEqual(mutations(), []);
        clean(errors);
    } finally {
        await context.close();
    }
});

function assertTabBoundary(tab) {
    for (const [other, key] of Object.entries(tabKeys)) {
        assert.equal(
            state.assets.includes(manifest[key].file),
            other === tab,
            `${other} owner request boundary`,
        );
    }
    assert.equal(state.assets.includes(editorFile), false);
}
function recordTab(tab, width) {
    traces.push({
        surface: 'group-tab',
        tab,
        width,
        requests: [...new Set(state.assets)],
        calls: [...state.calls],
    });
}
for (const width of [1440, 390]) {
    test(`group members ${width}: selected owner retains member role and inherited-membership boundaries`, async () => {
        const { page, context, errors } = await open(
            'group',
            width,
            'editor',
            'block',
            false,
            'members',
        );
        try {
            await page.waitForLoadState('networkidle');
            assertTabBoundary('members');
            const read = state.calls.find((call) => call.path.endsWith('/groups/2/members'));
            const query = new URLSearchParams(read.search);
            assert.equal(query.get('per_page'), '20');
            assert.deepEqual(query.getAll('roles[]'), ['admin', 'mod', 'member']);
            const card = (name) =>
                page.getByRole('heading', { name, exact: true }).locator('xpath=../..');
            // Each card's actions open from its own button; the removal is one of those actions.
            const actions = (name) =>
                card(name).getByRole('button', { name: `Actions for ${name}`, exact: true });
            const removal = page.getByRole('menuitem', { name: 'Remove', exact: true });
            assert.equal(await actions('Direct fixture member').count(), 1);
            await actions('Direct fixture member').click();
            assert.equal(await removal.count(), 1);
            await page.keyboard.press('Escape');
            await actions('Inherited fixture member').click();
            assert.equal(await removal.count(), 0);
            await page.keyboard.press('Escape');
            for (const name of ['Own fixture member', 'Creator fixture member'])
                assert.equal(await actions(name).count(), 0);
            await page.getByText('Inherited from Parent fixture', { exact: true }).waitFor();
            assert.deepEqual(mutations(), []);
            clean(errors);
            recordTab('members', width);
        } finally {
            await context.close();
        }
    });
    test(`group notifications ${width}: selected owner saves one channel without changing other overrides`, async () => {
        const { page, context, errors } = await open(
            'group',
            width,
            'member',
            'block',
            false,
            'email',
        );
        try {
            await page.waitForLoadState('networkidle');
            assertTabBoundary('email');
            const selects = page.getByRole('combobox');
            assert.equal(await selects.count(), 3);
            await selects.nth(1).selectOption('off');
            await page.waitForFunction(
                () => document.querySelectorAll('select')[1]?.value === 'off',
            );
            await page.waitForLoadState('networkidle');
            assert.deepEqual(
                mutations().map((call) => ({
                    method: call.method,
                    path: call.path,
                    body: call.body,
                })),
                [
                    {
                        method: 'POST',
                        path: '/wp-json/iarf/v1/members/me/notifications',
                        body: { groups: { 2: { push_enabled: false } } },
                    },
                ],
            );
            assert.equal(await selects.nth(0).inputValue(), 'inherit');
            assert.equal(await selects.nth(2).inputValue(), 'inherit');
            clean(errors);
            recordTab('email', width);
        } finally {
            await context.close();
        }
    });
    test(`group library ${width}: selected owner retains private token and debounced search without member writes`, async () => {
        const { page, context, errors } = await open(
            'group',
            width,
            'member',
            'block',
            false,
            'library',
        );
        try {
            await page.getByRole('heading', { name: 'Fixture resource', exact: true }).waitFor();
            await page.waitForLoadState('networkidle');
            assertTabBoundary('library');
            assert.equal(
                await page.getByRole('link', { name: 'Add Resource', exact: true }).count(),
                0,
            );
            const items = () =>
                state.calls.filter((call) => call.path === '/wp-json/free-library/v1/items');
            assert.equal(items().length, 1);
            const response = page.waitForResponse(
                (res) =>
                    res.url().includes('/free-library/v1/items') &&
                    new URL(res.url()).searchParams.get('search') === 'needle',
            );
            await page.getByPlaceholder('Search library...').fill('needle');
            await response;
            await page.getByText('No results found for "needle".', { exact: true }).waitFor();
            assert.equal(items().length, 2);
            for (const call of items()) {
                const query = new URLSearchParams(call.search);
                assert.equal(query.get('collections'), '501');
                assert.equal(query.get('share_token'), 'fixture-private-token');
                assert.equal(query.get('per_page'), '12');
            }
            assert.deepEqual(mutations(), []);
            clean(errors);
            recordTab('library', width);
        } finally {
            await context.close();
        }
    });
    test(`group route intent ${width}: focusing Members preloads only its owner before navigation`, async () => {
        const { page, context, errors } = await open('group', width);
        try {
            await page.waitForLoadState('networkidle');
            assertTabBoundary('home');
            const nav = page.locator('nav[aria-label="Group sections"]:visible');
            let link = nav.getByRole('link', { name: 'Members', exact: true });
            if (!(await link.isVisible())) {
                await nav.getByRole('button', { name: 'More sections', exact: true }).click();
                link = nav.getByRole('link', { name: 'Members', exact: true });
            }
            const response = page.waitForResponse((res) =>
                res.url().endsWith(manifest[tabKeys.members].file),
            );
            await link.focus();
            await response;
            assert.equal(
                state.calls.some((call) => call.path.endsWith('/groups/2/members')),
                false,
            );
            assert.equal(state.assets.includes(manifest[tabKeys.email].file), false);
            assert.equal(state.assets.includes(manifest[tabKeys.library].file), false);
            assert.equal(state.assets.includes(editorFile), false);
            await link.press('Enter');
            await page
                .getByRole('heading', { name: 'Direct fixture member', exact: true })
                .waitFor();
            await page.waitForLoadState('networkidle');
            assert.equal(
                state.calls.filter((call) => call.path.endsWith('/groups/2/members')).length,
                1,
            );
            assert.deepEqual(mutations(), []);
            clean(errors);
            recordTab('members-intent', width);
        } finally {
            await context.close();
        }
    });
}

test('worker-controlled phone group loads only the selected Library owner on navigation', async () => {
    const { page, context, errors } = await open('group', 390, 'member', 'allow');
    try {
        await page.evaluate(async (prefix) => {
            await navigator.serviceWorker.register(`${prefix}sw.js`, { scope: '/' });
            await navigator.serviceWorker.ready;
        }, prefix);
        await page.waitForFunction(() => Boolean(navigator.serviceWorker.controller));
        await page.reload();
        await page.getByText('Post an update...', { exact: true }).waitFor();
        await page.waitForLoadState('networkidle');
        assertTabBoundary('home');
        const nav = page.locator('nav[aria-label="Group sections"]:visible');
        let link = nav.getByRole('link', { name: 'Library', exact: true });
        if (!(await link.isVisible())) {
            await nav.getByRole('button', { name: 'More sections', exact: true }).click();
            link = nav.getByRole('link', { name: 'Library', exact: true });
        }
        await link.click();
        await page.getByRole('heading', { name: 'Fixture resource', exact: true }).waitFor();
        await page.waitForLoadState('networkidle');
        assert.equal(state.assets.includes(manifest[tabKeys.library].file), true);
        for (const tab of ['members', 'email'])
            assert.equal(state.assets.includes(manifest[tabKeys[tab]].file), false);
        assert.equal(state.assets.includes(editorFile), false);
        assert.deepEqual(mutations(), []);
        clean(errors);
        recordTab('library-worker', 390);
    } catch (error) {
        if (process.env.IARF_LOADING_DEBUG_DIR) {
            await page.screenshot({
                path: path.join(process.env.IARF_LOADING_DEBUG_DIR, 'group-worker.png'),
                fullPage: true,
            });
            await writeFile(
                path.join(process.env.IARF_LOADING_DEBUG_DIR, 'group-worker.json'),
                JSON.stringify(
                    {
                        body: await page.locator('body').innerText(),
                        nav: await page
                            .locator('nav[aria-label="Group sections"]')
                            .evaluateAll((nodes) => nodes.map((node) => node.outerHTML)),
                        calls: state.calls,
                        errors,
                    },
                    null,
                    2,
                ),
            );
        }
        throw error;
    } finally {
        await context.close();
    }
});

for (const width of [1440, 390]) {
    test(`release translation settings ${width}: deferred cards retain the workspace draft`, async () => {
        const { page, context, errors } = await open('translation', width, 'editor');
        try {
            const key =
                'src/features/lms/pages/CourseWizard/components/TranslationTargetSettings.tsx';
            const file = manifest[key].file;
            const invitationFile =
                manifest[
                    'src/features/lms/pages/CourseWizard/components/TranslationInvitationPanel.tsx'
                ].file;
            assert.equal(state.assets.includes(file), false);
            assert.equal(state.assets.includes(invitationFile), false);
            assert.equal(
                state.calls.some((call) => call.path.endsWith('/translation-invitations')),
                false,
            );
            const before = [...state.assets];
            await page.getByRole('button', { name: 'Languages', exact: true }).click();
            await page.getByLabel('Invitation target language').selectOption('pl');
            await page.getByLabel('Invitation expiry').selectOption('72');
            assert.equal(state.assets.filter((asset) => asset === invitationFile).length, 1);
            const card = page
                .getByRole('article')
                .filter({ has: page.getByRole('button', { name: 'pl', exact: true }) });
            await card
                .getByRole('combobox', { name: 'Delivery', exact: true })
                .selectOption('dubbed');
            assert.equal(state.assets.filter((asset) => asset === file).length, 1);
            await card.getByRole('combobox', { name: 'Translator', exact: true }).selectOption('8');
            const dialog = page.getByRole('dialog', { name: 'Course languages', exact: true });
            assert.equal(
                await dialog.evaluate((node) => node.scrollWidth <= node.clientWidth),
                true,
            );
            if (process.env.IARF_LOADING_DEBUG_DIR) {
                await card.scrollIntoViewIfNeeded();
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_LOADING_DEBUG_DIR,
                        `translation-settings-${width}.png`,
                    ),
                });
            }
            await page
                .getByRole('button', { name: 'Close language settings', exact: true })
                .click();
            await page.getByRole('button', { name: 'Languages', exact: true }).click();
            assert.equal(await page.getByLabel('Invitation target language').inputValue(), 'pl');
            assert.equal(await page.getByLabel('Invitation expiry').inputValue(), '72');
            assert.equal(state.assets.filter((asset) => asset === invitationFile).length, 1);
            assert.equal(
                await card.getByRole('combobox', { name: 'Delivery', exact: true }).inputValue(),
                'dubbed',
            );
            assert.equal(
                await card.getByRole('combobox', { name: 'Translator', exact: true }).inputValue(),
                '8',
            );
            assert.equal(state.assets.filter((asset) => asset === file).length, 1);
            assert.deepEqual(mutations(), []);
            clean(errors);
            traces.push({
                surface: 'translation-settings',
                width,
                before,
                after: [...state.assets],
                calls: [...state.calls],
                errors: [...errors],
            });
        } finally {
            await context.close();
        }
    });
}

for (const width of [1440, 390]) {
    test(`release media intent ${width}: cancellation defers the matrix and reopening retains language drafts`, async () => {
        const { page, context, errors } = await open('translation', width, 'editor');
        let release;
        const held = new Promise((resolve) => {
            release = resolve;
        });
        try {
            await page.waitForLoadState('networkidle');
            const managerKey =
                'src/features/lms/pages/CourseWizard/components/TranslationMediaManager.tsx';
            // The preceding build has the eager matrix but no dialog owner.
            const matrixFile = Object.values(manifest).find((entry) =>
                /\/MediaTrackMatrix-/.test(entry.file),
            )?.file;
            const file = manifest[managerKey]?.file || matrixFile;
            assert.ok(file, 'The measured build includes the media implementation.');
            assert.equal(state.assets.includes(file), false);
            if (matrixFile) assert.equal(state.assets.includes(matrixFile), false);
            assert.equal(
                collectStaticAssets(
                    manifest,
                    'src/features/lms/pages/CourseManagementWorkspace/index.tsx',
                ).javascript.includes(file),
                false,
            );
            const before = [...state.assets];
            await page.getByRole('button', { name: 'Languages', exact: true }).click();
            const card = page
                .getByRole('article')
                .filter({ has: page.getByRole('button', { name: 'pl', exact: true }) });
            await card
                .getByRole('combobox', { name: 'Delivery', exact: true })
                .selectOption('dubbed');
            await page
                .getByRole('button', { name: 'Close language settings', exact: true })
                .click();
            if (width === 390)
                await page.getByRole('button', { name: 'Show details panel', exact: true }).click();
            // The outline marks a saved note with an icon of the same name.
            const notes = page.getByRole('textbox', { name: 'Review notes', exact: true });
            await notes.fill('Retained media intent note');
            await page.route(`**/${file}`, async (route) => {
                await held;
                await route.continue();
            });
            const trigger = page.getByRole('button', { name: 'Media', exact: true });
            await trigger.click();
            await page.getByRole('dialog', { name: 'Opening media', exact: true }).waitFor();
            assert.equal(
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .evaluate((node) => node === document.activeElement),
                true,
            );
            await page.keyboard.press('Escape');
            await page.getByRole('dialog').waitFor({ state: 'hidden' });
            assert.equal(await trigger.evaluate((node) => node === document.activeElement), true);
            const loaded = page.waitForResponse((response) => response.url().endsWith(file));
            release();
            await loaded;
            await page.waitForLoadState('networkidle');
            assert.equal(
                state.calls.some((call) => call.path.endsWith('/media-tracks')),
                false,
            );
            await trigger.click();
            const dialog = page.getByRole('dialog', {
                name: 'Media & translated materials',
                exact: true,
            });
            await dialog.waitFor();
            assert.equal(
                await dialog.evaluate((node) => node.scrollWidth <= node.clientWidth),
                true,
            );
            assert.equal(
                await dialog.evaluate((node) => node === document.activeElement),
                true,
                'a screen reader starts with the title',
            );
            if (process.env.IARF_LOADING_DEBUG_DIR)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_LOADING_DEBUG_DIR,
                        `media-manager-${width}.png`,
                    ),
                    fullPage: true,
                });
            await page.keyboard.press('Shift+Tab');
            assert.equal(
                await dialog.evaluate((node) => node.contains(document.activeElement)),
                true,
            );
            await page.keyboard.press('Escape');
            await dialog.waitFor({ state: 'hidden' });
            assert.equal(await trigger.evaluate((node) => node === document.activeElement), true);
            assert.equal(await notes.inputValue(), 'Retained media intent note');
            await page.getByRole('button', { name: 'Languages', exact: true }).click();
            assert.equal(
                await card.getByRole('combobox', { name: 'Delivery', exact: true }).inputValue(),
                'dubbed',
            );
            assert.equal(state.assets.filter((asset) => asset === file).length, 1);
            assert.equal(
                state.calls.filter((call) => call.path.endsWith('/media-tracks')).length,
                1,
            );
            // The typed review note is autosaved with the draft (it may
            // already have fired during the dialog work above); opening the
            // media manager itself adds no further mutation.
            for (let attempt = 0; attempt < 50 && mutations().length === 0; attempt++)
                await new Promise((resolve) => setTimeout(resolve, 100));
            assert.deepEqual(
                mutations().map((call) => [call.method, call.path]),
                [['PUT', '/wp-json/iarf-lms/v1/courses/1/localizations/course/1/pl']],
            );
            assert.equal(mutations()[0].body.review_notes, 'Retained media intent note');
            clean(errors);
            traces.push({
                surface: 'translation-media-intent',
                width,
                before,
                after: [...state.assets],
                calls: [...state.calls],
                errors: [...errors],
            });
        } finally {
            release();
            await context.close();
        }
    });
}

for (const width of [1440, 390]) {
    test(`release media save ${width}: the loaded manager retains target and revision bindings`, async () => {
        const { page, context, errors } = await open('translation', width, 'editor');
        const writes = [];
        const retainedDocument = {
            id: 77,
            entity_type: 'course',
            entity_id: 1,
            role: 'translated_document',
            language: 'de',
            timeline_group: 'original',
            readiness_status: 'ready',
            sources: [{ provider: 'library', library_version_id: 789 }],
        };
        try {
            await page.route(
                (url) => url.pathname.endsWith('/wp-json/iarf-lms/v1/courses/1/media-tracks'),
                async (route) => {
                    if (route.request().method() === 'GET')
                        return route.fulfill({
                            json: {
                                content_revision: writes.length ? 13 : 12,
                                media_tracks: [retainedDocument],
                            },
                        });
                    assert.equal(route.request().method(), 'POST');
                    writes.push(route.request().postDataJSON());
                    return route.fulfill({
                        json: { content_revision: 13, media_track: { id: 91 } },
                    });
                },
            );
            if (width === 390)
                await page.getByRole('button', { name: 'Show details panel', exact: true }).click();
            await page.getByRole('button', { name: 'Media', exact: true }).click();
            const dialog = page.getByRole('dialog', {
                name: 'Media & translated materials',
                exact: true,
            });
            const retainedCard = dialog.locator('article').filter({ hasText: 'Document' });
            await retainedCard
                .getByRole('button', { name: 'Remove translated material', exact: true })
                .waitFor();
            assert.equal(
                await retainedCard.getByRole('button', { name: 'Replace recording' }).count(),
                0,
            );
            await dialog
                .getByRole('button', { name: 'Add recording, subtitles or material', exact: true })
                .click();
            assert.deepEqual(
                await dialog
                    .getByLabel('What are you adding?')
                    .locator('option')
                    .evaluateAll((options) => options.map((option) => option.value)),
                ['main', 'dub', 'subtitle', 'transcript'],
            );
            assert.equal(
                await retainedCard
                    .getByText(
                        'Add new document translations as separate Library items, then select them as document alternatives. This existing document is retained for review.',
                        { exact: true },
                    )
                    .count(),
                1,
            );
            assert.equal(
                await dialog.evaluate((node) => node.scrollWidth <= node.clientWidth),
                true,
            );
            if (process.env.IARF_LOADING_DEBUG_DIR)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_LOADING_DEBUG_DIR,
                        `retained-document-authoring-${width}.png`,
                    ),
                    fullPage: true,
                });
            await dialog
                .getByRole('button', { name: 'Existing Library version', exact: true })
                .click();
            await dialog.getByLabel('Library version ID').fill('456');
            await dialog.getByRole('button', { name: 'Add dub', exact: true }).click();
            await dialog
                .getByRole('button', { name: 'Add recording, subtitles or material', exact: true })
                .waitFor();
            assert.equal(writes.length, 1);
            assert.equal(writes[0].entity_type, 'course');
            assert.equal(writes[0].entity_id, 1);
            assert.equal(writes[0].language, 'pl');
            assert.equal(writes[0].role, 'dub');
            assert.equal(writes[0].dub_mode, 'alternate_audio');
            assert.equal(writes[0].expected_revision, 12);
            assert.deepEqual(writes[0].sources, [
                { library_version_id: 456, readiness_status: 'ready', is_default: true },
            ]);
            assert.equal(await retainedCard.isVisible(), true);
            await page.getByRole('button', { name: 'Close media manager', exact: true }).click();
            await page.getByText('Working revision 13', { exact: true }).waitFor();
            clean(errors);
            traces.push({
                surface: 'translation-media-save',
                width,
                writes,
                assets: [...state.assets],
                calls: [...state.calls],
                errors: [...errors],
            });
        } finally {
            await context.close();
        }
    });
}

for (const width of [1440, 390]) {
    test(`release media confirmation ${width}: cancelling preserves the manager and confirming detaches once`, async () => {
        const { page, context, errors } = await open('translation', width, 'editor');
        let tracks = [
            {
                id: 77,
                entity_type: 'course',
                entity_id: 1,
                role: 'dub',
                language: 'pl',
                dub_mode: 'alternate_audio',
                timeline_group: 'original',
                readiness_status: 'ready',
                sources: [{ provider: 'library', library_version_id: 456 }],
            },
        ];
        const writes = [];
        try {
            await page.route('**/wp-json/iarf-lms/v1/courses/1/media-tracks**', async (route) => {
                if (route.request().method() === 'GET')
                    return route.fulfill({
                        json: { content_revision: writes.length ? 13 : 12, media_tracks: tracks },
                    });
                writes.push({
                    method: route.request().method(),
                    path: new URL(route.request().url()).pathname,
                    body: route.request().postDataJSON(),
                });
                tracks = [];
                return route.fulfill({ json: { deleted: true, content_revision: 13 } });
            });
            if (width === 390)
                await page.getByRole('button', { name: 'Show details panel', exact: true }).click();
            await page.getByRole('button', { name: 'Media', exact: true }).click();
            const manager = page.getByRole('dialog', {
                name: 'Media & translated materials',
                exact: true,
            });
            await manager
                .getByRole('button', { name: 'Remove dubbed recording', exact: true })
                .click();
            const confirmation = page.getByRole('alertdialog', {
                name: 'Remove dubbed recording?',
                exact: true,
            });
            await confirmation.getByRole('button', { name: 'Cancel', exact: true }).click();
            await confirmation.waitFor({ state: 'hidden' });
            assert.equal(await manager.isVisible(), true);
            assert.equal(writes.length, 0);
            await manager
                .getByRole('button', { name: 'Remove dubbed recording', exact: true })
                .click();
            await confirmation.getByRole('button', { name: 'Detach media', exact: true }).click();
            await manager
                .getByRole('button', { name: 'Remove dubbed recording', exact: true })
                .waitFor({ state: 'hidden' });
            assert.deepEqual(writes, [
                {
                    method: 'DELETE',
                    path: '/wp-json/iarf-lms/v1/courses/1/media-tracks/77',
                    body: { expected_revision: 12 },
                },
            ]);
            await page.getByRole('button', { name: 'Close media manager', exact: true }).click();
            await page.getByText('Working revision 13', { exact: true }).waitFor();
            clean(errors);
            traces.push({
                surface: 'translation-media-confirmation',
                width,
                writes,
                assets: [...state.assets],
                calls: [...state.calls],
                errors: [...errors],
            });
        } finally {
            await context.close();
        }
    });
}

for (const width of [1440, 390]) {
    test(`release subtitle intent ${width}: pending cancellation preserves language drafts and fetches only on reopen`, async () => {
        const { page, context, errors } = await open('translation', width, 'editor');
        let release;
        const held = new Promise((resolve) => {
            release = resolve;
        });
        try {
            await page.waitForLoadState('networkidle');
            const file =
                manifest['src/features/lms/pages/CourseWizard/components/SubtitleWorkspace.tsx']
                    .file;
            assert.equal(state.assets.includes(file), false);
            assert.equal(
                collectStaticAssets(
                    manifest,
                    'src/features/lms/pages/CourseManagementWorkspace/index.tsx',
                ).javascript.includes(file),
                false,
            );
            await page.getByRole('button', { name: 'Languages', exact: true }).click();
            const card = page
                .getByRole('article')
                .filter({ has: page.getByRole('button', { name: 'pl', exact: true }) });
            await card
                .getByRole('combobox', { name: 'Delivery', exact: true })
                .selectOption('dubbed');
            await page
                .getByRole('button', { name: 'Close language settings', exact: true })
                .click();
            await page.route(`**/${file}`, async (route) => {
                await held;
                await route.continue();
            });
            const trigger = page.getByRole('button', { name: 'Subtitles', exact: true });
            await trigger.click();
            await page.getByRole('dialog', { name: 'Opening subtitles', exact: true }).waitFor();
            assert.equal(
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .evaluate((node) => node === document.activeElement),
                true,
            );
            await page.keyboard.press('Escape');
            await page
                .getByRole('dialog', { name: 'Opening subtitles', exact: true })
                .waitFor({ state: 'hidden' });
            assert.equal(await trigger.evaluate((node) => node === document.activeElement), true);
            const loaded = page.waitForResponse((response) => response.url().endsWith(file));
            release();
            await loaded;
            await page.waitForLoadState('networkidle');
            assert.equal(
                state.calls.some((call) => call.path.includes('/subtitle-workspace/')),
                false,
            );
            await trigger.click();
            await page.getByRole('textbox', { name: 'Subtitle cue 1', exact: true }).waitFor();
            assert.equal(
                await page
                    .getByRole('textbox', { name: 'Subtitle cue 1', exact: true })
                    .inputValue(),
                'Retained subtitle fixture',
            );
            assert.equal(state.assets.filter((asset) => asset === file).length, 1);
            assert.equal(
                state.calls.filter((call) => call.path.includes('/subtitle-workspace/')).length,
                1,
            );
            await page
                .getByRole('button', { name: 'Close subtitle workspace', exact: true })
                .click();
            await page.getByRole('button', { name: 'Languages', exact: true }).click();
            assert.equal(
                await card.getByRole('combobox', { name: 'Delivery', exact: true }).inputValue(),
                'dubbed',
            );
            assert.deepEqual(mutations(), []);
            clean(errors);
            traces.push({
                surface: 'subtitle-intent',
                width,
                assets: [...state.assets],
                calls: [...state.calls],
                errors: [...errors],
            });
        } finally {
            release();
            await context.close();
        }
    });
}
