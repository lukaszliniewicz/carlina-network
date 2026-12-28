import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getLearningParticipant, updateParticipantEvidence, type LearningParticipant } from '@/api';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import Heading from '@/shared/components/ui/Heading';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { statusTone } from '../components/statusTone';
import { MetricCard, Notice } from '../components/WorkspacePrimitives';
import { formatDateTime, formatDuration } from '../components/workspaceFormatters';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

interface ParticipantDetail {
    participant: {
        user_id: number;
        display_name: string;
        email: string;
        avatar_url?: string;
        enrollment_status: string;
        date_enrolled?: string | null;
    };
    summary: Record<string, string | number | null>;
    items: Array<Record<string, string | number | null>>;
    media: Array<Record<string, string | number | null>>;
    attempts: Array<Record<string, string | number | boolean | null>>;
    awards: Array<Record<string, string | number | null>>;
    activity: Array<Record<string, string | number | null>>;
    approval?: { granted: boolean; changed_at: string; changed_by: string } | null;
    /** How many registers hold a mark for the participant, and in how many of them they are present. */
    register?: { sessions: number; present: number };
}

/** The manager approval line of the record: whether it was given or withdrawn, when, and by whom. */
const approvalLine = (approval: ParticipantDetail['approval']) => {
    if (!approval)
        return (
            /* translators: Shown when no manager approval has been recorded for the participant. */
            __('No manager approval has been recorded for this participant.', 'iarf-network')
        );
    const when = formatDateTime(approval.changed_at);
    if (approval.changed_by)
        return approval.granted
            ? sprintf(
                  /* translators: %1$s: the date and time the approval was given, %2$s: the name of the staff member who gave it. */
                  __('Manager approval was given on %1$s by %2$s.', 'iarf-network'),
                  when,
                  approval.changed_by,
              )
            : sprintf(
                  /* translators: %1$s: the date and time the approval was withdrawn, %2$s: the name of the staff member who withdrew it. */
                  __('Manager approval was withdrawn on %1$s by %2$s.', 'iarf-network'),
                  when,
                  approval.changed_by,
              );
    return approval.granted
        ? sprintf(
              /* translators: %s: the date and time the approval was given. */
              __('Manager approval was given on %s.', 'iarf-network'),
              when,
          )
        : sprintf(
              /* translators: %s: the date and time the approval was withdrawn. */
              __('Manager approval was withdrawn on %s.', 'iarf-network'),
              when,
          );
};

