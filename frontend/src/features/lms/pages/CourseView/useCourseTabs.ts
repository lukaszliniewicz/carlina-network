import { useEffect, useMemo } from 'react';
import { useLocation, useNavigate } from 'react-router';
import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import { sharedWithVisitor } from '../../share/shareLinks';
import { coursePath, courseSessionPath } from '../../utils/permalinks';
import { progressTarget } from '../../utils/unitProgression';
import { courseItemLabels } from './courseItemLabels';
import { courseHasResources } from './courseHasResources';
import { useContentLanguagePath } from './useContentLanguagePath';
import type { CourseLearning } from './useCourseLearning';

/** The course page's tabs, by their address. */
const COURSE_TABS = new Set([
    'about',
    'content',
    'resources',
    'work',
    'progress',
    'contributors',
    'students',
    'discussion',
    'notifications',
]);

/** The tabs this course offers this reader, and the way back from an address it does not offer. */
export function useCourseTabs({
    course,
    id,
    tab,
    isLoading,
    hasFullAccess,
    learning,
}: {
    course: Course | undefined;
    /** The course as the address names it, until it has loaded. */
    id: string;
    tab: string | undefined;
    isLoading: boolean;
    hasFullAccess: boolean | undefined;
    learning: CourseLearning;
}) {
    const navigate = useNavigate();
    const location = useLocation();
    const contentLanguagePath = useContentLanguagePath();
    const { labelContent, labelContributors } = courseItemLabels(course);
    const { work, record } = learning;
    const learningRecord = record.data;
    const courseTabItems = useMemo(
        () => [
            {
                id: 'about',
                label: __('About', 'iarf-network'),
                icon: 'info-circle',
                href: contentLanguagePath(coursePath(course || id, 'about')),
            },
            {
                id: 'content',
                label: labelContent,
                icon: 'book-open',
                // A link to one session makes that session this visitor's content.
                href: contentLanguagePath(
                    coursePath(
                        course || id,
                        'content',
                        (course && sharedWithVisitor(course)?.units[0]) || undefined,
                    ),
                ),
            },
            ...(hasFullAccess && courseHasResources(course)
                ? [
                      {
                          id: 'resources',
                          label: __('Resources', 'iarf-network'),
                          icon: 'folder-open',
                          href: contentLanguagePath(coursePath(course || id, 'resources')),
                      },
                  ]
                : []),
            ...(work.data?.has_course_work || (work.failed && tab === 'work')
                ? [
                      {
                          id: 'work',
                          label: __('Course Work', 'iarf-network'),
                          icon: 'clipboard-list',
                          href: contentLanguagePath(coursePath(course || id, 'work')),
                      },
                  ]
                : []),
            ...((learningRecord &&
                (learningRecord.tracking_visible ||
                    learningRecord.profile.credential_mode !== 'none' ||
                    Boolean(learningRecord.attendance?.length) ||
                    learningRecord.summary.certificate_status !== 'none')) ||
            (record.failed && tab === 'progress')
                ? [
                      {
                          id: 'progress',
                          label: __('My Progress', 'iarf-network'),
                          icon: 'chart-line',
                          href: contentLanguagePath(coursePath(course || id, 'progress')),
                      },
                  ]
                : []),
            ...(course?.contributors?.length
                ? [
                      {
                          id: 'contributors',
                          label: labelContributors,
                          icon: 'graduation-cap',
                          href: contentLanguagePath(coursePath(course || id, 'contributors')),
                      },
                  ]
                : []),
            ...(!course?.read_only_preview
                ? [
                      {
                          id: 'students',
                          label: __('Participants', 'iarf-network'),
                          icon: 'users',
                          href: contentLanguagePath(coursePath(course || id, 'students')),
                      },
                      {
                          id: 'discussion',
                          label: __('News & Discussion', 'iarf-network'),
                          icon: 'comments',
                          href: contentLanguagePath(coursePath(course || id, 'discussion')),
                      },
                      {
                          id: 'notifications',
                          label: __('Notifications', 'iarf-network'),
                          icon: 'bell',
                          href: contentLanguagePath(coursePath(course || id, 'notifications')),
                      },
                  ]
                : []),
        ],
        [
            contentLanguagePath,
            course,
            work.data?.has_course_work,
            work.failed,
            hasFullAccess,
            id,
            labelContent,
            labelContributors,
            learningRecord,
            record.failed,
            tab,
        ],
    );
    // An address for a tab that does not exist, or that this course does not offer you, opens
    // About instead of an empty page (lessons plan, P1b): an unknown tab, "My Progress" or
    // "Course Work" once their reads say there is nothing to show, and an empty instructors tab.
    useEffect(() => {
        if (!course || isLoading || !tab) return;
        if (tab === 'continue') {
            const target = progressTarget(course);
            navigate(
                contentLanguagePath(
                    target ? courseSessionPath(course, target) : coursePath(course, 'about'),
                ),
                { replace: true },
            );
            return;
        }
        const offered = courseTabItems.some((item) => item.id === tab);
        const gone =
            !COURSE_TABS.has(tab) ||
            (tab === 'progress' && !record.isLoading && !offered) ||
            (tab === 'work' && !work.isLoading && !offered) ||
            (tab === 'contributors' && !offered);
        if (gone)
            navigate(`${contentLanguagePath(coursePath(course, 'about'))}${location.hash}`, {
                replace: true,
            });
    }, [
        contentLanguagePath,
        course,
        courseTabItems,
        work.isLoading,
        isLoading,
        record.isLoading,
        location.hash,
        navigate,
        tab,
    ]);
    return courseTabItems;
}
