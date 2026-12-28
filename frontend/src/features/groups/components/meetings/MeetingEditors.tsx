import type {
    CalendarCategory,
    GroupMeeting,
    GroupSettings,
    MeetingCalendarAudience,
    MeetingStorageProvider,
    MeetingType,
    UpdateGroupMeetingInput,
} from '@/api';
import { defaultMeetingReminders, type MeetingReminderSettings } from '@/api/meetings';
import { MeetingReminderFields } from './MeetingReminderFields';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __ } from '@/shared/i18n/wordpress';
import { useLmsConnections } from '@/features/lms/useLmsConnections';
import { formatForInput, getUserTimezone, inputToUTC } from '@/shared/utils/timezone';
import { useMeetingEditorDraft } from './useMeetingEditorDraft';
import { MeetingPostEditor } from './MeetingPostEditor';
import { meetingPostIsValid } from './meetingPostContent';

export function MeetingEditorActions({
    isSaving,
    conflict = false,
    disabled = false,
    onCancel,
}: {
    isSaving: boolean;
    conflict?: boolean;
    disabled?: boolean;
    onCancel: () => void;
}) {
    const picturesPending = usePicturesPending();
    return (
        <div className="sticky bottom-0 -mx-5 sm:-mx-6 px-5 sm:px-6 py-4 bg-meeting-surface/95 backdrop-blur border-t border-meeting-line flex justify-end gap-3">
            <button
                type="button"
                onClick={onCancel}
                disabled={isSaving}
                className="px-4 py-2 rounded-lg border border-meeting-outline bg-meeting-surface text-sm font-bold text-meeting-body hover:bg-meeting-inset disabled:opacity-50"
            >
                {__('Cancel', 'iarf-network')}
            </button>
            <button
                type="submit"
                disabled={isSaving || conflict || disabled || picturesPending}
                className="px-4 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 disabled:opacity-50"
            >
                {isSaving ? __('Saving...', 'iarf-network') : __('Save changes', 'iarf-network')}
            </button>
        </div>
    );
}

