import type { CalendarCategory, GroupMeeting } from '@/api';
import { createMeetingRepublishNotificationOccurrenceKey } from '@/api';
import Icon from '@/shared/components/Icon';
import { confirmDialog } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatList } from '@/shared/i18n/locale';
import { InfoPanel } from './MeetingInfoPanel';
import type { useMeetingWorkspaceCommands } from './useMeetingWorkspaceCommands';

interface Props {
    meeting: GroupMeeting;
    calendarCategories: CalendarCategory[];
    commands: ReturnType<typeof useMeetingWorkspaceCommands>;
    publishCategoryId: string;
    setPublishCategoryOverride: (category: string) => void;
    republishSubject: string;
    setRepublishSubject: (subject: string) => void;
    onDelete: (meetingId: number) => void;
}
export function MeetingSettingsPanel({
    meeting,
    calendarCategories,
    commands,
    publishCategoryId,
    setPublishCategoryOverride,
    republishSubject,
    setRepublishSubject,
    onDelete,
}: Props) {
    const { publishMutation, syncMutation, unpublishMutation, republishMutation } = commands;
    // Each of these is sent only after the person has said yes, and names who is mailed or what becomes public.
    const publishPublicly = async () => {
        const confirmed = await confirmDialog({
            title: __('Publish publicly?', 'iarf-network'),
            message: meeting.share_zoom_with_calendar
                ? __(
                      'This puts the meeting on the public calendar, where anyone can see it, with its Zoom call link.',
                      'iarf-network',
                  )
                : __(
                      'This puts the meeting on the public calendar, where anyone can see it.',
                      'iarf-network',
                  ),
            confirmLabel: __('Publish publicly', 'iarf-network'),
        });
        if (!confirmed) return;
        publishMutation.mutate({
            calendar_audience: 'public',
            share_zoom_with_calendar: meeting.share_zoom_with_calendar,
            calendar_category_id: Number(publishCategoryId),
        });
    };
    const republishAndEmail = async () => {
        const confirmed = await confirmDialog({
            title: __('Republish and email?', 'iarf-network'),
            message:
                meeting.notification_audience === 'selected'
                    ? __('The people selected for this meeting are emailed again.', 'iarf-network')
                    : __('Everyone in the group is emailed again.', 'iarf-network'),
            confirmLabel: __('Republish and email', 'iarf-network'),
        });
        if (!confirmed) return;
        // The key is made for this confirmed send, so a retry of the same request cannot mail people twice.
        republishMutation.mutate({
            send_email_notifications: true,
            notification_occurrence_key: createMeetingRepublishNotificationOccurrenceKey(),
            ...(republishSubject.trim() ? { notification_subject: republishSubject.trim() } : {}),
        });
    };
    return (
        <>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                <InfoPanel title={__('Storage', 'iarf-network')} icon="folder-open">
                    <div className="font-bold text-meeting-heading">
                        {meeting.storage_provider === 'gdrive'
                            ? __('Google Drive', 'iarf-network')
                            : __('Private local storage', 'iarf-network')}
                    </div>
                    {meeting.gdrive_folder_name && (
                        <div className="text-xs text-meeting-muted mt-1">
                            {meeting.gdrive_folder_name}
                        </div>
                    )}
                </InfoPanel>
                <InfoPanel title={__('Calendar publishing', 'iarf-network')} icon="calendar">
                    <div className="font-bold text-meeting-heading">
                        {meeting.calendar_event_id
                            ? __('Published', 'iarf-network')
                            : __('Not published', 'iarf-network')}
                    </div>
                    {meeting.calendar_event_id && (
                        <div className="text-xs text-meeting-muted mt-1">
                            {meeting.calendar_audience === 'public'
                                ? __('Public audience', 'iarf-network')
                                : __('Network members', 'iarf-network')}
                        </div>
                    )}
                </InfoPanel>
                <InfoPanel title={__('Notifications', 'iarf-network')} icon="bell">
                    <div className="font-bold text-meeting-heading">
                        {meeting.notify_all
                            ? __('Forced notifications enabled', 'iarf-network')
                            : __('Normal group preferences', 'iarf-network')}
                    </div>
                </InfoPanel>
            </div>

            <section className="bg-meeting-surface border border-meeting-line rounded-xl p-5 space-y-2">
                <h4 className="font-bold text-meeting-heading">
                    {__('Automatic reminders', 'iarf-network')}
                </h4>
                <p className="text-sm text-meeting-body">
                    {meeting.reminders?.enabled
                        ? sprintf(
                              /* translators: 1: day counts before the meeting, joined into a list (the plural form follows the last number), 2: who receives the reminder, 3: delivery channels. */
                              _n(
                                  '%1$s day before the meeting · %2$s · %3$s',
                                  '%1$s days before the meeting · %2$s · %3$s',
                                  Number(
                                      meeting.reminders.days_before[
                                          meeting.reminders.days_before.length - 1
                                      ] ?? 0,
                                  ),
                                  'iarf-network',
                              ),
                              formatList(meeting.reminders.days_before.map(String)),
                              meeting.reminders.audience === 'selected' ||
                                  meeting.notification_audience === 'selected'
                                  ? __('Meeting participants', 'iarf-network')
                                  : __('Whole group', 'iarf-network'),
                              meeting.reminders.channels
                                  .map((c) =>
                                      c === 'in_app'
                                          ? __('In the Network', 'iarf-network')
                                          : c === 'email'
                                            ? __('Email', 'iarf-network')
                                            : __('Push', 'iarf-network'),
                                  )
                                  .join(', '),
                          )
                        : __('Off', 'iarf-network')}
                </p>
                <p className="text-xs text-meeting-muted">
                    {__(
                        'Use Edit settings to change reminders. Recipients’ notification preferences apply.',
                        'iarf-network',
                    )}
                    {!meeting.start_at && meeting.reminders?.enabled ? (
                        <> {__('Waiting for the final meeting date.', 'iarf-network')}</>
                    ) : null}
                </p>
            </section>

            <section className="bg-meeting-surface border border-meeting-line rounded-xl p-5 space-y-4">
                <div>
                    <h4 className="font-bold text-meeting-heading">
                        {__('Calendar publishing', 'iarf-network')}
                    </h4>
                    <p className="text-sm text-meeting-muted">
                        {__(
                            'Publish, synchronize, or remove this meeting from the shared calendar.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                {!meeting.start_at && (
                    <div className="text-sm text-meeting-muted">
                        {__('Choose a poll date before publishing this meeting.', 'iarf-network')}
                    </div>
                )}
                {!meeting.calendar_event_id && (
                    <div className="max-w-sm">
                        <label
                            htmlFor="meeting-settings-panel-calendar-category"
                            className="block text-xs font-bold text-meeting-secondary mb-1"
                        >
                            {__('Calendar category *', 'iarf-network')}
                        </label>
                        <select
                            id="meeting-settings-panel-calendar-category"
                            value={publishCategoryId}
                            onChange={(e) => setPublishCategoryOverride(e.target.value)}
                            className="w-full p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-sm"
                            disabled={!meeting.start_at}
                        >
                            <option value="">{__('Select category', 'iarf-network')}</option>
                            {calendarCategories.map((category) => (
                                <option key={category.id} value={category.id}>
                                    {category.category_name}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
                <div className="flex flex-wrap gap-2">
                    {!meeting.calendar_event_id ? (
                        <>
                            <button
                                disabled={
                                    !meeting.start_at ||
                                    !publishCategoryId ||
                                    publishMutation.isPending
                                }
                                onClick={() =>
                                    publishMutation.mutate({
                                        calendar_audience: 'network_members',
                                        share_zoom_with_calendar: meeting.share_zoom_with_calendar,
                                        calendar_category_id: Number(publishCategoryId),
                                    })
                                }
                                className="px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 disabled:opacity-50"
                            >
                                {__('Publish for members', 'iarf-network')}
                            </button>
                            <button
                                disabled={
                                    !meeting.start_at ||
                                    !publishCategoryId ||
                                    publishMutation.isPending
                                }
                                onClick={() => void publishPublicly()}
                                className="px-3 py-2 rounded-lg bg-meeting-surface border border-meeting-outline text-sm font-bold hover:bg-meeting-inset disabled:opacity-50"
                            >
                                {__('Publish publicly', 'iarf-network')}
                            </button>
                        </>
                    ) : (
                        <>
                            <button
                                onClick={() => syncMutation.mutate()}
                                disabled={syncMutation.isPending}
                                className="px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 disabled:opacity-50"
                            >
                                {__('Sync calendar', 'iarf-network')}
                            </button>
                            <button
                                onClick={() => unpublishMutation.mutate()}
                                disabled={unpublishMutation.isPending}
                                className="px-3 py-2 rounded-lg bg-meeting-surface border border-meeting-outline text-sm font-bold hover:bg-meeting-inset disabled:opacity-50"
                            >
                                {__('Unpublish', 'iarf-network')}
                            </button>
                        </>
                    )}
                </div>
            </section>

            <section className="bg-meeting-surface border border-meeting-line rounded-xl p-5 space-y-4">
                <div>
                    <h4 className="font-bold text-meeting-heading">
                        {__('Group feed', 'iarf-network')}
                    </h4>
                    <p className="text-sm text-meeting-muted">
                        {__(
                            'Republish the meeting announcement when members need a reminder.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <label className="block max-w-md text-sm font-bold text-meeting-body">
                    {__('Email subject (optional)', 'iarf-network')}
                    <input
                        value={republishSubject}
                        maxLength={160}
                        onChange={(event) => setRepublishSubject(event.target.value)}
                        placeholder={__(
                            'e.g. Meeting reminder: Q3 planning (Working group)',
                            'iarf-network',
                        )}
                        aria-describedby="meeting-republish-subject-help"
                        className="mt-1 w-full p-2 border border-meeting-outline rounded-lg font-normal"
                    />
                    <span
                        id="meeting-republish-subject-help"
                        className="mt-1 block text-xs font-normal text-meeting-muted"
                    >
                        {__(
                            'Used as the email subject only for “Republish and email”. Leave blank to use the usual subject.',
                            'iarf-network',
                        )}
                    </span>
                </label>
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        onClick={() =>
                            republishMutation.mutate({
                                send_email_notifications: false,
                            })
                        }
                        disabled={republishMutation.isPending}
                        className="px-3 py-2 rounded-lg bg-meeting-surface border border-meeting-outline text-sm font-bold hover:bg-meeting-inset disabled:opacity-50 inline-flex items-center gap-2"
                    >
                        <Icon name="rotate-right" /> {__('Republish', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        onClick={() => void republishAndEmail()}
                        disabled={republishMutation.isPending}
                        className="px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 disabled:opacity-50 inline-flex items-center gap-2"
                    >
                        <Icon name="envelope" /> {__('Republish and email', 'iarf-network')}
                    </button>
                </div>
            </section>

            <section className="bg-red-50 border border-red-100 rounded-xl p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h4 className="font-bold text-red-900">
                        {__('Delete meeting', 'iarf-network')}
                    </h4>
                    <p className="text-sm text-red-700">
                        {__(
                            'The Drive folder will move to Trash; private local files will be permanently deleted.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <button
                    type="button"
                    onClick={() => onDelete(meeting.id)}
                    disabled={commands.isPending}
                    className="px-4 py-2 rounded-lg bg-meeting-surface border border-red-200 text-red-700 font-bold hover:bg-red-100"
                >
                    {__('Delete meeting', 'iarf-network')}
                </button>
            </section>
        </>
    );
}
