import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { confirmDialog } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { __ } from '@/shared/i18n/wordpress';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useLocation, useNavigate, useParams } from 'react-router';
import { getCourse, getLearningProfile, getLearningSummary, type LearningSummary } from '@/api';
import ProductState from '@/shared/components/ProductState';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import CoursePublicationPanel from '../CourseWizard/components/CoursePublicationPanel';
import {
    canManagePublication,
    canPublishCourse,
} from '../CourseWizard/components/useCoursePublication';
import TranslationWorkspace from '../CourseWizard/components/TranslationWorkspace';
import AudienceModule from '../../audience/AudienceModule';
import AssessmentsModule from './modules/AssessmentsModule';
import AttendanceModule from './modules/AttendanceModule';
import CertificatesModule from './modules/CertificatesModule';
import CompletionModule from './modules/CompletionModule';
import GradingModule from './modules/GradingModule';
import LearningDesignModule from './modules/LearningDesignModule';
import OverviewModule from './modules/OverviewModule';
import ParticipantsModule from './modules/ParticipantsModule';
import TeamModule from './modules/TeamModule';
import { Notice } from './components/WorkspacePrimitives';
import WorkspaceHeader from './components/WorkspaceHeader';
import WorkspaceNavigation from './components/WorkspaceNavigation';
import WorkspaceSkeleton from './components/WorkspaceSkeleton';
import WorkspaceViewport from './components/WorkspaceViewport';
import {
    anyWorkspaceCapability,
    truthy,
    workspaceNavigation,
    type ModuleKey,
    type WorkspaceCapabilities,
} from './workspaceNavigation';
import { coursesPath, pathSegment } from '../../utils/permalinks';
import { workspaceOffersLanguage } from '../../utils/translationAccess';

const CourseWizard = lazy(() => loadChunkWithRecovery(() => import('../CourseWizard')));
const PageEditorScreen = lazy(() =>
    loadChunkWithRecovery(() => import('../textEditor/PageEditorScreen')),
);

export default function CourseManagementWorkspace() {
    const { id = '' } = useParams();
    // Revisions, dirty state and pending editor callbacks belong to one course
    // route lifetime. Returning to the same course starts a fresh lifetime too.
    return <CourseManagementCourse key={id} />;
}

/** A BCP 47 tag in its canonical case (`pt-BR`), or '' when it is not one. */
const canonicalLanguage = (segment: string): string => {
    if (!/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{1,8})*$/.test(segment)) return '';
    try {
        return Intl.getCanonicalLocales(segment)[0] ?? '';
    } catch {
        return '';
    }
};

