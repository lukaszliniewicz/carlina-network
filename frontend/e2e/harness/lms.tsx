import React, { useEffect, useState } from 'react';
import { MemoryRouter, Routes, Route } from 'react-router';
import CourseManagementWorkspace from '../../src/features/lms/pages/CourseManagementWorkspace';
import CourseCreationWorkspace from '../../src/features/lms/pages/CourseManagementWorkspace/CourseCreationWorkspace';
import FeedbackHost from '../../src/shared/feedback/FeedbackHost';
import ScopedPortal from '../../src/shared/components/ScopedPortal';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, QueryObserver, useQuery } from '@tanstack/react-query';
import { getCourse } from '../../src/api';
import CourseCover from '../../src/features/lms/components/CourseCover';
import CourseRecordingDialog from '../../src/features/lms/components/CourseRecordingDialog';
import CourseGrid from '../../src/features/lms/pages/CourseCatalog/CourseGrid';
import '../../src/index.css';
import TranslationWorkspace from '../../src/features/lms/pages/CourseWizard/components/TranslationWorkspace';
import LocalizedMediaPlayer from '../../src/features/lms/components/LocalizedMediaPlayer';
import CourseLanguageControl from '../../src/features/lms/pages/CourseView/CourseLanguageDialog';
import { useLearningMediaTelemetry } from '../../src/features/lms/learning/useLearningMediaTelemetry';
import { installUnsavedWorkGuard } from '../../src/shared/unsaved/unsavedWork';

installUnsavedWorkGuard();

const HASH_A = 'a'.repeat(64);

declare global {
    interface Window {
        __lmsYoutubePlayerConfigs: Array<{ videoId: string; playerVars: Record<string, unknown> }>;
        __lmsYoutubePlayerEvents: string[];
        YT: any;
    }
}

window.__lmsYoutubePlayerConfigs = [];
window.__lmsYoutubePlayerEvents = [];

class FakeYouTubePlayer {
    private iframe: HTMLIFrameElement;
    private currentTime = 42;

    constructor(container: HTMLElement, config: any) {
        // v3 passes an existing iframe; v2 passed a host and playerVars.
        if (container instanceof HTMLIFrameElement) {
            const url = new URL(container.src);
            config.videoId = url.pathname.split('/').pop();
            config.playerVars = Object.fromEntries(url.searchParams);
            for (const key of ['cc_load_policy', 'start']) {
                if (config.playerVars[key] !== undefined)
                    config.playerVars[key] = Number(config.playerVars[key]);
            }
        }
        window.__lmsYoutubePlayerConfigs.push({
            videoId: config.videoId,
            playerVars: { ...config.playerVars },
        });
        this.iframe =
            container instanceof HTMLIFrameElement ? container : document.createElement('iframe');
        this.iframe.title = `Fake YouTube ${config.videoId}`;
        this.iframe.dataset.videoId = config.videoId;
        if (container !== this.iframe) container.appendChild(this.iframe);
        window.setTimeout(() => config.events?.onReady?.({ target: this }), 0);
    }

    addEventListener() {}
    removeEventListener() {}
    getOption() {
        return [];
    }
    getVolume() {
        return 100;
    }
    getPlaybackRate() {
        return 1;
    }
    isMuted() {
        return false;
    }
    getCurrentTime() {
        return this.currentTime;
    }
    getPlayerState() {
        return 1;
    }
    getDuration() {
        return 100;
    }
    getVideoLoadedFraction() {
        return 1;
    }
    getIframe() {
        return this.iframe;
    }
    seekTo(value: number) {
        this.currentTime = value;
        window.__lmsYoutubePlayerEvents.push(`seek:${value}`);
    }
    playVideo() {
        window.__lmsYoutubePlayerEvents.push('play');
    }
    pauseVideo() {
        window.__lmsYoutubePlayerEvents.push('pause');
    }
    stopVideo() {
        window.__lmsYoutubePlayerEvents.push('stop');
    }
    setVolume() {}
    setPlaybackRate() {}
    setLoop() {}
    mute() {}
    unMute() {}
}