export function MeetingOverviewEditor({
    meeting,
    types,
    isSaving,
    onSave,
    onCancel,
}: {
    meeting: GroupMeeting;
    types: MeetingType[];
    isSaving: boolean;
    onSave: (data: UpdateGroupMeetingInput) => void;
    onCancel: () => void;
}) {
    const { draft, setDraft, conflict, reload } = useMeetingEditorDraft({
        title: meeting.title || '',
        type_id: meeting.type_id ? String(meeting.type_id) : '',
        announcement: meeting.announcement || '',
        description: meeting.description || '',
    });
    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                if (isSaving || conflict || !meetingPostIsValid(draft.announcement)) return;
                onSave({ ...draft, type_id: draft.type_id ? Number(draft.type_id) : 0 });
            }}
            className="bg-meeting-surface border border-meeting-line rounded-xl p-5 sm:p-6 space-y-5"
        >
            <fieldset disabled={isSaving} className="min-w-0 space-y-5">
                {conflict && (
                    <div
                        role="status"
                        className="p-3 rounded-lg bg-meeting-warning-surface text-amber-900 text-sm"
                    >
                        {__(
                            'This meeting changed while you were editing. Your draft is preserved; review the latest version before saving.',
                            'iarf-network',
                        )}
                        <button
                            type="button"
                            className="block mt-2 font-bold underline"
                            onClick={reload}
                        >
                            {__('Discard draft and reload', 'iarf-network')}
                        </button>
                    </div>
                )}
                <div>
                    <h4 className="text-lg font-bold text-meeting-heading">
                        {__('Edit overview', 'iarf-network')}
                    </h4>
                    <p className="text-sm text-meeting-muted">
                        {__('Update the meeting’s identity and description.', 'iarf-network')}
                    </p>
                </div>
                <div>
                    <label
                        htmlFor="meeting-editors-title"
                        className="block text-sm font-bold text-meeting-body mb-1"
                    >
                        {__('Title *', 'iarf-network')}
                    </label>
                    <input
                        id="meeting-editors-title"
                        required
                        value={draft.title}
                        onChange={(event) => setDraft({ ...draft, title: event.target.value })}
                        className="w-full p-2.5 border border-meeting-outline rounded-lg"
                    />
                </div>
                <div>
                    <label
                        htmlFor="meeting-editors-type"
                        className="block text-sm font-bold text-meeting-body mb-1"
                    >
                        {__('Type', 'iarf-network')}
                    </label>
                    <select
                        id="meeting-editors-type"
                        value={draft.type_id}
                        onChange={(event) => setDraft({ ...draft, type_id: event.target.value })}
                        className="w-full p-2.5 border border-meeting-outline rounded-lg bg-meeting-surface"
                    >
                        <option value="">{__('No type', 'iarf-network')}</option>
                        {types.map((type) => (
                            <option key={type.id} value={type.id}>
                                {type.name}
                            </option>
                        ))}
                    </select>
                </div>
                <MeetingPostEditor
                    value={draft.announcement}
                    onChange={(announcement) => setDraft({ ...draft, announcement })}
                    disabled={isSaving}
                />
                <div>
                    <label
                        htmlFor="meeting-editors-description"
                        className="block text-sm font-bold text-meeting-body mb-1"
                    >
                        {__('Meeting description', 'iarf-network')}
                    </label>
                    <p className="mb-2 text-xs text-meeting-muted">
                        {__(
                            'Stable information shown inside the card and used for calendar details.',
                            'iarf-network',
                        )}
                    </p>
                    <textarea
                        id="meeting-editors-description"
                        value={draft.description}
                        onChange={(event) =>
                            setDraft({ ...draft, description: event.target.value })
                        }
                        rows={8}
                        className="w-full p-2.5 border border-meeting-outline rounded-lg"
                    />
                </div>
                <MeetingEditorActions
                    isSaving={isSaving}
                    conflict={conflict}
                    disabled={!meetingPostIsValid(draft.announcement)}
                    onCancel={onCancel}
                />
            </fieldset>
        </form>
    );
}

