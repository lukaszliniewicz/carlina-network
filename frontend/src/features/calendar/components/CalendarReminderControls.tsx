import { useMemo, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import {
    deletePersonalCalendarReminder,
    upsertPersonalCalendarReminder,
    type PersonalCalendarItem,
    type PersonalCalendarNotificationChannel,
} from '@/api/calendar';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatList } from '@/shared/i18n/locale';

const leadOptions = () => [
    { value: 15, label: __('15 minutes before', 'iarf-network') },
    { value: 30, label: __('30 minutes before', 'iarf-network') },
    { value: 60, label: __('1 hour before', 'iarf-network') },
    { value: 120, label: __('2 hours before', 'iarf-network') },
    { value: 1440, label: __('1 day before', 'iarf-network') },
    { value: 2880, label: __('2 days before', 'iarf-network') },
    { value: 10080, label: __('1 week before', 'iarf-network') },
];

const notificationChannels = (): Array<{
    value: PersonalCalendarNotificationChannel;
    label: string;
}> => [
    { value: 'email', label: __('Email', 'iarf-network') },
    { value: 'push', label: __('Push', 'iarf-network') },
    { value: 'in_app', label: __('In the Network', 'iarf-network') },
];

const originLabel = (origin: string) => {
    if (origin === 'personal_calendar') return __('Calendar', 'iarf-network');
    if (origin === 'course') return __('Course', 'iarf-network');
    return __('Events', 'iarf-network');
};

const channelLabel = (channel: PersonalCalendarNotificationChannel) =>
    notificationChannels().find((candidate) => candidate.value === channel)?.label ||
    channel.replace('_', '-');

const leadLabel = (minutes: number) =>
    leadOptions().find((option) => option.value === minutes)?.label ||
    sprintf(_n('%d minute before', '%d minutes before', minutes, 'iarf-network'), minutes);

type Props = {
    item: PersonalCalendarItem;
    timezone: string;
    defaultLead: number;
    defaultChannels: PersonalCalendarNotificationChannel[];
    onChanged: () => void;
};

