import type { ReactNode } from 'react';
import type { EmailSubscriptionCategory, NotificationPreferences } from '@/api';
import { Heading } from '@/shared/components/ui';
import { _n, __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { SettingSelect, SettingSwitch } from './NotificationSettingsControls';
import { deliveryPauseNote, networkDigestOptions } from './notificationSettingsText';
import type { NotificationPreferencesCommand } from './useNotificationPreferencesCommand';

const MANDATORY_STREAMS = ['account', 'security', 'operational_roster'] as const;

function EmailRow({
    id,
    title,
    description,
    control,
    lead = false,
    children,
}: {
    id: string;
    title: string;
    description: string;
    control?: ReactNode;
    lead?: boolean;
    children?: ReactNode;
}) {
    return (
        <div className={lead ? 'iarf-notify-row iarf-notify-row--lead' : 'iarf-notify-row'}>
            <div className="iarf-notify-row__text">
                <span id={`${id}-title`} className="iarf-notify-topic__title">
                    {title}
                </span>
                <span id={`${id}-description`} className="iarf-notify-topic__desc">
                    {description}
                </span>
                {children}
            </div>
            {control && <div className="iarf-notify-row__control">{control}</div>}
        </div>
    );
}

function Warning({ children }: { children: ReactNode }) {
    return <span className="iarf-notify-hint iarf-notify-hint--warning">{children}</span>;
}

const digestNote = (digest: EmailSubscriptionCategory): string => {
    const reason = digest.composite?.whole_envelope.reason ?? '';
    if (reason === 'section_cadence_or_eligibility')
        return __(
            'Nothing is set to arrive as a summary at the moment, so no summary email is sent.',
            'iarf-network',
        );
    return deliveryPauseNote(reason);
};

const calendarCriteria = (calendar: EmailSubscriptionCategory['calendar']): string => {
    if (!calendar?.criteria_active)
        return __(
            'You do not follow any Calendar categories or organisers yet, so there is nothing to send.',
            'iarf-network',
        );
    const count = calendar.selection_summary?.selected_count ?? 0;
    return sprintf(
        /* translators: %d: how many Calendar categories and organisers the member follows. */
        _n(
            'You follow %d Calendar category or organiser.',
            'You follow %d Calendar categories and organisers.',
            count,
            'iarf-network',
        ),
        count,
    );
};

const newsletterNote = (newsletter: EmailSubscriptionCategory): ReactNode => {
    if (newsletter.reason === 'identity_conflict')
        return __(
            'This subscription could not be matched safely to your account. Please contact us to change it.',
            'iarf-network',
        );
    if (newsletter.reason === 'confirmation_pending')
        return __(
            'Check your inbox for the confirmation link to complete your subscription.',
            'iarf-network',
        );
    if (newsletter.protected && !newsletter.effective_enabled)
        return __(
            'Delivery to your address is blocked and cannot be switched back on here. Please contact us if the address is correct.',
            'iarf-network',
        );
    if (!newsletter.configurable)
        return __(
            'Newsletter settings are unavailable just now. Please try again later.',
            'iarf-network',
        );
    return deliveryPauseNote(newsletter.reason);
};

/** Email-only choices: the optional-email pause, the summary email, Calendar and the newsletter. */
export function MemberEmailSubscriptions({
    preferences,
    command,
}: {
    preferences: NotificationPreferences;
    command: NotificationPreferencesCommand;
}) {
    const subscriptions = preferences.email_subscriptions;
    const save = command.mutate;
    // A site without the Newsletter plugin has no newsletter switch, so the text does not name one. While the
    // settings cannot be loaded the screen cannot tell, and the text stays as it was.
    const offersNewsletter = !subscriptions || Boolean(subscriptions.streams.newsletter);
    const head = (
        <div className="iarf-notify-section-head">
            <Heading as="h3" size="subsection" weight="bold" id="email-subscriptions-heading">
                {__('Email', 'iarf-network')}
            </Heading>
            <p>
                {offersNewsletter
                    ? sprintf(
                          /* translators: %s: short name of the organisation. */
                          __(
                              'Summary emails, Calendar announcements and the %s newsletter.',
                              'iarf-network',
                          ),
                          networkShortName(),
                      )
                    : __('Summary emails and Calendar announcements.', 'iarf-network')}
            </p>
        </div>
    );
    if (!subscriptions)
        return (
            <section aria-labelledby="email-subscriptions-heading">
                {head}
                <div className="iarf-notify-card">
                    <p className="iarf-notify-note iarf-notify-note--warning" role="alert">
                        {__(
                            'Email subscription settings could not be loaded. Please try again.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </section>
        );

    const global = subscriptions.global_optional;
    const globalEnabled = global.enabled && !global.protected;
    const streamDisabled = (category: EmailSubscriptionCategory) =>
        !subscriptions.suppression_available || !category.configurable || !globalEnabled;
    const updateStream = (stream: string, enabled: boolean) =>
        save({ email_subscriptions: { streams: { [stream]: enabled } } });
    const digest = subscriptions.streams.digest;
    const calendar = subscriptions.streams.calendar_subscription;
    const reminder = subscriptions.streams.reminder;
    const newsletter = subscriptions.streams.newsletter;
    const blockedMandatory = MANDATORY_STREAMS.some(
        (stream) =>
            subscriptions.streams[stream] && !subscriptions.streams[stream].effective_enabled,
    );
    const digestPause = digest ? digestNote(digest) : '';
    const calendarPause =
        calendar?.delivery_pause_reason && calendar.delivery_pause_reason !== 'criteria_inactive'
            ? deliveryPauseNote(calendar.delivery_pause_reason)
            : '';
    const newsletterHint = newsletter ? newsletterNote(newsletter) : '';

    return (
        <section aria-labelledby="email-subscriptions-heading">
            {head}
            <div className="iarf-notify-card">
                {!subscriptions.suppression_available && (
                    <p className="iarf-notify-note iarf-notify-note--warning" role="status">
                        {__(
                            'Email delivery status is unavailable just now, so these settings cannot be changed. Please try again later.',
                            'iarf-network',
                        )}
                    </p>
                )}

                <EmailRow
                    id="email-subscriptions-global"
                    lead
                    title={__('Optional email from the Network', 'iarf-network')}
                    description={
                        offersNewsletter
                            ? __(
                                  'Switch off to pause every optional email at once, including the topics above. Your choices are kept for when you switch it back on. The newsletter is separate.',
                                  'iarf-network',
                              )
                            : __(
                                  'Switch off to pause every optional email at once, including the topics above. Your choices are kept for when you switch it back on.',
                                  'iarf-network',
                              )
                    }
                    control={
                        <SettingSwitch
                            checked={global.enabled}
                            labelledBy="email-subscriptions-global-title"
                            describedBy="email-subscriptions-global-description"
                            disabled={!global.configurable}
                            onChange={(enabled) =>
                                save({ email_subscriptions: { global_optional: enabled } })
                            }
                        />
                    }
                >
                    {global.protected && (
                        <Warning>
                            {deliveryPauseNote(global.reason) ||
                                __('This pause cannot be lifted here.', 'iarf-network')}{' '}
                            {__('Please contact us if your address is correct.', 'iarf-network')}
                        </Warning>
                    )}
                </EmailRow>

                {digest && (
                    <EmailRow
                        id="notify-digest"
                        title={__('Summary email', 'iarf-network')}
                        description={__(
                            'One email that gathers everything you set to a daily, 3-day or weekly summary.',
                            'iarf-network',
                        )}
                        control={
                            <SettingSwitch
                                checked={globalEnabled && digest.enabled}
                                labelledBy="notify-digest-title"
                                describedBy="notify-digest-description"
                                disabled={streamDisabled(digest)}
                                onChange={(enabled) => updateStream('digest', enabled)}
                            />
                        }
                    >
                        <label className="iarf-notify-row__inline">
                            <span id="notify-network-news">
                                {__('News from across the Network', 'iarf-network')}
                            </span>
                            <SettingSelect
                                value={preferences.network_digest_frequency || 'never'}
                                options={networkDigestOptions()}
                                labelledBy="notify-network-news"
                                onChange={(value) => save({ network_digest_frequency: value })}
                            />
                        </label>
                        {digestPause && <Warning>{digestPause}</Warning>}
                    </EmailRow>
                )}

                {calendar && (
                    <EmailRow
                        id="notify-calendar"
                        title={__('Calendar announcements', 'iarf-network')}
                        description={__(
                            'Email about new events from the Calendar categories and organisers you follow.',
                            'iarf-network',
                        )}
                        control={
                            <SettingSwitch
                                checked={globalEnabled && calendar.enabled}
                                labelledBy="notify-calendar-title"
                                describedBy="notify-calendar-description"
                                disabled={streamDisabled(calendar)}
                                onChange={(enabled) =>
                                    updateStream('calendar_subscription', enabled)
                                }
                            />
                        }
                    >
                        <span className="iarf-notify-hint">
                            {calendarCriteria(calendar.calendar)}
                        </span>
                        {calendarPause && <Warning>{calendarPause}</Warning>}
                        {calendar.manage_url && (
                            <a href={calendar.manage_url} className="iarf-notify-link">
                                {__('Choose what to follow in the Calendar', 'iarf-network')}
                            </a>
                        )}
                    </EmailRow>
                )}

                {reminder && (
                    <EmailRow
                        id="notify-reminders"
                        title={__('Reminders', 'iarf-network')}
                        description={__(
                            'Courses remind you a day before each session, through the channels you choose for groups, courses and mentions. Add your own reminders to anything in your Calendar.',
                            'iarf-network',
                        )}
                    >
                        {reminder.manage_url && (
                            <a href={reminder.manage_url} className="iarf-notify-link">
                                {__('Open the Calendar', 'iarf-network')}
                            </a>
                        )}
                    </EmailRow>
                )}

                {newsletter && (
                    <EmailRow
                        id="notify-newsletter"
                        title={sprintf(
                            /* translators: %s: short name of the organisation. */
                            __('%s newsletter', 'iarf-network'),
                            networkShortName(),
                        )}
                        description={sprintf(
                            /* translators: %s: short name of the organisation. */
                            __(
                                'News and events from the %s, usually once a month, sent to your account email.',
                                'iarf-network',
                            ),
                            networkShortName(),
                        )}
                        control={
                            <SettingSwitch
                                checked={newsletter.enabled}
                                labelledBy="notify-newsletter-title"
                                describedBy="notify-newsletter-description"
                                disabled={!newsletter.configurable}
                                onChange={(enabled) => updateStream('newsletter', enabled)}
                            />
                        }
                    >
                        {newsletterHint && <Warning>{newsletterHint}</Warning>}
                    </EmailRow>
                )}

                <p className="iarf-notify-always">
                    {__(
                        'Always sent: account, sign-in and security emails, and service notices about rosters you are on.',
                        'iarf-network',
                    )}
                    {blockedMandatory && (
                        <Warning>
                            {__(
                                'Some of these cannot reach your address at the moment. Please contact us if the address is correct.',
                                'iarf-network',
                            )}
                        </Warning>
                    )}
                </p>
            </div>
        </section>
    );
}
