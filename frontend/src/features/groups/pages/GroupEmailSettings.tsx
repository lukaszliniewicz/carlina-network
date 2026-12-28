import { decodeHtmlText } from '@/shared/utils/serverText';
import { useOutletContext } from 'react-router';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getNotificationPrefs, updateNotificationPrefs } from '@/api';
import type {
    NotificationGroupEmailFrequency,
    NotificationGroupOverride,
    NotificationPreferencesUpdate,
} from '@/api';
import { toast } from '@/shared/feedback';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { NETWORK_QUERY_STALE_TIME, NETWORK_QUERY_GC_TIME } from '@/shared/query/networkQueryPolicy';
import Icon from '@/shared/components/Icon';
import type { GroupOutletContext } from './groupOutletContext';

// The same labels as the member's notification settings, so both screens name a choice alike.
const frequencyLabels = (): Record<string, string> => ({
    immediate: _x('Right away', 'email frequency', 'iarf-network'),
    daily: _x('Daily summary', 'email frequency', 'iarf-network'),
    threedays: _x('Summary every 3 days', 'email frequency', 'iarf-network'),
    weekly: _x('Weekly summary', 'email frequency', 'iarf-network'),
    none: _x('Off', 'email frequency', 'iarf-network'),
});
const frequencyLabel = (value: string): string => frequencyLabels()[value] ?? value;

export default function GroupEmailSettings() {
    const { group } = useOutletContext<GroupOutletContext>();
    const queryClient = useQueryClient();

    const { data: notifPrefs, isLoading } = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const mutation = useMutation({
        mutationFn: (data: NotificationPreferencesUpdate) => updateNotificationPrefs(data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['notification-prefs'] });
            toast.success(__('Settings updated', 'iarf-network'));
        },
        onError: () => toast.error(__('Failed to save settings', 'iarf-network')),
    });

    if (isLoading)
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading settings...', 'iarf-network')}
            </div>
        );

    const currentPref = notifPrefs?.groups?.[group.id] || {
        email_frequency: 'inherit',
        push_enabled: null,
        in_app_enabled: null,
    };
    const globalDefault = {
        email_frequency: notifPrefs?.email_frequency || 'none',
        push_enabled: !!notifPrefs?.push_enabled,
        in_app_enabled: !!notifPrefs?.in_app_enabled,
    };

    const handleEmailChange = (value: NotificationGroupEmailFrequency) => {
        mutation.mutate({
            groups: { [group.id]: { email_frequency: value } },
        });
    };

    const handleBooleanChannelChange = (
        field: 'push_enabled' | 'in_app_enabled',
        value: boolean | null,
    ) => {
        const override: Partial<NotificationGroupOverride> = {};
        override[field] = value;
        mutation.mutate({
            groups: { [group.id]: override },
        });
    };

    return (
        <div className="max-w-2xl mx-auto bg-white p-8 rounded-xl border border-gray-200 shadow-sm animate-fade-in">
            <div className="flex items-center gap-4 mb-6 pb-6 border-b border-gray-100">
                <div className="w-12 h-12 rounded-full bg-blue-50 text-primary flex items-center justify-center text-xl shrink-0">
                    <Icon name="bell" aria-hidden="true" />
                </div>
                <div>
                    <h2 className="text-xl font-heading font-bold text-gray-800">
                        {__('Notification Preferences', 'iarf-network')}
                    </h2>
                    <p className="text-sm text-gray-500">
                        {sprintf(
                            /* translators: %s: group name. */
                            __('Manage notifications for %s', 'iarf-network'),
                            decodeHtmlText(group.name),
                        )}
                    </p>
                </div>
            </div>

            <div className="space-y-6">
                <div className="p-4 rounded-lg border border-blue-100 bg-blue-50/50">
                    <p className="text-sm text-blue-800 mb-1">
                        {interpolate(
                            sprintf(
                                /* translators: 1: email frequency, 2: whether push is on or off, 3: whether in the Network is on or off. */
                                __(
                                    '<strong>Global defaults:</strong> Email <value>%1$s</value>, push <value>%2$s</value>, in the Network <value>%3$s</value>',
                                    'iarf-network',
                                ),
                                frequencyLabel(globalDefault.email_frequency),
                                globalDefault.push_enabled
                                    ? _x('on', 'notification channel state', 'iarf-network')
                                    : _x('off', 'notification channel state', 'iarf-network'),
                                globalDefault.in_app_enabled
                                    ? _x('on', 'notification channel state', 'iarf-network')
                                    : _x('off', 'notification channel state', 'iarf-network'),
                            ),
                            { strong: <strong />, value: <span className="font-bold" /> },
                        )}
                    </p>
                    <p className="text-xs text-blue-600">
                        {__(
                            'You can narrow an enabled global channel for this group below. A globally disabled channel remains off.',
                            'iarf-network',
                        )}
                    </p>
                </div>

                <div>
                    <p className="mb-3 mt-0 text-sm font-bold text-gray-700">
                        {__('Channel overrides', 'iarf-network')}
                    </p>
                    <div className="grid gap-3 sm:grid-cols-3">
                        <label className="text-xs font-bold text-gray-600">
                            {__('Email', 'iarf-network')}
                            <select
                                value={currentPref.email_frequency || 'inherit'}
                                onChange={(event) =>
                                    handleEmailChange(
                                        event.target.value as NotificationGroupEmailFrequency,
                                    )
                                }
                                className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 text-sm"
                            >
                                <option value="inherit">
                                    {sprintf(
                                        __('Use global (%s)', 'iarf-network'),
                                        frequencyLabel(globalDefault.email_frequency),
                                    )}
                                </option>
                                {Object.entries(frequencyLabels()).map(([value, label]) => (
                                    <option key={value} value={value}>
                                        {label}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {(
                            [
                                {
                                    field: 'push_enabled',
                                    label: __('Push', 'iarf-network'),
                                    fallback: globalDefault.push_enabled,
                                },
                                {
                                    field: 'in_app_enabled',
                                    label: __('In the Network', 'iarf-network'),
                                    fallback: globalDefault.in_app_enabled,
                                },
                            ] as const
                        ).map((channel) => (
                            <label key={channel.field} className="text-xs font-bold text-gray-600">
                                {channel.label}
                                <select
                                    value={
                                        currentPref[channel.field] === null ||
                                        currentPref[channel.field] === undefined
                                            ? 'inherit'
                                            : currentPref[channel.field]
                                              ? 'on'
                                              : 'off'
                                    }
                                    onChange={(event) =>
                                        handleBooleanChannelChange(
                                            channel.field,
                                            event.target.value === 'inherit'
                                                ? null
                                                : event.target.value === 'on',
                                        )
                                    }
                                    className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 text-sm"
                                >
                                    <option value="inherit">
                                        {sprintf(
                                            __('Use global (%s)', 'iarf-network'),
                                            channel.fallback
                                                ? _x(
                                                      'on',
                                                      'notification channel state',
                                                      'iarf-network',
                                                  )
                                                : _x(
                                                      'off',
                                                      'notification channel state',
                                                      'iarf-network',
                                                  ),
                                        )}
                                    </option>
                                    <option value="on">{__('On', 'iarf-network')}</option>
                                    <option value="off">{__('Off', 'iarf-network')}</option>
                                </select>
                            </label>
                        ))}
                    </div>
                    <p className="mt-3 text-xs text-gray-500">
                        {__(
                            "Turning a channel off is a hard opt-out for this group. An administrator's Notify All flag can override it.",
                            'iarf-network',
                        )}
                    </p>
                </div>
            </div>
        </div>
    );
}
