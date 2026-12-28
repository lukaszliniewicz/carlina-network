import api from '@/api/client';
import { clearOnSignOut } from '@/shared/utils/browserPrivacy';
import { rememberBrowserAlerts } from './pushAlertsResume';
import { getPushActorId, getPushDeviceId } from './pushDevices';

/** The longest a sign-out waits for this browser's push device to be removed. */
export const PUSH_DEVICE_LEAVE_LIMIT_MS = 2_000;

type SignOutClick = Pick<
    MouseEvent,
    'altKey' | 'button' | 'ctrlKey' | 'metaKey' | 'preventDefault' | 'shiftKey'
>;

/**
 * Removes this browser from the signed-in account's push devices and drops its
 * browser subscription. When the browser had alerts on, the member's id is kept, so
 * that the alerts come back when the member signs in here again.
 */
export async function removeThisBrowserPushDevice(actorId: number): Promise<void> {
    if (!('serviceWorker' in navigator)) return;
    const registration = await navigator.serviceWorker.getRegistration();
    const subscription = await registration?.pushManager?.getSubscription();
    if (!subscription) return;
    rememberBrowserAlerts(actorId);
    const deviceId = await getPushDeviceId(subscription.endpoint);
    await Promise.allSettled([
        subscription.unsubscribe(),
        api.delete(`iarf/v1/push/devices/${deviceId}`),
    ]);
}

/**
 * Follows a sign-out link once this browser's push device is removed and its private
 * state is cleared, or when the time limit runs out. Both start at once, so the
 * clearing does not wait for a server that does not answer.
 */
export async function followSignOutLink(href: string): Promise<void> {
    const actorId = getPushActorId();
    let timer: number | undefined;
    const limit = new Promise<void>((resolve) => {
        timer = window.setTimeout(resolve, PUSH_DEVICE_LEAVE_LIMIT_MS);
    });
    try {
        await Promise.race([
            Promise.allSettled([removeThisBrowserPushDevice(actorId), clearOnSignOut()]),
            limit,
        ]);
    } finally {
        window.clearTimeout(timer);
    }
    window.location.assign(href);
}

/**
 * The click handler of every sign-out link. A click with a modifier key or a
 * button other than the primary one keeps the browser's own behaviour.
 */
export function signOutFromLink(event: SignOutClick, href: string): void {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)
        return;
    event.preventDefault();
    void followSignOutLink(href);
}