/** One participant's whole record, and the evidence staff may add to it. */
export default function ParticipantDrawer({
    course,
    participant,
    canEditEvidence,
    onClose,
}: {
    course: Course;
    participant: LearningParticipant;
    canEditEvidence: boolean;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();
    const userId = participant.user_id || 0;
    const detailQuery = useQuery<ParticipantDetail>({
        queryKey: ['lms-learning-participant', course.id, userId],
        queryFn: () => getLearningParticipant(course.id, userId),
        enabled: userId > 0,
        staleTime: 15_000,
    });
    const [attendance, setAttendance] = useState(participant.live_minutes_attended || 0);
    // Sent only when typed here, whatever the number: the list's row can be older than what is stored.
    const [attendanceTyped, setAttendanceTyped] = useState(false);
    const [approvalChange, setApprovalChange] = useState<'unchanged' | 'grant' | 'revoke'>(
        'unchanged',
    );
    const [reason, setReason] = useState('');

    const evidenceMutation = useMutation({
        mutationFn: () =>
            updateParticipantEvidence(course.id, userId, {
                ...(attendanceTyped ? { attendance_minutes: attendance } : {}),
                ...(approvalChange === 'unchanged'
                    ? {}
                    : { manager_approved: approvalChange === 'grant' }),
                reason,
            }),
        onSuccess: () => {
            setAttendanceTyped(false);
            queryClient.invalidateQueries({ queryKey: ['lms-learning-participants', course.id] });
            queryClient.invalidateQueries({
                queryKey: ['lms-learning-participant', course.id, userId],
            });
            queryClient.invalidateQueries({ queryKey: ['lms-learning-summary', course.id] });
            setReason('');
            setApprovalChange('unchanged');
            toast.success(
                __('Trusted evidence updated and completion re-evaluated.', 'iarf-network'),
            );
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('The evidence could not be updated.', 'iarf-network')),
            ),
    });

    const requestClose = useGuardedClose(
        attendanceTyped || approvalChange !== 'unchanged' || Boolean(reason),
        onClose,
    );
    const dialog = useModalDialog(() => void requestClose());

    const detail = detailQuery.data;
    return (
        <div {...dialog.backdrop} className="fixed inset-0 z-[10060] flex justify-end bg-black/30">
            <div
                {...dialog.frame}
                aria-label={sprintf(
                    __('Participant details for %s', 'iarf-network'),
                    participant.display_name,
                )}
                className="h-full w-full max-w-2xl overflow-y-auto bg-gray-50 shadow-2xl"
            >
                <div className="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-gray-200 bg-white/95 p-5 backdrop-blur">
                    <div className="flex min-w-0 items-center gap-3">
                        {participant.avatar_url ? (
                            <img
                                src={participant.avatar_url}
                                alt=""
                                className="h-11 w-11 rounded-full object-cover"
                            />
                        ) : (
                            <span className="flex h-11 w-11 items-center justify-center rounded-full bg-blue-50 text-primary">
                                <Icon name="user" />
                            </span>
                        )}
                        <div className="min-w-0">
                            <Heading
                                as="h2"
                                size="subsection"
                                weight="bold"
                                className="truncate text-lg font-bold text-gray-950"
                            >
                                {participant.display_name}
                            </Heading>
                            <p className="truncate text-xs text-gray-500">
                                {participant.email ||
                                    participant.participant_key ||
                                    __('Email address not shown', 'iarf-network')}
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={() => void requestClose()}
                        className="rounded-xl p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-700"
                        aria-label={__('Close', 'iarf-network')}
                    >
                        <Icon name="times" />
                    </button>
                </div>

                <div className="space-y-5 p-5">
                    {detailQuery.isLoading && (
                        <div className="h-64 animate-pulse rounded-2xl bg-gray-200" />
                    )}
                    {detailQuery.isError && (
                        <Notice
                            tone="red"
                            title={__('Participant details could not be loaded.', 'iarf-network')}
                        >
                            {__(
                                'Identity-sensitive records are available only to authorized course staff.',
                                'iarf-network',
                            )}
                        </Notice>
                    )}
                    {detail && (
                        <>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <MetricCard
                                    label={__('Progress', 'iarf-network')}
                                    value={`${Number(detail.summary.progress_percent || 0)}%`}
                                    icon="chart-line"
                                />
                                <MetricCard
                                    label={__('Active time', 'iarf-network')}
                                    value={formatDuration(
                                        Number(detail.summary.active_learning_seconds || 0),
                                    )}
                                    icon="clock"
                                />
                                <MetricCard
                                    label={__('Video coverage', 'iarf-network')}
                                    value={formatDuration(
                                        Number(detail.summary.video_unique_seconds || 0),
                                    )}
                                    icon="film"
                                    tone="violet"
                                />
                                <MetricCard
                                    label={__('Attendance', 'iarf-network')}
                                    value={`${Number(detail.summary.live_minutes_attended || 0)}m`}
                                    icon="user-check"
                                    tone="green"
                                />
                            </div>
                            <p className="mt-4 text-sm text-gray-700">
                                {approvalLine(detail.approval)}
                            </p>

                            <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                                <Heading
                                    as="h3"
                                    size="card"
                                    weight="bold"
                                    className="font-bold text-gray-900"
                                >
                                    {__('Media evidence', 'iarf-network')}
                                </Heading>
                                <p className="mt-1 text-xs leading-5 text-gray-500">
                                    {__(
                                        'Active playback and unique timeline coverage are kept separate. Neither is presented as proof of attention.',
                                        'iarf-network',
                                    )}
                                </p>
                                <div className="mt-4 space-y-2">
                                    {detail.media.map((media, index) => (
                                        <div
                                            key={String(media.logical_media_key || index)}
                                            className="grid grid-cols-1 gap-2 rounded-xl bg-gray-50 p-3 text-xs sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-center"
                                        >
                                            <span className="truncate font-bold text-gray-700">
                                                {String(
                                                    media.session_title ||
                                                        media.logical_media_key ||
                                                        __('Media item', 'iarf-network'),
                                                )}
                                            </span>
                                            <span className="text-gray-500">
                                                {sprintf(
                                                    __('%s active', 'iarf-network'),
                                                    formatDuration(
                                                        Number(media.active_seconds || 0),
                                                    ),
                                                )}
                                            </span>
                                            <span className="font-bold text-primary">
                                                {sprintf(
                                                    __('%d%% covered', 'iarf-network'),
                                                    Number(media.coverage_percent || 0),
                                                )}
                                            </span>
                                        </div>
                                    ))}
                                    {!detail.media.length && (
                                        <p className="rounded-xl bg-gray-50 p-4 text-sm text-gray-500">
                                            {__(
                                                'No media evidence has been recorded.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    )}
                                </div>
                            </section>

                            <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                                <Heading
                                    as="h3"
                                    size="card"
                                    weight="bold"
                                    className="font-bold text-gray-900"
                                >
                                    {__('Assessment history', 'iarf-network')}
                                </Heading>
                                <div className="mt-4 space-y-2">
                                    {detail.attempts.map((attempt) => (
                                        <div
                                            key={Number(attempt.id)}
                                            className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-100 p-3"
                                        >
                                            <div>
                                                <div className="text-sm font-bold text-gray-800">
                                                    {String(
                                                        attempt.title ||
                                                            __('Assessment', 'iarf-network'),
                                                    )}
                                                </div>
                                                <div className="mt-1 text-xs text-gray-500">
                                                    {sprintf(
                                                        /* translators: 1: the attempt number, 2: the kind of assessment, such as quiz or assignment. */
                                                        __('Attempt %1$d · %2$s', 'iarf-network'),
                                                        Number(attempt.attempt_number || 1),
                                                        String(
                                                            attempt.assessment_type || '',
                                                        ).replaceAll('_', ' '),
                                                    )}
                                                </div>
                                            </div>
                                            <div className="text-right">
                                                <span
                                                    className={`rounded-full px-2 py-1 text-[11px] font-bold uppercase ${statusTone(String(attempt.status || ''))}`}
                                                >
                                                    {String(attempt.status || '').replaceAll(
                                                        '_',
                                                        ' ',
                                                    )}
                                                </span>
                                                <div
                                                    className={`mt-1 text-xs font-bold ${attempt.evaluation_mode === 'pass_fail' && attempt.passed != null ? (attempt.passed ? 'text-emerald-700' : 'text-red-700') : 'text-gray-700'}`}
                                                >
                                                    {attempt.evaluation_mode === 'pass_fail'
                                                        ? attempt.passed == null
                                                            ? __('Decision pending', 'iarf-network')
                                                            : attempt.passed
                                                              ? __('Passed', 'iarf-network')
                                                              : __('Not passed', 'iarf-network')
                                                        : `${Number(attempt.points_earned || 0)} / ${Number(attempt.points_possible || 0)}`}
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                    {!detail.attempts.length && (
                                        <p className="rounded-xl bg-gray-50 p-4 text-sm text-gray-500">
                                            {__('No assessment attempts.', 'iarf-network')}
                                        </p>
                                    )}
                                </div>
                            </section>

                            {canEditEvidence && (
                                <section className="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                                    <Heading
                                        as="h3"
                                        size="card"
                                        weight="bold"
                                        className="font-bold text-amber-950"
                                    >
                                        {__('Trusted evidence adjustment', 'iarf-network')}
                                    </Heading>
                                    <p className="mt-1 text-xs leading-5 text-amber-900/75">
                                        {__(
                                            'Manual attendance and manager decisions are audited. A reason is required and completion is recalculated immediately.',
                                            'iarf-network',
                                        )}
                                    </p>
                                    <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        {detail.register?.sessions ? (
                                            <div className="text-xs text-amber-950">
                                                <span className="font-bold">
                                                    {__('Attendance', 'iarf-network')}
                                                </span>
                                                <p className="mb-0 mt-1 text-sm leading-6">
                                                    {sprintf(
                                                        /* translators: 1: sessions the person was at, 2: sessions with a register. */
                                                        _n(
                                                            'Comes from the register: present at %1$d of %2$d session.',
                                                            'Comes from the registers: present at %1$d of %2$d sessions.',
                                                            detail.register.sessions,
                                                            'iarf-network',
                                                        ),
                                                        detail.register.present,
                                                        detail.register.sessions,
                                                    )}
                                                </p>
                                            </div>
                                        ) : (
                                            <label className="text-xs font-bold text-amber-950">
                                                {__('Verified attendance minutes', 'iarf-network')}
                                                <input
                                                    type="number"
                                                    min={0}
                                                    value={attendance}
                                                    onChange={(event) => {
                                                        setAttendance(
                                                            Math.max(0, Number(event.target.value)),
                                                        );
                                                        setAttendanceTyped(true);
                                                    }}
                                                    className="mt-1 w-full rounded-lg border border-amber-200 bg-white px-3 py-2"
                                                />
                                            </label>
                                        )}
                                        <label className="text-xs font-bold text-amber-950">
                                            {__('Manager approval', 'iarf-network')}
                                            <select
                                                value={approvalChange}
                                                onChange={(event) =>
                                                    setApprovalChange(
                                                        event.target.value as typeof approvalChange,
                                                    )
                                                }
                                                className="mt-1 w-full rounded-lg border border-amber-200 bg-white px-3 py-2"
                                            >
                                                <option value="unchanged">
                                                    {__('Leave unchanged', 'iarf-network')}
                                                </option>
                                                <option value="grant">
                                                    {__('Grant approval', 'iarf-network')}
                                                </option>
                                                <option value="revoke">
                                                    {__('Revoke approval', 'iarf-network')}
                                                </option>
                                            </select>
                                        </label>
                                    </div>
                                    <label className="mt-3 block text-xs font-bold text-amber-950">
                                        {__('Reason', 'iarf-network')}
                                        <input
                                            value={reason}
                                            onChange={(event) => setReason(event.target.value)}
                                            placeholder={__(
                                                'Attendance register checked…',
                                                'iarf-network',
                                            )}
                                            className="mt-1 w-full rounded-lg border border-amber-200 bg-white px-3 py-2"
                                        />
                                    </label>
                                    <button
                                        type="button"
                                        onClick={() => evidenceMutation.mutate()}
                                        disabled={
                                            evidenceMutation.isPending || reason.trim().length < 3
                                        }
                                        className="mt-4 inline-flex items-center gap-1.5 rounded-xl bg-amber-900 px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                                    >
                                        <Icon name="shield-alt" />{' '}
                                        {evidenceMutation.isPending
                                            ? __('Updating…', 'iarf-network')
                                            : __('Update evidence', 'iarf-network')}
                                    </button>
                                </section>
                            )}

                            <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                                <Heading
                                    as="h3"
                                    size="card"
                                    weight="bold"
                                    className="font-bold text-gray-900"
                                >
                                    {__('Recent evidence log', 'iarf-network')}
                                </Heading>
                                <div className="mt-4 divide-y divide-gray-100">
                                    {detail.activity.slice(0, 30).map((event) => (
                                        <div
                                            key={Number(event.id)}
                                            className="flex items-center justify-between gap-3 py-2 text-xs"
                                        >
                                            <span className="font-semibold text-gray-700">
                                                {String(event.event_type || '').replaceAll(
                                                    '_',
                                                    ' ',
                                                )}
                                            </span>
                                            <span className="shrink-0 text-gray-500">
                                                {formatDateTime(String(event.occurred_at || ''))}
                                            </span>
                                        </div>
                                    ))}
                                    {!detail.activity.length && (
                                        <p className="py-3 text-sm text-gray-500">
                                            {__('No normalized activity events.', 'iarf-network')}
                                        </p>
                                    )}
                                </div>
                            </section>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
