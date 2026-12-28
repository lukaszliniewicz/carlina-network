import { lazy, Suspense, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useOutletContext } from 'react-router';
import { getNotificationPrefs } from '@/api';
import {
    getPersonalCalendarPreferences,
    updatePersonalCalendarPreferences,
    type PersonalCalendarPreferences,
} from '@/api/calendar';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import { Heading } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getUserTimezone } from '@/shared/utils/timezone';
import AccountCredentials from './AccountCredentials';
import { PrivacyDataSection } from './PrivacyDataSection';
import { settings, type MemberOutletContext } from './memberModels';
import { SettingsSaveStatus, SettingsTabIntro } from './SettingsSaveStatus';
import { SwitchRow } from './NotificationSettingsControls';
import './settings.css';
import {
    useNotificationPreferencesCommand,
    type NotificationSaveStatus,
} from './useNotificationPreferencesCommand';

const IdentityConnections = lazy(() => import('../../identity/IdentityConnections'));

function SectionHead({ id, title, text }: { id: string; title: string; text?: string }) {
    return (
        <div className="iarf-notify-section-head">
            <Heading as="h3" size="subsection" weight="bold" id={id}>
                {title}
            </Heading>
            {text && <p>{text}</p>}
        </div>
    );
}

/** Account: sign-in email, password and Google. Changes wait for "Save changes". */
export function AccountSettings() {
    const { member } = useOutletContext<MemberOutletContext>();
    const googleEnabled = !!window.IARF_Settings?.google_identity?.enabled;
    return (
        <div className="iarf-notify-body">
            <SettingsTabIntro
                text={__(
                    'How you sign in. Changes here need your current password and take effect when you save them.',
                    'iarf-network',
                )}
            />
            <section aria-labelledby="settings-sign-in-title" className="iarf-settings-section">
                <SectionHead
                    id="settings-sign-in-title"
                    title={__('Email address and password', 'iarf-network')}
                />
                <div className="iarf-notify-card iarf-settings-card">
                    <AccountCredentials memberId={member.id} />
                </div>
            </section>
            {googleEnabled && (
                <section aria-labelledby="settings-google-title" className="iarf-settings-section">
                    <SectionHead
                        id="settings-google-title"
                        title={__('Sign in with Google', 'iarf-network')}
                    />
                    <div className="iarf-notify-card iarf-settings-card">
                        <Suspense
                            fallback={
                                <p role="status">
                                    {__('Loading sign-in settings…', 'iarf-network')}
                                </p>
                            }
                        >
                            <IdentityConnections />
                        </Suspense>
                    </div>
                </section>
            )}
        </div>
    );
}

/** A visible copy of the theme's language menu: the header one on a computer. */
const visibleLanguageMenu = (): HTMLDetailsElement | undefined =>
    Array.from(document.querySelectorAll<HTMLDetailsElement>('details.iarf-language-control')).find(
        (menu) => menu.getClientRects().length > 0,
    );

const languageName = (tag: string): string => {
    const primary = tag.split(/[-_]/)[0] || 'en';
    try {
        return new Intl.DisplayNames([primary], { type: 'language' }).of(primary) || primary;
    } catch {
        return primary;
    }
};

/**
 * The account language belongs to the site's language menu (theme and Site Platform), which
 * also moves the member to the matching language version of each page. The Network cannot
 * write it, so this explains where the choice lives instead of offering a second control.
 */
