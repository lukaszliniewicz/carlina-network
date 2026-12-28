import './courseStyles';
import React, { useMemo, useRef, useState } from 'react';
import { useLocation, useParams } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { getContentLanguages, getLmsSettings } from '@/api';
import type { ContentLanguage, CourseSyllabusItem } from '@/types';
import PostUpdateModal from '@/shared/components/LazyPostUpdateModal';
import { CourseLoadingShell, RouteLoading } from '@/shared/components/RouteLoading';
import { interfaceLocale } from '@/shared/i18n';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { getUserTimezone } from '@/shared/utils/timezone';
import CourseAudienceCounter from '../../audience/CourseAudienceCounter';
import { pageLanguagePreference } from '../../pageLanguage';
import { courseTextLanguage, unitTextLanguage } from '../../utils/courseTextLanguage';
import { nextCourseMeeting } from '../../utils/liveMeetings';
import { coursePath } from '../../utils/permalinks';
import { useNow } from '../../utils/useNow';
import CoursePageHeader from './header/CoursePageHeader';
import CourseAboutTab from './tabs/CourseAboutTab';
import CourseContentTab from './tabs/CourseContentTab';
import CourseContributorsTab from './tabs/CourseContributorsTab';
import {
    LazyCourseDiscussionTab,
    LazyCourseNotificationsTab,
    LazyCourseParticipantsTab,
    LazyCourseProgressTab,
    LazyCourseWorkTab,
} from './courseTabLoaders';
import ClosedUnitPage from './ClosedUnitPage';
import { opensUnit } from './courseAccess';
import { CourseProvider } from './CourseContext';
import { useCourseContext } from './courseContextState';
import CourseJoinRedirect from './CourseJoinRedirect';
import { CourseLanguageLoading } from './CourseLanguageDialog';
import { contentLanguageLabel, courseLanguages } from './courseLanguages';
import CourseRecordingEditor from './CourseRecordingEditor';
import CourseResourcesPanel from './CourseResourcesPanel';
import { processSyllabus } from './courseSessionTimes';
import { ROOT, settings } from './courseSettings';
import CourseShareNotice from './CourseShareNotice';
import CourseStickyRow from './CourseStickyRow';
import CourseTextRoute from './CourseTextRoute';
import CourseUnavailable from './CourseUnavailable';
import CourseWelcomePrompt from './CourseWelcomePrompt';
import { useContentLanguagePath } from './useContentLanguagePath';
import { useCourseAddress } from './useCourseAddress';
import { useCourseDiscussion } from './useCourseDiscussion';
import { useCourseLearning } from './useCourseLearning';
import { useCourseOutlineState } from './useCourseOutlineState';
import { useCourseTabs } from './useCourseTabs';
import { usePageTitle } from '@/shared/navigation/usePageTitle';

const CourseGuidedTour = React.lazy(() =>
    loadChunkWithRecovery(() => import('./CourseGuidedTour')),
);

const COURSE_VIEW_SHELL_CLASS_NAME =
    'iarf-course-view-shell bg-white min-h-[calc(100vh-100px)] flex flex-col';

/**
 * The page's frame: what it reads, what it remembers while the reader moves between its tabs,
 * and which part is on screen. The parts are in `header/`, `tabs/` and beside this file.
 */
