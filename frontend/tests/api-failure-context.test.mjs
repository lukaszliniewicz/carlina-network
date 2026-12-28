import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

const require = createRequire(import.meta.url);
let dom, client, getApiFailure, silentRequestConfig;
const axios = require('axios');
before(async () => {
    dom = new JSDOM('', { url: 'https://library.invalid' });
    globalThis.window = dom.window;
    globalThis.CustomEvent = dom.window.CustomEvent;
    window.IARF_Settings = { root: 'https://library.invalid/wp-json/', user_id: 8 };
    const compiled = await build({
        entryPoints: [fileURLToPath(new URL('../src/api/client.ts', import.meta.url))],
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['axios'],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ default: client, getApiFailure, silentRequestConfig } = module.exports);
});
after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.CustomEvent;
});

async function fail(path, config = {}, status = 0, code = '') {
    const events = [];
    const listener = (event) => events.push(event.detail);
    window.addEventListener('iarf-api-failure', listener);
    let failure;
    try {
        await client.get(path, {
            ...config,
            adapter: async (request) => {
                throw new axios.AxiosError(
                    'Fixture failure',
                    code || (status ? 'ERR_BAD_RESPONSE' : 'ECONNABORTED'),
                    request,
                    undefined,
                    status ? { status, headers: {}, config: request } : undefined,
                );
            },
        });
    } catch (error) {
        failure = getApiFailure(error);
    } finally {
        window.removeEventListener('iarf-api-failure', listener);
    }
    return { events, failure };
}

test('message polling timeouts are identified without exposing request tokens', async () => {
    const { events, failure } = await fail('iarf/v1/messages/unread-count?nonce=PRIVATE_TOKEN');
    assert.equal(failure.operation, 'message_count');
    assert.equal(failure.kind, 'timeout');
    assert.equal(events.length, 1);
    assert.doesNotMatch(JSON.stringify(events), /PRIVATE_TOKEN|nonce|unread-count/);
});
test('ordinary requests retain their general failure handling', async () => {
    const { events, failure } = await fail('iarf-lms/v1/courses/80');
    assert.equal(failure.operation, undefined);
    assert.equal(events.length, 1);
});
test('silent progress delivery rejects for queue retry without a timeout toast event', async () => {
    const { events, failure } = await fail(
        'iarf-lms/v1/courses/80/learning-events/batch',
        silentRequestConfig(),
    );
    assert.equal(failure.operation, 'learning_events');
    assert.equal(failure.retryable, true);
    assert.deepEqual(events, []);
});
test('background request suppression preserves session-expiration warnings', async () => {
    const { events, failure } = await fail(
        'iarf-lms/v1/courses/80/learning-events/batch',
        silentRequestConfig(),
        401,
    );
    assert.equal(failure.kind, 'session');
    assert.equal(events.length, 1);
});
test('a blocked analytics or device-timezone request never reports the member offline', async () => {
    for (const path of ['iarf/v1/analytics/visit', 'iarf/v1/members/me/device-timezone']) {
        const { events, failure } = await fail(path, {}, 0, 'ERR_NETWORK');
        assert.equal(failure.kind, 'offline');
        assert.deepEqual(events, [], `${path} raised a connection toast`);
    }
});
test('a request the page needs still reports a lost connection', async () => {
    const { events } = await fail('buddypress/v1/activity', {}, 0, 'ERR_NETWORK');
    assert.deepEqual(
        events.map((event) => event.kind),
        ['offline'],
    );
});
