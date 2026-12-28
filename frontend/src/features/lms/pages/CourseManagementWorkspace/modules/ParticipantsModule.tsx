import { useMemo, useState } from 'react';
import { useInfiniteQuery } from '@tanstack/react-query';
import { getLearningParticipants, type LearningParticipant } from '@/api';
import type { Course } from '@/types';
import AddParticipants from '@/features/lms/components/AddParticipants';
import Icon from '@/shared/components/Icon';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import TextField from '@/shared/components/ui/TextField';
import { toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { csvCell, csvFile } from '@/shared/utils/csvCell';
import { statusTone } from '../components/statusTone';
import { EmptyState, MetricCard, SectionHeading } from '../components/WorkspacePrimitives';
import { formatDateTime, formatDuration } from '../components/workspaceFormatters';
import ParticipantDrawer from './ParticipantDrawer';

type ParticipantsPage = {
    items: LearningParticipant[];
    next_cursor: string | null;
    has_more: boolean;
};

const csvHeadings = [
    'participant',
    'email',
    'enrollment_status',
    'progress_percent',
    'active_learning_seconds',
    'video_active_seconds',
    'video_unique_seconds',
    'live_minutes_attended',
    'assessments_passed',
    'assessments_required',
    'assignments_submitted',
    'assignments_graded',
    'completion_status',
    'certificate_status',
    'last_activity_at',
];

// The filters, sort and direction the server reads. The server sorts a column from its largest
// value down unless told otherwise, so names are asked for A to Z.
const listParams = (query: string, progressBand: string, sort: string) => ({
    query: query || undefined,
    progress_band: progressBand || undefined,
    sort,
    direction: sort === 'name' ? 'asc' : undefined,
});

function downloadCsv(course: Course, rows: LearningParticipant[]) {
    const csv = csvFile([
        csvHeadings.join(','),
        ...rows.map((item) =>
            [
                item.display_name,
                item.email,
                item.enrollment_status,
                item.progress_percent,
                item.active_learning_seconds,
                item.video_active_seconds,
                item.video_unique_seconds,
                item.live_minutes_attended,
                item.assessments_passed,
                item.assessments_required,
                item.assignments_submitted,
                item.assignments_graded,
                item.completion_status,
                item.certificate_status,
                item.last_activity_at,
            ]
                .map(csvCell)
                .join(','),
        ),
    ]);
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = `${course.slug || `course-${course.id}`}-participants.csv`;
    anchor.click();
    URL.revokeObjectURL(url);
}

function ProgressBar({ value }: { value: number }) {
    const safe = Math.max(0, Math.min(100, Number(value || 0)));
    return (
        <div className="min-w-28">
            <div className="flex items-center justify-between gap-2 text-xs font-semibold text-gray-500">
                <span>{Math.round(safe)}%</span>
                <span>
                    {safe >= 100 ? __('Complete', 'iarf-network') : __('Progress', 'iarf-network')}
                </span>
            </div>
            <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-gray-100">
                <div className="h-full rounded-full bg-primary" style={{ width: `${safe}%` }} />
            </div>
        </div>
    );
}

export default function ParticipantsModule({
    course,
    capabilities,
}: {
    course: Course;
    capabilities: Record<string, boolean | string[]>;
}) {
    const [query, setQuery] = useState('');
    const [progressBand, setProgressBand] = useState('');
    const [sort, setSort] = useState('last_activity');
    const [selected, setSelected] = useState<LearningParticipant | null>(null);
    const [exporting, setExporting] = useState(false);
    const participantsQuery = useInfiniteQuery({
        queryKey: ['lms-learning-participants', course.id, query, progressBand, sort],
        queryFn: ({ pageParam }): Promise<ParticipantsPage> =>
            getLearningParticipants(course.id, {
                ...listParams(query, progressBand, sort),
                per_page: 100,
                cursor: pageParam || undefined,
            }),
        initialPageParam: '',
        getNextPageParam: (lastPage) => lastPage.next_cursor || undefined,
        staleTime: 15_000,
    });
    const items = useMemo(
        () => (participantsQuery.data?.pages ?? []).flatMap((page) => page.items),
        [participantsQuery.data],
    );
    const totals = useMemo(
        () => ({
            active: items.filter((item) => item.enrollment_status === 'active').length,
            complete: items.filter((item) => item.completion_status === 'completed').length,
            video: items.reduce((sum, item) => sum + item.video_unique_seconds, 0),
            grading: items.reduce(
                (sum, item) =>
                    sum + Math.max(0, item.assignments_submitted - item.assignments_graded),
                0,
            ),
        }),
        [items],
    );
    const identityVisible = capabilities.can_view_participant_identity === true;

    // Every page of the current filters, so that the export holds the whole list.
    const collectParticipants = async () => {
        const rows: LearningParticipant[] = [];
        const seen = new Set<string>();
        let cursor: string | null = null;
        do {
            const page: ParticipantsPage = await getLearningParticipants(course.id, {
                ...listParams(query, progressBand, sort),
                per_page: 100,
                cursor: cursor ?? undefined,
            });
            rows.push(...page.items);
            cursor = page.next_cursor;
            if (cursor) {
                if (seen.has(cursor)) break;
                seen.add(cursor);
            }
        } while (cursor);
        return rows;
    };

    const exportCurrent = async () => {
        setExporting(true);
        try {
            downloadCsv(course, await collectParticipants());
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The export could not be prepared. Try again.', 'iarf-network'),
                ),
            );
        } finally {
            setExporting(false);
        }
    };

    return (
        <div>
            <SectionHeading
                title={__('Participants', 'iarf-network')}
                description={__(
                    'Who takes part, how far they have come, and which sessions they attended.',
                    'iarf-network',
                )}
                actions={
                    <>
                        {capabilities.can_add_participants === true && (
                            <AddParticipants courseId={course.id} />
                        )}
                        {capabilities.can_export_learning_data === true && (
                            <button
                                type="button"
                                onClick={() => void exportCurrent()}
                                disabled={!items.length || exporting}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 disabled:opacity-50"
                            >
                                <Icon name="download" />{' '}
                                {exporting
                                    ? __('Preparing export…', 'iarf-network')
                                    : __('Export current view', 'iarf-network')}
                            </button>
                        )}
                    </>
                }
            />
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <MetricCard
                    label={__('Participants shown', 'iarf-network')}
                    value={items.length}
                    detail={sprintf(
                        _n(
                            '%d active enrolments',
                            '%d active enrolments',
                            totals.active,
                            'iarf-network',
                        ),
                        totals.active,
                    )}
                    icon="users"
                />
                <MetricCard
                    label={__('Completed', 'iarf-network')}
                    value={totals.complete}
                    detail={__('Of the participants shown', 'iarf-network')}
                    icon="check-circle"
                    tone="green"
                />
                <MetricCard
                    label={__('Recordings watched', 'iarf-network')}
                    value={formatDuration(totals.video)}
                    detail={__(
                        'By the participants shown together, repeats left out',
                        'iarf-network',
                    )}
                    icon="film"
                    tone="violet"
                />
                <MetricCard
                    label={__('Needs grading', 'iarf-network')}
                    value={totals.grading}
                    detail={__('Assignments of the participants shown', 'iarf-network')}
                    icon="clipboard-list"
                    tone={totals.grading ? 'amber' : 'gray'}
                />
            </div>

            <div className="mt-5 flex flex-wrap gap-3 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm">
                <label className="min-w-56 flex-1 text-xs font-bold uppercase tracking-wide text-gray-500">
                    <span className="sr-only">{__('Search participants', 'iarf-network')}</span>
                    <TextField
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        disabled={!identityVisible}
                        placeholder={
                            identityVisible
                                ? __('Search name or email', 'iarf-network')
                                : __('Identity search unavailable', 'iarf-network')
                        }
                        icon="search"
                        className="font-normal normal-case tracking-normal disabled:bg-gray-100"
                    />
                </label>
                <select
                    value={progressBand}
                    onChange={(event) => setProgressBand(event.target.value)}
                    className="rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm"
                >
                    <option value="">{__('All progress', 'iarf-network')}</option>
                    <option value="not_started">{__('Not started', 'iarf-network')}</option>
                    <option value="in_progress">{__('In progress', 'iarf-network')}</option>
                    <option value="complete">{__('Complete', 'iarf-network')}</option>
                </select>
                <select
                    value={sort}
                    onChange={(event) => setSort(event.target.value)}
                    className="rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm"
                >
                    <option value="last_activity">{__('Recent activity', 'iarf-network')}</option>
                    <option value="progress">{__('Progress', 'iarf-network')}</option>
                    {identityVisible && <option value="name">{__('Name', 'iarf-network')}</option>}
                    <option value="enrolled">{__('Enrolment date', 'iarf-network')}</option>
                </select>
            </div>

            <div className="mt-5 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                {participantsQuery.isLoading && <div className="h-80 animate-pulse bg-gray-100" />}
                {participantsQuery.isLoadingError && (
                    <LoadFailed
                        query={participantsQuery}
                        message={__(
                            'The participant statistics could not be loaded.',
                            'iarf-network',
                        )}
                    />
                )}
                {participantsQuery.isSuccess && !items.length && (
                    <div className="p-5">
                        <EmptyState
                            icon="users"
                            title={__('No participant records match', 'iarf-network')}
                            description={__(
                                'People appear here when they join the course. If you expected somebody, clear the filters.',
                                'iarf-network',
                            )}
                        />
                    </div>
                )}
                {!!items.length && (
                    <div className="overflow-x-auto">
                        <table className="min-w-[1050px] w-full text-left text-sm">
                            <thead className="bg-gray-50 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                <tr>
                                    <th className="px-4 py-3">
                                        {__('Participant', 'iarf-network')}
                                    </th>
                                    <th className="px-4 py-3">{__('Progress', 'iarf-network')}</th>
                                    <th className="px-4 py-3">
                                        {__('Learning time', 'iarf-network')}
                                    </th>
                                    <th className="px-4 py-3">{__('Video', 'iarf-network')}</th>
                                    <th className="px-4 py-3">
                                        {__('Attendance', 'iarf-network')}
                                    </th>
                                    <th className="px-4 py-3">
                                        {__('Assessments', 'iarf-network')}
                                    </th>
                                    <th className="px-4 py-3">{__('Outcome', 'iarf-network')}</th>
                                    <th className="px-4 py-3">
                                        {__('Last activity', 'iarf-network')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {items.map((item) => (
                                    <tr
                                        key={item.participant_key ?? item.enrollment_id}
                                        className={
                                            item.user_id ? 'cursor-pointer hover:bg-blue-50/40' : ''
                                        }
                                        onClick={() => item.user_id && setSelected(item)}
                                    >
                                        <td className="px-4 py-3">
                                            <div className="flex items-center gap-3">
                                                {item.avatar_url ? (
                                                    <img
                                                        src={item.avatar_url}
                                                        alt=""
                                                        className="h-9 w-9 rounded-full object-cover"
                                                    />
                                                ) : (
                                                    <span className="flex h-9 w-9 items-center justify-center rounded-full bg-gray-100 text-gray-600">
                                                        <Icon name="user" />
                                                    </span>
                                                )}
                                                <div>
                                                    <div className="font-bold text-gray-900">
                                                        {item.user_id ? (
                                                            <button
                                                                type="button"
                                                                className="text-left font-bold text-gray-900 hover:underline"
                                                            >
                                                                {item.display_name}
                                                            </button>
                                                        ) : (
                                                            item.display_name
                                                        )}
                                                    </div>
                                                    <div className="max-w-48 truncate text-xs text-gray-500">
                                                        {item.email || item.participant_key}
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <ProgressBar value={item.progress_percent} />
                                        </td>
                                        <td className="px-4 py-3 font-semibold text-gray-700">
                                            {formatDuration(item.active_learning_seconds)}
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="font-semibold text-gray-700">
                                                {sprintf(
                                                    __('%s unique', 'iarf-network'),
                                                    formatDuration(item.video_unique_seconds),
                                                )}
                                            </div>
                                            <div className="text-xs text-gray-500">
                                                {sprintf(
                                                    __('%s active', 'iarf-network'),
                                                    formatDuration(item.video_active_seconds),
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 font-semibold text-gray-700">
                                            {item.live_minutes_attended}m
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="font-semibold text-gray-700">
                                                {sprintf(
                                                    /* translators: 1: the number of assessments passed, 2: the number of assessments required. */
                                                    __('%1$s/%2$s passed', 'iarf-network'),
                                                    item.assessments_passed,
                                                    item.assessments_required,
                                                )}
                                            </div>
                                            <div className="text-xs text-gray-500">
                                                {sprintf(
                                                    /* translators: 1: the number of assignments graded, 2: the number of assignments submitted. */
                                                    __(
                                                        '%1$s/%2$s assignments graded',
                                                        'iarf-network',
                                                    ),
                                                    item.assignments_graded,
                                                    item.assignments_submitted,
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`rounded-full px-2 py-1 text-[11px] font-bold uppercase ${statusTone(item.completion_status)}`}
                                            >
                                                {item.completion_status.replaceAll('_', ' ')}
                                            </span>
                                            <div className="mt-1 text-[11px] font-semibold uppercase text-gray-500">
                                                {sprintf(
                                                    /* translators: %s: the certificate status of the participant, such as issued or not issued. */
                                                    __('Certificate: %s', 'iarf-network'),
                                                    item.certificate_status,
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-xs text-gray-500">
                                            {formatDateTime(item.last_activity_at)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {!!items.length && (
                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 px-4 py-3">
                        <p className="text-xs text-gray-500">
                            {sprintf(
                                /* translators: %s: the number of participants listed. */
                                _n(
                                    'Showing %s participant',
                                    'Showing %s participants',
                                    items.length,
                                    'iarf-network',
                                ),
                                items.length,
                            )}
                        </p>
                        {participantsQuery.hasNextPage && (
                            <button
                                type="button"
                                disabled={participantsQuery.isFetchingNextPage}
                                onClick={() => void participantsQuery.fetchNextPage()}
                                className="rounded-xl border border-gray-300 px-3 py-2 text-sm font-bold text-gray-700 disabled:opacity-50"
                            >
                                {__('Load more', 'iarf-network')}
                            </button>
                        )}
                    </div>
                )}
                {participantsQuery.isFetchNextPageError && <LoadFailed query={participantsQuery} />}
            </div>
            {selected && (
                <ParticipantDrawer
                    course={course}
                    participant={selected}
                    canEditEvidence={capabilities.can_manage_completion_rules === true}
                    onClose={() => setSelected(null)}
                />
            )}
        </div>
    );
}
