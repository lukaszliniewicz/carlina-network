import { preloadCourseTabFromEvent } from '../courseTabLoaders';
import type { Dispatch, RefObject, SetStateAction } from 'react';
import { useLocation, useNavigate } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import ResponsiveNavigationMenu, {
    type ResponsiveNavigationItem,
} from '@/shared/components/ResponsiveNavigationMenu';
import { interfaceLocale } from '@/shared/i18n';
import { __ } from '@/shared/i18n/wordpress';
import { shouldUseDocumentNavigation } from '@/shared/navigation/networkNavPolicy';
import { searchWithoutLanguage } from '@/shared/navigation/prefixedRoutes';
import { ROUTE_PREFIX } from '@/shared/navigation/routePrefix';
import CourseCover from '../../../components/CourseCover';
import CourseLeaveButton from '../../../components/CourseLeaveButton';
import { courseTextLanguage, unitTextLanguage } from '../../../utils/courseTextLanguage';
import type { NextCourseMeeting } from '../../../utils/liveMeetings';
import { coursePath } from '../../../utils/permalinks';
import CourseBannerTitle from '../CourseBannerTitle';
import { useCourseContext } from '../courseContextState';
import CourseDraftNotice from '../CourseDraftNotice';
import { courseItemLabels } from '../courseItemLabels';
import type { CourseLanguages } from '../courseLanguages';
import { isSessionPast, isSessionUpcoming } from '../courseSessionTimes';
import { useContentLanguagePath } from '../useContentLanguagePath';
import CourseLanguageNotices from './CourseLanguageNotices';
import CoursePageToolbar from './CoursePageToolbar';

/** The course page's header: the toolbar, the cover with the title, and the tabs. */
export default function CoursePageHeader({
    course,
    activeTab,
    selectedSession,
    courseTabItems,
    languages,
    localizationEditorEnabled,
    displayTz,
    setDisplayTz,
    nextMeeting,
    now,
    pageOpen,
    recordingTriggerRef,
    setRecordingSession,
}: {
    course: Course;
    activeTab: string;
    selectedSession: CourseSyllabusItem | null;
    courseTabItems: ResponsiveNavigationItem[];
    languages: CourseLanguages;
    localizationEditorEnabled: boolean;
    displayTz: string;
    setDisplayTz: Dispatch<SetStateAction<string>>;
    nextMeeting: NextCourseMeeting | null;
    now: number;
    /** What the read carries may be joined from here. */
    pageOpen: boolean;
    recordingTriggerRef: RefObject<HTMLButtonElement | null>;
    setRecordingSession: (session: CourseSyllabusItem) => void;
}) {
    const navigate = useNavigate();
    const location = useLocation();
    const contentLanguagePath = useContentLanguagePath();
    const { isEnrolled } = useCourseContext();
    const { labelCourse, itemTypeSentence } = courseItemLabels(course);
    return (
        <header className="course-page-header">
            <CourseCover
                key={course.id}
                course={course}
                session={activeTab === 'content' ? selectedSession : null}
                short={activeTab !== 'about'}
                renderToolbar={(coverSettings) => (
                    <CoursePageToolbar
                        course={course}
                        activeTab={activeTab}
                        selectedSession={selectedSession}
                        languages={languages}
                        localizationEditorEnabled={localizationEditorEnabled}
                        displayTz={displayTz}
                        setDisplayTz={setDisplayTz}
                        coverSettings={coverSettings}
                        recordingTriggerRef={recordingTriggerRef}
                        setRecordingSession={setRecordingSession}
                    />
                )}
            >
                <div className="flex w-full flex-col gap-3 tour-header">
                    {course.is_draft_preview ? <CourseDraftNotice course={course} /> : null}
                    <CourseBannerTitle
                        course={course}
                        label={labelCourse}
                        page={activeTab === 'content' ? selectedSession : null}
                        lang={courseTextLanguage(course, interfaceLocale)}
                        titleLang={(row) => unitTextLanguage(row, course, interfaceLocale)}
                        aboutHref={contentLanguagePath(coursePath(course))}
                        next={nextMeeting}
                        now={now}
                        timeZone={displayTz}
                        canViewContent={pageOpen}
                        isSessionPast={isSessionPast}
                        isSessionUpcoming={isSessionUpcoming}
                    />
                    <CourseLanguageNotices languages={languages} />
                    <div className="course-hero-meta">
                        {isEnrolled && (
                            <span>
                                <Icon name="check-circle" /> {__('Registered', 'iarf-network')}
                            </span>
                        )}
                        <CourseLeaveButton
                            course={course}
                            variant="link"
                            search={
                                ROUTE_PREFIX
                                    ? searchWithoutLanguage(location.search)
                                    : location.search
                            }
                            onLeft={() => navigate(contentLanguagePath(coursePath(course)))}
                        />
                        {course.access_mode === 'public' && (
                            <span>
                                <Icon name="globe" /> {__('Public access', 'iarf-network')}
                            </span>
                        )}
                    </div>
                </div>
            </CourseCover>
            <div
                className="course-page-tabs relative border-b border-gray-200 px-6 md:px-10 tour-tabs"
                onPointerOver={(event) => preloadCourseTabFromEvent(event.target, courseTabItems)}
                onFocus={(event) => preloadCourseTabFromEvent(event.target, courseTabItems)}
            >
                <ResponsiveNavigationMenu
                    items={courseTabItems}
                    activeId={activeTab}
                    ariaLabel={itemTypeSentence(
                        __('Webinar sections', 'iarf-network'),
                        __('Discussion Series sections', 'iarf-network'),
                        __('Event sections', 'iarf-network'),
                        __('Course sections', 'iarf-network'),
                    )}
                    moreLabel={__('More', 'iarf-network')}
                    routeKey={location.pathname}
                    onNavigate={(event, item) => {
                        if (!item.href) return;
                        // Under a language prefix a tab outside this course's
                        // learner pages is a document link: the browser follows it.
                        if (shouldUseDocumentNavigation(item.href, location.pathname)) return;
                        event.preventDefault();
                        navigate(item.href);
                    }}
                />
            </div>
        </header>
    );
}
