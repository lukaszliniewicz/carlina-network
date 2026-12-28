import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { Link } from 'react-router';
import type { ContentLanguage, Course, CourseSyllabusItem } from '@/types';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import MediaTrackMatrix from '../pages/CourseWizard/components/MediaTrackMatrix';
import { courseManagementPath } from '../utils/permalinks';

type Props = {
    course: Course;
    session: CourseSyllabusItem;
    languages: ContentLanguage[];
    onClose: () => void;
};

export default function CourseRecordingDialog({ course, session, languages, onClose }: Props) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const [revision, setRevision] = useState(Number(course.content_revision || 0));
    const [busy, setBusy] = useState(false);
    const [leaveAsked, setLeaveAsked] = useState(false);
    const questionId = useId();
    // Once nothing is being sent, the question has nothing left to protect and goes away.
    const reportBusy = useCallback((value: boolean) => {
        setBusy(value);
        if (!value) setLeaveAsked(false);
    }, []);
    // Closing while media is still being sent asks first. The question sits inside this dialog:
    // its native modal is in the top layer, above the shared prompt, which could not be clicked.
    // "Leave anyway" closes the editor, which cancels the send.
    const requestClose = () => {
        if (busy) setLeaveAsked(true);
        else onClose();
    };
    useDocumentScrollLock();
    useEffect(() => {
        const dialog = dialogRef.current;
        dialog?.showModal();
        return () => dialog?.close();
    }, []);
    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                aria-labelledby={titleId}
                onCancel={(event) => {
                    event.preventDefault();
                    requestClose();
                }}
                className="fixed inset-0 m-auto max-h-[calc(100dvh-24px)] w-[calc(100vw-24px)] max-w-3xl overflow-y-auto rounded-2xl border border-gray-200 bg-white p-0 text-gray-900 shadow-2xl backdrop:bg-slate-950/60"
            >
                <header className="flex items-start justify-between gap-3 border-b border-gray-100 px-5 py-4">
                    <div>
                        <h2 id={titleId} className="m-0 text-lg font-bold">
                            {__('Session recording', 'iarf-network')}
                        </h2>
                        <p className="mb-0 mt-1 text-sm text-gray-600">{session.title}</p>
                    </div>
                    <button
                        type="button"
                        onClick={requestClose}
                        aria-label={__('Close recording editor', 'iarf-network')}
                        className="rounded-lg p-2 text-gray-500 hover:bg-gray-100"
                    >
                        <Icon name="xmark" />
                    </button>
                </header>
                <div className="space-y-4 p-5">
                    {leaveAsked && (
                        <div
                            role="alert"
                            aria-labelledby={questionId}
                            className="rounded-xl border border-red-200 bg-red-50 p-4"
                        >
                            <p id={questionId} className="m-0 text-sm font-bold text-red-950">
                                {__('Leave while the media is being saved?', 'iarf-network')}
                            </p>
                            <p className="mb-0 mt-1 text-sm leading-6 text-red-900">
                                {__(
                                    'The file or change is still being sent. Leaving now may stop it.',
                                    'iarf-network',
                                )}
                            </p>
                            <div className="mt-3 flex flex-wrap justify-end gap-2">
                                <button
                                    type="button"
                                    autoFocus
                                    onClick={() => setLeaveAsked(false)}
                                    className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-100"
                                >
                                    {__('Stay here', 'iarf-network')}
                                </button>
                                <button
                                    type="button"
                                    onClick={onClose}
                                    className="rounded-lg bg-red-600 px-4 py-2 text-sm font-bold text-white hover:bg-red-700"
                                >
                                    {__('Leave anyway', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                    )}
                    <p className="m-0 rounded-xl bg-blue-50 px-4 py-3 text-sm leading-6 text-blue-950">
                        {__(
                            'You are editing the course draft. Learners keep the published recording until you review and publish your changes.',
                            'iarf-network',
                        )}
                    </p>
                    <MediaTrackMatrix
                        course={course}
                        entityType="syllabus"
                        entityId={Number(session.id)}
                        expectedRevision={revision}
                        onRevisionChange={setRevision}
                        defaultLanguage={course.source_language || 'en'}
                        languages={languages}
                        entityTitle={session.title}
                        entityDescription={session.description}
                        initialRole="main"
                        canManageMedia={Boolean(course.capabilities?.can_manage_course)}
                        onBusyChange={reportBusy}
                    />
                </div>
                <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 bg-gray-50 px-5 py-4">
                    {busy ? (
                        <span role="status" className="text-sm text-gray-600">
                            {__('Saving recording…', 'iarf-network')}
                        </span>
                    ) : (
                        <Link
                            to={courseManagementPath(course)}
                            onClick={onClose}
                            className="text-sm font-bold text-primary hover:underline"
                        >
                            {__('Review and publish course changes', 'iarf-network')}
                        </Link>
                    )}
                    <button
                        type="button"
                        onClick={requestClose}
                        className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold"
                    >
                        {__('Done', 'iarf-network')}
                    </button>
                </footer>
            </dialog>
        </ScopedPortal>
    );
}
