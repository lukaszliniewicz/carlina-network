import { lazy, Suspense, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { leaveCourse } from '@/api/lms';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { courseDetailQueryScope } from '../query/courseQueryScopes';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import './courseParticipation.css';

const LeaveDialog = lazy(() => loadChunkWithRecovery(() => import('./CourseLeaveDialog')));

// Whole sentences per kind: "this" agrees with the noun's gender in many languages.
const leaveCopy = (type: Course['type']) => {
    switch (type) {
        case 'series':
            return {
                leave: __('Leave this series', 'iarf-network'),
                left: __('You have left this series.', 'iarf-network'),
            };
        case 'webinar':
            return {
                leave: __('Leave this webinar', 'iarf-network'),
                left: __('You have left this webinar.', 'iarf-network'),
            };
        case 'event':
            return {
                leave: __('Leave this event', 'iarf-network'),
                left: __('You have left this event.', 'iarf-network'),
            };
        default:
            return {
                leave: __('Leave this course', 'iarf-network'),
                left: __('You have left this course.', 'iarf-network'),
            };
    }
};

/**
 * Leave the course, after a confirmation. `link` is the course header's quiet text link beside
 * "Registered" (lessons plan, decision 20); the catalogue keeps the outlined button.
 */
export default function CourseLeaveButton({
    course,
    search = '',
    compact = false,
    variant = 'button',
    onLeft,
}: {
    course: Course;
    search?: string;
    compact?: boolean;
    variant?: 'button' | 'link';
    onLeft?: () => void;
}) {
    const [open, setOpen] = useState(false);
    const queryClient = useQueryClient();
    const mutation = useMutation({
        mutationFn: () => leaveCourse(course.id),
        onSuccess: async () => {
            setOpen(false);
            onLeft?.();
            toast.success(leaveCopy(course.type).left);
            queryClient.removeQueries({
                predicate: (query) =>
                    ['lms-course-work', 'lms-learning-record', 'lms-course-participation'].includes(
                        String(query.queryKey[0]),
                    ) && String(query.queryKey[1]) === String(course.id),
            });
            await Promise.allSettled([
                queryClient.resetQueries(courseDetailQueryScope(Number(course.id), course.slug)),
                queryClient.invalidateQueries({ queryKey: ['lms-courses'] }),
                queryClient.invalidateQueries({ queryKey: ['course-students', course.id] }),
                queryClient.invalidateQueries({
                    queryKey: ['lms-learning-participants', course.id],
                }),
                queryClient.invalidateQueries({
                    queryKey: ['lms-learning-participant', course.id],
                }),
                queryClient.invalidateQueries({ queryKey: ['lms-learning-summary', course.id] }),
                queryClient.invalidateQueries({ queryKey: ['personal-calendar'] }),
            ]);
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Could not leave. Please try again.', 'iarf-network')),
            ),
    });
    if (!course.capabilities?.can_leave || course.read_only_preview) return null;
    return (
        <>
            <button
                type="button"
                className={variant === 'link' ? 'course-leave-link' : 'course-leave-button'}
                aria-label={sprintf(
                    /* translators: %s: the course title. */
                    __('Leave %s', 'iarf-network'),
                    course.title,
                )}
                disabled={mutation.isPending}
                onClick={() => setOpen(true)}
            >
                {!compact && variant === 'button' && <Icon name="arrow-right-from-bracket" />}
                {compact ? __('Leave', 'iarf-network') : leaveCopy(course.type).leave}
            </button>
            {open && (
                <Suspense fallback={<span role="status">{__('Opening…', 'iarf-network')}</span>}>
                    <LeaveDialog
                        course={course}
                        search={search}
                        pending={mutation.isPending}
                        onClose={() => {
                            if (!mutation.isPending) setOpen(false);
                        }}
                        onLeave={() => mutation.mutate()}
                    />
                </Suspense>
            )}
        </>
    );
}
