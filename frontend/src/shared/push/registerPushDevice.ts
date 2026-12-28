import api from '@/api/client';
import { getInstallBrowserInfo } from '@/shared/utils/pwaInstallBridge';
import { showBrowserCapabilityNotice } from '@/shared/utils/browserCapabilityNotice';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import {
    getPushDeviceId,
    isPushDeviceEligible,
    matchesApplicationKey,
    readyPushRegistration,
    urlBase64ToUint8Array,
    type PushDevice,
} from './pushDevices';

function getPushUnsupportedMessage(): string {
    const browser = getInstallBrowserInfo();
    if (browser.isIOS)
        return __(
            'On iPhone or iPad, push notifications only work after the site is added to the Home Screen and opened from that app icon. Add the app first, then try again.',
            'iarf-network',
        );
    if (browser.isFirefoxDesktop)
        return __(
            'This Firefox setup does not expose web push notifications for this site. Check Firefox site permissions, or use Chrome or Edge if you want app-style push notifications.',
            'iarf-network',
        );
    if (browser.isSafari && browser.isMacOS)
        return __(
            'This Safari setup does not expose web push notifications for this site. Check Safari notification permissions, or use Chrome or Edge if you want app-style push notifications.',
            'iarf-network',
        );
    return sprintf(
        /* translators: %s: short name of the organisation. */
        __(
            'This browser does not support the background push notification features used by %s. You can still get notifications in the Network and summary emails.',
            'iarf-network',
        ),
        networkShortName(),
    );
}

function notice(title: string, message: string, kind: 'info' | 'warning' | 'error' = 'warning') {
    showBrowserCapabilityNotice({ title, message, kind, icon: 'bell-slash' });
}

export async function registerPushDevice({
    publicKey,
    permission,
    current,
    signal,
    quiet = false,
}: {
    publicKey: string;
    permission: NotificationPermission | null;
    current: () => boolean;
    signal: AbortSignal;
    /** Shows no notices, and lets a failure reach the caller. For a registration nobody asked for. */
    quiet?: boolean;
}): Promise<{ deviceId: string; device: PushDevice } | null> {
    const say = (...args: Parameters<typeof notice>) => {
        if (!quiet) notice(...args);
    };
    if (!current()) return null;
    if (!publicKey) {
        say(
            __('Notifications are not configured', 'iarf-network'),
            __(
                'Push notifications are not configured on the server yet. Notifications in the Network and summary emails still work.',
                'iarf-network',
            ),
        );
        return null;
    }
    if (
        !('serviceWorker' in navigator) ||
        !('PushManager' in window) ||
        !('Notification' in window)
    ) {
        say(
            __('Notifications are not supported here', 'iarf-network'),
            getPushUnsupportedMessage(),
        );
        return null;
    }
    if (Notification.permission === 'denied') {
        say(
            __('Notifications are blocked', 'iarf-network'),
            __(
                "Notifications are blocked for this site. Allow notifications in your browser's site settings, then try again.",
                'iarf-network',
            ),
        );
        return null;
    }
    if (permission !== null && permission !== 'granted') {
        say(
            __('Notifications were not enabled', 'iarf-network'),
            __(
                "You can enable notifications later from your browser's site settings.",
                'iarf-network',
            ),
            'info',
        );
        return null;
    }
    let stage: 'browser' | 'server' = 'browser';
    try {
        const registration = await readyPushRegistration();
        if (!current()) return null;
        if (!registration.pushManager) {
            say(
                __('Notifications are not supported here', 'iarf-network'),
                getPushUnsupportedMessage(),
            );
            return null;
        }
        const existing = await registration.pushManager.getSubscription();
        if (!current()) return null;
        if (existing && !matchesApplicationKey(existing, publicKey)) {
            say(
                __('Notification setup needs refreshing', 'iarf-network'),
                __(
                    'Notification setup has changed. Revoke this browser in your account notification devices, then enable notifications again.',
                    'iarf-network',
                ),
            );
            return null;
        }
        const subscription =
            existing ??
            (await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(publicKey) as BufferSource,
            }));
        const deviceId = await getPushDeviceId(subscription.endpoint);
        if (!current()) return null;
        stage = 'server';
        const { data } = await api.post<{ success: boolean; device: PushDevice }>(
            'iarf/v1/push/subscribe',
            {
                ...subscription.toJSON(),
                device_name: [
                    window.matchMedia?.('(display-mode: standalone)').matches
                        ? 'Installed app'
                        : 'Browser',
                    navigator.platform || '',
                ]
                    .filter(Boolean)
                    .join(' · '),
            },
            { signal },
        );
        if (!current()) return null;
        if (!data.success || data.device?.id !== deviceId || !isPushDeviceEligible(data.device))
            throw Object.assign(new Error('Server registration was not confirmed.'), {
                refused: true,
            });
        return { deviceId, device: data.device };
    } catch (error) {
        if (quiet) throw error;
        if (current())
            say(
                __('Could not enable notifications', 'iarf-network'),
                stage === 'server'
                    ? sprintf(
                          /* translators: %s: short name of the organisation. */
                          __(
                              'The browser is ready, but %s could not save its notification registration. Check your connection and try again.',
                              'iarf-network',
                          ),
                          networkShortName(),
                      )
                    : __(
                          'The browser did not complete notification setup. Check site permissions and try again.',
                          'iarf-network',
                      ),
                'error',
            );
        return null;
    }
}