window.YT = {
    loaded: 1,
    Player: FakeYouTubePlayer,
    PlayerState: { UNSTARTED: -1, ENDED: 0, PLAYING: 1, PAUSED: 2, BUFFERING: 3, CUED: 5 },
};

const course: any = {
    id: 42,
    title: 'Freedom of conscience',
    description: '<p>Original source description.</p>',
    source_language: 'en',
    content_revision: 7,
    published_revision: 3,
    publication_state: 'draft',
    available_languages: [
        { language: 'pl', delivery_level: 'subtitled', status: 'draft', completion_percent: 37 },
        { language: 'de', delivery_level: 'text', status: 'draft', completion_percent: 0 },
    ],
    capabilities: {
        can_manage_course: true,
        can_translate: true,
        can_submit_review: true,
        can_approve: true,
        can_publish: true,
    },
    course_materials: [
        {
            id: 501,
            title: 'Reading list',
            description: 'Source material',
            download_url: '/fixtures/reading-list.pdf',
        },
    ],
    syllabus: [
        {
            id: 101,
            title: '01 - First session',
            description: '<p>The first session remains first.</p>',
            sort_order: 0,
            attachments: [],
            occurrences: [
                {
                    id: 111,
                    title: 'Live occurrence',
                    description: '<p>Occurrence source.</p>',
                    sort_order: 0,
                    attachments: [],
                },
            ],
        },
        {
            id: 102,
            title: '02 - Second session',
            description: '<p>The second session remains second.</p>',
            sort_order: 1,
            attachments: [],
            occurrences: [],
        },
    ],
    media_tracks: [],
};

