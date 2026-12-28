import type { ReactNode } from 'react';
import type {
    ChannelChoices,
    NotificationGroupEmailFrequency,
    NotificationGroupOverride,
    NotificationPreferences,
} from '@/api';
import type { Course, Group } from '@/types';
import { Heading } from '@/shared/components/ui';
import { interfaceLocale } from '@/shared/i18n';
import { _x, __ } from '@/shared/i18n/wordpress';
import { courseTextLanguage } from '@/features/lms/utils/courseTextLanguage';
import { PUSH_DEVICES_SECTION_ID } from './settingsSections';
import { oneClickEmailSwitch } from './oneClickEmailSwitch';
import {
    ChannelCell,
    ChannelUnavailable,
    SettingSelect,
    SettingSwitch,
} from './NotificationSettingsControls';
import {
    courseFrequencyOptions,
    deliveryPauseNote,
    emailFrequencyOptions,
    type ChoiceOption,
} from './notificationSettingsText';
import type { NotificationPreferencesCommand } from './useNotificationPreferencesCommand';
import { htmlToPlainText } from '@/shared/utils/plainText';

const COLUMN = {
    email: 'notify-col-email',
    push: 'notify-col-push',
    inApp: 'notify-col-in-app',
} as const;

const channelNames = () => ({
    email: _x('Email', 'notification channel', 'iarf-network'),
    push: _x('Push', 'notification channel', 'iarf-network'),
    inApp: _x('In the Network', 'notification channel', 'iarf-network'),
});

// Organiser alerts default to email and in-app; push is opt-in.
const POLL_DEFAULTS = { email_enabled: true, push_enabled: false, in_app_enabled: true };
const LIBRARY_DEFAULTS = { email_enabled: true, push_enabled: true, in_app_enabled: true };
const COURSEWORK_DEFAULTS = { email_enabled: true, push_enabled: false, in_app_enabled: true };

function TopicRow({
    id,
    title,
    description,
    nested = false,
    children,
}: {
    id: string;
    title: string;
    description: ReactNode;
    nested?: boolean;
    children: ReactNode;
}) {
    return (
        <div
            role="group"
            aria-labelledby={`${id}-title`}
            className={nested ? 'iarf-notify-topic iarf-notify-topic--nested' : 'iarf-notify-topic'}
        >
            <div>
                <span id={`${id}-title`} className="iarf-notify-topic__title">
                    {title}
                </span>
                <span className="iarf-notify-topic__desc">{description}</span>
            </div>
            {children}
        </div>
    );
}

const named = (column: string, row: string) => `${column} ${row}-title`;

/** One kind of update with a switch for each channel, each of them under the member's general switch for it. */
function CategoryRow({
    id,
    title,
    description,
    choices,
    ceiling,
    email,
    onSave,
}: {
    id: string;
    title: string;
    description: string;
    choices: ChannelChoices;
    ceiling: { email: boolean; push: boolean; inApp: boolean };
    email: { checked: boolean; disabled: boolean; hint?: string; note?: string };
    onSave: (change: Partial<ChannelChoices>) => void;
}) {
    const channel = channelNames();
    return (
        <TopicRow
            id={id}
            nested
            title={title}
            description={
                <>
                    {description}
                    {(!ceiling.email || !ceiling.push || !ceiling.inApp) && (
                        <span className="iarf-notify-hint">
                            {__(
                                'A channel switched off for groups, courses and mentions is off here too.',
                                'iarf-network',
                            )}
                        </span>
                    )}
                </>
            }
        >
            <ChannelCell channel={channel.email} email>
                <SettingSwitch
                    checked={email.checked}
                    labelledBy={named(COLUMN.email, id)}
                    describedBy={email.hint ? `${id}-email-hint` : undefined}
                    disabled={email.disabled}
                    onChange={(value) => onSave({ email_enabled: value })}
                />
                {email.hint && (
                    <span id={`${id}-email-hint`} className="iarf-notify-cell__hint">
                        {email.hint}
                    </span>
                )}
                {email.note && (
                    <span className="iarf-notify-hint iarf-notify-hint--warning">{email.note}</span>
                )}
            </ChannelCell>
            <ChannelCell channel={channel.push}>
                <SettingSwitch
                    checked={choices.push_enabled}
                    labelledBy={named(COLUMN.push, id)}
                    disabled={!ceiling.push}
                    onChange={(value) => onSave({ push_enabled: value })}
                />
            </ChannelCell>
            <ChannelCell channel={channel.inApp}>
                <SettingSwitch
                    checked={choices.in_app_enabled}
                    labelledBy={named(COLUMN.inApp, id)}
                    disabled={!ceiling.inApp}
                    onChange={(value) => onSave({ in_app_enabled: value })}
                />
            </ChannelCell>
        </TopicRow>
    );
}

