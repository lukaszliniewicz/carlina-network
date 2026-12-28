import { useRef } from 'react';
import { useLocation, useNavigate } from 'react-router';
import type { ContentLanguage, Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { RecordingControl } from '../../../components/LocalizedMediaPlayer';
import type { CourseUnit } from '../../../utils/courseUnits';
import { coursePath, courseSessionPath } from '../../../utils/permalinks';
import { unitLock, unitLockSentence } from '../../../utils/unitProgression';
import { useCourseContext } from '../courseContextState';
import { isSingleSessionWebinar } from '../courseItemLabels';
import { contentLanguageLabel, type CourseLanguages } from '../courseLanguages';
import { CourseOutlineList, CourseOutlineSheet } from '../CourseOutline';
import { courseOutlineNames, courseOutlineProps } from '../courseOutlineProps';
import CourseResourcesPanel from '../CourseResourcesPanel';
import { courseSessionDone } from '../courseSessionProgress';
import {
    formatInTimezone,
    isSessionPast,
    isSessionUpcoming,
    type ProcessedCourseSession,
} from '../courseSessionTimes';
import CourseUnitLocked from '../CourseUnitLocked';
import CourseUnitPage, { type UnitPageSession } from '../CourseUnitPage';
import { seekStartFromSearch } from '../texts/textIndex';
import { unitPageModel } from '../unitPageModel';
import { useContentLanguagePath } from '../useContentLanguagePath';
import type { CourseOutlineState } from '../useCourseOutlineState';
import OpenUnitContents from './OpenUnitContents';

/** The outline and the open session, lesson or time slot beside it. */
export default function CourseContentTab({
    course,
    activeSession,
    processedSyllabus,
    outlineState,
    languages,
    contentLanguages,
    displayTz,
}: {
    course: Course;
    /** The unit the address opens, or the course's shared materials. */
    activeSession: CourseUnit | 'globals' | null;
    processedSyllabus: ProcessedCourseSession[];
    outlineState: CourseOutlineState;
    languages: CourseLanguages;
    /** The site's language registry. */
    contentLanguages: ContentLanguage[];
    displayTz: string;
}) {
    const navigate = useNavigate();
    const location = useLocation();
    const contentLanguagePath = useContentLanguagePath();
    const { isEnrolled, isLoggedIn, progressMutation } = useCourseContext();
    const recordingControlRef = useRef<RecordingControl | null>(null);
    const { contentsOpen, setContentsOpenOn, outlineListOn, outlineRef } = outlineState;
    const { localizedPublicReadsEnabled, currentContentLanguage } = languages;
    const currentSession = activeSession;
    const selectedSession = currentSession === 'globals' ? null : currentSession;
    // The server's lock (P10): a time slot follows its unit.
    const selectedLock = selectedSession
        ? unitLock(
              selectedSession,
              (course?.syllabus ?? []).find(
                  (unit) => Number(unit.id) === Number(selectedSession.parent_id),
              ),
          )
        : null;
    const sessionContributors =
        currentSession && currentSession !== 'globals'
            ? currentSession.effective_contributors ||
              currentSession.contributors ||
              course.contributors ||
              []
            : [];
    const markedUnits = new Set((course.user_progress || []).map(Number));
    // A session's page shows it done when it or any of its time slots is ticked; a time slot's
    // page shows that slot only (lessons plan 6.2). Marking it incomplete clears every tick that
    // made it done.
    const unitDone = (unit: UnitPageSession) =>
        unit.parent ? markedUnits.has(Number(unit.id)) : courseSessionDone(unit, markedUnits);
    const toggleUnitDone = (unit: UnitPageSession) => {
        if (!unitDone(unit)) {
            progressMutation.mutate({ sessionId: unit.id, completed: true });
            return;
        }
        const rows = unit.parent ? [unit] : [unit, ...(unit.occurrences ?? [])];
        for (const row of rows)
            if (markedUnits.has(Number(row.id)))
                progressMutation.mutate({ sessionId: row.id, completed: false });
    };
    const courseMaterials = course?.course_materials || [];
    const syllabus = course.syllabus || [];
    const seekStart = seekStartFromSearch(location.search);
    const textReturn = Boolean((location.state as { textReturn?: boolean } | null)?.textReturn);
    const outline = courseOutlineProps({
        course,
        processedSyllabus,
        selectedSession,
        isEnrolled,
        displayTz,
        contentLanguagePath,
        outlineState,
    });

    // The open unit's sections, shared by its page and the outline's contents (P11).
    const unitModel =
        selectedSession && !selectedLock
            ? unitPageModel({
                  course,
                  session: selectedSession,
                  isSessionPast,
                  isSessionUpcoming,
                  hasPeople: sessionContributors.length > 0,
              })
            : null;
    const { outlineTitle } = courseOutlineNames(course);
    const unitContents =
        unitModel && selectedSession && outlineListOn !== location.key
            ? (onNavigate?: () => void) => (
                  <OpenUnitContents
                      course={course}
                      selectedSession={selectedSession}
                      unitModel={unitModel}
                      outline={outline}
                      outlineState={outlineState}
                      onNavigate={onNavigate}
                  />
              )
            : null;
    const hasOutline = !isSingleSessionWebinar(course) && syllabus.length > 0;

    return (
        <div className="course-content-layout flex flex-col lg:flex-row flex-1">
            {hasOutline && (
                <aside
                    aria-label={__('Session outline', 'iarf-network')}
                    className="course-session-outline tour-content-sidebar"
                    ref={outlineRef}
                >
                    {unitContents ? (
                        <>
                            <h2 className="screen-reader-text">{__('Contents', 'iarf-network')}</h2>
                            {unitContents()}
                        </>
                    ) : (
                        <>
                            <h2 className="course-outline-title">{outlineTitle}</h2>
                            <CourseOutlineList {...outline} />
                        </>
                    )}
                </aside>
            )}
            <div className="course-session-content min-w-0 flex-1 scroll-smooth">
                {/* Below 1024 px the outline opens from here (lessons plan 6.2). */}
                {hasOutline && (
                    <div className="course-contents-bar">
                        <button
                            type="button"
                            className="course-contents-button"
                            aria-haspopup="dialog"
                            onClick={() => setContentsOpenOn(location.pathname)}
                        >
                            <Icon name="list-ol" />
                            <span>{__('Contents', 'iarf-network')}</span>
                        </button>
                    </div>
                )}
                {contentsOpen && (
                    <CourseOutlineSheet
                        title={unitContents ? __('Contents', 'iarf-network') : outlineTitle}
                        onClose={() => setContentsOpenOn(null)}
                    >
                        {(close) =>
                            unitContents ? (
                                unitContents(close)
                            ) : (
                                <CourseOutlineList {...outline} onNavigate={close} />
                            )
                        }
                    </CourseOutlineSheet>
                )}
                {activeSession === 'globals' ? (
                    <CourseResourcesPanel
                        courseMaterials={courseMaterials}
                        syllabus={syllabus}
                        contentHref={contentLanguagePath(coursePath(course, 'content'))}
                    />
                ) : !selectedSession ? (
                    <div className="h-full flex flex-col items-center justify-center text-gray-500 space-y-4">
                        <div className="w-20 h-20 bg-gray-50 rounded-full flex items-center justify-center">
                            <Icon name="book-open" className="text-4xl opacity-30 text-gray-500" />
                        </div>
                        <p className="text-lg font-medium text-gray-500">
                            {syllabus.length > 0
                                ? __('Choose a session to begin.', 'iarf-network')
                                : __('No sessions found for this course.', 'iarf-network')}
                        </p>
                    </div>
                ) : selectedLock ? (
                    <CourseUnitLocked
                        title={selectedSession.title}
                        sentence={unitLockSentence(
                            selectedLock,
                            (unitId) => syllabus.find((unit) => Number(unit.id) === unitId)?.title,
                            (date) => formatInTimezone(date, displayTz, 'full') ?? date,
                        )}
                        before={
                            selectedLock.reason === 'order'
                                ? syllabus.find(
                                      (unit) => Number(unit.id) === selectedLock.after_unit_id,
                                  )
                                : undefined
                        }
                        href={(item) => contentLanguagePath(courseSessionPath(course, item))}
                    />
                ) : unitModel ? (
                    <CourseUnitPage
                        course={course}
                        session={selectedSession}
                        isSessionPast={isSessionPast}
                        isSessionUpcoming={isSessionUpcoming}
                        isEnrolled={Boolean(isEnrolled)}
                        isLoggedIn={isLoggedIn}
                        model={unitModel}
                        language={currentContentLanguage}
                        languageRegistry={contentLanguages}
                        contentLanguagePath={contentLanguagePath}
                        recordingControlRef={recordingControlRef}
                        seekStart={seekStart}
                        textReturn={textReturn}
                        onTextReturn={() => navigate(-1)}
                        displayTz={displayTz}
                        fallbackNotice={
                            localizedPublicReadsEnabled && selectedSession.fallback_used
                                ? sprintf(
                                      /* translators: 1: the language you chose, 2: the language the session is shown in. */
                                      __(
                                          'This session isn’t available in %1$s yet. Showing the %2$s original.',
                                          'iarf-network',
                                      ),
                                      contentLanguageLabel(currentContentLanguage),
                                      contentLanguageLabel(
                                          selectedSession.resolved_language ||
                                              course.source_language ||
                                              'en',
                                      ),
                                  )
                                : null
                        }
                        contributors={sessionContributors}
                        titleLang={outline.titleLang}
                        completed={unitDone(selectedSession)}
                        onToggleComplete={() => toggleUnitDone(selectedSession)}
                    />
                ) : null}
            </div>
        </div>
    );
}