const playerEntity: any = {
    id: 42,
    source_language: 'en',
    media_tracks: [
        {
            id: 1,
            role: 'main',
            language: 'en',
            timeline_group: 'original',
            readiness_status: 'ready',
            is_default: true,
            sources: [
                {
                    id: 11,
                    provider: 'library',
                    source_url: '/fixtures/main-en.mp4',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 2,
            role: 'dub',
            dub_mode: 'separate_video',
            language: 'pl',
            label: 'voiceover-final-2026-08-31.mp4',
            timeline_group: 'original',
            readiness_status: 'ready',
            sources: [
                {
                    id: 12,
                    provider: 'library',
                    source_url: '/fixtures/dub-pl.mp4',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 3,
            role: 'dub',
            dub_mode: 'separate_video',
            language: 'de',
            label: 'internal-track-3',
            timeline_group: 'recut-de',
            readiness_status: 'ready',
            sources: [
                {
                    id: 13,
                    provider: 'library',
                    source_url: '/fixtures/dub-de.mp4',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 4,
            role: 'subtitle',
            language: 'en',
            timeline_group: 'original',
            readiness_status: 'ready',
            sources: [
                {
                    id: 41,
                    provider: 'library',
                    source_url: '/fixtures/original-en.vtt',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 5,
            role: 'subtitle',
            language: 'pl',
            timeline_group: 'original',
            readiness_status: 'ready',
            sources: [
                {
                    id: 42,
                    provider: 'library',
                    source_url: '/fixtures/original-pl.vtt',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 6,
            role: 'subtitle',
            language: 'de',
            timeline_group: 'recut-de',
            readiness_status: 'ready',
            sources: [
                {
                    id: 43,
                    provider: 'library',
                    source_url: '/fixtures/recut-de.vtt',
                    readiness_status: 'ready',
                },
            ],
        },
    ],
};

const youtubePlayerEntity: any = {
    id: 43,
    source_language: 'en',
    media_tracks: [
        {
            id: 21,
            role: 'main',
            language: 'en',
            timeline_group: 'original',
            readiness_status: 'ready',
            is_default: true,
            sources: [
                {
                    id: 211,
                    provider: 'youtube',
                    provider_ref: 'ENGLISH0001',
                    readiness_status: 'ready',
                    is_default: true,
                },
                {
                    id: 212,
                    provider: 'google_drive',
                    source_url: '/fixtures/youtube-backup.mp4',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 22,
            role: 'subtitle',
            language: 'en',
            timeline_group: 'original',
            readiness_status: 'ready',
            sources: [
                {
                    id: 44,
                    provider: 'library',
                    source_url: '/fixtures/original-en.vtt',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 23,
            role: 'subtitle',
            language: 'pl',
            timeline_group: 'original',
            readiness_status: 'ready',
            sources: [
                {
                    id: 45,
                    provider: 'library',
                    source_url: '/fixtures/original-pl.vtt',
                    readiness_status: 'ready',
                },
            ],
        },
        {
            id: 24,
            role: 'subtitle',
            language: 'de',
            timeline_group: 'original',
            readiness_status: 'ready',
            sources: [
                {
                    id: 46,
                    provider: 'library',
                    source_url: '/fixtures/original-de.vtt',
                    readiness_status: 'ready',
                },
            ],
        },
    ],
};

const queryClient = new QueryClient({
    defaultOptions: {
        queries: { retry: false, staleTime: 0 },
        mutations: { retry: false },
    },
});
queryClient.setQueryData(
    ['lms-content-languages'],
    [
        {
            language_code: 'en',
            english_name: 'English',
            native_name: 'English',
            youtube_code: 'en',
        },
        { language_code: 'pl', english_name: 'Polish', native_name: 'Polski', youtube_code: 'pl' },
        { language_code: 'de', english_name: 'German', native_name: 'Deutsch', youtube_code: 'de' },
        {
            language_code: 'fr',
            english_name: 'French',
            native_name: 'Français',
            youtube_code: 'fr',
        },
    ],
);
queryClient.setQueryData(['lms-course-languages', 42], {
    content_revision: 7,
    languages: course.available_languages,
});
// Test-only cache refresh: exercise the real workspace against replaced server data.
window.addEventListener('iarf-test-language-refresh', (event) => {
    queryClient.setQueryData(['lms-course-languages', 42], (event as CustomEvent).detail);
});
window.addEventListener('iarf-test-localization-refresh', (event) => {
    queryClient.setQueryData(['lms-course-localizations', 42, 'pl'], (event as CustomEvent).detail);
});
// The picker asks again for each name typed and each person chosen; every such question gets these people.
queryClient.setQueryDefaults(['lms-course-translation-assignees'], {
    initialData: {
        users: [
            { id: 8, display_name: 'Translator One' },
            { id: 9, display_name: 'Manager One' },
        ],
    },
});
queryClient.setQueryData(['lms-course-localizations', 42, 'pl'], {
    content_revision: 7,
    localizations: [
        {
            id: 701,
            entity_type: 'course',
            entity_id: 42,
            language: 'pl',
            title: 'Wolność sumienia',
            description: '<p>Polski opis przygotowany dla uczestników.</p>',
            status: 'draft',
            source_hash: HASH_A,
            revision: 1,
            is_stale: false,
        },
    ],
    source_entities: [
        { entity_type: 'course', entity_id: 42, source_hash: HASH_A },
        { entity_type: 'syllabus', entity_id: 101, source_hash: 'b'.repeat(64) },
        { entity_type: 'syllabus', entity_id: 111, source_hash: 'c'.repeat(64) },
        { entity_type: 'syllabus', entity_id: 102, source_hash: 'd'.repeat(64) },
        { entity_type: 'attachment', entity_id: 501, source_hash: 'e'.repeat(64) },
    ],
});
if (new URLSearchParams(window.location.search).get('workspace') !== 'recording')
    queryClient.setQueryData(['lms-course-media-tracks', 42], {
        content_revision: 7,
        media_tracks: [],
    });

// Count real invalidation-driven refetches without introducing API/provider traffic.
if (new URLSearchParams(window.location.search).has('queryScopes')) {
    const counts: Record<string, number> = {};
    for (const [label, queryKey, data] of [
        ['own-detail', ['lms-course', 42], { id: 42 }],
        ['own-fallback', ['lms-course', '42', 'site-default', true, false], { id: 42 }],
        ['own-preview', ['lms-course', 'freedom', 'pl', false, true], { id: 42 }],
        ['other-detail', ['lms-course', 43, 'site-default', true, false], { id: 43 }],
        ['own-german', ['lms-course-localizations', 42, 'de'], { localizations: [] }],
        ['other-german', ['lms-course-localizations', 43, 'de'], { localizations: [] }],
    ] as const) {
        counts[label] = 0;
        queryClient.setQueryData(queryKey, data);
        const observer = new QueryObserver(queryClient, {
            queryKey,
            staleTime: Infinity,
            queryFn: async () => {
                counts[label]++;
                document.documentElement.setAttribute(
                    'data-test-query-refetches',
                    JSON.stringify(counts),
                );
                return data;
            },
        });
        observer.subscribe(() => undefined);
    }
    document.documentElement.setAttribute('data-test-query-refetches', JSON.stringify(counts));
}

function CoverHarness() {
    const { data } = useQuery({ queryKey: ['lms-course', '42'], queryFn: () => getCourse('42') });
    if (!data) return <p>Loading course…</p>;
    return (
        <div className="mx-auto max-w-5xl p-5">
            <h1>Course cover</h1>
            <CourseCover course={data} />
            <section aria-label="Catalogue preview" className="max-w-sm">
                <CourseGrid
                    items={[data]}
                    scope="all"
                    contentLanguage="en"
                    contentLanguages={[]}
                    isApprovedMember
                />
            </section>
        </div>
    );
}

function RecordingHarness() {
    const [open, setOpen] = useState(false);
    return (
        <div className="px-6 pt-32">
            <button onClick={() => setOpen(true)}>Manage recording</button>
            {open && (
                <CourseRecordingDialog
                    course={course}
                    session={course.syllabus[0]}
                    languages={[{ language_code: 'en', english_name: 'English' }]}
                    onClose={() => setOpen(false)}
                />
            )}
        </div>
    );
}

function TelemetryHarness() {
    const telemetry = useLearningMediaTelemetry({
        enabled: true,
        courseId: 42,
        mediaKey: 'fixture:42',
    });
    return (
        <div className="iarf-network" style={{ paddingTop: 120 }}>
            <button
                type="button"
                onClick={() => {
                    for (let index = 0; index < 20; index++) telemetry.ready(index, 100);
                }}
            >
                Record 20 media samples
            </button>
        </div>
    );
}

function Harness() {
    const [courseLanguage, setCourseLanguage] = useState('en');
    const [translationCourse, setTranslationCourse] = useState(() =>
        new URLSearchParams(window.location.search).has('emptyCourse')
            ? { ...course, id: 0, syllabus: [], course_materials: [] }
            : course,
    );
    useEffect(() => {
        const changeCourse = (event: Event) =>
            setTranslationCourse({
                ...course,
                id: Number((event as CustomEvent).detail),
                content_revision: 3,
            });
        window.addEventListener('iarf-test-course-change', changeCourse);
        return () => window.removeEventListener('iarf-test-course-change', changeCourse);
    }, []);

    const workspaceMode = new URLSearchParams(window.location.search).get('workspace');
    if (workspaceMode === 'telemetry') return <TelemetryHarness />;
    if (workspaceMode)
        return (
            <QueryClientProvider client={queryClient}>
                <div className="iarf-network" style={{ transform: 'translateZ(0)', height: 500 }}>
                    <MemoryRouter
                        initialEntries={[
                            ['cover', 'recording'].includes(workspaceMode)
                                ? '/network/courses/42'
                                : workspaceMode === 'create'
                                  ? '/network/courses/create'
                                  : '/network/courses/42/manage/content',
                        ]}
                    >
                        <Routes>
                            <Route
                                path="/network/courses/:id"
                                element={
                                    workspaceMode === 'recording' ? (
                                        <RecordingHarness />
                                    ) : (
                                        <CoverHarness />
                                    )
                                }
                            />
                            <Route
                                path="/network/courses/create"
                                element={<CourseCreationWorkspace />}
                            />
                            <Route
                                path="/network/courses/:id/manage/*"
                                element={<CourseManagementWorkspace />}
                            />
                        </Routes>
                    </MemoryRouter>
                </div>
                <ScopedPortal>
                    <FeedbackHost />
                </ScopedPortal>
            </QueryClientProvider>
        );

    return (
        <QueryClientProvider client={queryClient}>
            <div className="iarf-network min-h-screen bg-slate-100 p-4" data-source-hash={HASH_A}>
                <ScopedPortal>
                    <FeedbackHost />
                </ScopedPortal>
                <TranslationWorkspace
                    course={
                        new URLSearchParams(window.location.search).get('role') === 'translator'
                            ? {
                                  ...translationCourse,
                                  capabilities: {
                                      can_translate: true,
                                      assigned_translation_languages: ['pl'],
                                  },
                              }
                            : translationCourse
                    }
                    asyncPublicationEnabled
                />
                <section className="mt-10 rounded-xl bg-white p-5" data-testid="lms-local-player">
                    <h2 className="mb-4 text-xl font-bold">LMS local variant player</h2>
                    <LocalizedMediaPlayer
                        entity={playerEntity}
                        pageLanguage="pl"
                        languageRegistry={
                            [
                                {
                                    language_code: 'en',
                                    english_name: 'English',
                                    youtube_code: 'en',
                                },
                                { language_code: 'pl', english_name: 'Polish', youtube_code: 'pl' },
                                { language_code: 'de', english_name: 'German', youtube_code: 'de' },
                            ] as any
                        }
                    />
                </section>
                <section className="mt-10 rounded-xl bg-white p-5" data-testid="lms-empty-player">
                    <h2>Invalid legacy provider values</h2>
                    <LocalizedMediaPlayer
                        entity={{
                            id: 99,
                            youtube_id: 'undefined',
                            media_url: '0',
                            subtitle_url: 'null',
                        }}
                        pageLanguage="pl"
                    />
                </section>
                <section className="mt-10 rounded-xl bg-white p-5" data-testid="lms-youtube-player">
                    <h2 className="mb-4 text-xl font-bold">LMS YouTube variant player</h2>
                    <LocalizedMediaPlayer
                        entity={youtubePlayerEntity}
                        pageLanguage="pl"
                        languageRegistry={
                            [
                                {
                                    language_code: 'en',
                                    english_name: 'English',
                                    youtube_code: 'en',
                                },
                                { language_code: 'pl', english_name: 'Polish', youtube_code: 'pl' },
                                { language_code: 'de', english_name: 'German', youtube_code: 'de' },
                            ] as any
                        }
                    />
                </section>
                <section
                    className="mt-10 rounded-xl bg-white p-5"
                    data-testid="course-language-control"
                >
                    <CourseLanguageControl
                        currentLanguage={courseLanguage}
                        choices={[
                            {
                                code: 'en',
                                name: 'English',
                                summary: 'All 5 sessions · original course language',
                                source: true,
                                updatePending: false,
                            },
                            {
                                code: 'de',
                                name: 'German',
                                summary:
                                    '1 of 5 sessions currently available · dubbed audio and subtitles where available',
                                source: false,
                                updatePending: false,
                            },
                        ]}
                        onChoose={setCourseLanguage}
                    />
                </section>
            </div>
        </QueryClientProvider>
    );
}

createRoot(document.getElementById('root')!).render(<Harness />);
