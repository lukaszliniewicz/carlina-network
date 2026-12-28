import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { toast } from '@/shared/feedback';
import { useState, useId } from 'react';
import { useForm } from 'react-hook-form';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
    createSchedulerPoll,
    updateSchedulerPoll,
    rescheduleSchedulerPoll,
    type SchedulerPoll,
    type SchedulerPollInput,
} from '@/api';
import { getUserTimezone } from '@/shared/utils/timezone';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import { HeaderRow, IconButton } from '@/shared/components/ui';
import { getApiErrorMessage } from '@/shared/utils/errors';
import SchedulingPollOptionsEditor from './SchedulingPollOptionsEditor';
import {
    buildSchedulingPollOptions,
    createSchedulingPollDraft,
    type SchedulingPollDraft,
} from '@/features/polls/schedulingPollOptions';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface PollFormValues {
    title: string;
    description: string;
    require_login: boolean;
    allow_editing: boolean;
    announcement: string;
    send_notifications: boolean;
    notification_subject: string;
}

interface PollCreateModalProps {
    groupId: number;
    poll?: SchedulerPoll | null;
    onClose: () => void;
}

export default function PollCreateModal({ groupId, poll = null, onClose }: PollCreateModalProps) {
    const queryClient = useQueryClient();
    const requiresTimes = Boolean(poll?.meeting_id);
    const isReschedule = Boolean(poll?.meeting_id && poll?.status === 'called');
    const [draft, setDraft] = useState<SchedulingPollDraft>(() => {
        const initial = createSchedulingPollDraft(
            poll?.poll_options || [],
            requiresTimes ? 'global' : 'none',
        );
        return requiresTimes && initial.timeMode === 'none'
            ? { ...initial, timeMode: 'global' }
            : initial;
    });
    const [timezone, setTimezone] = useState(() => poll?.timezone || getUserTimezone());
    const [opened] = useState(() => JSON.stringify([draft, timezone]));

    const {
        register,
        handleSubmit,
        formState: { errors, isSubmitting, isDirty },
    } = useForm<PollFormValues>({
        defaultValues: {
            title: poll?.title || '',
            description: poll?.description || '',
            require_login: poll?.settings?.require_login ?? true,
            allow_editing: poll?.settings?.allow_vote_editing ?? true,
            announcement: '',
            send_notifications: true,
            notification_subject: '',
        },
    });

    const requestClose = useGuardedClose(
        isDirty || JSON.stringify([draft, timezone]) !== opened,
        onClose,
    );

    const mutation = useMutation({
        mutationFn: async (data: PollFormValues) => {
            if (draft.selectedDates.length === 0)
                throw new Error(__('Please select at least one date.', 'iarf-network'));
            const built = buildSchedulingPollOptions(draft, { requireTimes: requiresTimes });
            if (Object.keys(built.invalidTimeTokens).length > 0) {
                throw new Error(
                    __('Correct the invalid times before saving the poll.', 'iarf-network'),
                );
            }
            if (built.missingTimeDates.length > 0) {
                throw new Error(
                    requiresTimes
                        ? __('Every meeting date needs at least one valid time.', 'iarf-network')
                        : __('Add a valid time or choose Dates only.', 'iarf-network'),
                );
            }
            if (built.options.length === 0)
                throw new Error(__('Please select at least one date.', 'iarf-network'));

            const pollPayload: SchedulerPollInput = {
                title: data.title,
                description: data.description || '',
                poll_options: built.options,
                bp_group_id: groupId,
                settings: {
                    require_login: !!data.require_login,
                    allow_vote_editing: !!data.allow_editing,
                    timezone: timezone,
                },
            };

            if (poll?.meeting_id && poll.status === 'called') {
                return rescheduleSchedulerPoll(poll.poll_id || poll.id, {
                    poll_options: built.options,
                    ...(data.announcement.trim() ? { announcement: data.announcement } : {}),
                    send_notifications: !!data.send_notifications,
                    ...(data.send_notifications && data.notification_subject.trim()
                        ? { notification_subject: data.notification_subject.trim() }
                        : {}),
                    ...(data.send_notifications
                        ? {
                              notification_occurrence_key: (
                                  window.crypto?.randomUUID?.() || `${Date.now()}-reschedule`
                              ).replace(/[^a-zA-Z0-9_-]/g, ''),
                          }
                        : {}),
                });
            }
            if (poll) {
                return updateSchedulerPoll(poll.poll_id || poll.id, pollPayload);
            }
            return createSchedulerPoll(pollPayload);
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-polls', groupId] });
            queryClient.invalidateQueries({ queryKey: ['group-activity', groupId] });
            if (poll) {
                queryClient.invalidateQueries({
                    queryKey: ['scheduler-poll', poll.poll_id || poll.id],
                });
            }
            onClose();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to save poll', 'iarf-network'))),
    });

    const titleId = useId();
    const fieldId = useId();
    const dialog = useModalDialog(() => void requestClose(), { closeOnBackdrop: false });

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10050] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white w-full max-w-2xl rounded-xl shadow-2xl flex flex-col max-h-[90vh]"
                >
                    <HeaderRow
                        size="sm"
                        className="p-5 border-b border-gray-100 bg-gray-50 rounded-t-xl"
                        actions={
                            <IconButton
                                onClick={() => void requestClose()}
                                className="text-gray-500 hover:text-gray-600"
                                variant="ghost"
                                size="sm"
                                icon="times"
                                aria-label={__('Close poll dialog', 'iarf-network')}
                            />
                        }
                    >
                        <h3 id={titleId} className="text-lg font-heading font-bold text-gray-800">
                            {isReschedule
                                ? __('Reschedule Meeting Poll', 'iarf-network')
                                : poll
                                  ? _x('Edit Poll', 'scheduling poll', 'iarf-network')
                                  : __('Create New Poll', 'iarf-network')}
                        </h3>
                    </HeaderRow>

                    <form
                        onSubmit={handleSubmit((values) => mutation.mutateAsync(values))}
                        className="p-6 overflow-y-auto custom-scrollbar flex-1"
                    >
                        <div className="space-y-6">
                            {poll && (poll.response_count || 0) > 0 && (
                                <div className="bg-amber-50 border border-amber-200 text-amber-800 p-4 rounded-lg text-sm">
                                    <div className="flex gap-2">
                                        <Icon
                                            name="triangle-exclamation"
                                            className="text-amber-500 mt-0.5 text-base"
                                        />
                                        <div>
                                            <strong className="block font-bold mb-0.5">
                                                {__('Existing Votes', 'iarf-network')}
                                            </strong>
                                            {isReschedule
                                                ? sprintf(
                                                      /* translators: %d: number of responses the poll already has. */
                                                      _n(
                                                          'This poll has %d response. Reopening it with new dates will clear all previous availability, and everyone will need to vote again.',
                                                          'This poll has %d response(s). Reopening it with new dates will clear all previous availability, and everyone will need to vote again.',
                                                          poll.response_count || 0,
                                                          'iarf-network',
                                                      ),
                                                      poll.response_count || 0,
                                                  )
                                                : sprintf(
                                                      /* translators: %d: number of responses the poll already has. */
                                                      _n(
                                                          'This poll already has %d response. Votes for removed or changed slots will be cleared. Replies saying none of the dates work will need to be submitted again if new or changed slots are offered.',
                                                          'This poll already has %d response(s). Votes for removed or changed slots will be cleared. Replies saying none of the dates work will need to be submitted again if new or changed slots are offered.',
                                                          poll.response_count || 0,
                                                          'iarf-network',
                                                      ),
                                                      poll.response_count || 0,
                                                  )}
                                        </div>
                                    </div>
                                </div>
                            )}
                            {!isReschedule && (
                                <div className="space-y-4">
                                    <div>
                                        <label
                                            htmlFor={`${fieldId}-title`}
                                            className="block text-sm font-bold text-gray-700 mb-1"
                                        >
                                            {__('Title', 'iarf-network')}
                                        </label>
                                        <input
                                            id={`${fieldId}-title`}
                                            {...register('title', { required: true })}
                                            className="w-full p-2 border border-gray-300 rounded"
                                            placeholder={__(
                                                'e.g. Next Meeting Date',
                                                'iarf-network',
                                            )}
                                        />
                                        {errors.title && (
                                            <span className="text-red-500 text-xs">
                                                {__('Required', 'iarf-network')}
                                            </span>
                                        )}
                                    </div>
                                    <div>
                                        <label
                                            htmlFor={`${fieldId}-description`}
                                            className="block text-sm font-bold text-gray-700 mb-1"
                                        >
                                            {__('Description', 'iarf-network')}
                                        </label>
                                        <textarea
                                            id={`${fieldId}-description`}
                                            {...register('description')}
                                            className="w-full p-2 border border-gray-300 rounded"
                                            rows={2}
                                        />
                                    </div>
                                </div>
                            )}

                            <SchedulingPollOptionsEditor
                                draft={draft}
                                onChange={setDraft}
                                timezone={timezone}
                                onTimezoneChange={setTimezone}
                                requireTimes={requiresTimes}
                                timezoneDisabled={requiresTimes}
                            />

                            {isReschedule ? (
                                <div className="pt-4 border-t border-gray-100 space-y-4">
                                    <label className="block">
                                        <span className="block text-sm font-bold text-gray-700 mb-1">
                                            {__(
                                                'Announcement for the reopened poll',
                                                'iarf-network',
                                            )}
                                        </span>
                                        <textarea
                                            {...register('announcement')}
                                            maxLength={5000}
                                            rows={3}
                                            className="w-full p-2.5 border border-gray-300 rounded-lg"
                                            placeholder={__(
                                                'We need to choose a new date. Please vote again…',
                                                'iarf-network',
                                            )}
                                        />
                                    </label>
                                    <label className="block">
                                        <span className="block text-sm font-bold text-gray-700 mb-1">
                                            {__('Email subject (optional)', 'iarf-network')}
                                        </span>
                                        <input
                                            {...register('notification_subject')}
                                            type="text"
                                            maxLength={160}
                                            className="w-full p-2.5 border border-gray-300 rounded-lg"
                                            placeholder={__(
                                                'e.g. Meeting rescheduled: Q3 planning (Working group)',
                                                'iarf-network',
                                            )}
                                        />
                                        <span className="block text-xs text-gray-500 mt-1">
                                            {__(
                                                'Used as the email subject for this notification only. Leave blank to use the usual subject.',
                                                'iarf-network',
                                            )}
                                        </span>
                                    </label>
                                    <label className="flex items-start gap-2 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            {...register('send_notifications')}
                                            className="mt-1 text-primary rounded"
                                        />
                                        <span>
                                            <span className="block text-sm font-bold text-gray-700">
                                                {__('Notify members again', 'iarf-network')}
                                            </span>
                                            <span className="block text-xs text-gray-500 mt-0.5">
                                                {__(
                                                    'Refresh the meeting card and send a fresh notification about the reopened poll.',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        </span>
                                    </label>
                                </div>
                            ) : (
                                <div className="pt-4 border-t border-gray-100 space-y-2">
                                    <label className="flex items-center gap-2 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            {...register('require_login')}
                                            className="text-primary rounded"
                                        />
                                        <span className="text-sm text-gray-700">
                                            {__('Require Login to Vote', 'iarf-network')}
                                        </span>
                                    </label>
                                    <label className="flex items-center gap-2 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            {...register('allow_editing')}
                                            className="text-primary rounded"
                                        />
                                        <span className="text-sm text-gray-700">
                                            {__(
                                                'Allow Participants to Change Vote',
                                                'iarf-network',
                                            )}
                                        </span>
                                    </label>
                                </div>
                            )}
                        </div>
                    </form>

                    <div className="p-5 border-t border-gray-100 bg-gray-50 flex justify-end gap-3 rounded-b-xl">
                        <button
                            onClick={() => void requestClose()}
                            className="px-4 py-2 text-gray-600 font-bold hover:bg-gray-200 rounded-lg"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            onClick={handleSubmit((values) => mutation.mutateAsync(values))}
                            disabled={isSubmitting || mutation.isPending}
                            className="bg-primary text-white px-6 py-2 rounded-lg font-bold hover:opacity-90 disabled:opacity-50"
                        >
                            {isSubmitting
                                ? isReschedule
                                    ? __('Reopening...', 'iarf-network')
                                    : poll
                                      ? __('Saving...', 'iarf-network')
                                      : __('Creating...', 'iarf-network')
                                : isReschedule
                                  ? __('Reopen poll', 'iarf-network')
                                  : poll
                                    ? __('Save Changes', 'iarf-network')
                                    : _x('Create Poll', 'scheduling poll', 'iarf-network')}
                        </button>
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
}
