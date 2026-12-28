import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import { useEffect, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
    callSchedulerPollDate,
    getPublicSchedulerPoll,
    getSchedulerPoll,
    submitPublicSchedulerResponse,
    submitSchedulerResponse,
    deleteSchedulerResponse,
    deleteSchedulerPoll,
    retrySchedulerPollCompletion,
} from '@/api';
import type {
    SchedulerPoll,
    SchedulerPollCompletionEffect,
    SchedulerPollOption,
    SchedulerPollResponseInput,
} from '@/api';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { formatEventDate, getTimezones, getUserTimezone } from '@/shared/utils/timezone';
import { optionLabel as describeOption, optionValue } from '../pollOption';
import { getApiErrorMessage } from '@/shared/utils/errors';
import Icon from '../../../shared/components/Icon';
import { HeaderRow } from '@/shared/components/ui';
import PollCreateModal from './PollCreateModal';
import SchedulingPollBallot from './SchedulingPollBallot';
import SchedulingPollFollowUp from './SchedulingPollFollowUp';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import { usePageTitle } from '@/shared/navigation/usePageTitle';

const settings = window.IARF_Settings || { user_id: 0 };

interface PollVoteProps {
    pollId?: number | null;
    pollSlug?: string;
    pollToken?: string;
    shareUrl?: string;
    canAdmin?: boolean;
    embedded?: boolean;
    onDateCalled?: () => void;
    onVoteSuccess?: () => void;
}

interface CallDateDialogState {
    optionValue: string;
    generateZoom: boolean;
    sendScheduleNotification: boolean;
    announcement: string;
    notificationSubject: string;
}

type CallDateVariables = CallDateDialogState;

const buildCallDateOptions = ({
    generateZoom,
    sendScheduleNotification,
    announcement,
    notificationSubject,
}: Pick<
    CallDateVariables,
    'generateZoom' | 'sendScheduleNotification' | 'announcement' | 'notificationSubject'
>) => ({
    generate_zoom: generateZoom,
    send_schedule_notification: sendScheduleNotification,
    ...(announcement.trim() ? { announcement } : {}),
    ...(sendScheduleNotification && notificationSubject.trim()
        ? { notification_subject: notificationSubject.trim() }
        : {}),
});

