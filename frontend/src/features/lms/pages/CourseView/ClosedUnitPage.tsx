import { useLocation } from 'react-router';
import type { Course } from '@/types';
import SafeHtml from '@/shared/components/SafeHtml';
import { __ } from '@/shared/i18n/wordpress';
import CourseContributorProfiles from '../../components/CourseContributorProfiles';
import { contributorTabLabel } from '../../utils/contributorLabels';
import { coursePath } from '../../utils/permalinks';
import AccessNotice from './AccessNotice';
import { contentAccessNotice } from './courseAccess';
import { useCourseContext } from './courseContextState';
import CourseUnitSection from './CourseUnitSection';
import { hasText, UNIT_SECTION_ID, type UnitPageSession } from './unitPageModel';
import { useContentLanguagePath } from './useContentLanguagePath';

/**
 * Content this reader may not open yet. On a session's page, first what the session is about and
 * who leads it, as far as the calendar tells everyone; then how to open the rest.
 */
export default function ClosedUnitPage({
    course,
    session,
}: {
    course: Course;
    session: UnitPageSession | null;
}) {
    const context = useCourseContext();
    const location = useLocation();
    const contentLanguagePath = useContentLanguagePath();
    const description = session?.description || session?.parent?.description;
    const people = session?.effective_contributors ?? session?.contributors ?? [];
    return (
        <div className="course-tab-body">
            <div className="course-session-column">
                {session && (hasText(description) || people.length > 0) && (
                    <CourseUnitSection
                        id={UNIT_SECTION_ID.about}
                        icon="circle-info"
                        title={__('About this session', 'iarf-network')}
                    >
                        {hasText(description) && (
                            <SafeHtml
                                as="div"
                                className="course-session-introduction prose max-w-none"
                                html={description ?? ''}
                            />
                        )}
                        {people.length > 0 && (
                            <div className="course-unit-people">
                                <CourseContributorProfiles
                                    contributors={people}
                                    compact
                                    isLoggedIn={context.isLoggedIn}
                                    title={contributorTabLabel(people)}
                                    headingAs="h3"
                                    sessionSection
                                />
                            </div>
                        )}
                    </CourseUnitSection>
                )}
                <AccessNotice
                    placement=""
                    {...contentAccessNotice(course, context)}
                    // The unit they opened: the tab's own address leads to the first one.
                    targetPath={`${location.pathname}${location.search}`}
                    aboutPath={contentLanguagePath(coursePath(course))}
                />
            </div>
        </div>
    );
}
