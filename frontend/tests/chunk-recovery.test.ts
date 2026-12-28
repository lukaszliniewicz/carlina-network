import assert from 'node:assert/strict';
import test from 'node:test';

import {
    installChunkRecovery,
    isChunkLoadError,
    loadChunkSpeculatively,
    loadChunkWithRecovery,
    requestUserInitiatedChunkRecovery,
} from '../src/shared/utils/chunkRecovery.ts';

test('recognizes browser and Vite dynamic-import failures', () => {
    const messages = [
        'Failed to fetch dynamically imported module: https://example.org/assets/CourseView.js',
        'Importing a module script failed.',
        'Loading chunk 421 failed.',
        'Failed to load module script: Expected a JavaScript-or-Wasm module script.',
    ];

    for (const message of messages) {
        assert.equal(isChunkLoadError(new Error(message)), true, message);
    }
});

test('recognizes React lazy default-export fallout only with a Lazy component stack', () => {
    const error = new TypeError("Cannot read properties of undefined (reading 'default')");

    assert.equal(isChunkLoadError(error), false);
    assert.equal(isChunkLoadError(error, '\n    at Lazy (<anonymous>)\n    at Suspense'), true);
});

test('passes healthy lazy modules through unchanged', async () => {
    const component = () => null;
    const module = await loadChunkWithRecovery(async () => ({ default: component }));

    assert.equal(module.default, component);
});

test('does not reinterpret ordinary loader errors as chunk failures', async () => {
    const expected = new Error('Course data is invalid');

    await assert.rejects(
        loadChunkWithRecovery(async () => {
            throw expected;
        }),
        (error: unknown) => error === expected,
    );
});

test('a failed load ahead of time leaves the page alone', async (t) => {
    const originalWindow = Object.getOwnPropertyDescriptor(globalThis, 'window');
    const target = new EventTarget();
    const timers: number[] = [];
    let navigations = 0;
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: Object.assign(target, {
            sessionStorage: { getItem: () => null, setItem: () => undefined },
            location: { href: 'https://iarf.test/network/', replace: () => (navigations += 1) },
            setTimeout: (_callback: () => void, delay: number) => timers.push(delay),
        }),
    });
    t.after(() => {
        if (originalWindow) Object.defineProperty(globalThis, 'window', originalWindow);
        else Reflect.deleteProperty(globalThis, 'window');
    });
    installChunkRecovery();

    const failure = new Error('Failed to fetch dynamically imported module: /assets/Groups.js');
    let prevented = true;
    const loaded = await loadChunkSpeculatively(async () => {
        // What Vite does first when the file of a finished build is gone.
        const event = new Event('vite:preloadError', { cancelable: true });
        target.dispatchEvent(event);
        prevented = event.defaultPrevented;
        throw failure;
    });

    assert.equal(loaded, null);
    assert.equal(prevented, false, 'the error goes to its own loader');
    assert.deepEqual(timers, [], 'no recovery has started');
    assert.equal(navigations, 0);

    const component = () => null;
    assert.equal(
        (await loadChunkSpeculatively(async () => ({ default: component })))?.default,
        component,
    );
});

test('a guarded chunk failure can be retried only through one explicit cache-refresh navigation', async (t) => {
    const originalWindow = Object.getOwnPropertyDescriptor(globalThis, 'window');
    const originalNavigator = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    const storage = new Map<string, string>();
    const deletedCaches: string[] = [];
    const workerMessages: string[] = [];
    let navigatedTo = '';
    let navigationCount = 0;
    let timeoutCallback: (() => void) | undefined;
    let resolveWorkerUpdate: (() => void) | undefined;
    const workerUpdate = new Promise<void>((resolve) => {
        resolveWorkerUpdate = resolve;
    });

    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: {
            sessionStorage: {
                getItem: (key: string) => storage.get(key) || null,
                setItem: (key: string, value: string) => storage.set(key, value),
            },
            caches: {
                delete: async (name: string) => {
                    deletedCaches.push(name);
                    return true;
                },
            },
            location: {
                href: 'https://iarf.test/network/activity?from=widget',
                replace: (next: string) => {
                    navigatedTo = next;
                    navigationCount += 1;
                },
            },
            setTimeout: (callback: () => void, delay: number) => {
                assert.equal(delay, 2_000);
                timeoutCallback = callback;
                return 1;
            },
        },
    });
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            serviceWorker: {
                getRegistration: async () => ({
                    waiting: {
                        postMessage: ({ type }: { type: string }) => workerMessages.push(type),
                    },
                    update: async () => workerUpdate,
                }),
            },
        },
    });
    t.after(() => {
        if (originalWindow) Object.defineProperty(globalThis, 'window', originalWindow);
        else Reflect.deleteProperty(globalThis, 'window');
        if (originalNavigator) Object.defineProperty(globalThis, 'navigator', originalNavigator);
        else Reflect.deleteProperty(globalThis, 'navigator');
    });

    assert.equal(requestUserInitiatedChunkRecovery(1_700_000_000_000), true);
    assert.equal(requestUserInitiatedChunkRecovery(1_700_000_000_001), false);
    await Promise.resolve();
    timeoutCallback?.();

    assert.deepEqual(deletedCaches, ['iarf-static-assets']);
    assert.deepEqual(workerMessages, ['SKIP_WAITING']);
    assert.match(navigatedTo, /_iarf_chunk_recovery=1700000000000/);
    assert.match(navigatedTo, /from=widget/);
    assert.equal(navigationCount, 1);

    resolveWorkerUpdate?.();
    await new Promise<void>((resolve) => setTimeout(resolve, 0));
    assert.equal(navigationCount, 1);
});
