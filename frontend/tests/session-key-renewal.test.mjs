import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';

// A page left open outlives its REST nonce. The real client and the real shell reader run against
// a small stand-in for WordPress: it knows who is signed in and which key it accepts.

const require = createRequire(import.meta.url);
const EXPIRED = { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' };
let dom, app, site;
const notices = [];

before(async () => {
    dom = new JSDOM('', { url: 'https://network.invalid/network/' });
    globalThis.window = dom.window;
    globalThis.CustomEvent = dom.window.CustomEvent;
    dom.window.addEventListener('iarf-api-failure', (event) => notices.push(event.detail.kind));
    window.IARF_Settings = {};
    const compiled = await build({
        stdin: {
            contents: `
                export { default as client } from './api/client.ts';
                export { shellRestGet } from './shared/utils/shellRest.ts';
            `,
            resolveDir: fileURLToPath(new URL('../src/', import.meta.url)),
            sourcefile: 'session-key-entry.ts',
            loader: 'ts',
        },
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
    app = module.exports;

    const wordpress = (key) => {
        if (!key) return site.signedIn ? { status: 401, body: { code: 'rest_forbidden' } } : null;
        if (key !== site.key) return { status: 403, body: EXPIRED };
        return null;
    };
    app.client.defaults.adapter = async (config) => {
        const key = config.headers.get('X-WP-Nonce');
        site.calls.push({
            url: config.url,
            key,
            body: config.data,
            idempotency: config.headers.get('Idempotency-Key'),
        });
        const refusal = wordpress(key);
        const response = {
            data: refusal ? refusal.body : { ok: true },
            status: refusal ? refusal.status : 200,
            statusText: '',
            headers: refusal ? {} : { 'x-wp-nonce': site.next ?? site.key },
            config,
            request: {},
        };
        if (refusal) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
        return response;
    };
    globalThis.fetch = async (input, init = {}) => {
        const url = String(input);
        const key = new Headers(init.headers).get('X-WP-Nonce');
        if (url.includes('action=rest-nonce')) {
            site.asked += 1;
            if (site.ajaxDown) return new Response('busy', { status: 503 });
            return site.signedIn
                ? new Response(site.key, { status: 200 })
                : new Response('0', { status: 400 });
        }
        const refusal = wordpress(key);
        if (refusal) return Response.json(refusal.body, { status: refusal.status });
        return Response.json(url.endsWith('/iarf/v1/me') ? { id: site.signedIn } : { ok: true });
    };
});

beforeEach(() => {
    notices.length = 0;
    site = { signedIn: 8, key: 'bbbbbbbbbb', asked: 0, calls: [] };
    Object.assign(window.IARF_Settings, {
        root: 'https://network.invalid/wp-json/',
        nonce_url: 'https://network.invalid/wp-admin/admin-ajax.php?action=rest-nonce',
        nonce: 'aaaaaaaaaa',
        user_id: 8,
    });
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.CustomEvent;
});

test('the key that comes with an answer is used for the next request', async () => {
    window.IARF_Settings.nonce = site.key;
    site.next = 'cccccccccc';
    await app.client.get('iarf/v1/one');
    site.key = 'cccccccccc';
    await app.client.get('iarf/v1/two');
    assert.deepEqual(
        site.calls.map((call) => call.key),
        ['bbbbbbbbbb', 'cccccccccc'],
    );
    assert.equal(site.asked, 0);
});

test('a refused key is renewed once and the same request goes out again, unnoticed', async () => {
    const answers = await Promise.all([
        app.client.post('iarf/v1/activity', { content: 'Zażółć "gęślą"' }),
        app.client.get('iarf/v1/feed'),
    ]);
    assert.deepEqual(
        answers.map((answer) => answer.data),
        [{ ok: true }, { ok: true }],
    );
    assert.equal(site.asked, 1, 'both waited for one renewal');
    const [first, second] = site.calls.filter((call) => call.url === 'iarf/v1/activity');
    assert.equal(second.key, 'bbbbbbbbbb');
    assert.equal(second.body, first.body, 'the text is sent as it was');
    assert.equal(second.idempotency, first.idempotency);
    assert.deepEqual(notices, []);
});

test('somebody who has been signed out is told so, once per request', async () => {
    site.signedIn = 0;
    site.key = 'dddddddddd';
    await assert.rejects(app.client.post('iarf/v1/activity', { content: 'text' }), (error) => {
        assert.equal(error.iarf.kind, 'session');
        return true;
    });
    assert.equal(site.calls.length, 1, 'it is not sent again');
    assert.deepEqual(notices, ['session']);
});

test('nothing is sent in the name of another account that signed in since', async () => {
    site.signedIn = 31;
    await assert.rejects(app.client.post('iarf/v1/activity', { content: 'text' }), (error) => {
        assert.equal(error.iarf.kind, 'session');
        return true;
    });
    assert.equal(site.calls.length, 1);
    assert.equal(window.IARF_Settings.nonce, 'aaaaaaaaaa');
});

test('a page told that another account is signed in can tell it from a sign-out', async () => {
    site.signedIn = 31;
    await assert.rejects(app.client.post('iarf/v1/activity', { content: 'text' }), (error) => {
        assert.equal(error.iarf.kind, 'session');
        assert.equal(error.iarf.memberChanged, true);
        return true;
    });
});

test('a sign-out does not count as a change of account', async () => {
    site.signedIn = 0;
    site.key = 'dddddddddd';
    await assert.rejects(app.client.post('iarf/v1/activity', { content: 'text' }), (error) => {
        assert.equal(error.iarf.kind, 'session');
        assert.equal(error.iarf.memberChanged, undefined);
        return true;
    });
});

test('a server that cannot be asked does not count as the end of the session', async () => {
    site.ajaxDown = true;
    await assert.rejects(app.client.get('iarf/v1/feed'), (error) => {
        assert.equal(error.iarf.kind, 'http');
        assert.equal(error.iarf.retryable, true);
        return true;
    });
    assert.deepEqual(notices, []);
});

test('a visitor with an old stored page goes on without a key', async () => {
    Object.assign(window.IARF_Settings, { user_id: 0 });
    site.signedIn = 0;
    const answer = await app.client.get('iarf/v1/courses');
    assert.deepEqual(answer.data, { ok: true });
    assert.equal(site.asked, 0);
    assert.equal(site.calls.at(-1).key ?? null, null);
});

test('the site-wide sidebar renews the key too', async () => {
    assert.deepEqual(await app.shellRestGet('iarf/v1/shell'), { ok: true });
    assert.equal(window.IARF_Settings.nonce, 'bbbbbbbbbb');
});
