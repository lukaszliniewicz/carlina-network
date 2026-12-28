import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api from '@/api';
import { Heading } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { usePushSubscription } from '@/shared/hooks/usePushSubscription';
import { formatDateTime } from '@/shared/i18n';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { forgetBrowserAlerts } from '@/shared/push/pushAlertsResume';
import { networkShortName } from '@/shared/utils/networkIdentity';
import {
    canUsePushAccount,
    currentBrowserPushDeviceId,
    getPushActorId,
    pushDevicesKey,
    pushDevicesQueryOptions,
} from '@/shared/push/pushDevices';
import type { PushDevice } from './memberModels';
import { PUSH_DEVICES_SECTION_ID } from './settingsSections';
import './settings.css';

const deviceStatusLabel = (status: string) => {
    switch (status) {
        case 'active':
            return _x('working', 'notification device status', 'iarf-network');
        case 'failing':
            return _x('not receiving alerts', 'notification device status', 'iarf-network');
        default:
            return status;
    }
};

/** Every browser or installed app that receives push alerts, on the Notifications tab. */
export function PushDevicesSection() {
    const queryClient = useQueryClient();
    const actorId = getPushActorId();
    const { subscribeToPush, loading: pushSetupLoading, isSubscribed } = usePushSubscription();
    const devicesQuery = useQuery({
        ...pushDevicesQueryOptions(actorId),
        enabled: canUsePushAccount(actorId),
    });
    const refreshDevices = () =>
        queryClient.invalidateQueries(
            { queryKey: pushDevicesKey(actorId) },
            { cancelRefetch: false },
        );

    const revokeMutation = useMutation({
        mutationFn: async (deviceId: string) => {
            let isCurrentBrowser = false;
            try {
                isCurrentBrowser = (await currentBrowserPushDeviceId()) === deviceId;
            } catch {
                // Server-side revocation remains authoritative if browser inspection fails.
            }

            await api.delete(`iarf/v1/push/devices/${deviceId}`);
            let browserCleanupFailed = false;
            if (isCurrentBrowser) {
                try {
                    const registration = await navigator.serviceWorker.ready;
                    await (await registration.pushManager?.getSubscription())?.unsubscribe();
                } catch {
                    browserCleanupFailed = true;
                }
            }

            return { browserCleanupFailed };
        },
        onSuccess: ({ browserCleanupFailed }: { browserCleanupFailed: boolean }) => {
            void refreshDevices();
            forgetBrowserAlerts();
            window.dispatchEvent(new CustomEvent('iarf-push-devices-changed'));
            if (browserCleanupFailed) {
                toast.warning(
                    __(
                        'Device removed, but this browser still holds its old alert settings. Use "Refresh this browser" before you switch alerts on again.',
                        'iarf-network',
                    ),
                );
            } else {
                toast.success(__('Device removed.', 'iarf-network'));
            }
        },
        onError: () => toast.error(__('The device could not be removed.', 'iarf-network')),
    });
    const testMutation = useMutation({
        mutationFn: (deviceId: string) => api.post(`iarf/v1/push/devices/${deviceId}/test`),
        onSuccess: () => {
            void refreshDevices();
            toast.success(__('Test alert sent.', 'iarf-network'));
        },
        onError: () => toast.error(__('The test alert could not be delivered.', 'iarf-network')),
    });

    const devices: PushDevice[] = Array.isArray(devicesQuery.data?.devices)
        ? devicesQuery.data.devices
        : [];
    const limit = devicesQuery.data?.limit || 8;

    return (
        <section
            id={PUSH_DEVICES_SECTION_ID}
            tabIndex={-1}
            aria-labelledby="push-devices-title"
            className="iarf-settings-section"
        >
            <div className="iarf-notify-section-head iarf-settings-section-head--action">
                <div>
                    <Heading as="h3" size="subsection" weight="bold" id="push-devices-title">
                        {__('Devices for push alerts', 'iarf-network')}
                    </Heading>
                    <p>
                        {isSubscribed
                            ? sprintf(
                                  /* translators: %s: short name of the organisation. */
                                  __(
                                      'Every browser or installed app that can receive push alerts from the %s. This browser is one of them.',
                                      'iarf-network',
                                  ),
                                  networkShortName(),
                              )
                            : sprintf(
                                  /* translators: %s: short name of the organisation. */
                                  __(
                                      'Every browser or installed app that can receive push alerts from the %s. This browser is not enabled yet.',
                                      'iarf-network',
                                  ),
                                  networkShortName(),
                              )}
                    </p>
                </div>
                <button
                    type="button"
                    className="iarf-settings-button iarf-settings-button--primary"
                    disabled={pushSetupLoading}
                    onClick={() => void subscribeToPush()}
                >
                    {isSubscribed
                        ? __('Refresh this browser', 'iarf-network')
                        : __('Enable this browser', 'iarf-network')}
                </button>
            </div>
            <div className="iarf-notify-card">
                {devicesQuery.isLoading ? (
                    <p className="iarf-notify-always" role="status">
                        {__('Loading devices…', 'iarf-network')}
                    </p>
                ) : devices.length === 0 ? (
                    <p className="iarf-notify-always" role="status">
                        {__('No device receives push alerts yet.', 'iarf-network')}
                    </p>
                ) : (
                    <ul className="iarf-settings-list">
                        {devices.map((device) => (
                            <li key={device.id} className="iarf-notify-row">
                                <div className="iarf-notify-row__text">
                                    <span className="iarf-notify-topic__title">
                                        {device.label || __('Browser', 'iarf-network')}
                                    </span>
                                    <span className="iarf-notify-topic__desc">
                                        {deviceStatusLabel(device.status)} ·{' '}
                                        {__('Added', 'iarf-network')}{' '}
                                        {formatDateTime(`${device.created_at}Z`, {
                                            dateStyle: 'medium',
                                        })}
                                    </span>
                                    {device.last_failure_at && (
                                        <span className="iarf-notify-hint iarf-notify-hint--warning">
                                            {__('Last failed alert', 'iarf-network')}:{' '}
                                            {formatDateTime(`${device.last_failure_at}Z`)}
                                        </span>
                                    )}
                                </div>
                                <div className="iarf-notify-row__control iarf-settings-actions">
                                    <button
                                        type="button"
                                        className="iarf-settings-button"
                                        disabled={testMutation.isPending}
                                        onClick={() => testMutation.mutate(device.id)}
                                    >
                                        {__('Send a test alert', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        className="iarf-settings-button iarf-settings-button--danger"
                                        disabled={revokeMutation.isPending}
                                        onClick={() => revokeMutation.mutate(device.id)}
                                    >
                                        {__('Remove', 'iarf-network')}
                                    </button>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                <p className="iarf-notify-always iarf-settings-footnote">
                    {sprintf(
                        /* translators: %d: how many devices one account can register for push alerts. */
                        _n(
                            'Devices that stay inactive are removed after 180 days. You can add up to %d device.',
                            'Devices that stay inactive are removed after 180 days. You can add up to %d devices.',
                            limit,
                            'iarf-network',
                        ),
                        limit,
                    )}
                </p>
            </div>
        </section>
    );
}