function LanguagePreference() {
    const [hasMenu] = useState(() => !!visibleLanguageMenu());
    if (settings.content_language_control !== 'theme') return null;
    const current = languageName(String(settings.interface_language || settings.locale || 'en'));
    return (
        <section aria-labelledby="settings-language-title" className="iarf-settings-section">
            <SectionHead id="settings-language-title" title={__('Language', 'iarf-network')} />
            <div className="iarf-notify-card">
                <div className="iarf-notify-row">
                    <div className="iarf-notify-row__text">
                        <span className="iarf-notify-topic__title">
                            {sprintf(
                                /* translators: %s: name of a language, written in that language. */
                                __('The Network is shown in %s.', 'iarf-network'),
                                current,
                            )}
                        </span>
                        <span className="iarf-notify-topic__desc">
                            {__(
                                'To change it, use the language menu at the top of the page. While you are signed in, your choice there is saved to your account.',
                                'iarf-network',
                            )}
                        </span>
                    </div>
                    {hasMenu && (
                        <div className="iarf-notify-row__control">
                            <button
                                type="button"
                                className="iarf-settings-button"
                                onClick={() => {
                                    const menu = visibleLanguageMenu();
                                    if (!menu) return;
                                    menu.open = true;
                                    menu.querySelector('summary')?.focus();
                                }}
                            >
                                {__('Open the language menu', 'iarf-network')}
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}

const CALENDAR_PREFERENCES_KEY = ['personal-calendar', 'preferences'] as const;

/** Preferences: language, time zone and comment layout, each saved as it changes. */
export function PreferenceSettings() {
    const queryClient = useQueryClient();
    const [lastChange, setLastChange] = useState<'zone' | 'comments' | null>(null);
    const preferences = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const calendar = useQuery({
        queryKey: CALENDAR_PREFERENCES_KEY,
        queryFn: getPersonalCalendarPreferences,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const command = useNotificationPreferencesCommand();
    // The Calendar writes the same zone; its revision guards against a change made there meanwhile.
    const zone = useMutation({
        mutationFn: (timezone: string) => {
            if (!calendar.data) throw new Error('Calendar preferences are not loaded.');
            return updatePersonalCalendarPreferences({
                timezone,
                expected_revision: calendar.data.revision,
            });
        },
        onSuccess: (updated: PersonalCalendarPreferences) => {
            queryClient.setQueryData(CALENDAR_PREFERENCES_KEY, updated);
            void queryClient.invalidateQueries({ queryKey: ['personal-calendar'] });
        },
        onError: () => void calendar.refetch(),
    });
    const saveZone = (timezone: string) => {
        if (zone.isPending) return;
        setLastChange('zone');
        zone.mutate(timezone);
    };
    const zoneStatus: NotificationSaveStatus = zone.isPending
        ? 'saving'
        : zone.isError
          ? 'error'
          : zone.isSuccess
            ? 'saved'
            : 'idle';
    const status =
        lastChange === 'zone' ? zoneStatus : lastChange === 'comments' ? command.status : 'idle';
    const deviceZone = getUserTimezone() || 'UTC';
    const chosenZone = calendar.data?.timezone ?? '';
    const commentMode = preferences.data?.comment_view_mode || 'flat';

    return (
        <div className="iarf-notify-body">
            <SettingsTabIntro
                text={__(
                    'How the Network looks and keeps time for you. Changes are saved as you make them.',
                    'iarf-network',
                )}
                status={status}
            />
            <LanguagePreference />

            <section aria-labelledby="settings-timezone-title" className="iarf-settings-section">
                <SectionHead
                    id="settings-timezone-title"
                    title={__('Time zone', 'iarf-network')}
                    text={__(
                        'Used by your Calendar and for the times in emails and reminders sent to you. The Calendar’s own setting changes the same time zone.',
                        'iarf-network',
                    )}
                />
                <div className="iarf-notify-card">
                    {calendar.isPending ? (
                        <p className="iarf-notify-always" role="status">
                            {__('Loading your time zone…', 'iarf-network')}
                        </p>
                    ) : calendar.isError || !calendar.data ? (
                        <div className="iarf-notify-row">
                            <p className="iarf-notify-row__text" role="alert">
                                {__('Your time zone could not be loaded.', 'iarf-network')}
                            </p>
                            <button
                                type="button"
                                className="iarf-settings-button"
                                onClick={() => void calendar.refetch()}
                            >
                                {__('Try again', 'iarf-network')}
                            </button>
                        </div>
                    ) : (
                        <div className="iarf-notify-row">
                            <div className="iarf-notify-row__text">
                                <span
                                    id="settings-timezone-mode"
                                    className="iarf-notify-topic__title"
                                >
                                    {chosenZone
                                        ? sprintf(
                                              /* translators: %s: a time zone such as Europe/Warsaw. */
                                              __('Always %s', 'iarf-network'),
                                              chosenZone.replace(/_/g, ' '),
                                          )
                                        : sprintf(
                                              /* translators: %s: the time zone of the member's device, such as Europe/Warsaw. */
                                              __('This device’s time zone, now %s', 'iarf-network'),
                                              deviceZone.replace(/_/g, ' '),
                                          )}
                                </span>
                                <span className="iarf-notify-topic__desc">
                                    {chosenZone
                                        ? __(
                                              'Times stay in this zone wherever you sign in from.',
                                              'iarf-network',
                                          )
                                        : __(
                                              'Times follow the device you last used, so they change when you travel.',
                                              'iarf-network',
                                          )}
                                </span>
                                {chosenZone && (
                                    <div className="iarf-settings-timezone">
                                        <TimezoneCombobox
                                            value={chosenZone}
                                            label={__('Time zone', 'iarf-network')}
                                            disabled={zone.isPending}
                                            onChange={(timezone) => {
                                                if (timezone && timezone !== chosenZone)
                                                    saveZone(timezone);
                                            }}
                                        />
                                    </div>
                                )}
                            </div>
                            <div
                                className="iarf-notify-row__control iarf-notify-segment"
                                role="group"
                                aria-labelledby="settings-timezone-title"
                            >
                                <button
                                    type="button"
                                    aria-pressed={!chosenZone}
                                    disabled={zone.isPending}
                                    onClick={() => chosenZone && saveZone('')}
                                >
                                    {__('Follow my device', 'iarf-network')}
                                </button>
                                <button
                                    type="button"
                                    aria-pressed={!!chosenZone}
                                    disabled={zone.isPending}
                                    onClick={() => !chosenZone && saveZone(deviceZone)}
                                >
                                    {__('Keep one zone', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            </section>

            <section aria-labelledby="settings-comments-title" className="iarf-settings-section">
                <SectionHead
                    id="settings-comments-title"
                    title={__('Comments in the feed', 'iarf-network')}
                />
                <div className="iarf-notify-card">
                    {preferences.isPending ? (
                        <p className="iarf-notify-always" role="status">
                            {__('Loading…', 'iarf-network')}
                        </p>
                    ) : !preferences.data ? (
                        <div className="iarf-notify-row">
                            <p className="iarf-notify-row__text" role="alert">
                                {__('Could not load notification preferences.', 'iarf-network')}
                            </p>
                            <button
                                type="button"
                                className="iarf-settings-button"
                                onClick={() => void preferences.refetch()}
                            >
                                {__('Retry preferences', 'iarf-network')}
                            </button>
                        </div>
                    ) : (
                        <fieldset aria-busy={command.isPending} className="iarf-settings-fieldset">
                            <div className="iarf-notify-row">
                                <div className="iarf-notify-row__text">
                                    <span
                                        id="notify-comments-title"
                                        className="iarf-notify-topic__title"
                                    >
                                        {__('Replies', 'iarf-network')}
                                    </span>
                                    <span className="iarf-notify-topic__desc">
                                        {__(
                                            'Show replies in one list, or nested under the comment they answer.',
                                            'iarf-network',
                                        )}
                                    </span>
                                </div>
                                <div
                                    className="iarf-notify-row__control iarf-notify-segment"
                                    role="group"
                                    aria-labelledby="notify-comments-title"
                                >
                                    <button
                                        type="button"
                                        aria-pressed={commentMode === 'flat'}
                                        onClick={() => {
                                            setLastChange('comments');
                                            command.mutate({ comment_view_mode: 'flat' });
                                        }}
                                    >
                                        {__('Flat list', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        aria-pressed={commentMode === 'threaded'}
                                        onClick={() => {
                                            setLastChange('comments');
                                            command.mutate({ comment_view_mode: 'threaded' });
                                        }}
                                    >
                                        {__('Threaded', 'iarf-network')}
                                    </button>
                                </div>
                            </div>
                        </fieldset>
                    )}
                </div>
            </section>
        </div>
    );
}

/** Privacy and data: a copy or erasure, each confirmed by email first. */
export function PrivacySettings() {
    return (
        <div className="iarf-notify-body">
            <PrivacyChoices />
            <PrivacyDataSection />
        </div>
    );
}

/** The two switches that decide what other members see of this member. */
function PrivacyChoices() {
    const { data: preferences } = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const command = useNotificationPreferencesCommand();
    if (!preferences) return null;
    return (
        <fieldset aria-busy={command.isPending} className="iarf-notify-body">
            <SwitchRow
                id="privacy-online"
                title={__('Show when I am online', 'iarf-network')}
                description={__(
                    'When off, you are left out of the online list for everyone, administrators included, and your last activity is hidden from other members. You can still see who is online.',
                    'iarf-network',
                )}
                checked={preferences.privacy?.show_online ?? true}
                onChange={(value) => command.mutate({ privacy: { show_online: value } })}
            />
            <SwitchRow
                id="privacy-receipts"
                title={__('Send read receipts', 'iarf-network')}
                description={__(
                    'When off, other members do not see when you read their messages, and you do not see when they read yours.',
                    'iarf-network',
                )}
                checked={preferences.privacy?.read_receipts ?? true}
                onChange={(value) => command.mutate({ privacy: { read_receipts: value } })}
            />
            <SettingsSaveStatus status={command.status} />
        </fieldset>
    );
}
