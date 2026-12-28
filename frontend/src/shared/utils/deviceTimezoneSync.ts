import client, { silentRequestConfig } from '../../api/client.ts';

type DeviceTimezoneSettings = {
    user_id?: number | string;
    approval_status?: string;
    device_timezone?: string;
};

const pending = new Set<string>();

function detectDeviceTimezone(): string {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch {
        return '';
    }
}

function readSessionValue(key: string): string | null {
    try {
        return window.sessionStorage.getItem(key);
    } catch {
        return null;
    }
}

function writeSessionValue(key: string, value: string): void {
    try {
        window.sessionStorage.setItem(key, value);
    } catch {
        // Without storage the next page load reports the zone again; the server ignores repeats.
    }
}

/**
 * Tell the server the browser's time zone, so emails and push messages can use
 * it when the member has not chosen one in the Calendar. Fire and forget: at
 * most one request per zone and browser session, and failures stay silent.
 */
export async function syncDeviceTimezone(
    settings: DeviceTimezoneSettings | undefined,
): Promise<void> {
    const userId = Number(settings?.user_id || 0);
    if (!(userId > 0)) return;
    // The server advertises the route by sending device_timezone ('' when nothing is stored).
    if (typeof settings?.device_timezone !== 'string') return;
    if (String(settings?.approval_status || 'approved').toLowerCase() !== 'approved') return;

    const zone = detectDeviceTimezone();
    if (!zone || zone === settings?.device_timezone) return;

    const key = `iarf-device-timezone:${userId}`;
    if (readSessionValue(key) === zone || pending.has(key)) return;

    pending.add(key);
    try {
        await client.post(
            'iarf/v1/members/me/device-timezone',
            { timezone: zone },
            silentRequestConfig(),
        );
        writeSessionValue(key, zone);
    } catch {
        // Message times keep their previous zone until a later visit succeeds.
    } finally {
        pending.delete(key);
    }
}
