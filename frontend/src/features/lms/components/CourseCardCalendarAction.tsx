import { Suspense, lazy, useState } from 'react';
import { getCourse } from '@/api/lms';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { cardHasFutureDate } from '../utils/courseCalendarExport';
import { courseCatalogueGroup } from '../pages/CourseCatalog/catalogueLayout';

const CourseCalendarDialog = lazy(() => import('./CourseCalendarDialog'));

type Props = {
    course: Course;
    language?: string;
};

type FetchState = 'closed' | 'loading' | 'error' | 'open';

/**
 * Compact calendar action for catalogue cards. Cards only carry thin date
 * summaries, so visibility uses those and nothing is fetched on render. The
 * full authorized syllabus is fetched once via the canonical `getCourse`
 * API when the viewer explicitly opens the dialog.
 */
export default function CourseCardCalendarAction({ course, language }: Props) {
    const [state, setState] = useState<FetchState>('closed');
    const [fullCourse, setFullCourse] = useState<Course | null>(null);

    if (
        !course ||
        course.status !== 'published' ||
        course.type === 'self-paced' ||
        courseCatalogueGroup(course) === 'past' ||
        !cardHasFutureDate(course)
    ) {
        return null;
    }

    const load = () => {
        setState('loading');
        getCourse(course.slug || course.id, language || undefined)
            .then((loaded) => {
                setFullCourse(loaded);
                setState('open');
            })
            .catch((error: unknown) => {
                setState('error');
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Calendar details could not be loaded.', 'iarf-network'),
                    ),
                );
            });
    };

    return (
        <>
            <button
                type="button"
                onClick={state === 'error' ? load : state === 'closed' ? load : undefined}
                disabled={state === 'loading'}
                aria-label={
                    state === 'error'
                        ? __('Retry loading calendar details', 'iarf-network')
                        : __('Add to calendar', 'iarf-network')
                }
                title={
                    state === 'error'
                        ? __('Retry loading calendar details', 'iarf-network')
                        : __('Add to calendar', 'iarf-network')
                }
                aria-haspopup="dialog"
                aria-busy={state === 'loading'}
                className={`flex h-11 w-11 flex-none items-center justify-center rounded border border-gray-200 font-bold transition-colors ${
                    state === 'error'
                        ? 'bg-red-50 text-red-700 hover:bg-red-100'
                        : 'bg-gray-50 text-gray-700 hover:bg-gray-100'
                } disabled:opacity-60`}
            >
                <Icon
                    name={
                        state === 'loading'
                            ? 'spinner'
                            : state === 'error'
                              ? 'rotate-right'
                              : 'calendar-plus'
                    }
                    className={state === 'loading' ? 'animate-spin' : ''}
                />
            </button>
            {state === 'open' && fullCourse && (
                <Suspense fallback={null}>
                    <CourseCalendarDialog course={fullCourse} onClose={() => setState('closed')} />
                </Suspense>
            )}
        </>
    );
}