/** Push reaches only enabled devices; they are listed further down this tab. */
function PushDeviceNote() {
    return (
        <div className="iarf-notify-push">
            <p>
                {__(
                    'Push alerts reach only the browsers and apps listed under Devices for push alerts below.',
                    'iarf-network',
                )}{' '}
                <button
                    type="button"
                    className="iarf-notify-link"
                    onClick={() => {
                        const target = document.getElementById(PUSH_DEVICES_SECTION_ID);
                        target?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        target?.focus({ preventScroll: true });
                    }}
                >
                    {__('Go to devices', 'iarf-network')}
                </button>
            </p>
        </div>
    );
}

const onOff = (value: boolean) =>
    value
        ? _x('On', 'notification setting', 'iarf-network')
        : _x('Off', 'notification setting', 'iarf-network');

function GroupAdjustments({
    groups,
    preferences,
    save,
}: {
    groups: Group[];
    preferences: NotificationPreferences;
    save: NotificationPreferencesCommand['mutate'];
}) {
    const channel = channelNames();
    // The row above shows the general choice, so the inherited option stays short.
    const asAbove = _x('As above', 'a group follows the general choice', 'iarf-network');
    const emailOptions: ChoiceOption<NotificationGroupEmailFrequency>[] = [
        { value: 'inherit', label: asAbove },
        ...emailFrequencyOptions(),
    ];
    const switchOptions: ChoiceOption<'inherit' | 'on' | 'off'>[] = [
        { value: 'inherit', label: asAbove },
        { value: 'on', label: onOff(true) },
        { value: 'off', label: onOff(false) },
    ];
    const update = (
        groupId: number,
        field: keyof NotificationGroupOverride,
        value: NotificationGroupOverride[keyof NotificationGroupOverride],
    ) => save({ groups: { [groupId]: { [field]: value } } });
    const switchValue = (value: boolean | null | undefined) =>
        value === null || value === undefined ? 'inherit' : value ? 'on' : 'off';
    return (
        <details className="iarf-notify-adjust">
            <summary>
                <span>{__('Adjust for each group', 'iarf-network')}</span>
                <span className="iarf-notify-adjust__count">{groups.length}</span>
            </summary>
            <p className="iarf-notify-adjust__intro">
                {__(
                    'Groups follow the choices above unless you change them here. A channel switched off above stays off in every group.',
                    'iarf-network',
                )}
            </p>
            <div className="iarf-notify-adjust__list">
                {groups.map((group) => {
                    const current = preferences.groups?.[group.id];
                    const rowId = `notify-group-${group.id}`;
                    return (
                        <div
                            key={group.id}
                            className="iarf-notify-adjust-row"
                            role="group"
                            aria-labelledby={rowId}
                        >
                            <span id={rowId} className="iarf-notify-adjust-row__name">
                                {htmlToPlainText(group.name)}
                            </span>
                            <ChannelCell channel={channel.email} email>
                                <SettingSelect
                                    value={current?.email_frequency || 'inherit'}
                                    options={emailOptions}
                                    labelledBy={`${COLUMN.email} ${rowId}`}
                                    disabled={preferences.email_frequency === 'none'}
                                    onChange={(value) => update(group.id, 'email_frequency', value)}
                                />
                            </ChannelCell>
                            <ChannelCell channel={channel.push}>
                                <SettingSelect
                                    value={switchValue(current?.push_enabled)}
                                    options={switchOptions}
                                    labelledBy={`${COLUMN.push} ${rowId}`}
                                    disabled={!preferences.push_enabled}
                                    onChange={(value) =>
                                        update(
                                            group.id,
                                            'push_enabled',
                                            value === 'inherit' ? null : value === 'on',
                                        )
                                    }
                                />
                            </ChannelCell>
                            <ChannelCell channel={channel.inApp}>
                                <SettingSelect
                                    value={switchValue(current?.in_app_enabled)}
                                    options={switchOptions}
                                    labelledBy={`${COLUMN.inApp} ${rowId}`}
                                    disabled={!preferences.in_app_enabled}
                                    onChange={(value) =>
                                        update(
                                            group.id,
                                            'in_app_enabled',
                                            value === 'inherit' ? null : value === 'on',
                                        )
                                    }
                                />
                            </ChannelCell>
                        </div>
                    );
                })}
            </div>
        </details>
    );
}