function CourseViewInner() {
    const { id = '', tab, session, text: textId } = useParams();
    const location = useLocation();
    // The course read and its texts use the working draft together (lessons plan 6.6).
    const previewDraft = new URLSearchParams(location.search).get('view') === 'working_draft';
    const contentLanguagePath = useContentLanguagePath();
    const context = useCourseContext();
    const {
        course,
        isLoading,
        isLanguageChanging,
        hasFullAccess,
        canReadDiscussion,
        canManageCourse,
        isEnrolled,
        runTour,
        showWelcomePrompt,
    } = context;

    const activeTab = tab || (session ? 'content' : 'about');
    const [recordingSession, setRecordingSession] = useState<CourseSyllabusItem | null>(null);
    const recordingTriggerRef = useRef<HTMLButtonElement>(null);
    const closeRecordingEditor = () => {
        setRecordingSession(null);
        window.setTimeout(() => recordingTriggerRef.current?.focus(), 0);
    };
    // About's own choices, kept here so that another tab and back finds them as they were.
    const [descriptionExpanded, setDescriptionExpanded] = useState(false);
    const [aboutSyllabusTab, setAboutSyllabusTab] = useState('upcoming');

    // Timezone Overrides
    const [displayTz, setDisplayTz] = useState(() => getUserTimezone());
    // One clock and one next meeting for the header line, the About card and the overview.
    const now = useNow();
    const nextMeeting = useMemo(
        () => (course ? nextCourseMeeting(course, now) : null),
        [course, now],
    );

    const { data: lmsFeatureSettings } = useQuery({
        queryKey: ['lms-settings'],
        queryFn: () => getLmsSettings(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const { data: contentLanguages = [] } = useQuery({
        queryKey: ['lms-content-languages'],
        queryFn: () => getContentLanguages().catch((): ContentLanguage[] => []),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const learning = useCourseLearning(course, isEnrolled);
    const courseTabItems = useCourseTabs({ course, id, tab, isLoading, hasFullAccess, learning });
    const discussion = useCourseDiscussion({
        courseId: course?.id ?? id,
        enabled: activeTab === 'discussion' && canReadDiscussion && !!course?.title,
    });
    const processedSyllabus = useMemo(() => processSyllabus(course), [course]);
    const activeSession = useCourseAddress({ course, id, session, textId, activeTab, isLoading });
    const selectedSession = activeSession === 'globals' ? null : activeSession;
    usePageTitle(selectedSession?.title, course?.title);
    const outlineState = useCourseOutlineState(selectedSession ? String(selectedSession.id) : null);

    const languagePreference = pageLanguagePreference(location.search, settings.content_language);

    if (isLoading) {
        return (
            <CourseLoadingShell>
                <RouteLoading
                    label={__('Loading course...', 'iarf-network')}
                    variant="course"
                    suppressRecent={false}
                    className="flex-1"
                />
            </CourseLoadingShell>
        );
    }
    if (!course) return <CourseUnavailable languagePreference={languagePreference} />;

    const languages = courseLanguages(course, lmsFeatureSettings, languagePreference);
    const localizationEditorEnabled = Boolean(
        course?.feature_flags?.localization_editor ??
        lmsFeatureSettings?.localization_editor_enabled,
    );
    const contentOpen = selectedSession
        ? opensUnit(course, selectedSession, hasFullAccess)
        : Boolean(hasFullAccess);
    // Elsewhere than on a closed session, what the read carries says what may be joined.
    const pageOpen =
        activeTab === 'content' ? contentOpen : Boolean(hasFullAccess || course.share_access);
    const languageLoading = isLanguageChanging && (
        <CourseLanguageLoading
            language={contentLanguageLabel(
                languagePreference.requestedLanguage || languages.currentContentLanguage,
            )}
        />
    );

    if (textId && activeTab === 'content') {
        return (
            <div className={COURSE_VIEW_SHELL_CLASS_NAME}>
                {languageLoading}
                <CourseTextRoute
                    course={course}
                    textId={textId}
                    selectedSession={selectedSession}
                    languagePreference={languagePreference}
                    currentContentLanguage={languages.currentContentLanguage}
                    previewDraft={previewDraft}
                    nextMeeting={nextMeeting}
                    now={now}
                    displayTz={displayTz}
                    pageOpen={pageOpen}
                />
            </div>
        );
    }

    return (
        <div className={COURSE_VIEW_SHELL_CLASS_NAME}>
            {languageLoading}
            {runTour && (
                <React.Suspense fallback={null}>
                    <CourseGuidedTour
                        course={course}
                        activeTab={activeTab}
                        wideOutline={outlineState.wideOutline}
                    />
                </React.Suspense>
            )}
            <CoursePageHeader
                course={course}
                activeTab={activeTab}
                selectedSession={selectedSession}
                courseTabItems={courseTabItems}
                languages={languages}
                localizationEditorEnabled={localizationEditorEnabled}
                displayTz={displayTz}
                setDisplayTz={setDisplayTz}
                nextMeeting={nextMeeting}
                now={now}
                pageOpen={pageOpen}
                recordingTriggerRef={recordingTriggerRef}
                setRecordingSession={setRecordingSession}
            />
            <CourseShareNotice
                course={course}
                unit={activeTab === 'content' ? selectedSession : null}
            />
            <CourseStickyRow
                course={course}
                page={activeTab === 'content' ? selectedSession : null}
                lang={courseTextLanguage(course, interfaceLocale)}
                titleLang={(row) => unitTextLanguage(row, course, interfaceLocale)}
                backHref={`${ROOT}/courses`}
                backLabel={__('Back to E-Learning Platform', 'iarf-network')}
                next={nextMeeting}
                now={now}
                timeZone={displayTz}
                canViewContent={pageOpen}
            />

            <div className="flex-1 flex flex-col">
                <React.Suspense
                    fallback={
                        <div
                            className="course-tab-body"
                            aria-busy="true"
                            style={{ minHeight: '60vh' }}
                        />
                    }
                >
                    {activeTab === 'about' && (
                        <CourseAboutTab
                            course={course}
                            processedSyllabus={processedSyllabus}
                            displayTz={displayTz}
                            descriptionExpanded={descriptionExpanded}
                            setDescriptionExpanded={setDescriptionExpanded}
                            aboutSyllabusTab={aboutSyllabusTab}
                            setAboutSyllabusTab={setAboutSyllabusTab}
                        />
                    )}
                    {hasFullAccess && activeTab === 'resources' && (
                        <div className="course-tab-body">
                            <CourseResourcesPanel
                                courseMaterials={course.course_materials || []}
                                syllabus={course.syllabus || []}
                                contentHref={contentLanguagePath(coursePath(course, 'content'))}
                            />
                        </div>
                    )}
                    {contentOpen && activeTab === 'content' && (
                        <CourseContentTab
                            course={course}
                            activeSession={activeSession}
                            processedSyllabus={processedSyllabus}
                            outlineState={outlineState}
                            languages={languages}
                            contentLanguages={contentLanguages}
                            displayTz={displayTz}
                        />
                    )}
                    {((activeTab === 'content' && !contentOpen) ||
                        (activeTab === 'resources' && !hasFullAccess)) && (
                        <ClosedUnitPage
                            course={course}
                            session={activeTab === 'content' ? selectedSession : null}
                        />
                    )}
                    {activeTab === 'work' && (
                        <LazyCourseWorkTab course={course} work={learning.work} />
                    )}
                    {activeTab === 'progress' && (
                        <LazyCourseProgressTab course={course} record={learning.record} />
                    )}
                    {activeTab === 'contributors' && <CourseContributorsTab course={course} />}
                    {activeTab === 'students' && <LazyCourseParticipantsTab course={course} />}
                    {activeTab === 'notifications' && (
                        <LazyCourseNotificationsTab course={course} />
                    )}
                    {activeTab === 'discussion' && (
                        <LazyCourseDiscussionTab course={course} discussion={discussion} />
                    )}
                </React.Suspense>
            </div>
            {recordingSession && canManageCourse && (
                <CourseRecordingEditor
                    course={course}
                    session={recordingSession}
                    languages={contentLanguages}
                    onClose={closeRecordingEditor}
                />
            )}
            <PostUpdateModal
                isOpen={discussion.isPostModalOpen}
                onClose={() => discussion.setIsPostModalOpen(false)}
                onPost={discussion.post}
                draftPlace={`course:${course?.id ?? id}`}
                isPosting={discussion.isPosting}
                title={sprintf(
                    /* translators: %s: the title of the course. */
                    __('Post to %s', 'iarf-network'),
                    course.title,
                )}
                showTopic={true}
                hideThemeSelector={true}
                courseContext={{ isInstructor: Boolean(canManageCourse || settings.is_site_admin) }}
            />
            {showWelcomePrompt && (
                <CourseWelcomePrompt course={course} onContent={activeTab === 'content'} />
            )}
        </div>
    );
}

/** A course's pages; with `join`, its join address, which forwards to the next meeting. */
export default function CourseView({ join = false }: { join?: boolean }) {
    const { id } = useParams();
    return (
        <CourseProvider key={id}>
            {join ? (
                <CourseJoinRedirect />
            ) : (
                <>
                    <CourseAudienceCounter />
                    <CourseViewInner />
                </>
            )}
        </CourseProvider>
    );
}
