import { useEffect, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import {
    updatePersonalCalendarPreferences,
    type PersonalCalendarFilter,
    type PersonalCalendarGridView,
    type PersonalCalendarNotificationChannel,
    type PersonalCalendarPreferences,
    type PersonalCalendarSavedView,
    type PersonalCalendarViewMode,
} from '@/api/calendar';
import Icon from '@/shared/components/Icon';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import { Heading } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getUserTimezone } from '@/shared/utils/timezone';
import { formatTimezoneLabel } from '@/shared/utils/timezoneOptions';
import {
    createPreferenceSaveQueue,
    type PreferenceSaveQueue,
    type PreferenceSaveStatus,
    type PreferenceUpdater,
} from '../utils/preferenceSaveQueue';

const reminderLeads = () =>
    [
        [15, __('15 minutes before', 'iarf-network')],
        [30, __('30 minutes before', 'iarf-network')],
        [60, __('1 hour before', 'iarf-network')],
        [120, __('2 hours before', 'iarf-network')],
        [1440, __('1 day before', 'iarf-network')],
        [2880, __('2 days before', 'iarf-network')],
        [10080, __('1 week before', 'iarf-network')],
    ] as const;

const notificationChannels = (): Array<{
    value: PersonalCalendarNotificationChannel;
    label: string;
}> => [
    { value: 'email', label: __('Email', 'iarf-network') },
    { value: 'push', label: __('Push', 'iarf-network') },
    { value: 'in_app', label: __('In the Network', 'iarf-network') },
];

// One look for the whole panel, at the Settings tabs' sizes.
const labelClassName = 'mb-1 block text-sm font-bold text-gray-700';
// The site theme gives every paragraph a bottom margin; the spacing here comes from the layout.
const helpClassName = 'mb-0 mt-1 text-sm leading-5 text-gray-600';
const controlClassName =
    'min-h-10 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
const checkboxClassName = 'h-4 w-4 rounded border-gray-300 text-primary focus:ring-primary';
// Each group spans three rows of the panel grid, so headings, help and first controls line up.
const sectionClassName = 'min-w-0 lg:row-span-3 lg:grid lg:grid-rows-subgrid';

type Props = {
    preferences: PersonalCalendarPreferences;
    filters: Set<PersonalCalendarFilter>;
    viewMode: PersonalCalendarViewMode;
    calendarView: PersonalCalendarGridView;
    conflictsOnly: boolean;
    onApplyView: (view: PersonalCalendarSavedView) => void;
    onSaved: (preferences: PersonalCalendarPreferences) => void;
};

type Draft = {
    timezone: string;
    conflictWarnings: boolean;
    lead: number;
    channels: PersonalCalendarNotificationChannel[];
};

const draftFrom = (preferences: PersonalCalendarPreferences, deviceTimezone: string): Draft => ({
    timezone: preferences.timezone || deviceTimezone,
    conflictWarnings: preferences.conflict_warnings,
    lead: preferences.reminder_defaults.lead_minutes,
    channels: preferences.reminder_defaults.channels,
});

/** The same "saved as you go" line the Settings tabs show. */
function CalendarSaveStatus({ status }: { status: PreferenceSaveStatus }) {
    const text = {
        idle: '',
        saving: __('Saving…', 'iarf-network'),
        saved: __('All changes saved', 'iarf-network'),
        error: __('Your last change was not saved.', 'iarf-network'),
    }[status];
    const tone =
        status === 'saved'
            ? 'text-[var(--iarf-appearance-success,#1d6b3a)]'
            : status === 'error'
              ? 'text-[var(--iarf-appearance-danger,#a61b1b)]'
              : 'text-gray-600';
    return (
        <p
            // No margin while empty, so the button beside it keeps its place on a phone.
            className={`m-0 min-h-5 text-[0.8125rem] font-semibold ${status === 'idle' ? '' : 'mr-3'} ${tone}`}
            data-status={status}
            role="status"
            aria-live="polite"
        >
            {text}
        </p>
    );
}