export function MeetingSchedulingEditor({
    meeting,
    isSaving,
    onSave,
    onCancel,
}: {
    meeting: GroupMeeting;
    isSaving: boolean;
    onSave: (data: UpdateGroupMeetingInput) => void;
    onCancel: () => void;
}) {
    const timezoneControlledByPoll =
        Boolean(meeting.scheduling_poll_id) && (meeting.status === 'polling' || !meeting.start_at);
    const { draft, setDraft, conflict, reload } = useMeetingEditorDraft<{
        start_at: string;
        timezone: string;
        duration_minutes: number;
        zoom_join_url: string;
        zoom_passcode: string;
        generate_zoom: boolean;
        send_schedule_notification: boolean;
        notification_subject: string;
    }>({
        start_at: formatForInput(meeting.start_at, meeting.timezone || getUserTimezone()) || '',
        timezone: meeting.timezone || getUserTimezone(),
        duration_minutes: meeting.duration_minutes || 60,
        zoom_join_url: meeting.zoom_join_url || '',
        zoom_passcode: meeting.zoom_passcode || '',
        generate_zoom: false,
        send_schedule_notification: false,
        notification_subject: '',
    });
    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                if (isSaving || conflict) return;
                onSave({
                    ...(!timezoneControlledByPoll
                        ? {
                              ...(draft.start_at
                                  ? { start_at: inputToUTC(draft.start_at, draft.timezone) }
                                  : {}),
                              timezone: draft.timezone,
                              duration_minutes: Number(draft.duration_minutes) || 60,
                              zoom_join_url: draft.zoom_join_url,
                              zoom_passcode: draft.zoom_passcode,
                              generate_zoom: draft.generate_zoom,
                              send_schedule_notification: draft.send_schedule_notification,
                              ...(draft.send_schedule_notification &&
                              draft.notification_subject.trim()
                                  ? { notification_subject: draft.notification_subject.trim() }
                                  : {}),
                          }
                        : {}),
                });
            }}
            className="bg-meeting-surface border border-meeting-line rounded-xl p-5 sm:p-6 space-y-5"
        >
            <fieldset disabled={isSaving} className="min-w-0 space-y-5">
                {conflict && (
                    <div
                        role="status"
                        className="p-3 rounded-lg bg-meeting-warning-surface text-amber-900 text-sm"
                    >
                        {__(
                            'This meeting changed while you were editing. Your draft is preserved; review the latest version before saving.',
                            'iarf-network',
                        )}
                        <button
                            type="button"
                            className="block mt-2 font-bold underline"
                            onClick={reload}
                        >
                            {__('Discard draft and reload', 'iarf-network')}
                        </button>
                    </div>
                )}
                <div>
                    <h4 className="text-lg font-bold text-meeting-heading">
                        {__('Edit scheduling', 'iarf-network')}
                    </h4>
                    <p className="text-sm text-meeting-muted">
                        {__(
                            'Change the scheduled time, duration, or video-call details.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                {!timezoneControlledByPoll ? (
                    <div>
                        <label
                            htmlFor="meeting-editors-date-and-time"
                            className="block text-sm font-bold text-meeting-body mb-1"
                        >
                            {__('Date and time *', 'iarf-network')}
                        </label>
                        <input
                            id="meeting-editors-date-and-time"
                            required
                            type="datetime-local"
                            value={draft.start_at}
                            onChange={(event) =>
                                setDraft({ ...draft, start_at: event.target.value })
                            }
                            className="w-full p-2.5 border border-meeting-outline rounded-lg"
                        />
                    </div>
                ) : (
                    <div className="rounded-lg bg-meeting-warning-surface border border-amber-100 p-3 text-sm text-amber-900">
                        {__(
                            'The meeting date is controlled by its open scheduling poll. Call a winning option before changing its schedule or video-call details.',
                            'iarf-network',
                        )}
                    </div>
                )}
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <TimezoneCombobox
                        label={__('Timezone', 'iarf-network')}
                        value={draft.timezone}
                        onChange={(timezone) => setDraft((current) => ({ ...current, timezone }))}
                        disabled={timezoneControlledByPoll}
                        required
                        description={
                            timezoneControlledByPoll
                                ? __(
                                      'The open scheduling poll owns the timezone and duration. Choose the winning time before changing them.',
                                      'iarf-network',
                                  )
                                : undefined
                        }
                    />
                    <div>
                        <label
                            htmlFor="meeting-editors-duration"
                            className="block text-sm font-bold text-meeting-body mb-1"
                        >
                            {__('Duration', 'iarf-network')}
                        </label>
                        <input
                            id="meeting-editors-duration"
                            type="number"
                            min="1"
                            value={draft.duration_minutes}
                            onChange={(event) =>
                                setDraft({ ...draft, duration_minutes: Number(event.target.value) })
                            }
                            disabled={timezoneControlledByPoll}
                            className="w-full p-2.5 border border-meeting-outline rounded-lg disabled:cursor-not-allowed disabled:bg-meeting-raised disabled:text-meeting-muted"
                        />
                        {timezoneControlledByPoll && (
                            <p className="mt-1 text-xs text-meeting-muted">
                                {__('The open scheduling poll owns this duration.', 'iarf-network')}
                            </p>
                        )}
                    </div>
                </div>
                {!timezoneControlledByPoll && (
                    <>
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label
                                    htmlFor="meeting-editors-zoom-join-url"
                                    className="block text-sm font-bold text-meeting-body mb-1"
                                >
                                    {__('Zoom join URL', 'iarf-network')}
                                </label>
                                <input
                                    id="meeting-editors-zoom-join-url"
                                    type="url"
                                    value={draft.zoom_join_url}
                                    onChange={(event) =>
                                        setDraft({
                                            ...draft,
                                            zoom_join_url: event.target.value,
                                            generate_zoom: false,
                                        })
                                    }
                                    className="w-full p-2.5 border border-meeting-outline rounded-lg"
                                    placeholder="https://zoom.us/j/..."
                                />
                            </div>
                            <div>
                                <label
                                    htmlFor="meeting-editors-zoom-passcode"
                                    className="block text-sm font-bold text-meeting-body mb-1"
                                >
                                    {__('Zoom passcode', 'iarf-network')}
                                </label>
                                <input
                                    id="meeting-editors-zoom-passcode"
                                    value={draft.zoom_passcode}
                                    onChange={(event) =>
                                        setDraft({ ...draft, zoom_passcode: event.target.value })
                                    }
                                    className="w-full p-2.5 border border-meeting-outline rounded-lg"
                                />
                            </div>
                        </div>
                        {!meeting.zoom_join_url && (
                            <label className="flex items-center gap-2 text-sm font-medium text-meeting-body">
                                <input
                                    type="checkbox"
                                    checked={draft.generate_zoom}
                                    onChange={(event) =>
                                        setDraft({
                                            ...draft,
                                            generate_zoom: event.target.checked,
                                            zoom_join_url: event.target.checked
                                                ? ''
                                                : draft.zoom_join_url,
                                        })
                                    }
                                />{' '}
                                {__('Auto-generate a Zoom meeting', 'iarf-network')}
                            </label>
                        )}
                        {meeting.start_at && (
                            <label className="flex items-center gap-2 text-sm font-medium text-meeting-body">
                                <input
                                    type="checkbox"
                                    checked={draft.send_schedule_notification}
                                    onChange={(event) =>
                                        setDraft({
                                            ...draft,
                                            send_schedule_notification: event.target.checked,
                                        })
                                    }
                                />{' '}
                                {__('Email members about this scheduling update', 'iarf-network')}
                            </label>
                        )}
                        {meeting.start_at && draft.send_schedule_notification && (
                            <label className="block text-sm font-bold text-meeting-body">
                                {__('Email subject (optional)', 'iarf-network')}
                                <input
                                    value={draft.notification_subject}
                                    maxLength={160}
                                    onChange={(event) =>
                                        setDraft({
                                            ...draft,
                                            notification_subject: event.target.value,
                                        })
                                    }
                                    placeholder={__(
                                        'e.g. Meeting rescheduled: Q3 planning (Working group)',
                                        'iarf-network',
                                    )}
                                    className="mt-1 w-full p-2.5 border border-meeting-outline rounded-lg font-normal"
                                />
                                <span className="mt-1 block text-xs font-normal text-meeting-muted">
                                    {__(
                                        'Used as the email subject for this scheduling update only. Leave blank to use the usual subject.',
                                        'iarf-network',
                                    )}
                                </span>
                            </label>
                        )}
                    </>
                )}
                {timezoneControlledByPoll ? (
                    <div className="sticky bottom-0 -mx-5 flex justify-end border-t border-meeting-line bg-meeting-surface/95 px-5 py-4 backdrop-blur sm:-mx-6 sm:px-6">
                        <button
                            type="button"
                            onClick={onCancel}
                            className="px-4 py-2 rounded-lg border border-meeting-outline bg-meeting-surface text-sm font-bold text-meeting-body hover:bg-meeting-inset"
                        >
                            {__('Close', 'iarf-network')}
                        </button>
                    </div>
                ) : (
                    <MeetingEditorActions
                        isSaving={isSaving}
                        conflict={conflict}
                        onCancel={onCancel}
                    />
                )}
            </fieldset>
        </form>
    );
}

