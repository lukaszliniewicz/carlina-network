import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

// Replaces the API client with a stub that records each request, so the test
// sees the server call and the order it happens in.
const apiClientStub = {
    name: 'api-client-stub',
    setup(buildContext) {
        buildContext.onResolve({ filter: /^@\/api\/client$/ }, () => ({
            path: 'api-client',
            namespace: 'stub',
        }));
        buildContext.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
            contents: 'export default { delete: (url) => globalThis.__apiDelete(url) };',
            loader: 'js',
        }));
    },
};

let leave;

before(async () => {
    const compiled = await build({
        entryPoints: [
            fileURLToPath(new URL('../src/shared/push/leavePushDevice.ts', import.meta.url)),
        ],
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        plugins: [apiClientStub],
    });
    const module = { exports: {} };
    new Function('module', 'exports', compiled.outputFiles[0].text)(module, module.exports);
    leave = module.exports;
});

class MemoryStorage {
    constructor() {
        this.map = new Map();
    }
    get length() {
        return this.map.size;
    }
    key(index) {
        return [...this.map.keys()][index] ?? null;
    }
    getItem(key) {
        return this.map.has(key) ? this.map.get(key) : null;
    }
    setItem(key, value) {
        this.map.set(key, String(value));
    }
    removeItem(key) {
        this.map.delete(key);
    }
}

const ENDPOINT = 'https://push.example.test/browser-one';
const deviceIdFor = (endpoint) => createHash('sha256').update(endpoint).digest('hex').slice(0, 24);

/** A browser: `subscription` is what the push manager holds, or null for none. */
function setUpBrowser({
    subscription = null,
    serviceWorker = true,
    remove = async () => ({}),
    userId = 0,
} = {}) {
    const storage = new MemoryStorage();
    const calls = [];
    globalThis.__apiDelete = (url) => {
        calls.push(['delete', url]);
        return remove(url);
    };
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        writable: true,
        value: {
            localStorage: storage,
            IARF_Settings: { user_id: userId },
            sessionStorage: new MemoryStorage(),
            setTimeout: globalThis.setTimeout.bind(globalThis),
            clearTimeout: globalThis.clearTimeout.bind(globalThis),
            location: { assign: (href) => calls.push(['assign', href]) },
        },
    });
    const holder = subscription
        ? {
              endpoint: subscription.endpoint,
              unsubscribe: async () => {
                  calls.push(['unsubscribe']);
                  return true;
              },
          }
        : null;
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        writable: true,
        value: serviceWorker
            ? {
                  serviceWorker: {
                      getRegistration: async () => ({
                          pushManager: { getSubscription: async () => holder },
                      }),
                      ready: new Promise(() => {}),
                  },
              }
            : {},
    });
    Object.defineProperty(calls, 'storage', { value: storage });
    return calls;
}

const click = (overrides = {}) => {
    const event = {
        button: 0,
        metaKey: false,
        ctrlKey: false,
        shiftKey: false,
        altKey: false,
        prevented: false,
        preventDefault() {
            this.prevented = true;
        },
        ...overrides,
    };
    return event;
};