function CourseAdjustments({
    courses,
    preferences,
    save,
}: {
    courses: Course[];
    preferences: NotificationPreferences;
    save: NotificationPreferencesCommand['mutate'];
}) {
    const channel = channelNames();
    const options = courseFrequencyOptions();
    return (
        <details className="iarf-notify-adjust">
            <summary>
                <span>{__('Adjust for each course', 'iarf-network')}</span>
                <span className="iarf-notify-adjust__count">{courses.length}</span>
            </summary>
            <p className="iarf-notify-adjust__intro">
                {preferences.email_frequency === 'none'
                    ? __(
                          'Course email is off because email for groups, courses and mentions is off above.',
                          'iarf-network',
                      )
                    : __(
                          'Choose how much email each course sends. Push and Network alerts follow the switches above.',
                          'iarf-network',
                      )}
            </p>
            <div className="iarf-notify-adjust__list">
                {courses.map((course) => {
                    const rowId = `notify-course-${course.id}`;
                    return (
                        <div
                            key={course.id}
                            className="iarf-notify-adjust-row"
                            role="group"
                            aria-labelledby={rowId}
                        >
                            <span
                                id={rowId}
                                className="iarf-notify-adjust-row__name"
                                lang={courseTextLanguage(course, interfaceLocale)}
                            >
                                {course.title}
                            </span>
                            <ChannelCell channel={channel.email} email>
                                <SettingSelect
                                    value={preferences.courses?.[course.id] || 'all_posts'}
                                    options={options}
                                    labelledBy={`${COLUMN.email} ${rowId}`}
                                    disabled={preferences.email_frequency === 'none'}
                                    onChange={(value) => save({ courses: { [course.id]: value } })}
                                />
                            </ChannelCell>
                            <ChannelCell channel={channel.push} />
                            <ChannelCell channel={channel.inApp} />
                        </div>
                    );
                })}
            </div>
        </details>
    );
}

