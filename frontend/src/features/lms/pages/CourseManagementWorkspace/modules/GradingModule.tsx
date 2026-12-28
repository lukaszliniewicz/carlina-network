import { useCallback, useEffect, useRef, useState } from 'react';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { getGradingAttempt, getGradingQueue } from '@/api';
import type { Course } from '@/types';
import { confirmDialog } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { EmptyState, Notice, SectionHeading } from '../components/WorkspacePrimitives';
import { formatDateTime } from '../components/workspaceFormatters';
import GradingAttemptEditor from './GradingAttemptEditor';
import { statusClass, statusLabel } from './gradingFormatters';
import type { GradingAttempt, QueueItem } from './gradingTypes';

type QueuePage = { items: QueueItem[]; next_cursor: string | null };

export default function GradingModule({
    course,
    onDirtyChange,
}: {
    course: Course;
    onDirtyChange?: (dirty: boolean) => void;
}) {
    const [status, setStatus] = useState('needs_grading');
    const [selectedId, setSelectedId] = useState(0);
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState(false);
    const [selecting, setSelecting] = useState(false);
    const commandBusyRef = useRef(false);
    const selectionPendingRef = useRef(false);
    const aliveRef = useRef(true);
    const reportBusy = useCallback((value: boolean) => {
        commandBusyRef.current = value;
        setBusy(value);
    }, []);
    useEffect(() => {
        aliveRef.current = true;
        return () => {
            aliveRef.current = false;
        };
    }, []);
    useEffect(() => {
        onDirtyChange?.(dirty || busy || selecting);
        return () => onDirtyChange?.(false);
    }, [dirty, busy, selecting, onDirtyChange]);
    const queueQuery = useInfiniteQuery({
        queryKey: ['lms-grading-queue', course.id, status],
        queryFn: ({ pageParam }): Promise<QueuePage> =>
            getGradingQueue(course.id, {
                status: status || undefined,
                per_page: 100,
                cursor: pageParam || undefined,
            }),
        initialPageParam: '',
        getNextPageParam: (lastPage) => lastPage.next_cursor || undefined,
        staleTime: 10_000,
    });
    // An attempt still in progress is the learner's to finish, so the queue leaves it out.
    const queueRows = (queueQuery.data?.pages ?? [])
        .flatMap((page) => page.items)
        .filter((row) => row.status !== 'in_progress');
    const attemptQuery = useQuery<GradingAttempt>({
        queryKey: ['lms-grading-attempt', course.id, selectedId],
        queryFn: () => getGradingAttempt(course.id, selectedId),
        enabled: selectedId > 0,
        staleTime: 10_000,
    });
    const changeSelection = async (nextId: number, nextStatus = status) => {
        if (
            commandBusyRef.current ||
            selectionPendingRef.current ||
            (nextId === selectedId && nextStatus === status)
        )
            return;
        selectionPendingRef.current = true;
        setSelecting(true);
        try {
            if (
                dirty &&
                !(await confirmDialog({
                    title: __('Discard unsaved grading?', 'iarf-network'),
                    message: __(
                        'Save or finalise this review before selecting another attempt or queue.',
                        'iarf-network',
                    ),
                    confirmLabel: __('Discard grading changes', 'iarf-network'),
                    cancelLabel: __('Keep editing', 'iarf-network'),
                    tone: 'danger',
                }))
            )
                return;
            if (!aliveRef.current) return;
            setDirty(false);
            setStatus(nextStatus);
            setSelectedId(nextId);
        } finally {
            selectionPendingRef.current = false;
            if (aliveRef.current) setSelecting(false);
        }
    };
    return (
        <div>
            <SectionHeading
                title={__('Grading and review', 'iarf-network')}
                description={__(
                    'Read what participants have handed in and give each a result: points, or pass or fail, depending on the activity. Participants see the result once you finalise it, and your comments once you return it.',
                    'iarf-network',
                )}
            />
            <div className="grid grid-cols-1 min-h-[650px] gap-5 xl:grid-cols-[300px_minmax(0,1fr)]">
                <aside className="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                    <div className="border-b border-gray-200 p-4">
                        <label className="text-xs font-bold uppercase tracking-wide text-gray-500">
                            {__('Queue', 'iarf-network')}
                            <select
                                disabled={busy || selecting}
                                value={status}
                                onChange={(event) => void changeSelection(0, event.target.value)}
                                className="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm normal-case tracking-normal"
                            >
                                <option value="needs_grading">
                                    {__('Needs grading', 'iarf-network')}
                                </option>
                                <option value="submitted">{__('Submitted', 'iarf-network')}</option>
                                <option value="auto_graded">
                                    {__('Auto graded', 'iarf-network')}
                                </option>
                                <option value="graded">{__('Finalised', 'iarf-network')}</option>
                                <option value="returned">{__('Returned', 'iarf-network')}</option>
                                <option value="reopened">{__('Reopened', 'iarf-network')}</option>
                                <option value="">{__('All attempts', 'iarf-network')}</option>
                            </select>
                        </label>
                        {!!queueRows.length && (
                            <p className="mt-2 text-xs text-gray-500">
                                {sprintf(
                                    /* translators: %s: the number of attempts listed in the queue. */
                                    _n(
                                        'Showing %s attempt',
                                        'Showing %s attempts',
                                        queueRows.length,
                                        'iarf-network',
                                    ),
                                    queueRows.length,
                                )}
                            </p>
                        )}
                    </div>
                    <div className="max-h-[620px] overflow-y-auto p-2">
                        {queueQuery.isLoading && (
                            <div className="h-48 animate-pulse rounded-xl bg-gray-100" />
                        )}
                        {queueQuery.isLoadingError && <LoadFailed query={queueQuery} />}
                        {queueRows.map((row) => (
                            <button
                                key={row.id}
                                type="button"
                                disabled={busy || selecting}
                                onClick={() => void changeSelection(row.id)}
                                className={`mb-1 w-full rounded-xl p-3 text-left ${selectedId === row.id ? 'bg-blue-50 ring-1 ring-blue-200' : 'hover:bg-gray-50'}`}
                            >
                                <span className="block truncate text-sm font-bold text-gray-900">
                                    {row.display_name ||
                                        __('Protected participant', 'iarf-network')}
                                </span>
                                <span className="mt-1 block truncate text-xs text-gray-500">
                                    {row.title}
                                </span>
                                <span className="mt-2 flex items-center justify-between gap-2">
                                    <span
                                        className={`rounded-full px-2 py-0.5 text-[11px] font-bold uppercase ${statusClass(row.status)}`}
                                    >
                                        {statusLabel(row.status)}
                                    </span>
                                    <span className="text-xs text-gray-500">
                                        {formatDateTime(row.submitted_at)}
                                    </span>
                                </span>
                            </button>
                        ))}
                        {queueQuery.hasNextPage && (
                            <button
                                type="button"
                                disabled={queueQuery.isFetchingNextPage}
                                onClick={() => void queueQuery.fetchNextPage()}
                                className="mb-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm font-bold text-gray-700 disabled:opacity-50"
                            >
                                {__('Load more', 'iarf-network')}
                            </button>
                        )}
                        {queueQuery.isFetchNextPageError && <LoadFailed query={queueQuery} />}
                        {queueQuery.isSuccess && !queueRows.length && (
                            <div className="p-3">
                                <EmptyState
                                    icon="check-circle"
                                    title={__('Queue is clear', 'iarf-network')}
                                    description={__(
                                        'No attempts match this status.',
                                        'iarf-network',
                                    )}
                                />
                            </div>
                        )}
                    </div>
                </aside>
                <main className="min-w-0">
                    {!selectedId && (
                        <EmptyState
                            icon="clipboard-list"
                            title={__('Choose an attempt', 'iarf-network')}
                            description={__(
                                'Choose somebody’s work from the list to read it with the questions they were given.',
                                'iarf-network',
                            )}
                        />
                    )}
                    {attemptQuery.isLoading && (
                        <div className="h-96 animate-pulse rounded-2xl bg-gray-100" />
                    )}
                    {attemptQuery.isError && (
                        <Notice
                            tone="red"
                            title={__('The attempt could not be loaded.', 'iarf-network')}
                        >
                            {__(
                                'Private grading records require the course grading capability.',
                                'iarf-network',
                            )}
                        </Notice>
                    )}
                    {attemptQuery.data && (
                        <GradingAttemptEditor
                            key={`${course.id}:${attemptQuery.data.id}`}
                            courseId={course.id}
                            source={attemptQuery.data}
                            onDirtyChange={setDirty}
                            onBusyChange={reportBusy}
                        />
                    )}
                </main>
            </div>
        </div>
    );
}