async function until(predicate, limitMs = 3000) {
    const started = Date.now();
    while (!predicate()) {
        if (Date.now() - started > limitMs) throw new Error('Timed out waiting for the sign-out.');
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
}

test('a plain click removes this browser first, then follows the sign-out link', async () => {
    const calls = setUpBrowser({ subscription: { endpoint: ENDPOINT } });
    const event = click();
    leave.signOutFromLink(event, '/logout?_wpnonce=1');
    assert.equal(event.prevented, true, 'The app takes over the click.');
    await until(() => calls.some(([kind]) => kind === 'assign'));
    assert.deepEqual(calls.slice(0, -1).sort(), [
        ['delete', `iarf/v1/push/devices/${deviceIdFor(ENDPOINT)}`],
        ['unsubscribe'],
    ]);
    assert.deepEqual(calls.at(-1), ['assign', '/logout?_wpnonce=1']);
});

test('a click with a modifier key keeps the browser behaviour and removes nothing', async () => {
    const calls = setUpBrowser({ subscription: { endpoint: ENDPOINT } });
    const event = click({ ctrlKey: true });
    leave.signOutFromLink(event, '/logout');
    await new Promise((resolve) => setTimeout(resolve, 20));
    assert.equal(event.prevented, false);
    assert.deepEqual(calls, []);
});

test('without a subscription on this browser the link is followed at once', async () => {
    const calls = setUpBrowser({ subscription: null });
    await leave.followSignOutLink('/logout');
    assert.deepEqual(calls, [['assign', '/logout']]);
});

test('a browser without service workers follows the link', async () => {
    const calls = setUpBrowser({ serviceWorker: false });
    await leave.followSignOutLink('/logout');
    assert.deepEqual(calls, [['assign', '/logout']]);
});

test('a server that does not answer does not hold the sign-out up beyond the limit', async () => {
    const calls = setUpBrowser({
        subscription: { endpoint: ENDPOINT },
        remove: () => new Promise(() => {}),
    });
    const started = Date.now();
    await leave.followSignOutLink('/logout');
    const elapsed = Date.now() - started;
    assert.ok(elapsed >= leave.PUSH_DEVICE_LEAVE_LIMIT_MS - 50, `Waited ${elapsed} ms.`);
    assert.ok(elapsed < leave.PUSH_DEVICE_LEAVE_LIMIT_MS + 1000, `Waited ${elapsed} ms.`);
    assert.ok(
        calls.some(([kind]) => kind === 'unsubscribe'),
        'The browser stops its subscription anyway.',
    );
    assert.deepEqual(calls.at(-1), ['assign', '/logout']);
});

test('a refused removal still drops the browser subscription and follows the link', async () => {
    const calls = setUpBrowser({
        subscription: { endpoint: ENDPOINT },
        remove: async () => {
            throw new Error('Refused.');
        },
    });
    await leave.followSignOutLink('/logout');
    assert.ok(
        calls.some(([kind]) => kind === 'unsubscribe'),
        'The browser stops its subscription anyway.',
    );
    assert.deepEqual(calls.at(-1), ['assign', '/logout']);
});

test('signing out from a browser with alerts keeps the member for the next sign-in', async () => {
    const calls = setUpBrowser({ subscription: { endpoint: ENDPOINT }, userId: 7 });
    await leave.followSignOutLink('/logout');
    assert.equal(
        calls.storage.getItem('iarf-network-push-resume-user'),
        '7',
        'The clearing of private state that follows the sign-out keeps the mark.',
    );
    assert.deepEqual(calls.at(-1), ['assign', '/logout']);
});

test('signing out from a browser without alerts leaves no mark behind', async () => {
    const calls = setUpBrowser({ subscription: null, userId: 7 });
    await leave.followSignOutLink('/logout');
    assert.equal(calls.storage.getItem('iarf-network-push-resume-user'), null);
});

test('private session state is cleared while a server that does not answer still holds the removal', async () => {
    const calls = setUpBrowser({
        subscription: { endpoint: ENDPOINT },
        remove: () => new Promise(() => {}),
    });
    window.sessionStorage.setItem('iarf-network-shell-notifications-preview-v1', 'open');
    const finished = leave.followSignOutLink('/logout');
    await new Promise((resolve) => setTimeout(resolve, 50));
    assert.equal(
        window.sessionStorage.getItem('iarf-network-shell-notifications-preview-v1'),
        null,
        'The private session state is cleared at once, not after the limit.',
    );
    assert.equal(
        calls.some(([kind]) => kind === 'assign'),
        false,
        'The link waits for the removal or the limit.',
    );
    await finished;
    assert.deepEqual(calls.at(-1), ['assign', '/logout']);
});
