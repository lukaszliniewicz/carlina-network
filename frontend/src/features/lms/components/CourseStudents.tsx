import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import React, { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router';
import { getCourseEnrollments, updateCourseEnrollment } from '@/api';
import Icon from '../../../shared/components/Icon';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { CourseEnrollmentStatus } from '@/api';
import type { Course } from '@/types';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { interpolate } from '@/shared/i18n/interpolate';
import { courseStudentEmails } from '../utils/courseStudentEmails';
import AddParticipants from './AddParticipants';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

interface CourseStudentsProps {
    courseId: number | string;
    isInstructor: boolean;
    canAddPeople?: boolean;
    courseType: Course['type'];
}

interface EnrollmentUpdate {
    userId: number;
    status: CourseEnrollmentStatus;
}

export default function CourseStudents({
    courseId,
    isInstructor,
    canAddPeople = false,
    courseType,
}: CourseStudentsProps) {
    const queryClient = useQueryClient();
    const [copyFeedback, setCopyFeedback] = useState('');

    const studentsQuery = useQuery({
        queryKey: ['course-students', courseId],
        queryFn: () => getCourseEnrollments(courseId),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const students = studentsQuery.data ?? [];

    const updateMutation = useMutation({
        mutationFn: ({ userId, status }: EnrollmentUpdate) =>
            updateCourseEnrollment(courseId, userId, status),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['course-students', courseId] });
            toast.success(__('Participant status saved.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Failed to update participant', 'iarf-network')),
            ),
    });

    // Dropping someone, or bringing back someone who left, changes what they can do in the course,
    // so both ask first. A cancelled change leaves the select showing the saved status.
    const changeStatus = async (
        userId: number,
        current: CourseEnrollmentStatus | undefined,
        status: CourseEnrollmentStatus,
    ) => {
        const left = current === 'withdrawn' || current === 'withdrawn_completed';
        if (status === 'dropped' || left) {
            const confirmed = await confirmDialog(
                status === 'dropped'
                    ? {
                          title: __('Mark this participant as dropped?', 'iarf-network'),
                          message: __(
                              'They are removed from the course, and they cannot rejoin on their own afterwards.',
                              'iarf-network',
                          ),
                          confirmLabel: __('Mark as dropped', 'iarf-network'),
                          cancelLabel: __('Cancel', 'iarf-network'),
                          tone: 'danger',
                      }
                    : {
                          title: __('Bring this participant back?', 'iarf-network'),
                          message: __(
                              'They left this course. Changing their status here brings them back into the course.',
                              'iarf-network',
                          ),
                          confirmLabel: __('Bring back', 'iarf-network'),
                          cancelLabel: __('Cancel', 'iarf-network'),
                      },
            );
            if (!confirmed) return;
        }
        updateMutation.mutate({ userId, status });
    };

    const emails = courseStudentEmails(students);

    const handleCopyEmails = async () => {
        if (emails.length === 0) {
            toast.warning(__('No email addresses found available to copy.', 'iarf-network'));
            return;
        }

        const emailString = emails.join(', ');

        try {
            await navigator.clipboard.writeText(emailString);
            toast.success(
                sprintf(
                    /* translators: %d: number of email addresses copied from the participant list. */
                    __('Copied %d addresses of active and completed participants.', 'iarf-network'),
                    emails.length,
                ),
            );
            setCopyFeedback(__('Copied!', 'iarf-network'));
            setTimeout(() => setCopyFeedback(''), 2000);
        } catch (err) {
            console.error('Failed to copy', err);
            void promptDialog({
                title: __('Copy participant emails', 'iarf-network'),
                message: __('Copy the email addresses below.', 'iarf-network'),
                inputLabel: __('Email addresses', 'iarf-network'),
                initialValue: emailString,
            });
        }
    };

    if (studentsQuery.isLoading)
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading students...', 'iarf-network')}
            </div>
        );

    if (studentsQuery.isError)
        return (
            <LoadFailed
                query={studentsQuery}
                message={__('The participants could not be loaded.', 'iarf-network')}
            />
        );

    return (
        <div className="animate-fade-in">
            <div className="mb-6 flex flex-wrap items-center gap-3">
                <h2 className="mr-auto text-2xl font-bold text-gray-800">
                    {__('Participants', 'iarf-network')}
                </h2>
                {canAddPeople && <AddParticipants courseId={courseId} />}

                {isInstructor && students?.length > 0 && (
                    <button
                        type="button"
                        onClick={handleCopyEmails}
                        className={`flex items-center justify-center gap-2 rounded-lg border px-4 py-2 text-xs font-bold shadow-sm transition-all ${
                            copyFeedback
                                ? 'bg-green-50 text-green-700 border-green-200'
                                : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'
                        }`}
                    >
                        {copyFeedback ? (
                            <>
                                <Icon name="check" /> {copyFeedback}
                            </>
                        ) : (
                            <>
                                <Icon name="copy" />{' '}
                                {sprintf(
                                    /* translators: %d: number of email addresses the button copies. */
                                    __('Copy Emails (%d)', 'iarf-network'),
                                    emails.length,
                                )}
                            </>
                        )}
                    </button>
                )}
            </div>

            {isInstructor && students.some((one) => one.was_added && !one.user_email) && (
                <p className="mb-4 text-sm text-gray-600">
                    {__(
                        'The email address of somebody who was added is not shown to the course team. You can write to them with “Message”.',
                        'iarf-network',
                    )}
                </p>
            )}

            {students?.length === 0 && (
                <div className="text-center p-8 bg-gray-50 border border-dashed border-gray-200 rounded text-gray-500">
                    {__('No students enrolled yet.', 'iarf-network')}
                </div>
            )}

            <div className="course-participant-grid tour-participants-list">
                {students?.map((student) => (
                    <div
                        key={student.id}
                        className="flex min-w-0 flex-col gap-3 overflow-hidden rounded-lg border border-gray-200 bg-white p-4 transition-shadow hover:shadow-sm sm:flex-row sm:items-center sm:justify-between sm:gap-4"
                    >
                        <div className="flex min-w-0 flex-1 items-center gap-3 sm:gap-4">
                            <img
                                loading="lazy"
                                decoding="async"
                                src={student.avatar_url}
                                alt=""
                                className="h-12 w-12 flex-none rounded-full border border-gray-100 bg-gray-100 object-cover"
                            />
                            <div className="min-w-0 flex-1">
                                <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 font-bold text-gray-900">
                                    <Link
                                        to={`${ROOT}/members/${student.user_nicename}`}
                                        className="min-w-0 truncate hover:text-primary hover:underline"
                                    >
                                        {student.user_name}
                                    </Link>
                                    {student.is_course_instructor && (
                                        <span className="shrink-0 rounded bg-primary px-1.5 py-0.5 text-[11px] font-bold uppercase text-white">
                                            {courseType === 'series'
                                                ? __('Leader', 'iarf-network')
                                                : courseType === 'event'
                                                  ? __('Speaker', 'iarf-network')
                                                  : __('Instructor', 'iarf-network')}
                                        </span>
                                    )}
                                </div>
                                {isInstructor && (
                                    <>
                                        {student.user_email && (
                                            <div className="truncate text-xs text-gray-500">
                                                {student.user_email}
                                            </div>
                                        )}
                                        {student.date_enrolled && (
                                            <div className="text-xs text-gray-500">
                                                {sprintf(
                                                    student.was_added
                                                        ? /* translators: %s: the date the course team added the participant. */
                                                          __('Added: %s', 'iarf-network')
                                                        : /* translators: %s: the date the participant enrolled. */
                                                          __('Enrolled: %s', 'iarf-network'),
                                                    new Date(
                                                        student.date_enrolled,
                                                    ).toLocaleDateString(displayLocale()),
                                                )}
                                            </div>
                                        )}
                                    </>
                                )}
                                {String(student.user_id) !== String(settings.user_id) && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            window.dispatchEvent(
                                                new CustomEvent('open-quick-message', {
                                                    detail: { userId: student.user_id },
                                                }),
                                            )
                                        }
                                        className="mt-1 flex min-h-6 items-center gap-1.5 border-none bg-transparent p-0 text-xs font-semibold text-primary hover:underline"
                                    >
                                        <Icon name="envelope" /> {__('Message', 'iarf-network')}
                                    </button>
                                )}
                            </div>
                        </div>

                        <div className="flex w-full flex-row items-center justify-between gap-2 sm:w-auto sm:flex-col sm:items-end">
                            {isInstructor && !student.is_course_instructor && (
                                <>
                                    <div className="shrink-0 whitespace-nowrap text-xs text-gray-500">
                                        {interpolate(
                                            /* translators: <count/> is the number of completed items. */
                                            _n(
                                                '<count/> done',
                                                '<count/> done',
                                                student.progress_count || 0,
                                                'iarf-network',
                                            ),
                                            {
                                                count: (
                                                    <span className="font-bold text-primary">
                                                        {student.progress_count || 0}
                                                    </span>
                                                ),
                                            },
                                        )}
                                    </div>
                                    <select
                                        value={student.status}
                                        onChange={(e) =>
                                            void changeStatus(
                                                student.user_id,
                                                student.status,
                                                e.target.value as CourseEnrollmentStatus,
                                            )
                                        }
                                        disabled={updateMutation.isPending}
                                        className={`max-w-full shrink-0 rounded border p-1 text-xs font-bold ${
                                            student.status === 'active'
                                                ? 'bg-green-50 text-green-700 border-green-200'
                                                : student.status === 'pending'
                                                  ? 'bg-yellow-50 text-yellow-700 border-yellow-200'
                                                  : 'bg-gray-50 text-gray-700 border-gray-200'
                                        }`}
                                    >
                                        {student.status === 'withdrawn' && (
                                            <option value="withdrawn" disabled>
                                                {_x('Left', 'enrollment status', 'iarf-network')}
                                            </option>
                                        )}
                                        {student.status === 'withdrawn_completed' && (
                                            <option value="withdrawn_completed" disabled>
                                                {_x(
                                                    'Left (completed)',
                                                    'enrollment status',
                                                    'iarf-network',
                                                )}
                                            </option>
                                        )}
                                        <option value="active">
                                            {_x('Active', 'enrollment status', 'iarf-network')}
                                        </option>
                                        <option value="pending">
                                            {_x('Pending', 'enrollment status', 'iarf-network')}
                                        </option>
                                        <option value="completed">
                                            {_x('Completed', 'enrollment status', 'iarf-network')}
                                        </option>
                                        <option value="dropped">
                                            {_x('Dropped', 'enrollment status', 'iarf-network')}
                                        </option>
                                    </select>
                                </>
                            )}
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}