const getParticipantKey = (): string => {
    const key = 'iarf_poll_participant_key';
    let value = window.localStorage?.getItem(key);
    if (!value) {
        value = (window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`).replace(
            /[^a-zA-Z0-9-]/g,
            '',
        );
        window.localStorage?.setItem(key, value);
    }
    return value;
};

export default function PollVote({
    pollId = null,
    pollSlug = '',
    pollToken = '',
    shareUrl,
    canAdmin = false,
    embedded = false,
    onDateCalled = () => {},
    onVoteSuccess = () => {},
}: PollVoteProps) {
    const queryClient = useQueryClient();
    const [displayTimezone, setDisplayTimezone] = useState('local');
    const [participantKey] = useState(getParticipantKey);
    const [participantName, setParticipantName] = useState(settings.user_name || '');
    const [callDialog, setCallDialog] = useState<CallDateDialogState | null>(null);
    const [rescheduleOpen, setRescheduleOpen] = useState(false);
    const [currentTime, setCurrentTime] = useState(() => Date.now());

    useEffect(() => {
        const clock = window.setInterval(() => setCurrentTime(Date.now()), 60_000);
        return () => window.clearInterval(clock);
    }, []);
    const isPublic = !!(pollSlug && pollToken);
    const publicParticipantKey = Number(settings.user_id || 0) > 0 ? '' : participantKey;

    const {
        data: poll,
        isLoading,
        error,
        refetch,
    } = useQuery({
        queryKey: isPublic
            ? ['public-scheduler-poll', pollSlug, pollToken, publicParticipantKey]
            : ['scheduler-poll', pollId, participantKey],
        queryFn: () => {
            if (isPublic) return getPublicSchedulerPoll(pollSlug, pollToken, publicParticipantKey);
            if (pollId === null || pollId === undefined)
                throw new Error(__('A poll ID is required.', 'iarf-network'));
            return getSchedulerPoll(pollId, participantKey);
        },
        enabled: isPublic ? true : !!pollId,
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchInterval: (query) => {
            const activeEffects =
                query.state.data?.completion?.effects.filter(
                    (effect) =>
                        effect.status === 'queued' ||
                        effect.status === 'running' ||
                        effect.status === 'retryable',
                ) || [];
            if (!activeEffects.length) return false;
            const retryTimes = activeEffects
                .map((effect) =>
                    effect.next_attempt_at
                        ? Date.parse(`${effect.next_attempt_at.replace(' ', 'T')}Z`)
                        : 0,
                )
                .filter((timestamp) => Number.isFinite(timestamp) && timestamp > Date.now());
            if (!retryTimes.length) return 4_000;
            return Math.min(60_000, Math.max(4_000, Math.min(...retryTimes) - Date.now()));
        },
    });

    const submitMutation = useMutation({
        mutationFn: (
            availability: Pick<SchedulerPollResponseInput, 'selected_options' | 'none_available'>,
        ) => {
            if (!settings.user_id && !participantName.trim())
                throw new Error(__('Enter your name before submitting your vote.', 'iarf-network'));
            const payload = {
                participant_name: participantName || settings.user_name || '',
                participant_key: participantKey,
                ...availability,
                expected_options_revision: poll?.options_revision,
            };
            if (isPublic) return submitPublicSchedulerResponse(pollSlug, pollToken, payload);
            if (pollId === null || pollId === undefined)
                throw new Error(__('A poll ID is required.', 'iarf-network'));
            return submitSchedulerResponse(pollId, payload);
        },
        onSuccess: (result) => {
            queryClient.setQueryData(
                isPublic
                    ? ['public-scheduler-poll', pollSlug, pollToken, publicParticipantKey]
                    : ['scheduler-poll', pollId, participantKey],
                result,
            );
            queryClient.invalidateQueries({
                queryKey: isPublic
                    ? ['public-scheduler-poll', pollSlug, pollToken, publicParticipantKey]
                    : ['scheduler-poll', pollId, participantKey],
            });
            onVoteSuccess();
            toast.success(__('Vote submitted!', 'iarf-network'));
        },
        onError: (error: unknown) => {
            queryClient.invalidateQueries({
                queryKey: isPublic
                    ? ['public-scheduler-poll', pollSlug, pollToken, publicParticipantKey]
                    : ['scheduler-poll', pollId, participantKey],
            });
            toast.error(getApiErrorMessage(error, __('Submission failed', 'iarf-network')));
        },
    });

    const deleteResponseMutation = useMutation({
        mutationFn: (responseId: number) => {
            if (pollId === null || pollId === undefined)
                throw new Error(__('A poll ID is required.', 'iarf-network'));
            return deleteSchedulerResponse(pollId, responseId);
        },
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['scheduler-poll', pollId] }),
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Could not delete the response', 'iarf-network')),
            ),
    });

    const deletePollMutation = useMutation({
        mutationFn: () => {
            if (pollId === null || pollId === undefined)
                throw new Error(__('A poll ID is required.', 'iarf-network'));
            return deleteSchedulerPoll(pollId);
        },
        onSuccess: () => {
            // Need to navigate back up - handled by parent refetch or callback usually
            window.location.reload();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Could not delete the poll', 'iarf-network'))),
    });

    const callDateMutation = useMutation<SchedulerPoll, unknown, CallDateVariables>({
        mutationFn: ({
            optionValue,
            generateZoom,
            sendScheduleNotification,
            announcement,
            notificationSubject,
        }: CallDateVariables) => {
            if (!poll) throw new Error(__('The poll is not loaded.', 'iarf-network'));
            return callSchedulerPollDate(
                poll.poll_id || poll.id,
                optionValue,
                buildCallDateOptions({
                    generateZoom,
                    sendScheduleNotification,
                    announcement,
                    notificationSubject,
                }),
            );
        },
        onSuccess: (result, variables) => {
            setCallDialog(null);
            queryClient.invalidateQueries({ queryKey: ['scheduler-poll', pollId, participantKey] });
            queryClient.invalidateQueries({ queryKey: ['activity'] });
            queryClient.invalidateQueries({ queryKey: ['group-activity'] });
            queryClient.invalidateQueries({ queryKey: ['group-meetings'] });
            queryClient.invalidateQueries({ queryKey: ['group-meeting'] });
            if (onDateCalled) onDateCalled();
            const requested = [variables.generateZoom, variables.sendScheduleNotification].filter(
                Boolean,
            ).length;
            toast.success(
                requested
                    ? __(
                          'Meeting date called. Follow-up actions are completing in the background.',
                          'iarf-network',
                      )
                    : __('Meeting date called and linked meeting updated.', 'iarf-network'),
            );
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Could not call date', 'iarf-network'))),
    });

    const retryCompletionMutation = useMutation<
        SchedulerPoll,
        unknown,
        SchedulerPollCompletionEffect[]
    >({
        mutationFn: (effects) => {
            if (!poll) throw new Error(__('The poll is not loaded.', 'iarf-network'));
            return retrySchedulerPollCompletion(poll.poll_id || poll.id, effects);
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['scheduler-poll', pollId, participantKey] });
            toast.success(
                __('Requested follow-up actions have been queued for retry.', 'iarf-network'),
            );
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not retry the meeting follow-up', 'iarf-network'),
                ),
            ),
    });

    const callDateDialog = useModalDialog(
        () => {
            if (!callDateMutation.isPending) setCallDialog(null);
        },
        { closeOnBackdrop: false },
    );

    usePageTitle(isPublic && poll?.title);

    if (isLoading) return <div>{__('Loading poll...', 'iarf-network')}</div>;
    // A failed refresh keeps the poll on screen with its selection; only a poll never loaded shows the error.
    if (error && !poll)
        return <div className="text-red-500">{__('Error loading poll', 'iarf-network')}</div>;
    if (!poll) return <div className="text-red-500">{__('Poll not found', 'iarf-network')}</div>;

    const options = poll.poll_options || [];
    const myResponse = poll.current_user_response;
    const pollTimezone = poll.timezone || poll.settings?.timezone || getUserTimezone();
    const timezones = getTimezones();

    const optionLabel = (option: SchedulerPollOption) =>
        describeOption(option, displayTimezone, pollTimezone);
    const optionSubLabel = (opt: SchedulerPollOption): string => {
        if (typeof opt === 'string') {
            return opt.includes(':') && opt.includes(' ') ? opt.split(' ')[1] : '';
        }
        if (opt.start_at) {
            const display = formatEventDate(opt.start_at, displayTimezone, pollTimezone);
            return display?.label || '';
        }
        return opt.date_only ? pollTimezone.replace(/_/g, ' ') : '';
    };

    const selectedCallOption = callDialog
        ? options.find((opt) => optionValue(opt) === callDialog.optionValue) || null
        : null;
    const canAutoGenerateZoom = Boolean(
        selectedCallOption &&
        typeof selectedCallOption !== 'string' &&
        selectedCallOption.start_at &&
        new Date(selectedCallOption.start_at).getTime() > currentTime,
    );
    const completion = poll.completion;
    const pollIsOpen = poll.status === 'open';
    const canVote =
        pollIsOpen &&
        (!poll.settings?.require_login || Boolean(settings.user_id)) &&
        (!myResponse || Boolean(poll.settings?.allow_vote_editing));
    const confirmedOption = options.find((option) => optionValue(option) === poll.selected_option);
    const PollHeading = embedded ? 'h3' : isPublic ? 'h1' : 'h2';
    const canReschedule =
        canAdmin && !isPublic && (poll.meeting_id || 0) > 0 && poll.status === 'called';
    const hasPollActions = Boolean(shareUrl || canReschedule);
    const copyPollLink = async () => {
        if (!shareUrl) return;
        try {
            await navigator.clipboard.writeText(shareUrl);
            toast.success(__('Poll link copied.', 'iarf-network'));
        } catch {
            await promptDialog({
                title: __('Copy poll link', 'iarf-network'),
                message: __('Select and copy the link below.', 'iarf-network'),
                inputLabel: __('Poll link', 'iarf-network'),
                initialValue: shareUrl,
                confirmLabel: __('Done', 'iarf-network'),
            });
        }
    };

    return (
        <div className="min-w-0 bg-white border border-gray-200 rounded-xl p-4 md:p-5 shadow-sm">
            {error && (
                <div
                    role="alert"
                    className="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                >
                    <span>{__('Error loading poll', 'iarf-network')}</span>
                    <button
                        type="button"
                        onClick={() => void refetch()}
                        className="min-h-11 font-bold text-primary underline-offset-2 hover:underline sm:min-h-0"
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                </div>
            )}
            <HeaderRow
                size="lg"
                className={`mb-4${hasPollActions ? ' flex-wrap items-start' : ''}`}
                actionsClassName={hasPollActions ? 'w-full sm:w-auto' : undefined}
                actions={
                    hasPollActions || (canAdmin && !isPublic && !poll.meeting_id) ? (
                        <div className="flex w-full flex-wrap justify-end gap-2">
                            {canReschedule && (
                                <button
                                    type="button"
                                    onClick={() => setRescheduleOpen(true)}
                                    className="min-h-11 w-full sm:w-auto inline-flex items-center justify-center gap-2 rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm font-bold text-amber-900 hover:bg-amber-50"
                                >
                                    <Icon name="rotate-right" />{' '}
                                    {__('Reschedule / reopen poll', 'iarf-network')}
                                </button>
                            )}
                            {shareUrl && (
                                <button
                                    type="button"
                                    onClick={() => void copyPollLink()}
                                    className="min-h-11 w-full sm:w-auto inline-flex items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-primary hover:bg-blue-50"
                                >
                                    <Icon name="link" /> {__('Copy poll link', 'iarf-network')}
                                </button>
                            )}
                            {canAdmin && !isPublic && !poll.meeting_id && (
                                <button
                                    onClick={async () => {
                                        if (
                                            await confirmDialog({
                                                title: __('Delete poll?', 'iarf-network'),
                                                message: __(
                                                    'Delete the entire poll and its responses?',
                                                    'iarf-network',
                                                ),
                                                confirmLabel: __('Delete poll', 'iarf-network'),
                                                tone: 'danger',
                                            })
                                        )
                                            deletePollMutation.mutate();
                                    }}
                                    className="text-red-500 hover:bg-red-50 p-2 rounded"
                                    title={_x('Delete Poll', 'scheduling poll', 'iarf-network')}
                                >
                                    <Icon name="trash" />
                                </button>
                            )}
                        </div>
                    ) : null
                }
            >
                <div className="min-w-0">
                    <PollHeading className="text-xl md:text-2xl font-bold text-gray-900 mb-2">
                        {poll.title}
                    </PollHeading>
                    {pollIsOpen && poll.description && (
                        <p className="text-sm text-gray-600">{poll.description}</p>
                    )}
                </div>
            </HeaderRow>

            <div className="flex flex-col md:flex-row md:items-center justify-between gap-3 mb-4">
                <div className="text-xs text-gray-500">
                    {__('Poll timezone:', 'iarf-network')}{' '}
                    <strong>{pollTimezone.replace(/_/g, ' ')}</strong>
                </div>
                <select
                    aria-label={__('Display dates in timezone', 'iarf-network')}
                    value={displayTimezone}
                    onChange={(e) => setDisplayTimezone(e.target.value)}
                    className="min-w-0 max-w-full bg-white border border-gray-300 rounded-lg px-3 py-2 text-sm"
                >
                    <option value="local">{__('My local time', 'iarf-network')}</option>
                    <option value="event">{__('Poll timezone', 'iarf-network')}</option>
                    <option value="UTC">UTC</option>
                    {timezones
                        .filter((tz) => tz !== 'UTC')
                        .map((tz) => (
                            <option key={tz} value={tz}>
                                {tz.replace(/_/g, ' ')}
                            </option>
                        ))}
                </select>
            </div>

            {poll.status === 'called' && completion && (
                <SchedulingPollFollowUp
                    completion={completion}
                    canRetry={canAdmin && !isPublic}
                    retrying={retryCompletionMutation.isPending}
                    onRetry={(effects) => retryCompletionMutation.mutate(effects)}
                />
            )}

            {!pollIsOpen && (
                <p className="mb-4 rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-gray-700">
                    {poll.status === 'called'
                        ? !embedded && confirmedOption
                            ? sprintf(
                                  /* translators: 1: confirmed date, 2: label describing the date. */
                                  __('Confirmed: %1$s (%2$s). Voting has ended.', 'iarf-network'),
                                  optionLabel(confirmedOption),
                                  optionSubLabel(confirmedOption),
                              )
                            : __('The meeting date is confirmed. Voting has ended.', 'iarf-network')
                        : __('This poll is closed. Voting has ended.', 'iarf-network')}
                </p>
            )}
            {pollIsOpen && !canVote && (
                <p className="mb-4 text-sm text-gray-600">
                    {myResponse
                        ? __(
                              'Your vote is saved. The organizer has disabled vote editing.',
                              'iarf-network',
                          )
                        : __('Please sign in to vote in this poll.', 'iarf-network')}
                </p>
            )}
            {canVote && !settings.user_id && (
                <label className="mb-4 block text-sm font-bold text-gray-700">
                    {__('Your name', 'iarf-network')}
                    <input
                        value={participantName}
                        onChange={(e) => setParticipantName(e.target.value)}
                        required
                        className="mt-1 block w-full md:w-80 p-2 border border-gray-300 rounded-lg"
                    />
                </label>
            )}

            <details open={pollIsOpen} className="min-w-0">
                <summary
                    className={
                        pollIsOpen ? 'hidden' : 'mb-4 cursor-pointer text-sm font-bold text-primary'
                    }
                >
                    {__('View original poll responses', 'iarf-network')}
                </summary>
                <SchedulingPollBallot
                    key={JSON.stringify([
                        poll.poll_id || poll.id,
                        poll.status,
                        poll.options_revision || [
                            poll.timezone,
                            options.map((option) =>
                                typeof option === 'string'
                                    ? option
                                    : [
                                          option.value,
                                          option.start_at,
                                          option.timezone,
                                          option.date_only,
                                      ],
                            ),
                        ],
                    ])}
                    poll={poll}
                    canVote={canVote}
                    canManageResponses={canAdmin && !isPublic && pollIsOpen}
                    isSaving={submitMutation.isPending}
                    optionLabel={optionLabel}
                    optionSubLabel={optionSubLabel}
                    onVote={(selected, noneAvailable) =>
                        submitMutation.mutateAsync({
                            selected_options: selected,
                            none_available: noneAvailable,
                        })
                    }
                    onDeleteResponse={(responseId) => {
                        void confirmDialog({
                            message: __('Delete this response?', 'iarf-network'),
                            confirmLabel: __('Delete', 'iarf-network'),
                            tone: 'danger',
                        }).then((confirmed) => {
                            if (confirmed) deleteResponseMutation.mutate(responseId);
                        });
                    }}
                    actions={
                        <>
                            {canAdmin && !isPublic && (poll.meeting_id || 0) > 0 && pollIsOpen && (
                                <select
                                    aria-label={__('Choose the final meeting date', 'iarf-network')}
                                    defaultValue=""
                                    onChange={(e) => {
                                        if (e.target.value) {
                                            const selected = options.find(
                                                (opt) => optionValue(opt) === e.target.value,
                                            );
                                            const canGenerate = Boolean(
                                                selected &&
                                                typeof selected !== 'string' &&
                                                selected.start_at &&
                                                new Date(selected.start_at).getTime() > Date.now(),
                                            );
                                            setCallDialog({
                                                optionValue: e.target.value,
                                                generateZoom: canGenerate,
                                                sendScheduleNotification: true,
                                                announcement: '',
                                                notificationSubject: '',
                                            });
                                        }
                                        e.target.value = '';
                                    }}
                                    className="min-h-11 min-w-0 max-w-full bg-white border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold"
                                >
                                    <option value="">
                                        {__('Call meeting date...', 'iarf-network')}
                                    </option>
                                    {options
                                        .filter((opt) => typeof opt !== 'string' && opt.start_at)
                                        .map((opt) => (
                                            <option key={optionValue(opt)} value={optionValue(opt)}>
                                                {optionLabel(opt)}
                                            </option>
                                        ))}
                                </select>
                            )}
                        </>
                    }
                />
            </details>
            {rescheduleOpen && (
                <PollCreateModal
                    groupId={poll.bp_group_id || 0}
                    poll={poll}
                    onClose={() => {
                        setRescheduleOpen(false);
                        queryClient.invalidateQueries({
                            queryKey: ['scheduler-poll', pollId, participantKey],
                        });
                        queryClient.invalidateQueries({ queryKey: ['activity'] });
                        queryClient.invalidateQueries({ queryKey: ['group-activity'] });
                        queryClient.invalidateQueries({ queryKey: ['group-meetings'] });
                        queryClient.invalidateQueries({ queryKey: ['group-meeting'] });
                    }}
                />
            )}

            {callDialog && (
                <ScopedPortal>
                    <div
                        {...callDateDialog.backdrop}
                        className="fixed inset-0 z-[10060] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4"
                    >
                        <div
                            {...callDateDialog.frame}
                            aria-label={__('Schedule this meeting', 'iarf-network')}
                            className="w-full max-w-lg max-h-[calc(100dvh-2rem)] rounded-2xl bg-white shadow-2xl overflow-hidden flex flex-col"
                        >
                            <div className="shrink-0 px-6 py-5 border-b border-gray-100 bg-gray-50">
                                <h3 className="text-lg font-bold text-gray-900">
                                    {__('Schedule this meeting', 'iarf-network')}
                                </h3>
                                <p className="text-sm text-gray-600 mt-1">
                                    {__(
                                        'Calling this option will schedule the linked meeting.',
                                        'iarf-network',
                                    )}
                                </p>
                            </div>
                            <div className="min-h-0 overflow-y-auto px-6 py-5 space-y-4">
                                <div className="rounded-xl border border-blue-100 bg-blue-50 px-4 py-3">
                                    <div className="text-xs font-bold uppercase tracking-wide text-blue-700">
                                        {__('Selected date', 'iarf-network')}
                                    </div>
                                    <div className="text-sm font-semibold text-gray-900 mt-1">
                                        {selectedCallOption
                                            ? optionLabel(selectedCallOption)
                                            : callDialog.optionValue}
                                    </div>
                                    {selectedCallOption && optionSubLabel(selectedCallOption) && (
                                        <div className="text-xs text-blue-700 mt-1">
                                            {optionSubLabel(selectedCallOption)}
                                        </div>
                                    )}
                                </div>

                                <label className="block">
                                    <span className="block text-sm font-bold text-gray-900">
                                        {__('Post text for this update', 'iarf-network')}
                                    </span>
                                    <span className="mt-1 block text-sm text-gray-600">
                                        {__(
                                            "Shown above the meeting card and included in the scheduled-meeting email. Leave this blank to keep the linked meeting's existing post text.",
                                            'iarf-network',
                                        )}
                                    </span>
                                    <textarea
                                        value={callDialog.announcement}
                                        placeholder={__(
                                            'The meeting date and time have been confirmed.',
                                            'iarf-network',
                                        )}
                                        maxLength={5000}
                                        onChange={(event) =>
                                            setCallDialog((current) =>
                                                current
                                                    ? {
                                                          ...current,
                                                          announcement: event.target.value,
                                                      }
                                                    : current,
                                            )
                                        }
                                        rows={3}
                                        className="mt-2 w-full rounded-lg border border-gray-300 p-2.5 text-sm"
                                    />
                                </label>

                                <label
                                    className={`flex items-start gap-3 rounded-xl border px-4 py-3 ${canAutoGenerateZoom ? 'border-gray-200 bg-white' : 'border-gray-100 bg-gray-50 text-gray-500'}`}
                                >
                                    <input
                                        type="checkbox"
                                        checked={callDialog.generateZoom && canAutoGenerateZoom}
                                        disabled={!canAutoGenerateZoom}
                                        onChange={(e) =>
                                            setCallDialog((current) =>
                                                current
                                                    ? { ...current, generateZoom: e.target.checked }
                                                    : current,
                                            )
                                        }
                                        className="mt-1"
                                    />
                                    <span>
                                        <span className="block font-bold text-gray-900">
                                            {__('Auto-generate a Zoom link', 'iarf-network')}
                                        </span>
                                        <span className="block text-sm mt-1">
                                            {canAutoGenerateZoom
                                                ? __(
                                                      'Create the Zoom meeting now so the scheduled card and notifications include the join link.',
                                                      'iarf-network',
                                                  )
                                                : __(
                                                      'Zoom auto-creation is only available for future meeting times.',
                                                      'iarf-network',
                                                  )}
                                        </span>
                                    </span>
                                </label>

                                <label className="flex items-start gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3">
                                    <input
                                        type="checkbox"
                                        checked={callDialog.sendScheduleNotification}
                                        onChange={(e) =>
                                            setCallDialog((current) =>
                                                current
                                                    ? {
                                                          ...current,
                                                          sendScheduleNotification:
                                                              e.target.checked,
                                                      }
                                                    : current,
                                            )
                                        }
                                        className="mt-1"
                                    />
                                    <span>
                                        <span className="block font-bold text-gray-900">
                                            {__(
                                                'Send the scheduled-meeting update',
                                                'iarf-network',
                                            )}
                                        </span>
                                        <span className="block text-sm text-gray-600 mt-1">
                                            {__(
                                                'Use the existing meeting notification flow after the date is set and any Zoom link is attached.',
                                                'iarf-network',
                                            )}
                                        </span>
                                    </span>
                                </label>

                                {callDialog.sendScheduleNotification && (
                                    <label className="block">
                                        <span className="block text-sm font-bold text-gray-900">
                                            {__(
                                                'Email subject for this update (optional)',
                                                'iarf-network',
                                            )}
                                        </span>
                                        <span className="mt-1 block text-sm text-gray-600">
                                            {__(
                                                'Used as the email subject for the scheduled-meeting email only. Leave blank to use the usual subject.',
                                                'iarf-network',
                                            )}
                                        </span>
                                        <input
                                            type="text"
                                            value={callDialog.notificationSubject}
                                            placeholder={__(
                                                'e.g. Meeting scheduled: Q3 planning (Working group)',
                                                'iarf-network',
                                            )}
                                            maxLength={160}
                                            onChange={(event) =>
                                                setCallDialog((current) =>
                                                    current
                                                        ? {
                                                              ...current,
                                                              notificationSubject:
                                                                  event.target.value,
                                                          }
                                                        : current,
                                                )
                                            }
                                            className="mt-2 w-full rounded-lg border border-gray-300 p-2.5 text-sm"
                                        />
                                    </label>
                                )}
                            </div>
                            <div className="shrink-0 px-6 py-4 border-t border-gray-100 bg-gray-50 flex flex-col-reverse sm:flex-row sm:justify-end gap-3">
                                <button
                                    type="button"
                                    data-autofocus
                                    onClick={() => setCallDialog(null)}
                                    disabled={callDateMutation.isPending}
                                    className="px-4 py-2 rounded-lg border border-gray-300 text-gray-700 font-semibold hover:bg-white disabled:opacity-50"
                                >
                                    {__('Cancel', 'iarf-network')}
                                </button>
                                <button
                                    type="button"
                                    onClick={() =>
                                        callDateMutation.mutate({
                                            optionValue: callDialog.optionValue,
                                            generateZoom:
                                                callDialog.generateZoom && canAutoGenerateZoom,
                                            sendScheduleNotification:
                                                callDialog.sendScheduleNotification,
                                            announcement: callDialog.announcement,
                                            notificationSubject: callDialog.notificationSubject,
                                        })
                                    }
                                    disabled={callDateMutation.isPending}
                                    className="px-4 py-2 rounded-lg bg-primary text-white font-semibold hover:opacity-90 disabled:opacity-50"
                                >
                                    {callDateMutation.isPending
                                        ? __('Scheduling...', 'iarf-network')
                                        : __('Call meeting date', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                    </div>
                </ScopedPortal>
            )}
        </div>
    );
}