export default function CalendarWorkspaceControls({
    preferences,
    filters,
    viewMode,
    calendarView,
    conflictsOnly,
    onApplyView,
    onSaved,
}: Props) {
    const queryClient = useQueryClient();
    const deviceTimezone = getUserTimezone() || 'UTC';
    const [open, setOpen] = useState(false);
    const [viewName, setViewName] = useState('');
    const [status, setStatus] = useState<PreferenceSaveStatus>('idle');
    const [draft, setDraft] = useState(() => draftFrom(preferences, deviceTimezone));
    const [syncedPreferences, setSyncedPreferences] = useState(preferences);

    // The server's copy wins whenever nothing of ours is on its way.
    if (preferences !== syncedPreferences && status !== 'saving') {
        setSyncedPreferences(preferences);
        setDraft(draftFrom(preferences, deviceTimezone));
    }

    const handlersRef = useRef({ onSaved, deviceTimezone, preferences });
    useEffect(() => {
        handlersRef.current = { onSaved, deviceTimezone, preferences };
    });

    // Made on the first change, from an event handler, and kept for the life of the panel.
    const queueRef = useRef<PreferenceSaveQueue | null>(null);
    const saveQueue = () => {
        queueRef.current ??= createPreferenceSaveQueue({
            initial: handlersRef.current.preferences,
            send: updatePersonalCalendarPreferences,
            onStatus: setStatus,
            onSaved: (saved) => {
                queryClient.invalidateQueries({ queryKey: ['personal-calendar'] });
                handlersRef.current.onSaved(saved);
            },
            onError: (_error, current) => {
                setDraft(draftFrom(current, handlersRef.current.deviceTimezone));
                queryClient.invalidateQueries({ queryKey: ['personal-calendar'] });
                toast.error(
                    __(
                        'Calendar settings changed elsewhere or could not be saved. Refresh and try again.',
                        'iarf-network',
                    ),
                );
            },
        });
        return queueRef.current;
    };

    useEffect(() => {
        queueRef.current?.observe(preferences);
    }, [preferences]);

    const change = (
        next: Partial<Draft>,
        updater: PreferenceUpdater,
        onSuccess?: (saved: PersonalCalendarPreferences) => void,
    ) => {
        setDraft((current) => ({ ...current, ...next }));
        saveQueue().enqueue(updater, onSuccess);
    };

    const chooseTimezone = (timezone: string) => {
        if (!timezone || timezone === draft.timezone) return;
        change({ timezone }, () => ({ timezone }));
    };

    const chooseLead = (lead: number) =>
        change({ lead }, (current) => ({
            reminder_defaults: { ...current.reminder_defaults, lead_minutes: lead },
        }));

    const toggleChannel = (channel: PersonalCalendarNotificationChannel) => {
        const channels = draft.channels.includes(channel)
            ? draft.channels.filter((candidate) => candidate !== channel)
            : [...draft.channels, channel];
        // Reminders need a way to arrive: the last ticked channel stays ticked.
        if (channels.length === 0) return;
        change({ channels }, (current) => ({
            reminder_defaults: { ...current.reminder_defaults, channels },
        }));
    };

    const saveCurrentView = () => {
        const name = viewName.trim();
        if (!name) {
            toast.error(__('Give this view a name.', 'iarf-network'));
            return;
        }
        const nextView: Omit<PersonalCalendarSavedView, 'id'> = {
            name,
            mode: viewMode,
            calendar_view: calendarView,
            sources: Array.from(filters),
            conflicts_only: conflictsOnly,
        };
        change(
            {},
            (current) => ({ views: [...current.views, nextView as PersonalCalendarSavedView] }),
            () => {
                setViewName('');
                toast.success(__('Calendar view saved.', 'iarf-network'));
            },
        );
    };

    const deleteView = (view: PersonalCalendarSavedView) =>
        change(
            {},
            (current) => ({
                views: current.views.filter((candidate) => candidate.id !== view.id),
                default_view_id: current.default_view_id === view.id ? '' : current.default_view_id,
            }),
            () => toast.success(__('Saved view removed.', 'iarf-network')),
        );

    const toggleDefault = (view: PersonalCalendarSavedView) => {
        // Decided when the change is sent, so two quick clicks set the default and clear it again.
        let clearing = false;
        change(
            {},
            (current) => {
                clearing = current.default_view_id === view.id;
                return { default_view_id: clearing ? '' : view.id };
            },
            () =>
                toast.success(
                    clearing
                        ? __('Default view cleared.', 'iarf-network')
                        : __('Default view updated.', 'iarf-network'),
                ),
        );
    };

    return (
        <div className="mb-5 rounded-xl border border-gray-200 bg-white shadow-sm">
            <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2">
                    <p className="m-0 flex min-w-0 items-center gap-2 text-sm text-gray-700">
                        <Icon name="clock" className="text-primary" />
                        <span>
                            {__('Times in', 'iarf-network')}{' '}
                            <strong className="font-bold text-gray-900">
                                {formatTimezoneLabel(draft.timezone)}
                            </strong>
                        </span>
                    </p>
                    {preferences.views.length > 0 && (
                        <select
                            defaultValue=""
                            aria-label={__('Apply a saved calendar view', 'iarf-network')}
                            onChange={(event) => {
                                const view = preferences.views.find(
                                    (candidate) => candidate.id === event.target.value,
                                );
                                if (view) onApplyView(view);
                                event.target.value = '';
                            }}
                            className="min-h-10 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900"
                        >
                            <option value="">{__('Saved views…', 'iarf-network')}</option>
                            {preferences.views.map((view) => (
                                <option key={view.id} value={view.id}>
                                    {preferences.default_view_id === view.id
                                        ? sprintf(__('%s · default', 'iarf-network'), view.name)
                                        : view.name}
                                </option>
                            ))}
                        </select>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-y-2">
                    <CalendarSaveStatus status={status} />
                    <button
                        type="button"
                        aria-expanded={open}
                        aria-controls="personal-calendar-settings"
                        onClick={() => setOpen((current) => !current)}
                        className="inline-flex min-h-10 items-center rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-gray-700 hover:border-primary hover:text-primary"
                    >
                        <Icon name="cog" className="mr-2" />
                        {open
                            ? __('Close settings', 'iarf-network')
                            : __('Views & settings', 'iarf-network')}
                    </button>
                </div>
            </div>

            {open && (
                <div
                    id="personal-calendar-settings"
                    className="grid gap-x-8 gap-y-7 border-t border-gray-200 p-4 sm:p-5 lg:grid-cols-3 lg:grid-rows-[auto_auto_1fr] lg:gap-y-0"
                >
                    <section
                        aria-labelledby="calendar-timezone-settings"
                        className={sectionClassName}
                    >
                        <Heading
                            as="h2"
                            size="subsection"
                            weight="bold"
                            id="calendar-timezone-settings"
                            className="text-gray-900"
                        >
                            {__('Time zone', 'iarf-network')}
                        </Heading>
                        <p className={helpClassName}>
                            {__(
                                'Events keep their original zone, but your calendar and reminder times display here.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="mt-4">
                            <TimezoneCombobox
                                id="personal-calendar-timezone"
                                value={draft.timezone}
                                onChange={chooseTimezone}
                                label={__('Calendar time zone', 'iarf-network')}
                                labelClassName="sr-only"
                                inputClassName="py-[9px]"
                            />
                        </div>
                    </section>

                    <section
                        aria-labelledby="calendar-reminder-defaults-settings"
                        className={sectionClassName}
                    >
                        <Heading
                            as="h2"
                            size="subsection"
                            weight="bold"
                            id="calendar-reminder-defaults-settings"
                            className="text-gray-900"
                        >
                            {__('Reminders', 'iarf-network')}
                        </Heading>
                        <p className={helpClassName}>
                            {__(
                                'New reminders start with this time and these ways of reaching you.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="mt-4 space-y-4">
                            <div>
                                <label htmlFor="personal-calendar-default-lead" className="sr-only">
                                    {__('Default reminder time', 'iarf-network')}
                                </label>
                                <select
                                    id="personal-calendar-default-lead"
                                    value={draft.lead}
                                    onChange={(event) => chooseLead(Number(event.target.value))}
                                    className={controlClassName}
                                >
                                    {reminderLeads().map(([value, label]) => (
                                        <option key={value} value={value}>
                                            {label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div role="group" aria-labelledby="calendar-reminder-defaults-settings">
                                <div className="flex flex-wrap gap-x-5 gap-y-2">
                                    {notificationChannels().map((channel) => {
                                        const checked = draft.channels.includes(channel.value);
                                        return (
                                            <label
                                                key={channel.value}
                                                className="inline-flex min-h-8 items-center gap-2 text-sm text-gray-800"
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={checked}
                                                    // The last ticked channel cannot be cleared.
                                                    disabled={
                                                        checked && draft.channels.length === 1
                                                    }
                                                    onChange={() => toggleChannel(channel.value)}
                                                    className={checkboxClassName}
                                                />
                                                {channel.label}
                                            </label>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>
                    </section>

                    <section
                        aria-labelledby="calendar-saved-views-settings"
                        className={sectionClassName}
                    >
                        <Heading
                            as="h2"
                            size="subsection"
                            weight="bold"
                            id="calendar-saved-views-settings"
                            className="text-gray-900"
                        >
                            {
                                /* translators: Heading of the calendar settings group that holds display options and saved views. */
                                __('Views', 'iarf-network')
                            }
                        </Heading>
                        <p className={helpClassName}>
                            {__(
                                'Keep the calendars, layout and time span you are looking at now, to open them again in one click.',
                                'iarf-network',
                            )}
                        </p>
                        <div className="mt-4 space-y-4">
                            <label className="flex min-h-10 items-center gap-2 text-sm text-gray-800">
                                <input
                                    type="checkbox"
                                    checked={draft.conflictWarnings}
                                    onChange={(event) => {
                                        const conflictWarnings = event.target.checked;
                                        change({ conflictWarnings }, () => ({
                                            conflict_warnings: conflictWarnings,
                                        }));
                                    }}
                                    className={checkboxClassName}
                                />
                                {__('Highlight overlapping timed items', 'iarf-network')}
                            </label>
                            <div>
                                <label
                                    htmlFor="personal-calendar-view-name"
                                    className={labelClassName}
                                >
                                    {__('View name', 'iarf-network')}
                                </label>
                                <div className="flex gap-2">
                                    <input
                                        id="personal-calendar-view-name"
                                        type="text"
                                        value={viewName}
                                        maxLength={60}
                                        onChange={(event) => setViewName(event.target.value)}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter') {
                                                event.preventDefault();
                                                saveCurrentView();
                                            }
                                        }}
                                        placeholder={__(
                                            'For example: Council week',
                                            'iarf-network',
                                        )}
                                        className={`${controlClassName} min-w-0 flex-1`}
                                    />
                                    <button
                                        type="button"
                                        disabled={
                                            preferences.views.length >= 12 || filters.size === 0
                                        }
                                        onClick={saveCurrentView}
                                        className="min-h-10 shrink-0 rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90 disabled:opacity-50"
                                    >
                                        {__('Save', 'iarf-network')}
                                    </button>
                                </div>
                            </div>
                            {preferences.views.length > 0 && (
                                <ul className="m-0 max-h-48 list-none divide-y divide-gray-200 overflow-auto rounded-lg border border-gray-200 p-0">
                                    {preferences.views.map((view) => {
                                        const isDefault = preferences.default_view_id === view.id;
                                        return (
                                            <li
                                                key={view.id}
                                                className="flex min-h-10 items-center gap-1 px-2"
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => onApplyView(view)}
                                                    className="min-h-10 min-w-0 flex-1 truncate px-1 text-left text-sm font-semibold text-gray-800 hover:text-primary"
                                                >
                                                    {view.name}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => toggleDefault(view)}
                                                    aria-pressed={isDefault}
                                                    className={`flex h-9 w-9 items-center justify-center rounded-md hover:bg-gray-100 ${isDefault ? 'text-amber-600' : 'text-gray-500 hover:text-amber-600'}`}
                                                    aria-label={
                                                        isDefault
                                                            ? sprintf(
                                                                  __(
                                                                      'Clear %s as default',
                                                                      'iarf-network',
                                                                  ),
                                                                  view.name,
                                                              )
                                                            : sprintf(
                                                                  __(
                                                                      'Make %s the default',
                                                                      'iarf-network',
                                                                  ),
                                                                  view.name,
                                                              )
                                                    }
                                                >
                                                    <Icon name="star" />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => deleteView(view)}
                                                    className="flex h-9 w-9 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 hover:text-red-600"
                                                    aria-label={sprintf(
                                                        __('Delete %s', 'iarf-network'),
                                                        view.name,
                                                    )}
                                                >
                                                    <Icon name="trash" />
                                                </button>
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </div>
                    </section>
                </div>
            )}
        </div>
    );
}
