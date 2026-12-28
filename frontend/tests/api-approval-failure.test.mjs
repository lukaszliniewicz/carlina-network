import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

// The "Access changed" toast is raised only when the server reports an account
// state other than the one the page was loaded with.

const require = createRequire(import.meta.url);
const axios = require('axios');
let dom, client, getApiFailure;

before(async () => {
    dom = new JSDOM('', { url: 'https://network.invalid' });
    globalThis.window = dom.window;
    globalThis.CustomEvent = dom.window.CustomEvent;
    window.IARF_Settings = { root: 'https://network.invalid/wp-json/', user_id: 8 };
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
    ({ default: client, getApiFailure } = module.exports);
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.CustomEvent;
});

async function refuse(loadedState, status, code) {
    window.IARF_Settings.approval_status = loadedState;
    const events = [];
    const listener = (event) => events.push(event.detail);
    window.addEventListener('iarf-api-failure', listener);
    let failure;
    try {
        await client.get('iarf-lms/v1/courses/77/course-work', {
            adapter: async (request) => {
                throw new axios.AxiosError(
                    'Fixture refusal',
                    'ERR_BAD_REQUEST',
                    request,
                    undefined,
                    {
                        status,
                        headers: {},
                        config: request,
                        data: { code, message: 'Fixture', data: { status } },
                    },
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

test('a pending account refused as pending gets no access-changed toast', async () => {
    const { events, failure } = await refuse('pending', 403, 'pending_approval');
    assert.equal(failure.kind, 'forbidden');
    assert.deepEqual(events, []);
});

test('other refusals of a pending account stay with the calling view', async () => {
    const { events, failure } = await refuse('pending', 403, 'rest_forbidden');
    assert.equal(failure.kind, 'forbidden');
    assert.deepEqual(events, []);
});

test('an approved page told the account is pending asks for a reload', async () => {
    const { events, failure } = await refuse('approved', 403, 'pending_approval');
    assert.equal(failure.kind, 'approval');
    assert.equal(events.length, 1);
    assert.equal(events[0].kind, 'approval');
});

test('a suspension reported to an approved or pending page asks for a reload', async () => {
    for (const loadedState of ['approved', 'pending']) {
        const { events, failure } = await refuse(loadedState, 403, 'account_suspended');
        assert.equal(failure.kind, 'approval', loadedState);
        assert.equal(events.length, 1, loadedState);
    }
});

test('a suspended page refused as suspended gets no access-changed toast', async () => {
    const { events, failure } = await refuse('suspended', 403, 'account_suspended');
    assert.equal(failure.kind, 'forbidden');
    assert.deepEqual(events, []);
});

test('an ordinary refusal of an approved member is not an approval change', async () => {
    const { events, failure } = await refuse('approved', 403, 'rest_forbidden');
    assert.equal(failure.kind, 'forbidden');
    assert.deepEqual(events, []);
});
