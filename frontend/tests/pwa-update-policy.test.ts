import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    PWA_BUILD_ID_REQUEST_TYPE,
    PWA_BUILD_ID_RESPONSE_TYPE,
    PWA_UPDATE_DISMISSED_BUILD_KEY,
    isPWABuildDismissed,
    readDismissedPWABuildId,
    rememberDismissedPWABuild,
    requestPWABuildId,
} from '../src/shared/utils/pwaUpdatePolicy.ts';

function fakeStorage(initial: Record<string, string> = {}) {
    const values = new Map(Object.entries(initial));
    return {
        getItem: (key: string) => values.get(key) ?? null,
        setItem: (key: string, value: string) => {
            values.set(key, value);
        },
    };
}

test('a dismissed build is remembered under the shared key and only for that build', () => {
    const storage = fakeStorage();

    assert.equal(readDismissedPWABuildId(storage), null);
    assert.equal(isPWABuildDismissed('sw-v1-aaaa', storage), false);

    rememberDismissedPWABuild('sw-v1-aaaa', storage);

    assert.equal(storage.getItem(PWA_UPDATE_DISMISSED_BUILD_KEY), 'sw-v1-aaaa');
    assert.equal(readDismissedPWABuildId(storage), 'sw-v1-aaaa');
    assert.equal(isPWABuildDismissed('sw-v1-aaaa', storage), true);
    assert.equal(isPWABuildDismissed('sw-v1-bbbb', storage), false);
    assert.equal(isPWABuildDismissed('', storage), false);
});

test('throwing storage is treated as "nothing dismissed"', () => {
    const storage = {
        getItem: () => {
            throw new Error('denied');
        },
        setItem: () => {
            throw new Error('denied');
        },
    };

    assert.equal(readDismissedPWABuildId(storage), null);
    assert.equal(isPWABuildDismissed('sw-v1-aaaa', storage), false);
    rememberDismissedPWABuild('sw-v1-aaaa', storage);
});

type FakeWorker = {
    scriptURL: string;
    postMessage: (message: unknown, transfer?: Transferable[]) => void;
};

function answeringWorker(buildId: string, requests: Array<{ type?: unknown }> = []): FakeWorker {
    return {
        scriptURL: 'https://example.test/service-worker.js',
        postMessage: (message, transfer) => {
            const request = message as { type?: unknown; requestId?: unknown };
            requests.push(request);
            const port = transfer?.[0] as unknown as {
                postMessage: (value: unknown) => void;
                start?: () => void;
            };
            port?.start?.();
            port?.postMessage({
                type: PWA_BUILD_ID_RESPONSE_TYPE,
                requestId: request.requestId,
                buildId,
            });
        },
    };
}

test('requestPWABuildId asks with the shared protocol and returns the reported build', async () => {
    const requests: Array<{ type?: unknown }> = [];
    const worker = answeringWorker('sw-v1-1234abcd', requests);

    assert.equal(await requestPWABuildId(worker), 'sw-v1-1234abcd');
    assert.deepEqual(requests, [
        { type: PWA_BUILD_ID_REQUEST_TYPE, requestId: requests[0].requestId },
    ]);
    assert.equal(typeof requests[0].requestId, 'string');
});

test('requestPWABuildId falls back to the script URL when the worker never answers', async () => {
    const worker: FakeWorker = {
        scriptURL: 'https://example.test/service-worker.js',
        postMessage: () => {},
    };

    assert.equal(await requestPWABuildId(worker, 20), 'https://example.test/service-worker.js');
});

test('requestPWABuildId falls back when posting to the worker throws', async () => {
    const worker: FakeWorker = {
        scriptURL: 'https://example.test/legacy.js',
        postMessage: () => {
            throw new Error('worker gone');
        },
    };

    assert.equal(await requestPWABuildId(worker, 20), 'https://example.test/legacy.js');
});

test('responses for another request are ignored', async () => {
    const worker: FakeWorker = {
        scriptURL: 'https://example.test/service-worker.js',
        postMessage: (message, transfer) => {
            const request = message as { requestId?: unknown };
            const port = transfer?.[0] as unknown as {
                postMessage: (value: unknown) => void;
                start?: () => void;
            };
            port?.start?.();
            port?.postMessage({
                type: PWA_BUILD_ID_RESPONSE_TYPE,
                requestId: 'someone-else',
                buildId: 'sw-v1-wrong',
            });
            queueMicrotask(() =>
                port?.postMessage({
                    type: PWA_BUILD_ID_RESPONSE_TYPE,
                    requestId: request.requestId,
                    buildId: 'sw-v1-right',
                }),
            );
        },
    };

    assert.equal(await requestPWABuildId(worker, 500), 'sw-v1-right');
});