/** What reaches the member, and on which channel, as one topic-by-channel matrix. */
export function NotificationTopics({
    preferences,
    command,
    groups,
    courses,
}: {
    preferences: NotificationPreferences;
    command: NotificationPreferencesCommand;
    groups: Group[];
    courses: Course[];
}) {
    const save = command.mutate;
    const channel = channelNames();
    const frequencies = emailFrequencyOptions();
    const poll = { ...POLL_DEFAULTS, ...preferences.scheduling_poll_organizer };
    const library = { ...LIBRARY_DEFAULTS, ...preferences.library_sharing };
    // The server lists the Library sharing stream only where the Library is installed.
    const libraryAvailable =
        !preferences.email_subscriptions ||
        'library_share' in preferences.email_subscriptions.streams;
    const coursework = { ...COURSEWORK_DEFAULTS, ...preferences.coursework };
    const courseworkStream = preferences.email_subscriptions?.streams?.coursework;
    const courseworkEmail = oneClickEmailSwitch(coursework.email_enabled, courseworkStream);
    const ceiling = {
        email: preferences.email_frequency !== 'none',
        push: preferences.push_enabled,
        inApp: preferences.in_app_enabled,
    };
    const emailPaused = preferences.email_subscriptions
        ? !preferences.email_subscriptions.global_optional.enabled
        : false;
    const pollEmail = oneClickEmailSwitch(
        poll.email_enabled,
        preferences.email_subscriptions?.streams?.scheduling_poll,
    );
    const pollEmailNote = deliveryPauseNote(pollEmail.reason);

    return (
        <section aria-labelledby="notify-topics-title">
            <div className="iarf-notify-section-head">
                <Heading as="h3" size="subsection" weight="bold" id="notify-topics-title">
                    {__('What you hear about', 'iarf-network')}
                </Heading>
                <p>
                    {__(
                        'For each kind of update, choose email, push alerts on your devices, alerts here in the Network, or any mix.',
                        'iarf-network',
                    )}
                </p>
            </div>
            <div className="iarf-notify-card">
                {emailPaused && (
                    <p className="iarf-notify-note iarf-notify-note--warning">
                        {__(
                            'Optional email is paused, so none of the email below is sent. Your choices are kept for when you switch it back on under Email.',
                            'iarf-network',
                        )}
                    </p>
                )}
                <div className="iarf-notify-matrix-head">
                    <span>{__('Updates', 'iarf-network')}</span>
                    <span id={COLUMN.email}>{channel.email}</span>
                    <span id={COLUMN.push}>{channel.push}</span>
                    <span id={COLUMN.inApp}>{channel.inApp}</span>
                </div>

                <TopicRow
                    id="notify-messages"
                    title={__('Direct messages', 'iarf-network')}
                    description={__(
                        'Private messages sent to you. Right-away email is sent only while you are offline.',
                        'iarf-network',
                    )}
                >
                    <ChannelCell channel={channel.email} email>
                        <SettingSelect
                            value={preferences.messages?.email_frequency || 'immediate'}
                            options={frequencies}
                            labelledBy={named(COLUMN.email, 'notify-messages')}
                            onChange={(value) => save({ messages: { email_frequency: value } })}
                        />
                    </ChannelCell>
                    <ChannelCell channel={channel.push}>
                        <SettingSwitch
                            checked={!!preferences.messages?.push_enabled}
                            labelledBy={named(COLUMN.push, 'notify-messages')}
                            onChange={(value) => save({ messages: { push_enabled: value } })}
                        />
                    </ChannelCell>
                    <ChannelCell channel={channel.inApp}>
                        <ChannelUnavailable
                            reason={__('New messages always show in your inbox.', 'iarf-network')}
                        />
                    </ChannelCell>
                </TopicRow>

                <TopicRow
                    id="notify-activity"
                    title={__('Groups, courses and mentions', 'iarf-network')}
                    description={__(
                        'Posts, replies and meetings in your groups and courses, and posts that mention you. A channel switched off here stays off for every group and course.',
                        'iarf-network',
                    )}
                >
                    <ChannelCell channel={channel.email} email>
                        <SettingSelect
                            value={preferences.email_frequency || 'none'}
                            options={frequencies}
                            labelledBy={named(COLUMN.email, 'notify-activity')}
                            onChange={(value) => save({ email_frequency: value })}
                        />
                    </ChannelCell>
                    <ChannelCell channel={channel.push}>
                        <SettingSwitch
                            checked={!!preferences.push_enabled}
                            labelledBy={named(COLUMN.push, 'notify-activity')}
                            onChange={(value) => save({ push_enabled: value })}
                        />
                    </ChannelCell>
                    <ChannelCell channel={channel.inApp}>
                        <SettingSwitch
                            checked={!!preferences.in_app_enabled}
                            labelledBy={named(COLUMN.inApp, 'notify-activity')}
                            onChange={(value) => save({ in_app_enabled: value })}
                        />
                    </ChannelCell>
                </TopicRow>

                {libraryAvailable && (
                    <CategoryRow
                        id="notify-library"
                        title={__('Library items shared with you', 'iarf-network')}
                        description={__(
                            'When someone gives you access to a Library item or collection.',
                            'iarf-network',
                        )}
                        choices={library}
                        ceiling={ceiling}
                        email={{
                            checked: library.email_enabled,
                            disabled: !ceiling.email,
                            hint: _x('Right away', 'email frequency', 'iarf-network'),
                        }}
                        onSave={(change) => save({ library_sharing: change })}
                    />
                )}

                {courseworkStream && (
                    <CategoryRow
                        id="notify-coursework"
                        title={__('Coursework', 'iarf-network')}
                        description={__(
                            'When your work is due within a day, when it has been graded or returned, and when work is waiting for you to grade.',
                            'iarf-network',
                        )}
                        choices={coursework}
                        ceiling={ceiling}
                        email={{
                            checked: ceiling.email
                                ? courseworkEmail.checked
                                : coursework.email_enabled,
                            disabled: courseworkEmail.disabled || !ceiling.email,
                            note: deliveryPauseNote(courseworkEmail.reason),
                        }}
                        onSave={(change) => save({ coursework: change })}
                    />
                )}

                <TopicRow
                    id="notify-polls"
                    title={__('Scheduling polls you organise', 'iarf-network')}
                    description={__(
                        'When people add, change or remove their availability. These settings apply whatever you choose for your groups.',
                        'iarf-network',
                    )}
                >
                    <ChannelCell channel={channel.email} email>
                        <SettingSwitch
                            checked={pollEmail.checked}
                            labelledBy={named(COLUMN.email, 'notify-polls')}
                            describedBy="notify-polls-email-hint"
                            disabled={pollEmail.disabled}
                            onChange={(value) =>
                                save({ scheduling_poll_organizer: { email_enabled: value } })
                            }
                        />
                        <span id="notify-polls-email-hint" className="iarf-notify-cell__hint">
                            {__('At most one email per poll each hour', 'iarf-network')}
                        </span>
                        {pollEmailNote && (
                            <span className="iarf-notify-hint iarf-notify-hint--warning">
                                {pollEmailNote}
                            </span>
                        )}
                    </ChannelCell>
                    <ChannelCell channel={channel.push}>
                        <SettingSwitch
                            checked={poll.push_enabled}
                            labelledBy={named(COLUMN.push, 'notify-polls')}
                            onChange={(value) =>
                                save({ scheduling_poll_organizer: { push_enabled: value } })
                            }
                        />
                    </ChannelCell>
                    <ChannelCell channel={channel.inApp}>
                        <SettingSwitch
                            checked={poll.in_app_enabled}
                            labelledBy={named(COLUMN.inApp, 'notify-polls')}
                            onChange={(value) =>
                                save({ scheduling_poll_organizer: { in_app_enabled: value } })
                            }
                        />
                    </ChannelCell>
                </TopicRow>

                {groups.length > 0 && (
                    <GroupAdjustments groups={groups} preferences={preferences} save={save} />
                )}
                {courses.length > 0 && (
                    <CourseAdjustments courses={courses} preferences={preferences} save={save} />
                )}
                <PushDeviceNote />
            </div>
        </section>
    );
}