export default function CalendarReminderControls({
    item,
    timezone,
    defaultLead,
    defaultChannels,
    onChanged,
}: Props) {
    const [leadMinutes, setLeadMinutes] = useState(defaultLead);
    const [channels, setChannels] =
        useState<PersonalCalendarNotificationChannel[]>(defaultChannels);

    const personalReminders = useMemo(
        () =>
            item.notification_coverage?.timed.filter(
                (entry) => entry.origin === 'personal_calendar',
            ) || [],
        [item.notification_coverage?.timed],
    );
    const equivalentCoverage = item.notification_coverage?.effective.find(
        (entry) => entry.lead_minutes === leadMinutes && channels.includes(entry.channel),
    );

    const save = useMutation({
        mutationFn: () =>
            upsertPersonalCalendarReminder({
                item_id: item.id,
                lead_minutes: leadMinutes,
                channels,
                timezone,
            }),
        onSuccess: () => {
            toast.success(
                __(
                    'Reminder saved. Duplicate deliveries will be suppressed automatically.',
                    'iarf-network',
                ),
            );
            onChanged();
        },
        onError: () =>
            toast.error(
                __(
                    'The reminder could not be saved. Its time may already have passed.',
                    'iarf-network',
                ),
            ),
    });

    const remove = useMutation({
        mutationFn: deletePersonalCalendarReminder,
        onSuccess: () => {
            toast.success(__('Reminder removed.', 'iarf-network'));
            onChanged();
        },
        onError: () => toast.error(__('The reminder could not be removed.', 'iarf-network')),
    });

    const toggleChannel = (channel: PersonalCalendarNotificationChannel) => {
        setChannels((current) =>
            current.includes(channel)
                ? current.filter((candidate) => candidate !== channel)
                : [...current, channel],
        );
    };

    return (
        <section
            className="mt-5 rounded-xl border border-gray-200 bg-gray-50 p-4"
            aria-labelledby="calendar-reminder-heading"
        >
            <div className="flex items-start justify-between gap-3">
                <div>
                    <Heading
                        as="h3"
                        size="card"
                        weight="bold"
                        id="calendar-reminder-heading"
                        className="text-sm text-gray-900"
                    >
                        {__('Reminders & notifications', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 text-xs leading-5 text-gray-600">
                        {__(
                            'If a course or the events page already reminds you at the same time and in the same way, you get one reminder, not two. Announcements of new events are separate.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <Icon name="bell" className="mt-0.5 text-primary" />
            </div>

            {(item.notification_coverage?.effective.length || 0) > 0 && (
                <div className="mt-3 space-y-2">
                    {item.notification_coverage.effective.map((entry) => (
                        <div
                            key={`${entry.lead_minutes}:${entry.channel}`}
                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-white px-3 py-2 text-xs"
                        >
                            <span className="font-bold text-gray-800">
                                {leadLabel(entry.lead_minutes)} · {channelLabel(entry.channel)}
                            </span>
                            <span className="text-gray-500">
                                {sprintf(
                                    __('via %s', 'iarf-network'),
                                    entry.origins.map(originLabel).join(' + '),
                                )}
                            </span>
                        </div>
                    ))}
                </div>
            )}

            {personalReminders.length > 0 && (
                <div className="mt-3 flex flex-wrap gap-2">
                    {personalReminders.map((reminder) => (
                        <button
                            key={reminder.id}
                            type="button"
                            disabled={remove.isPending}
                            onClick={() => remove.mutate(reminder.id)}
                            className="inline-flex min-h-9 items-center rounded-full border border-gray-300 bg-white px-3 py-1.5 text-xs font-bold text-gray-700 hover:border-red-300 hover:text-red-700 disabled:opacity-50"
                            aria-label={sprintf(
                                __('Remove reminder %s', 'iarf-network'),
                                leadLabel(reminder.lead_minutes),
                            )}
                        >
                            {leadLabel(reminder.lead_minutes)}
                            <Icon name="xmark" className="ml-2" />
                        </button>
                    ))}
                </div>
            )}

            {item.start && (
                <div className="mt-4 grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                    <div>
                        <label
                            htmlFor={`calendar-reminder-lead-${item.id}`}
                            className="mb-1 block text-xs font-bold text-gray-700"
                        >
                            {__('Add or replace a timed reminder', 'iarf-network')}
                        </label>
                        <select
                            id={`calendar-reminder-lead-${item.id}`}
                            value={leadMinutes}
                            onChange={(event) => setLeadMinutes(Number(event.target.value))}
                            className="min-h-10 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800"
                        >
                            {leadOptions().map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                        <div className="mt-2 flex flex-wrap gap-3">
                            {notificationChannels().map((channel) => (
                                <label
                                    key={channel.value}
                                    className="inline-flex items-center gap-1.5 text-xs font-medium text-gray-700"
                                >
                                    <input
                                        type="checkbox"
                                        checked={channels.includes(channel.value)}
                                        onChange={() => toggleChannel(channel.value)}
                                        className="rounded border-gray-300 text-primary focus:ring-primary"
                                    />
                                    {channel.label}
                                </label>
                            ))}
                        </div>
                    </div>
                    <button
                        type="button"
                        disabled={save.isPending || channels.length === 0}
                        onClick={() => save.mutate()}
                        className="inline-flex min-h-10 items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90 disabled:opacity-50"
                    >
                        <Icon
                            name={save.isPending ? 'spinner' : 'bell'}
                            className={`mr-2 ${save.isPending ? 'animate-spin' : ''}`}
                        />
                        {__('Save reminder', 'iarf-network')}
                    </button>
                </div>
            )}

            {equivalentCoverage && (
                <p className="mt-2 rounded-lg border border-blue-100 bg-blue-50 px-3 py-2 text-xs leading-5 text-blue-900">
                    {sprintf(
                        __(
                            'This time/channel is already covered by %s. Saving is safe: only one message will be delivered.',
                            'iarf-network',
                        ),
                        formatList(equivalentCoverage.origins.map(originLabel)),
                    )}
                </p>
            )}

            {item.notification_coverage?.announcement && (
                <p className="mt-3 text-xs leading-5 text-gray-500">
                    {item.notification_coverage.announcement.channels.length > 0
                        ? sprintf(
                              /* translators: 1: the announcement name, 2: the channels that deliver it. */
                              __(
                                  '%1$s uses your group activity settings (%2$s). It is not a pre-start reminder.',
                                  'iarf-network',
                              ),
                              item.notification_coverage.announcement.label,
                              item.notification_coverage.announcement.channels
                                  .map(channelLabel)
                                  .join(', '),
                          )
                        : sprintf(
                              __(
                                  '%s uses your group activity settings and is currently muted. It is not a pre-start reminder.',
                                  'iarf-network',
                              ),
                              item.notification_coverage.announcement.label,
                          )}
                </p>
            )}
        </section>
    );
}
