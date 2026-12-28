import api from '@/api/client';

export interface PushDevice {
    id: string;
    label: string;
    provider: string;
    status: string;
    created_at: string;
    updated_at?: string;
    last_success_at?: string;
    last_failure_at?: string;
    failure_count?: number;
    expires_at?: string;
}

export interface PushDevicesResponse {
    devices: PushDevice[];
    limit?: number;
}

export const getPushActorId = () => Number(window.IARF_Settings?.user_id) || 0;
export const canUsePushAccount = (actorId: number) =>
    actorId > 0 &&
    actorId === getPushActorId() &&
    (window.IARF_Settings?.approval_status || 'approved') === 'approved';
export const pushDevicesKey = (actorId: number) => ['push-devices', actorId] as const;

export function pushDevicesQueryOptions(actorId: number) {
    return {
        queryKey: pushDevicesKey(actorId),
        queryFn: async ({ signal }: { signal: AbortSignal }) => {
            if (!canUsePushAccount(actorId)) throw new Error('Push account changed.');
            const { data } = await api.get<PushDevicesResponse>('iarf/v1/push/devices', { signal });
            if (!canUsePushAccount(actorId)) throw new Error('Push account changed.');
            if (!Array.isArray(data.devices)) throw new Error('Invalid push devices response.');
            return data;
        },
        staleTime: 15_000,
        retry: false,
        refetchOnWindowFocus: false,
    };
}

export function getPushDeviceExpiry(device: PushDevice): number {
    const raw = device.expires_at?.trim();
    if (!raw) return Infinity;
    // The service stores MySQL UTC, not the phone's local wall time.
    const value = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(raw)
        ? Date.parse(`${raw.replace(' ', 'T')}Z`)
        : Date.parse(raw);
    return Number.isNaN(value) ? Infinity : value;
}

export const isPushDeviceEligible = (device: PushDevice) =>
    device.status === 'active' && getPushDeviceExpiry(device) > Date.now();

export async function getPushDeviceId(endpoint: string): Promise<string> {
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(endpoint));
    return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0'))
        .join('')
        .slice(0, 24);
}

export async function currentBrowserPushDeviceId(): Promise<string> {
    if (!('serviceWorker' in navigator) || !globalThis.crypto?.subtle) return '';
    const registration = await readyPushRegistration();
    const subscription = await registration.pushManager?.getSubscription();
    return subscription?.endpoint ? getPushDeviceId(subscription.endpoint) : '';
}

export async function readyPushRegistration(): Promise<ServiceWorkerRegistration> {
    let timeout: number | undefined;
    try {
        return await Promise.race([
            navigator.serviceWorker.ready,
            new Promise<never>((_resolve, reject) => {
                timeout = window.setTimeout(
                    () => reject(new Error('Service worker not ready.')),
                    10_000,
                );
            }),
        ]);
    } finally {
        window.clearTimeout(timeout);
    }
}

export function urlBase64ToUint8Array(base64String: string): Uint8Array {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);
    for (let i = 0; i < rawData.length; ++i) {
        outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
}

export function matchesApplicationKey(subscription: PushSubscription, key: string): boolean {
    const existing = subscription.options?.applicationServerKey;
    if (!existing) return true;
    const expected = urlBase64ToUint8Array(key);
    const actual = new Uint8Array(existing);
    return (
        actual.length === expected.length && actual.every((byte, index) => byte === expected[index])
    );
}
