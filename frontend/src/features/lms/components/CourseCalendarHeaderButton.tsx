import { Suspense, lazy, useState } from 'react';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { courseHasUpcomingSessions } from '../utils/courseCalendarExport';

const CourseCalendarDialog = lazy(() => import('./CourseCalendarDialog'));

/**
 * Header "Add to calendar" action for CourseView. Visible to every viewer of
 * a published course with scheduled future dates, independent of full
 * content access. Uses the already loaded authorized course DTO; the dialog
 * recomputes upcoming sessions at open.
 */
export default function CourseCalendarHeaderButton({
    course,
    compact = false,
}: {
    course: Course;
    compact?: boolean;
}) {
    const [open, setOpen] = useState(false);
    if (!course || course.status !== 'published' || !courseHasUpcomingSessions(course)) return null;

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                aria-label={__('Add to calendar', 'iarf-network')}
                title={__('Add to calendar', 'iarf-network')}
                aria-haspopup="dialog"
                className={
                    compact
                        ? 'course-utility-button course-utility-button--worded'
                        : 'flex h-10 w-10 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white p-0 text-xs font-bold text-gray-700 shadow-sm transition-colors hover:bg-gray-50 sm:w-auto sm:px-4'
                }
            >
                <Icon name="calendar-plus" />{' '}
                <span aria-hidden="true" className={compact ? undefined : 'hidden sm:inline'}>
                    {__('Add to calendar', 'iarf-network')}
                </span>
            </button>
            {open && (
                <Suspense fallback={null}>
                    <CourseCalendarDialog course={course} onClose={() => setOpen(false)} />
                </Suspense>
            )}
        </>
    );
}
