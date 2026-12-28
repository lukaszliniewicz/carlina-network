import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';

type SentRequest = {
    url?: string;
    method?: string;
    data?: string;
    headers?: { get(name: string): unknown };
};

const ROOT = 'https://network.test/wp-json/';
const ZONE = 'Europe/London';
const previousTimezone = process.env.TZ;
const storage = new Map<string, string>();
const sent: SentRequest[] = [];
const failures: unknown[] = [];
let respond: (request: SentRequest) => Promise<unknown>;
let syncDeviceTimezone: typeof import('../src/shared/utils/deviceTimezoneSync.ts').syncDeviceTimezone;

const ok = async (request: SentRequest) => ({
    data: { timezone: ZONE, changed: true },
    status: 200,
    statusText: 'OK',
    headers: {},
    config: request,
});

before(async () => {
    process.env.TZ = ZONE;
    (globalThis as { window?: unknown }).window = {
        IARF_Settings: { root: ROOT, nonce: 'nonce', user_id: 8 },
        sessionStorage: {
            getItem: (key: string) => storage.get(key) ?? null,
            setItem: (key: string, value: string) => void storage.set(key, value),
        },
        dispatchEvent: (event: unknown) => {
            failures.push(event);
            return true;
        },
    };
    const { default: client } = await import('../src/api/client.ts');
    client.defaults.adapter = (config) => {
        const request = config as unknown as SentRequest;
        sent.push(request);
        return respond(request) as never;
    };
    ({ syncDeviceTimezone } = await import('../src/shared/utils/deviceTimezoneSync.ts'));
});

after(() => {
    if (previousTimezone === undefined) delete process.env.TZ;
    else process.env.TZ = previousTimezone;
    delete (globalThis as { window?: unknown }).window;
});

beforeEach(() => {
    storage.clear();
    sent.length = 0;
    failures.length = 0;
    respond = ok;
});

const approved = { user_id: 8, approval_status: 'approved', device_timezone: 'Asia/Tokyo' };

test('posts the browser zone once when it differs from the stored one', async () => {
    await syncDeviceTimezone(approved);

    assert.equal(sent.length, 1);
    assert.equal(sent[0].url, 'iarf/v1/members/me/device-timezone');
    assert.equal(sent[0].method, 'post');
    assert.deepEqual(JSON.parse(String(sent[0].data)), { timezone: ZONE });
    assert.equal(sent[0].headers?.get('X-IARF-Silent'), '1', 'the request is marked silent');
    assert.equal(storage.get('iarf-device-timezone:8'), ZONE);
});

test('does nothing when the stored zone already matches', async () => {
    await syncDeviceTimezone({ ...approved, device_timezone: ZONE });
    assert.equal(sent.length, 0);
});

test('does nothing for signed-out visitors', async () => {
    await syncDeviceTimezone({ ...approved, user_id: 0 });
    await syncDeviceTimezone({ approval_status: 'approved' });
    await syncDeviceTimezone(undefined);
    assert.equal(sent.length, 0);
});

test('does nothing when the server does not advertise device_timezone', async () => {
    const { device_timezone: _omitted, ...withoutSetting } = approved;
    await syncDeviceTimezone(withoutSetting);
    assert.equal(sent.length, 0);
});

test('reports a first zone when nothing is stored yet', async () => {
    await syncDeviceTimezone({ ...approved, device_timezone: '' });
    assert.equal(sent.length, 1);
});

test('does nothing for pending or suspended accounts', async () => {
    await syncDeviceTimezone({ ...approved, approval_status: 'pending' });
    await syncDeviceTimezone({ ...approved, approval_status: 'suspended' });
    assert.equal(sent.length, 0);
});

test('posts at most once per user and browser session', async () => {
    await Promise.all([syncDeviceTimezone(approved), syncDeviceTimezone(approved)]);
    await syncDeviceTimezone(approved);
    assert.equal(sent.length, 1, 'concurrent and later calls in the session do not post again');

    await syncDeviceTimezone({ ...approved, user_id: 9 });
    assert.equal(sent.length, 2, 'another account in the same tab has its own key');
});

test('swallows failures and tries again on a later call', async () => {
    respond = async (request) => {
        throw Object.assign(new Error('Server error'), {
            config: request,
            response: { status: 500, data: { code: 'internal' }, headers: {} },
        });
    };
    await assert.doesNotReject(syncDeviceTimezone(approved));

    respond = async (request) => {
        throw Object.assign(new Error('timeout'), { config: request, code: 'ECONNABORTED' });
    };
    await assert.doesNotReject(syncDeviceTimezone(approved));

    assert.equal(sent.length, 2);
    assert.equal(
        storage.has('iarf-device-timezone:8'),
        false,
        'a failed request is not remembered',
    );
    assert.equal(failures.length, 0, 'no failure notice is raised');

    respond = ok;
    await syncDeviceTimezone(approved);
    assert.equal(sent.length, 3);
    assert.equal(storage.get('iarf-device-timezone:8'), ZONE);
});
