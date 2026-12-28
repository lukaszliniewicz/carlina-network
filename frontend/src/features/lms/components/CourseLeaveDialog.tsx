import { useEffect, useId, useRef } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { getCourse } from '@/api/lms';
import type { Course } from '@/types';
import { releasedRecordings, recordingSummary, recordingWithheld } from '../utils/recordingPlan';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { __ } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { coursePath, courseSessionPath } from '../utils/permalinks';
import { preserveCourseContentLanguage } from '../pages/CourseView/contentLanguagePreference';
import './courseDialogs.css';

// Whole sentences per kind: "this" agrees with the noun's gender in many languages.
function leaveCopy(type: Course['type']) {
    switch (type) {
        case 'series':
            return {
                title: __('Leave this series?', 'iarf-network'),
                leave: __('Leave this series', 'iarf-network'),
                recordingsPlanned: __(
                    'Recordings are planned for this series. Check the session pages for availability.',
                    'iarf-network',
                ),
                removes: __(
                    'Leaving removes this series from My Learning and stops its participant updates and reminders. Your progress and earned certificates are kept. You can rejoin while registration is open and space is available.',
                    'iarf-network',
                ),
                rejoin: __(
                    'You’ll need to rejoin to access this series’s recordings, materials and discussion.',
                    'iarf-network',
                ),
            };
        case 'webinar':
            return {
                title: __('Leave this webinar?', 'iarf-network'),
                leave: __('Leave this webinar', 'iarf-network'),
                recordingsPlanned: __(
                    'Recordings are planned for this webinar. Check the session pages for availability.',
                    'iarf-network',
                ),
                removes: __(
                    'Leaving removes this webinar from My Learning and stops its participant updates and reminders. Your progress and earned certificates are kept. You can rejoin while registration is open and space is available.',
                    'iarf-network',
                ),
                rejoin: __(
                    'You’ll need to rejoin to access this webinar’s recordings, materials and discussion.',
                    'iarf-network',
                ),
            };
        case 'event':
            return {
                title: __('Leave this event?', 'iarf-network'),
                leave: __('Leave this event', 'iarf-network'),
                recordingsPlanned: __(
                    'Recordings are planned for this event. Check the session pages for availability.',
                    'iarf-network',
                ),
                removes: __(
                    'Leaving removes this event from My Learning and stops its participant updates and reminders. Your progress and earned certificates are kept. You can rejoin while registration is open and space is available.',
                    'iarf-network',
                ),
                rejoin: __(
                    'You’ll need to rejoin to access this event’s recordings, materials and discussion.',
                    'iarf-network',
                ),
            };
        default:
            return {
                title: __('Leave this course?', 'iarf-network'),
                leave: __('Leave this course', 'iarf-network'),
                recordingsPlanned: __(
                    'Recordings are planned for this course. Check the session pages for availability.',
                    'iarf-network',
                ),
                removes: __(
                    'Leaving removes this course from My Learning and stops its participant updates and reminders. Your progress and earned certificates are kept. You can rejoin while registration is open and space is available.',
                    'iarf-network',
                ),
                rejoin: __(
                    'You’ll need to rejoin to access this course’s recordings, materials and discussion.',
                    'iarf-network',
                ),
            };
    }
}

export default function LeaveDialog({
    course,
    search,
    pending,
    onClose,
    onLeave,
}: {
    course: Course;
    search: string;
    pending: boolean;
    onClose: () => void;
    onLeave: () => void;
}) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const stayRef = useRef<HTMLButtonElement>(null);
    const titleId = useId();
    const descriptionId = useId();
    const language = new URLSearchParams(search).get('lang') || undefined;
    const { data: detail } = useQuery({
        queryKey: ['lms-course-participation', course.id, language],
        queryFn: () => getCourse(course.id, language),
        staleTime: 0,
        retry: false,
    });
    const recording = releasedRecordings(detail || course)[0];
    const summary = recordingSummary(detail || course);
    // A released recording that a locked unit withholds: the dialog does not call it planned.
    const withheld =
        !recording && ((detail || course).syllabus ?? []).some((row) => recordingWithheld(row));
    const hasLeaderAccess = Boolean(course.is_instructor || course.capabilities?.can_manage_course);
    const copy = leaveCopy(course.type);

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        const dialog = dialogRef.current;
        dialog?.showModal();
        stayRef.current?.focus();
        return () => {
            dialog?.close();
            if (previousFocus?.isConnected) previousFocus.focus();
        };
    }, []);

    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                className="course-dialog course-leave-dialog"
                aria-labelledby={titleId}
                aria-describedby={descriptionId}
                onCancel={(event) => {
                    event.preventDefault();
                    if (!pending) onClose();
                }}
            >
                <header className="border-b px-5 py-4 sm:px-6">
                    <h2 id={titleId} className="text-lg font-bold">
                        {copy.title}
                    </h2>
                    <p className="mt-1 text-sm text-gray-500">{course.title}</p>
                </header>
                <div id={descriptionId} className="space-y-4 px-5 py-5 text-sm leading-6 sm:px-6">
                    <div className="course-dialog-note rounded-xl border px-4 py-3">
                        <p>
                            {interpolate(
                                __(
                                    '<strong>Missed a session? There’s no need to leave.</strong> You’re welcome to stay registered, even if you can’t attend every session.',
                                    'iarf-network',
                                ),
                                { strong: <strong /> },
                            )}
                        </p>
                        {!recording && !withheld && summary.planned > 0 && (
                            <p className="mt-2">
                                {summary.planned === summary.total
                                    ? copy.recordingsPlanned
                                    : __(
                                          'Recordings are planned for some sessions. Check the session pages for availability.',
                                          'iarf-network',
                                      )}
                            </p>
                        )}
                        {recording && (
                            <p className="mt-2">
                                {__(
                                    'You can catch up with available recordings at your own pace.',
                                    'iarf-network',
                                )}{' '}
                                <Link
                                    to={preserveCourseContentLanguage(
                                        courseSessionPath(detail || course, recording),
                                        search,
                                    )}
                                    onClick={onClose}
                                >
                                    {__('View recordings', 'iarf-network')}
                                </Link>
                            </p>
                        )}
                    </div>
                    <p>{copy.removes}</p>
                    {course.access_mode === 'enrollment' && !hasLeaderAccess && (
                        <p>{copy.rejoin}</p>
                    )}
                    {hasLeaderAccess && (
                        <p>
                            {__(
                                'Any separate course-leader access and notifications will remain.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    <p>
                        {interpolate(
                            __(
                                'Just want fewer emails? <link>Change notification settings</link> while staying registered.',
                                'iarf-network',
                            ),
                            {
                                link: (
                                    <Link
                                        to={preserveCourseContentLanguage(
                                            coursePath(course, 'notifications'),
                                            search,
                                        )}
                                        onClick={onClose}
                                    />
                                ),
                            },
                        )}
                    </p>
                </div>
                <footer className="flex flex-wrap justify-end gap-2 border-t px-5 py-4 sm:px-6">
                    <button
                        ref={stayRef}
                        type="button"
                        className="course-dialog-primary rounded-lg px-4 py-2 font-bold"
                        disabled={pending}
                        onClick={onClose}
                    >
                        {__('Stay registered', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        className="course-dialog-button rounded-lg border px-4 py-2"
                        disabled={pending}
                        onClick={onLeave}
                    >
                        {pending ? __('Leaving…', 'iarf-network') : copy.leave}
                    </button>
                </footer>
            </dialog>
        </ScopedPortal>
    );
}
