import type { ComponentProps } from 'react';
import type { getCalCategories } from '@/api/events';
import { __ } from '@/shared/i18n/wordpress';
import type { MeetingEditorValues } from './meetingDraftValues';
import { draftInput } from './MeetingDraftFields';
import { MeetingPostEditor } from '../MeetingPostEditor';
import { defaultMeetingReminders } from '@/api/meetings';
import { MeetingReminderFields } from '../MeetingReminderFields';
type Category = Awaited<ReturnType<typeof getCalCategories>>[number];
type Props = {
    values: MeetingEditorValues;
    categories: Category[];
    onChange: (patch: Partial<MeetingEditorValues>) => void;
    disabled?: boolean;
};
function Toggle({ children, ...props }: ComponentProps<'input'>) {
    return (
        <label className="flex items-start gap-2 text-sm text-meeting-body">
            <input type="checkbox" {...props} />
            <span>{children}</span>
        </label>
    );
}
export function MeetingDraftOptions({ values: v, categories, onChange, disabled = false }: Props) {
    return (
        <div className="space-y-4">
            <div data-draft-field="reminders">
                <MeetingReminderFields
                    value={v.reminders || defaultMeetingReminders()}
                    participantCount={v.participant_user_ids.length}
                    selectedOnly={v.notification_audience === 'selected'}
                    awaitingDate={v.schedule_mode !== 'date'}
                    onChange={(reminders) => onChange({ reminders })}
                />
            </div>
            <details className="rounded-xl border border-meeting-line bg-meeting-surface p-4">
                <summary className="font-bold text-meeting-heading cursor-pointer">
                    {__('Zoom and calendar', 'iarf-network')}
                </summary>
                <div className="space-y-3 pt-4">
                    {v.schedule_mode !== 'poll' && (
                        <Toggle
                            data-draft-field="generate_zoom"
                            checked={!!v.generate_zoom}
                            onChange={(e) =>
                                onChange({
                                    generate_zoom: e.target.checked,
                                    ...(e.target.checked
                                        ? { zoom_join_url: '', zoom_passcode: '' }
                                        : {}),
                                })
                            }
                        >
                            {__('Generate a Zoom meeting on publication', 'iarf-network')}
                        </Toggle>
                    )}
                    {v.schedule_mode === 'poll' && (
                        <p className="text-sm text-meeting-muted">
                            {__(
                                'You can generate Zoom when choosing the final poll date.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {!v.generate_zoom && (
                        <>
                            <label className="block text-sm text-meeting-body">
                                {__('Video link', 'iarf-network')}
                                <input
                                    type="url"
                                    className={`${draftInput} mt-1`}
                                    value={v.zoom_join_url || ''}
                                    onChange={(e) => onChange({ zoom_join_url: e.target.value })}
                                />
                            </label>
                            <label className="block text-sm text-meeting-body">
                                {__('Passcode', 'iarf-network')}
                                <input
                                    className={`${draftInput} mt-1`}
                                    value={v.zoom_passcode || ''}
                                    onChange={(e) => onChange({ zoom_passcode: e.target.value })}
                                />
                            </label>
                        </>
                    )}
                    <Toggle
                        checked={!!v.export_to_calendar}
                        onChange={(e) => onChange({ export_to_calendar: e.target.checked })}
                    >
                        {v.schedule_mode === 'poll'
                            ? __(
                                  'Publish to the Network calendar when the final date is chosen',
                                  'iarf-network',
                              )
                            : __('Publish to the Network calendar', 'iarf-network')}
                    </Toggle>
                    {v.export_to_calendar && (
                        <>
                            <label className="block text-sm text-meeting-body">
                                {__('Calendar category', 'iarf-network')}
                                <select
                                    className={`${draftInput} mt-1`}
                                    data-draft-field="calendar_category_id"
                                    value={v.calendar_category_id || ''}
                                    onChange={(e) =>
                                        onChange({ calendar_category_id: Number(e.target.value) })
                                    }
                                >
                                    <option value="">
                                        {__('Choose a category', 'iarf-network')}
                                    </option>
                                    {categories.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.category_name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block text-sm text-meeting-body">
                                {__('Calendar visibility', 'iarf-network')}
                                <select
                                    className={`${draftInput} mt-1`}
                                    value={v.calendar_audience}
                                    onChange={(e) =>
                                        onChange({
                                            calendar_audience: e.target
                                                .value as MeetingEditorValues['calendar_audience'],
                                        })
                                    }
                                >
                                    <option value="network_members">
                                        {__('Network members', 'iarf-network')}
                                    </option>
                                    <option value="public">{__('Public', 'iarf-network')}</option>
                                </select>
                            </label>
                            <Toggle
                                checked={v.share_zoom_with_calendar !== false}
                                onChange={(e) =>
                                    onChange({ share_zoom_with_calendar: e.target.checked })
                                }
                            >
                                {__('Include Zoom details in the calendar event', 'iarf-network')}
                            </Toggle>
                        </>
                    )}
                </div>
            </details>
            <details open className="rounded-xl border border-meeting-line bg-meeting-surface p-4">
                <summary className="font-bold text-meeting-heading cursor-pointer">
                    {__('Publication and notifications', 'iarf-network')}
                </summary>
                <div className="space-y-3 pt-4">
                    <Toggle
                        checked={v.publish_activity !== false}
                        onChange={(e) => onChange({ publish_activity: e.target.checked })}
                    >
                        {__('Publish an announcement in the group feed', 'iarf-network')}
                    </Toggle>
                    <MeetingPostEditor
                        value={v.announcement || ''}
                        onChange={(announcement) => onChange({ announcement })}
                        disabled={disabled}
                    />
                    <Toggle
                        disabled={!v.publish_activity}
                        checked={!!v.send_notifications}
                        onChange={(e) => onChange({ send_notifications: e.target.checked })}
                    >
                        {__('Send meeting notifications on publication', 'iarf-network')}
                    </Toggle>
                    <Toggle
                        disabled={!v.publish_activity || !v.send_notifications}
                        checked={!!v.send_email_notifications}
                        onChange={(e) => onChange({ send_email_notifications: e.target.checked })}
                    >
                        {__('Include email notifications', 'iarf-network')}
                    </Toggle>
                    <Toggle
                        disabled={!v.publish_activity || !v.send_notifications}
                        checked={!!v.notify_all}
                        onChange={(e) => onChange({ notify_all: e.target.checked })}
                    >
                        {__(
                            'Use the important-announcement notification setting for the chosen audience',
                            'iarf-network',
                        )}
                    </Toggle>
                    <p className="text-xs text-meeting-muted">
                        {__(
                            '“Selected people only” always limits recipients, including important announcements.',
                            'iarf-network',
                        )}
                    </p>
                    <label className="block text-sm text-meeting-body">
                        {__('Optional email subject', 'iarf-network')}
                        <input
                            className={`${draftInput} mt-1`}
                            value={v.notification_subject || ''}
                            maxLength={160}
                            onChange={(e) => onChange({ notification_subject: e.target.value })}
                        />
                    </label>
                </div>
            </details>
        </div>
    );
}
