import { useEffect, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { forgetBrowserAlerts } from '@/shared/push/pushAlertsResume';
import { showBrowserCapabilityNotice } from '@/shared/utils/browserCapabilityNotice';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkName, networkShortName } from '@/shared/utils/networkIdentity';
import {
    canUsePushAccount,
    getPushActorId,
    getPushDeviceExpiry,
    getPushDeviceId,
    isPushDeviceEligible,
    pushDevicesKey,
    pushDevicesQueryOptions,
    readyPushRegistration,
    matchesApplicationKey,
    type PushDevicesResponse,
} from '@/shared/push/pushDevices';

function showNotificationNotice(
    title: string,
    message: string,
    kind: 'info' | 'success' | 'warning' | 'error' = 'warning',
) {
    showBrowserCapabilityNotice({
        title,
        message,
        kind,
        icon: kind === 'success' ? 'check' : 'bell-slash',
    });
}

type PushSession = { actorId: number; cancelled: boolean };
type BrowserPushState = {
    actorId: number;
    publicKey: string;
    deviceId: string;
    compatible: boolean;
};

export function usePushSubscription() {
    const actorId = getPushActorId();
    const publicKey = window.IARF_Settings?.vapid_public_key || '';
    const queryClient = useQueryClient();
    const [browser, setBrowser] = useState<BrowserPushState | null>(null);
    const [setupState, setSetupState] = useState({ actorId, publicKey, loading: false });
    if (setupState.actorId !== actorId || setupState.publicKey !== publicKey) {
        setSetupState({ actorId, publicKey, loading: false });
    }
    const sessionRef = useRef<PushSession | null>(null);
    const commandRef = useRef<{ session: PushSession; controller: AbortController } | null>(null);
    const permissionGranted = 'Notification' in window && Notification.permission === 'granted';
    const devicesQuery = useQuery({
        ...pushDevicesQueryOptions(actorId),
        enabled:
            canUsePushAccount(actorId) &&
            permissionGranted &&
            Boolean(publicKey) &&
            browser?.actorId === actorId &&
            browser.publicKey === publicKey &&
            Boolean(browser.deviceId) &&
            browser.compatible,
    });
    const device = devicesQuery.data?.devices.find((item) => item.id === browser?.deviceId);
    const isSubscribed =
        canUsePushAccount(actorId) &&
        permissionGranted &&
        browser?.actorId === actorId &&
        browser.publicKey === publicKey &&
        browser.compatible &&
        devicesQuery.isSuccess &&
        Boolean(device && isPushDeviceEligible(device));

    useEffect(() => {
        const session = { actorId, cancelled: false };
        sessionRef.current = session;
        let generation = 0;
        const sync = async (refreshServer: boolean) => {
            const request = ++generation;
            const current = () =>
                !session.cancelled && request === generation && canUsePushAccount(actorId);
            if (
                !canUsePushAccount(actorId) ||
                !publicKey ||
                !globalThis.crypto?.subtle ||
                !('Notification' in window) ||
                Notification.permission !== 'granted' ||
                !('serviceWorker' in navigator) ||
                !('PushManager' in window)
            ) {
                if (!session.cancelled) setBrowser(null);
                return;
            }
            try {
                const registration = await readyPushRegistration();
                const subscription = await registration.pushManager?.getSubscription();
                const deviceId = subscription?.endpoint
                    ? await getPushDeviceId(subscription.endpoint)
                    : '';
                if (!current()) return;
                const compatible = Boolean(
                    subscription && matchesApplicationKey(subscription, publicKey),
                );
                setBrowser({ actorId, publicKey, deviceId, compatible });
                if (
                    refreshServer &&
                    deviceId &&
                    compatible &&
                    Notification.permission === 'granted'
                ) {
                    await queryClient.invalidateQueries(
                        { queryKey: pushDevicesKey(actorId) },
                        { cancelRefetch: false },
                    );
                }
            } catch {
                if (current()) setBrowser(null);
            }
        };
        const refresh = () => {
            void sync(true);
        };
        void sync(false);
        window.addEventListener('focus', refresh);
        window.addEventListener('iarf-push-devices-changed', refresh);
        return () => {
            session.cancelled = true;
            if (commandRef.current?.session === session) commandRef.current.controller.abort();
            window.removeEventListener('focus', refresh);
            window.removeEventListener('iarf-push-devices-changed', refresh);
        };
    }, [actorId, publicKey, queryClient]);

    useEffect(() => {
        if (!device || !browser) return;
        const remaining = getPushDeviceExpiry(device) - Date.now();
        if (!Number.isFinite(remaining) || remaining <= 0) return;
        // Re-render at the stored expiry boundary; no registration or polling write.
        const timeout = window.setTimeout(
            () => setBrowser({ ...browser }),
            Math.min(remaining + 1, 2_147_483_647),
        );
        return () => window.clearTimeout(timeout);
    }, [device, browser]);

    const subscribeToPush = async () => {
        const session = sessionRef.current;
        if (!session || !canUsePushAccount(actorId)) {
            showNotificationNotice(
                __('Sign in to enable notifications', 'iarf-network'),
                sprintf(
                    /* translators: %s: short name of the organisation. */
                    __(
                        'Sign in with an approved %s account, then enable notifications from this browser.',
                        'iarf-network',
                    ),
                    networkShortName(),
                ),
            );
            return;
        }
        if (commandRef.current?.session === session) return;
        const command = { session, controller: new AbortController() };
        commandRef.current = command;
        const current = () =>
            !session.cancelled &&
            sessionRef.current === session &&
            canUsePushAccount(actorId) &&
            window.IARF_Settings?.vapid_public_key === publicKey;
        setSetupState({ actorId, publicKey, loading: true });
        try {
            // Keep permission inside the user gesture, before any lazy module load.
            let permission: NotificationPermission | null = null;
            if (
                publicKey &&
                'serviceWorker' in navigator &&
                'PushManager' in window &&
                'Notification' in window &&
                Notification.permission === 'default'
            ) {
                permission = await Notification.requestPermission();
                if (!current()) return;
            }
            const { default: registerPushDevice } = await loadChunkWithRecovery(() =>
                import('@/shared/push/registerPushDevice').then((module) => ({
                    default: module.registerPushDevice,
                })),
            );
            if (!current()) return;
            const registered = await registerPushDevice({
                publicKey,
                permission,
                current,
                signal: command.controller.signal,
            });
            if (!registered || !current()) return;
            const { deviceId, device } = registered;
            // A list started before this write must not replace its acknowledgement.
            await queryClient.cancelQueries({ queryKey: pushDevicesKey(actorId) });
            if (!current()) return;
            queryClient.setQueryData<PushDevicesResponse>(pushDevicesKey(actorId), (previous) => ({
                ...previous,
                devices: [
                    ...(previous?.devices ?? []).filter((item) => item.id !== deviceId),
                    device,
                ],
            }));
            setBrowser({ actorId, publicKey, deviceId, compatible: true });
            forgetBrowserAlerts();
            window.dispatchEvent(new CustomEvent('iarf-push-devices-changed'));
            showNotificationNotice(
                __('Notifications enabled', 'iarf-network'),
                sprintf(
                    /* translators: %s: name of the network. */
                    __('This browser is registered for %s notifications.', 'iarf-network'),
                    networkName(),
                ),
                'success',
            );
        } catch {
            if (current()) {
                showNotificationNotice(
                    __('Could not enable notifications', 'iarf-network'),
                    __(
                        'The browser did not complete notification setup. Check site permissions and try again.',
                        'iarf-network',
                    ),
                    'error',
                );
            }
        } finally {
            if (commandRef.current === command) {
                commandRef.current = null;
                if (current()) setSetupState({ actorId, publicKey, loading: false });
            }
        }
    };

    return {
        isSubscribed,
        subscribeToPush,
        loading:
            setupState.actorId === actorId &&
            setupState.publicKey === publicKey &&
            setupState.loading,
    };
}