export function MeetingSettingsEditor({
    meeting,
    participantCount = 0,
    settings,
    calendarCategories,
    isSaving,
    onSave,
    onCancel,
}: {
    meeting: GroupMeeting;
    participantCount?: number;
    settings?: GroupSettings;
    calendarCategories: CalendarCategory[];
    isSaving: boolean;
    onSave: (data: UpdateGroupMeetingInput) => void;
    onCancel: () => void;
}) {
    const driveConnected = useLmsConnections().google_drive;
    const { draft, setDraft, conflict, reload } = useMeetingEditorDraft<{
        storage_provider: MeetingStorageProvider;
        gdrive_parent_id: string;
        export_to_calendar: boolean;
        calendar_category_id: string;
        calendar_audience: MeetingCalendarAudience;
        share_zoom_with_calendar: boolean;
        notify_all: boolean;
        reminders: MeetingReminderSettings;
    }>({
        storage_provider: meeting.storage_provider || 'gdrive',
        gdrive_parent_id: meeting.gdrive_parent_id || settings?.meeting_gdrive_parent?.id || '',
        export_to_calendar: !!meeting.export_to_calendar,
        calendar_category_id: meeting.calendar_category_id
            ? String(meeting.calendar_category_id)
            : '',
        calendar_audience: meeting.calendar_audience || 'network_members',
        share_zoom_with_calendar: meeting.share_zoom_with_calendar ?? true,
        notify_all: !!meeting.notify_all,
        reminders: meeting.reminders || defaultMeetingReminders(),
    });
    const folders = settings?.gdrive_folders || [];
    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                if (isSaving || conflict) return;
                onSave({
                    ...draft,
                    calendar_category_id: draft.calendar_category_id
                        ? Number(draft.calendar_category_id)
                        : 0,
                });
            }}
            className="bg-meeting-surface border border-meeting-line rounded-xl p-5 sm:p-6 space-y-6"
        >
            <fieldset disabled={isSaving} className="min-w-0 space-y-6">
                {conflict && (
                    <div
                        role="status"
                        className="p-3 rounded-lg bg-meeting-warning-surface text-amber-900 text-sm"
                    >
                        {__(
                            'This meeting changed while you were editing. Your draft is preserved; review the latest version before saving.',
                            'iarf-network',
                        )}
                        <button
                            type="button"
                            className="block mt-2 font-bold underline"
                            onClick={reload}
                        >
                            {__('Discard draft and reload', 'iarf-network')}
                        </button>
                    </div>
                )}
                <div>
                    <h4 className="text-lg font-bold text-meeting-heading">
                        {__('Edit settings', 'iarf-network')}
                    </h4>
                    <p className="text-sm text-meeting-muted">
                        {__(
                            'Configure storage, shared-calendar visibility, and notifications.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <MeetingReminderFields
                    value={draft.reminders}
                    participantCount={participantCount}
                    selectedOnly={meeting.notification_audience === 'selected'}
                    awaitingDate={!meeting.start_at}
                    onChange={(reminders) => setDraft({ ...draft, reminders })}
                />
                <div>
                    <label
                        htmlFor="meeting-editors-storage"
                        className="block text-sm font-bold text-meeting-body mb-1"
                    >
                        {__('Storage', 'iarf-network')}
                    </label>
                    <select
                        id="meeting-editors-storage"
                        value={draft.storage_provider}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                storage_provider: event.target
                                    .value as typeof draft.storage_provider,
                            })
                        }
                        className="w-full p-2.5 border border-meeting-outline rounded-lg bg-meeting-surface"
                    >
                        <option value="gdrive" disabled={!driveConnected}>
                            {__('Google Drive meeting folder', 'iarf-network')}
                        </option>
                        <option value="local">{__('Private local storage', 'iarf-network')}</option>
                    </select>
                    {meeting.gdrive_folder_id && (
                        <p className="text-xs text-meeting-muted mt-1">
                            {__(
                                'The existing Drive folder remains tracked when local storage is active and will be reused if Drive is enabled again.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </div>
                {draft.storage_provider === 'gdrive' &&
                    driveConnected &&
                    !meeting.gdrive_folder_id &&
                    folders.length > 0 && (
                        <div>
                            <label
                                htmlFor="meeting-editors-drive-parent"
                                className="block text-sm font-bold text-meeting-body mb-1"
                            >
                                {__('Drive parent', 'iarf-network')}
                            </label>
                            <select
                                id="meeting-editors-drive-parent"
                                value={draft.gdrive_parent_id}
                                onChange={(event) =>
                                    setDraft({ ...draft, gdrive_parent_id: event.target.value })
                                }
                                className="w-full p-2.5 border border-meeting-outline rounded-lg bg-meeting-surface"
                            >
                                <option value="">{__('Use group default', 'iarf-network')}</option>
                                {folders.map((folder) => (
                                    <option key={folder.id} value={folder.id}>
                                        {folder.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                <div className="border-t border-meeting-line-soft pt-5 space-y-4">
                    <label className="flex items-center gap-2 text-sm font-medium text-meeting-body">
                        <input
                            type="checkbox"
                            checked={draft.export_to_calendar}
                            onChange={(event) =>
                                setDraft({ ...draft, export_to_calendar: event.target.checked })
                            }
                        />{' '}
                        {__('Publish this meeting to the shared calendar', 'iarf-network')}
                    </label>
                    {draft.export_to_calendar && (
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label
                                    htmlFor="meeting-editors-calendar-category"
                                    className="block text-sm font-bold text-meeting-body mb-1"
                                >
                                    {__('Calendar category *', 'iarf-network')}
                                </label>
                                <select
                                    id="meeting-editors-calendar-category"
                                    required
                                    value={draft.calendar_category_id}
                                    onChange={(event) =>
                                        setDraft({
                                            ...draft,
                                            calendar_category_id: event.target.value,
                                        })
                                    }
                                    className="w-full p-2.5 border border-meeting-outline rounded-lg bg-meeting-surface"
                                >
                                    <option value="">
                                        {__('Select category', 'iarf-network')}
                                    </option>
                                    {calendarCategories.map((category) => (
                                        <option key={category.id} value={category.id}>
                                            {category.category_name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label
                                    htmlFor="meeting-editors-audience"
                                    className="block text-sm font-bold text-meeting-body mb-1"
                                >
                                    {__('Audience', 'iarf-network')}
                                </label>
                                <select
                                    id="meeting-editors-audience"
                                    value={draft.calendar_audience}
                                    onChange={(event) =>
                                        setDraft({
                                            ...draft,
                                            calendar_audience: event.target
                                                .value as typeof draft.calendar_audience,
                                        })
                                    }
                                    className="w-full p-2.5 border border-meeting-outline rounded-lg bg-meeting-surface"
                                >
                                    <option value="network_members">
                                        {__('Network members', 'iarf-network')}
                                    </option>
                                    <option value="public">{__('Public', 'iarf-network')}</option>
                                </select>
                            </div>
                        </div>
                    )}
                    <label className="flex items-center gap-2 text-sm font-medium text-meeting-body">
                        <input
                            type="checkbox"
                            checked={draft.share_zoom_with_calendar}
                            onChange={(event) =>
                                setDraft({
                                    ...draft,
                                    share_zoom_with_calendar: event.target.checked,
                                })
                            }
                        />{' '}
                        {__('Include Zoom details in calendar publishing', 'iarf-network')}
                    </label>
                    <label className="flex items-center gap-2 text-sm font-medium text-meeting-body">
                        <input
                            type="checkbox"
                            checked={draft.notify_all}
                            onChange={(event) =>
                                setDraft({ ...draft, notify_all: event.target.checked })
                            }
                        />{' '}
                        {__('Force immediate notifications to all group members', 'iarf-network')}
                    </label>
                </div>
                <MeetingEditorActions isSaving={isSaving} conflict={conflict} onCancel={onCancel} />
            </fieldset>
        </form>
    );
}