function CourseManagementCourse() {
    const { id = '', '*': wildcard = '' } = useParams();
    const location = useLocation();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [mobileNavOpen, setMobileNavOpen] = useState(false);
    const [publicationOpen, setPublicationOpen] = useState(false);
    const [editorDirty, setEditorDirty] = useState(false);
    const [courseRevision, setCourseRevision] = useState(0);
    const requestedModule = (String(wildcard).split('/')[0] || 'overview') as ModuleKey;
    // `texts/{id}`: the text editor (lessons plan 6.7), outside the module navigation;
    // `texts/{id}/{language}`: the same editor on that language's translation of the text.
    const [textSegment, textIdSegment = '', textLanguageSegment = ''] = String(wildcard).split('/');
    const requestedTextId =
        textSegment === 'texts' && /^[1-9][0-9]*$/.test(textIdSegment)
            ? Number(textIdSegment)
            : null;
    const requestedTextLanguage = requestedTextId ? canonicalLanguage(textLanguageSegment) : '';
    const textLanguageInvalid = Boolean(textLanguageSegment) && !requestedTextLanguage;
    const courseQuery = useQuery({
        queryKey: ['lms-course', id],
        queryFn: () => getCourse(id),
        enabled: Boolean(id),
        staleTime: 30_000,
    });
    const course = courseQuery.data;
    const summaryQuery = useQuery<LearningSummary>({
        queryKey: ['lms-learning-summary', course?.id],
        queryFn: () => getLearningSummary(Number(course?.id)),
        enabled: Boolean(
            course?.id &&
            course?.feature_flags?.learning_rollups &&
            course?.capabilities?.can_view_learning_analytics,
        ),
        staleTime: 15_000,
        retry: false,
    });
    const profileQuery = useQuery({
        queryKey: ['lms-learning-profile', course?.id],
        queryFn: () => getLearningProfile(Number(course?.id)),
        // The profile is manager data; a translator working in this shell
        // must not be sent a request the server will refuse.
        enabled: Boolean(
            course?.id &&
            course?.feature_flags?.learning_profiles &&
            truthy(course?.capabilities?.can_manage_course),
        ),
        staleTime: 60_000,
        retry: false,
    });

    useDocumentScrollLock();

    useEffect(() => {
        if (!course) return;
        // eslint-disable-next-line react-hooks/set-state-in-effect -- initialize optimistic revision coordination from the server projection.
        setCourseRevision((current) => Math.max(current, Number(course.content_revision || 0)));
    }, [course]);

    const capabilities = useMemo<WorkspaceCapabilities>(() => {
        const merged = {
            ...(course?.capabilities || {}),
            ...(summaryQuery.data?.capabilities || {}),
        };
        const {
            translation_access: _translationAccess,
            share_links: _shareLinks,
            enrol_refusal: _enrolRefusal,
            view_refusal: _viewRefusal,
            ...flat
        } = merged;
        return flat;
    }, [course?.capabilities, summaryQuery.data?.capabilities]);
    const profile = profileQuery.data || summaryQuery.data?.profile;
    const navigation = workspaceNavigation({
        course,
        capabilities,
        profile,
        summary: summaryQuery.data,
    });

    // Assessment, grading, completion, and certificate navigation depends on
    // summary/profile queries. On a cold deep link, wait for those queries
    // before deciding that the requested module is unavailable; otherwise a
    // valid /manage/grading (or similar) URL is replaced with Overview.
    const navigationDependenciesLoading = Boolean(
        course && (summaryQuery.isLoading || profileQuery.isLoading),
    );
    const activeModule = navigation.some((item) => item.key === requestedModule)
        ? requestedModule
        : navigationDependenciesLoading
          ? undefined
          : navigation[0]?.key;
    const coursePath = course
        ? `${coursesPath()}/${pathSegment(course.slug || String(course.id))}`
        : coursesPath();
    const workspacePath = useCallback(
        (module: ModuleKey) => `${coursePath}/manage/${module}`,
        [coursePath],
    );

    // A translation opens for an editor, or for a translator assigned to its language.
    // The source language is the text itself, not a translation of it.
    const textTranslationLanguage =
        requestedTextLanguage.toLowerCase() === (course?.source_language || 'en').toLowerCase()
            ? ''
            : requestedTextLanguage;
    const textEditorOpen = Boolean(
        requestedTextId &&
        !textLanguageInvalid &&
        course?.feature_flags?.course_structure &&
        (truthy(capabilities.can_manage_course) ||
            (textTranslationLanguage &&
                truthy(capabilities.can_translate) &&
                workspaceOffersLanguage(course.capabilities, textTranslationLanguage))),
    );

    useEffect(() => {
        if (!course || !activeModule || textEditorOpen) return;
        const canonical = workspacePath(activeModule);
        if (location.pathname !== canonical)
            navigate(canonical + location.search, { replace: true });
    }, [
        activeModule,
        course,
        location.pathname,
        location.search,
        navigate,
        textEditorOpen,
        workspacePath,
    ]);

    const acceptRevision = useCallback((revision: number) => {
        setCourseRevision((current) => Math.max(current, Number(revision || 0)));
    }, []);

    // While a file is being sent, the course editor asks once, for the file and the form together.
    const editorUploadingRef = useRef(false);
    const confirmLeave = useCallback(
        async () =>
            editorUploadingRef.current ||
            confirmDialog({
                title: __('Leave unsaved course changes?', 'iarf-network'),
                message: __('Save the current form first to keep your edits.', 'iarf-network'),
                confirmLabel: __('Discard unsaved changes', 'iarf-network'),
                cancelLabel: __('Keep editing', 'iarf-network'),
                tone: 'danger',
            }),
        [],
    );
    const discardChanges = useCallback(() => setEditorDirty(false), []);
    // Links, Back and Forward, closing and reloading ask here while an editor holds edits.
    useUnsavedWork(editorDirty, {
        confirmLeave,
        onLeave: discardChanges,
        // The list of sessions and each register share one address and differ in `?session=`.
        addressMoves: activeModule === 'attendance',
    });

    const editorStepChange = useCallback(
        (step: 1 | 2 | 3 | 4) => {
            if (!course) return;
            const module: Record<number, ModuleKey> = {
                1: 'content',
                2: 'plan',
                3: 'settings',
                4: 'translations',
            };
            queryClient.invalidateQueries({
                queryKey: ['lms-course', course.slug || String(course.id)],
            });
            navigate(workspacePath(module[step]), { replace: false });
        },
        [course, navigate, queryClient, workspacePath],
    );

    if (courseQuery.isLoading) return <WorkspaceSkeleton />;
    if (courseQuery.isLoadingError || !course)
        return (
            <WorkspaceViewport className="overflow-y-auto p-8">
                <ProductState
                    kind="error"
                    title={__('Course management could not be opened', 'iarf-network')}
                    message={__(
                        'The course may not exist, or your account may not have access to its working version.',
                        'iarf-network',
                    )}
                    actions={
                        <Link to={coursesPath()} className="font-bold text-primary">
                            {__('Back to all courses', 'iarf-network')}
                        </Link>
                    }
                />
            </WorkspaceViewport>
        );
    // Core authoring is now canonical here for every item. Independent feature
    // gates still control analytics, assessments, completion, and credentials;
    // they must never make ordinary course editing depend on the retired route.
    if (!anyWorkspaceCapability(course))
        return (
            <WorkspaceViewport className="overflow-y-auto p-8">
                <ProductState
                    kind="permission"
                    title={__('Private course management', 'iarf-network')}
                    message={__(
                        'This full-viewport workspace is available only to the assigned course team and administrators.',
                        'iarf-network',
                    )}
                    actions={
                        <Link to={coursePath} className="font-bold text-primary">
                            {__('Open participant view', 'iarf-network')}
                        </Link>
                    }
                />
            </WorkspaceViewport>
        );
    if (textEditorOpen && requestedTextId) {
        return (
            <Suspense fallback={<WorkspaceSkeleton />}>
                <PageEditorScreen
                    course={course}
                    pageId={requestedTextId}
                    language={textTranslationLanguage}
                    onRevision={acceptRevision}
                />
            </Suspense>
        );
    }
    if (!activeModule && navigationDependenciesLoading) return <WorkspaceSkeleton />;
    if (!activeModule)
        return (
            <WorkspaceViewport className="overflow-y-auto p-8">
                <ProductState
                    kind="permission"
                    title={__('No management modules are assigned', 'iarf-network')}
                    message={__(
                        'Your course role currently has no workspace capabilities.',
                        'iarf-network',
                    )}
                    actions={
                        <Link to={coursePath} className="font-bold text-primary">
                            {__('Open participant view', 'iarf-network')}
                        </Link>
                    }
                />
            </WorkspaceViewport>
        );

    // Translation intentionally replaces the management shell. Nesting its body
    // portal inside the shell creates competing stacking contexts and also hides
    // editor dialogs such as Mermaid and Markdown prompts beneath the shell.
    if (activeModule === 'translations') {
        return (
            <TranslationWorkspace
                course={{ ...course, content_revision: courseRevision || course.content_revision }}
                asyncPublicationEnabled={Boolean(course.feature_flags?.async_publication ?? true)}
                forceFullViewport
                initialTargetLanguage={new URLSearchParams(location.search).get('language') || ''}
                initialTextId={Number(new URLSearchParams(location.search).get('text')) || null}
                initialSessionId={
                    Number(new URLSearchParams(location.search).get('session')) || null
                }
                onRevision={acceptRevision}
                onExitToSource={() => {
                    queryClient.invalidateQueries({
                        queryKey: ['lms-course', course.slug || String(course.id)],
                    });
                    const fallbackModule =
                        navigation.find((item) => item.key !== 'translations')?.key ||
                        'translations';
                    navigate(
                        workspacePath(
                            truthy(capabilities.can_manage_course) ? 'content' : fallbackModule,
                        ),
                    );
                }}
            />
        );
    }

    const editorSteps: Partial<Record<ModuleKey, 1 | 2 | 3>> = { content: 1, plan: 2, settings: 3 };
    const isEditor = Boolean(editorSteps[activeModule]);
    const publicationEnabled = Boolean(course.feature_flags?.async_publication ?? true);
    const canPublish = canPublishCourse(course, publicationEnabled);
    const publicationOff = !publicationEnabled && canManagePublication(course);
    const siteAdmin = Boolean((window.IARF_Settings || {}).is_site_admin);
    const hasUnpublishedChanges =
        course.sync_state === 'dirty' || courseRevision > Number(course.content_revision || 0);

    return (
        <WorkspaceViewport className="grid grid-rows-[64px_minmax(0,1fr)]">
            <WorkspaceHeader
                course={course}
                coursePath={coursePath}
                editorDirty={editorDirty}
                hasUnpublishedChanges={hasUnpublishedChanges}
                canPublish={canPublish}
                publishOff={publicationOff}
                settingsPath={siteAdmin ? `${coursesPath()}?panel=settings` : undefined}
                publicationOpen={publicationOpen}
                onTogglePublication={() => setPublicationOpen((open) => !open)}
                onOpenNavigation={() => setMobileNavOpen(true)}
            />

            {publicationOpen && canPublish && (
                <div
                    id="course-publication-panel"
                    className="absolute right-3 top-[72px] z-40 max-h-[calc(100vh-84px)] w-[min(620px,calc(100vw-24px))] overflow-y-auto rounded-2xl bg-white p-4 shadow-2xl ring-1 ring-gray-200"
                >
                    <CoursePublicationPanel
                        course={{
                            ...course,
                            content_revision: courseRevision || course.content_revision,
                        }}
                        expectedRevision={courseRevision || Number(course.content_revision || 0)}
                        enabled={publicationEnabled}
                        publishDisabledReason={
                            editorDirty
                                ? __(
                                      'Save your changes in the current section before publishing.',
                                      'iarf-network',
                                  )
                                : undefined
                        }
                        onRevisionChange={acceptRevision}
                    />
                </div>
            )}

            <div className="grid min-h-0 min-w-0 lg:grid-cols-[230px_minmax(0,1fr)]">
                <WorkspaceNavigation
                    items={navigation}
                    active={activeModule}
                    open={mobileNavOpen}
                    onClose={() => setMobileNavOpen(false)}
                    pathOf={workspacePath}
                />
                <main className={`min-h-0 min-w-0 overflow-y-auto ${isEditor ? 'bg-gray-50' : ''}`}>
                    <div
                        className={
                            isEditor
                                ? 'min-h-full p-4 sm:p-6'
                                : 'mx-auto w-full max-w-[1600px] p-4 sm:p-6 lg:p-8'
                        }
                    >
                        {activeModule === 'overview' && (
                            <OverviewModule
                                course={course}
                                summary={summaryQuery.data}
                                loading={summaryQuery.isLoading}
                            />
                        )}
                        {editorSteps[activeModule] && (
                            <Suspense
                                fallback={
                                    <p role="status">
                                        {__('Loading course editor…', 'iarf-network')}
                                    </p>
                                }
                            >
                                <CourseWizard
                                    key={activeModule}
                                    initialStep={editorSteps[activeModule]}
                                    minimumRevision={courseRevision}
                                    onEmbeddedStepChange={editorStepChange}
                                    onRevision={acceptRevision}
                                    onDirtyChange={setEditorDirty}
                                    onUploadingChange={(uploading) => {
                                        editorUploadingRef.current = uploading;
                                    }}
                                />
                            </Suspense>
                        )}
                        {activeModule === 'learning' && (
                            <LearningDesignModule
                                course={course}
                                onDirtyChange={setEditorDirty}
                                courseRevision={
                                    courseRevision || Number(course.content_revision || 0)
                                }
                                onRevision={acceptRevision}
                                readOnly={!truthy(capabilities.can_manage_completion_rules)}
                            />
                        )}
                        {activeModule === 'assessments' && profile && (
                            <AssessmentsModule
                                course={course}
                                quizzesEnabled={profile.quizzes_enabled}
                                assignmentsEnabled={profile.assignments_enabled}
                                courseRevision={
                                    courseRevision || Number(course.content_revision || 0)
                                }
                                onRevision={acceptRevision}
                                onDirtyChange={setEditorDirty}
                            />
                        )}
                        {activeModule === 'grading' && (
                            <GradingModule course={course} onDirtyChange={setEditorDirty} />
                        )}
                        {activeModule === 'participants' && (
                            <ParticipantsModule course={course} capabilities={capabilities} />
                        )}
                        {activeModule === 'attendance' && (
                            <AttendanceModule course={course} onDirtyChange={setEditorDirty} />
                        )}
                        {activeModule === 'audience' && <AudienceModule course={course} />}
                        {activeModule === 'completion' && (
                            <CompletionModule
                                course={course}
                                onDirtyChange={setEditorDirty}
                                courseRevision={
                                    courseRevision || Number(course.content_revision || 0)
                                }
                                onRevision={acceptRevision}
                            />
                        )}
                        {activeModule === 'certificates' && (
                            <CertificatesModule
                                course={course}
                                courseRevision={
                                    courseRevision || Number(course.content_revision || 0)
                                }
                                onRevision={acceptRevision}
                                canSelectForCourse={truthy(
                                    capabilities.can_manage_completion_rules,
                                )}
                                onDirtyChange={setEditorDirty}
                            />
                        )}
                        {activeModule === 'team' && <TeamModule course={course} />}
                        {activeModule === 'assessments' && !profile && (
                            <Notice
                                tone="amber"
                                title={__('Learning design is unavailable.', 'iarf-network')}
                            >
                                {__(
                                    'Enable and migrate learning profiles before authoring Course Work.',
                                    'iarf-network',
                                )}
                            </Notice>
                        )}
                    </div>
                </main>
            </div>
        </WorkspaceViewport>
    );
}
