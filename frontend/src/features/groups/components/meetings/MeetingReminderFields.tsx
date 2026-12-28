import { useState } from 'react';
import type { MeetingReminderSettings } from '@/api/meetings';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';

export function MeetingReminderFields({
    value,
    participantCount,
    selectedOnly = false,
    awaitingDate = false,
    onChange,
}: {
    value: MeetingReminderSettings;
    participantCount: number;
    selectedOnly?: boolean;
    awaitingDate?: boolean;
    onChange: (value: MeetingReminderSettings) => void;
}) {
    const [customDay, setCustomDay] = useState('');
    const days = [...new Set([1, 3, 7, ...value.days_before])].sort((a, b) => a - b);
    const change = (patch: Partial<MeetingReminderSettings>) => onChange({ ...value, ...patch });
    const customNumber = Number(customDay);
    return (
        <section
            className="rounded-xl border border-meeting-line bg-meeting-surface p-4 space-y-4"
            aria-label={__('Automatic meeting reminders', 'iarf-network')}
        >
            <label className="flex items-start gap-2 text-sm font-bold text-meeting-heading">
                <input
                    type="checkbox"
                    checked={value.enabled}
                    onChange={(e) => change({ enabled: e.target.checked })}
                />
                {__('Automatic reminders before the meeting', 'iarf-network')}
            </label>
            {value.enabled && (
                <>
                    <label className="block text-sm text-meeting-body">
                        {_x('Remind', 'label before the reminder audience', 'iarf-network')}
                        <select
                            aria-label={__('Reminder audience', 'iarf-network')}
                            value={selectedOnly ? 'selected' : value.audience}
                            onChange={(e) =>
                                change({
                                    audience: e.target.value as MeetingReminderSettings['audience'],
                                })
                            }
                            className="mt-1 block w-full rounded-lg border border-meeting-outline bg-meeting-surface p-2"
                        >
                            <option value="group" disabled={selectedOnly}>
                                {__('Whole group', 'iarf-network')}
                            </option>
                            <option value="selected" disabled={!participantCount}>
                                {__('Meeting participants', 'iarf-network')}
                            </option>
                        </select>
                    </label>
                    <p className="text-xs text-meeting-muted">
                        {selectedOnly
                            ? __(
                                  'Only the selected meeting participants will receive reminders.',
                                  'iarf-network',
                              )
                            : value.audience === 'selected'
                              ? sprintf(
                                    _n(
                                        '%d selected participant.',
                                        '%d selected participants.',
                                        participantCount,
                                        'iarf-network',
                                    ),
                                    participantCount,
                                )
                              : __(
                                    'Group members and any invited participants will receive reminders.',
                                    'iarf-network',
                                )}
                    </p>
                    <fieldset className="space-y-2">
                        <legend className="text-sm font-bold text-meeting-body">
                            {__('When', 'iarf-network')}
                        </legend>
                        <div className="flex flex-wrap gap-x-5 gap-y-2">
                            {days.map((day) => (
                                <label
                                    key={day}
                                    className="flex items-center gap-2 text-sm text-meeting-body"
                                >
                                    <input
                                        type="checkbox"
                                        checked={value.days_before.includes(day)}
                                        disabled={
                                            !value.days_before.includes(day) &&
                                            value.days_before.length >= 6
                                        }
                                        onChange={(e) =>
                                            change({
                                                days_before: (e.target.checked
                                                    ? [...value.days_before, day]
                                                    : value.days_before.filter((d) => d !== day)
                                                ).sort((a, b) => b - a),
                                            })
                                        }
                                    />
                                    {sprintf(
                                        _n('%d day before', '%d days before', day, 'iarf-network'),
                                        day,
                                    )}
                                </label>
                            ))}
                        </div>
                        <div className="flex flex-wrap items-end gap-2">
                            <label className="text-sm text-meeting-body">
                                {__('Another number of days', 'iarf-network')}
                                <input
                                    type="number"
                                    min={1}
                                    max={365}
                                    step={1}
                                    value={customDay}
                                    onChange={(e) => setCustomDay(e.target.value)}
                                    className="mt-1 block w-32 rounded-lg border border-meeting-outline bg-meeting-surface p-2"
                                />
                            </label>
                            <button
                                type="button"
                                disabled={
                                    !Number.isInteger(customNumber) ||
                                    customNumber < 1 ||
                                    customNumber > 365 ||
                                    value.days_before.includes(customNumber) ||
                                    value.days_before.length >= 6
                                }
                                onClick={() => {
                                    change({
                                        days_before: [...value.days_before, customNumber].sort(
                                            (a, b) => b - a,
                                        ),
                                    });
                                    setCustomDay('');
                                }}
                                className="rounded-lg border border-meeting-outline px-3 py-2 text-sm font-bold text-meeting-body disabled:opacity-50"
                            >
                                {__('Add reminder', 'iarf-network')}
                            </button>
                        </div>
                        {!value.days_before.length && (
                            <p role="alert" className="text-sm text-meeting-body">
                                {__('Choose at least one reminder time.', 'iarf-network')}
                            </p>
                        )}
                        <p className="text-xs text-meeting-muted">
                            {__(
                                'Up to six reminders, 1–365 days before the start. A day means 24 hours. Times that have already passed are skipped.',
                                'iarf-network',
                            )}
                        </p>
                    </fieldset>
                    <fieldset className="space-y-2">
                        <legend className="text-sm font-bold text-meeting-body">
                            {__('Send through', 'iarf-network')}
                        </legend>
                        <div className="flex flex-wrap gap-x-5 gap-y-2">
                            {(['email', 'in_app', 'push'] as const).map((channel) => (
                                <label
                                    key={channel}
                                    className="flex items-center gap-2 text-sm text-meeting-body"
                                >
                                    <input
                                        type="checkbox"
                                        checked={value.channels.includes(channel)}
                                        onChange={(e) =>
                                            change({
                                                channels: e.target.checked
                                                    ? [...value.channels, channel]
                                                    : value.channels.filter((c) => c !== channel),
                                            })
                                        }
                                    />
                                    {
                                        {
                                            email: __('Email', 'iarf-network'),
                                            in_app: __('In the Network', 'iarf-network'),
                                            push: __('Push', 'iarf-network'),
                                        }[channel]
                                    }
                                </label>
                            ))}
                        </div>
                        {!value.channels.length && (
                            <p role="alert" className="text-sm text-meeting-body">
                                {__('Choose at least one delivery channel.', 'iarf-network')}
                            </p>
                        )}
                    </fieldset>
                    <p className="text-xs text-meeting-muted">
                        {__(
                            'Recipients’ notification preferences apply. Push also requires an enabled device. Reminders follow date changes and stop when disabled or the meeting is deleted.',
                            'iarf-network',
                        )}
                    </p>
                    {awaitingDate && (
                        <p className="text-sm text-meeting-body">
                            {__(
                                'Reminders will start after publication and once the final meeting date is chosen.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </>
            )}
        </section>
    );
}
